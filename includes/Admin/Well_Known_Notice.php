<?php
namespace BCS_MCP\Admin;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Detects when something outside this plugin's control is blocking OAuth
 * discovery/registration — a web server or CDN intercepting /.well-known/*
 * before PHP runs, or a host redirecting POST /register with a 301 that
 * OAuth clients won't follow — and surfaces a specific, actionable admin
 * notice instead of leaving the admin to guess from a vague "couldn't
 * connect" message in their AI client.
 *
 * These are all cases no WordPress or plugin setting can fix; the point of
 * this class is purely diagnosis and pointing the admin at the right fix.
 */
class Well_Known_Notice {

    const TRANSIENT_KEY          = 'bcs_mcp_well_known_status';
    const TRANSIENT_TTL          = 12 * HOUR_IN_SECONDS;
    const TRANSIENT_TTL_WAF      = 1 * HOUR_IN_SECONDS;
    const REGISTER_301_TRANSIENT = 'bcs_mcp_register_301_status';
    const DISMISS_KEY_PREFIX     = 'bcs_mcp_well_known_dismissed_';
    const RECHECK_ACTION         = 'bcs_mcp_recheck_well_known';
    const RECHECK_NONCE          = 'bcs_mcp_recheck_well_known_nonce';

    public function __construct() {
        add_action( 'admin_notices', [ $this, 'maybe_render_notice' ] );
        add_action( 'admin_init', [ $this, 'maybe_dismiss' ] );
        add_action( 'update_option_bcs_mcp_settings', [ $this, 'invalidate_check' ] );
        add_action( 'update_option_permalink_structure', [ $this, 'invalidate_check' ] );
        add_action( 'admin_post_' . self::RECHECK_ACTION, [ $this, 'handle_recheck' ] );
    }

    public function maybe_render_notice() {
        if ( ! current_user_can( 'manage_options' ) ) { return; }

        $screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
        if ( ! $screen || false === strpos( (string) $screen->id, 'bcs-mcp' ) ) {
            // Also show on the main Plugins list screen, same as the other admin notices in this plugin.
            if ( ! $screen || 'plugins' !== $screen->id ) {
                return;
            }
        }

        $settings = get_option( 'bcs_mcp_settings', [] );
        if ( empty( $settings['enabled'] ) ) { return; }

        if ( $this->is_dev_host() ) { return; }
        if ( is_multisite() && ! is_main_site() ) { return; }

        // Cheapest possible early exit: rewrite rules never fire on Plain
        // permalinks, so every downstream check would misdiagnose the 404.
        if ( '' === (string) get_option( 'permalink_structure', '' ) ) {
            $this->render_notice(
                'plain_permalinks',
                __( 'OAuth discovery requires pretty permalinks.', 'bcs-mcp-manager' ),
                sprintf(
                    /* translators: %s: literal URL path code */
                    __( 'WordPress is currently set to Plain permalinks. This plugin serves its OAuth endpoints (%s and others) from the domain root via rewrite rules, which don\'t fire on Plain. AI clients can\'t complete a connection until this changes.', 'bcs-mcp-manager' ),
                    '<code>/.well-known/oauth-authorization-server</code>'
                ),
                __( 'The fix takes 10 seconds: open Settings → Permalinks, choose any option except Plain, and Save Changes.', 'bcs-mcp-manager' ),
                admin_url( 'options-permalink.php' ),
                __( 'Fix in Permalink Settings', 'bcs-mcp-manager' )
            );
            return;
        }

        $status = $this->check_well_known();

        $notices = [
            'sucuri_cloudproxy_blocked' => [
                __( 'OAuth discovery is being blocked at the Sucuri firewall edge.', 'bcs-mcp-manager' ),
                sprintf(
                    /* translators: %s: literal URL path code */
                    __( 'Sucuri / CloudProxy is intercepting %s and returning a 404 before your site receives the request. This is an edge-CDN configuration change, not a WordPress or host-server setting.', 'bcs-mcp-manager' ),
                    '<code>/.well-known/oauth-authorization-server</code>'
                ),
                __( 'In your Sucuri firewall dashboard, add /.well-known/*, /authorize, /token, and /register to Allow URL Paths.', 'bcs-mcp-manager' ),
            ],
            'blocked' => [
                __( 'OAuth discovery is being blocked before WordPress sees it.', 'bcs-mcp-manager' ),
                sprintf(
                    /* translators: %s: literal URL path code */
                    __( '%s is 404ing before WordPress ever sees the request. Usually your host or CDN blocking dot-prefixed paths by default — but an active security plugin\'s own firewall can do this too.', 'bcs-mcp-manager' ),
                    '<code>/.well-known/oauth-authorization-server</code>'
                ),
                $this->build_blocked_fix_text(),
            ],
            'body_is_html' => [
                __( 'OAuth discovery is being served as HTML instead of JSON.', 'bcs-mcp-manager' ),
                sprintf(
                    /* translators: %s: literal URL path code */
                    __( '%s returned an HTML document instead of JSON. Another plugin (often a membership/login plugin) or your theme is intercepting the request and serving its own page. AI clients require JSON here and will fail to connect.', 'bcs-mcp-manager' ),
                    '<code>/.well-known/oauth-authorization-server</code>'
                ),
                __( 'Check any membership/access-control plugin for an "unrestricted URLs" list and add the OAuth paths to it, then re-save Permalinks. If unsure, deactivate other plugins one at a time to find the culprit.', 'bcs-mcp-manager' ),
            ],
        ];

        if ( isset( $notices[ $status ] ) ) {
            [ $title, $body, $fix ] = $notices[ $status ];
            $this->render_notice( $status, $title, $body, $fix );
            return;
        }

        // Second, independent self-check: does the host 301-redirect
        // POST /register to /register/? OAuth clients don't follow
        // redirects on POST, so registration silently dies pre-PHP even
        // when .well-known/ discovery works fine — a completely different
        // failure mode from the ones above.
        if ( $this->check_register_301() ) {
            $this->render_notice(
                'register_301',
                __( 'OAuth registration may be blocked by your web server.', 'bcs-mcp-manager' ),
                sprintf(
                    /* translators: 1: literal URL path code, 2: literal URL path code */
                    __( 'Your web server is redirecting %1$s to %2$s with a 301. OAuth clients don\'t follow 301 redirects on POST requests, so the AI client\'s registration request dies before it reaches this plugin. This is a web-server config issue (nginx, Apache mod_dir, or .htaccess canonicalization), not a plugin setting.', 'bcs-mcp-manager' ),
                    '<code>/register</code>',
                    '<code>/register/</code>'
                ),
                __( 'Ask your host to disable trailing-slash redirects for /register, /token, and /authorize, or add explicit rewrite rules that skip canonicalization for those exact paths.', 'bcs-mcp-manager' )
            );
        }
    }

    /**
     * Known security/firewall plugins whose own protection layer can run
     * before WordPress loads (Wordfence's optional "Extended Protection"
     * mode, for example, installs a .user.ini/auto_prepend_file that runs
     * ahead of WordPress entirely) — so a 'blocked' classification can come
     * from one of these just as easily as from host/CDN infrastructure.
     */
    private static function known_security_plugins() {
        return [
            'wordfence/wordfence.php'                             => 'Wordfence Security',
            'all-in-one-wp-security-and-firewall/wp-security.php' => 'All In One WP Security & Firewall',
            'better-wp-security/better-wp-security.php'           => 'iThemes/Solid Security',
            'sucuri-scanner/sucuri.php'                           => 'Sucuri Security',
            'wp-cerber/wp-cerber.php'                              => 'WP Cerber Security',
        ];
    }

    /**
     * Builds the fix guidance for the generic 'blocked' case, naming any
     * currently-active security plugin explicitly when one is found so the
     * admin knows exactly which settings screen to check first, instead of
     * only pointing at their host/CDN.
     */
    private function build_blocked_fix_text() {
        if ( ! function_exists( 'is_plugin_active' ) ) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        $active = [];
        foreach ( self::known_security_plugins() as $plugin_file => $label ) {
            if ( is_plugin_active( $plugin_file ) ) { $active[] = $label; }
        }

        $host_cdn_text = __( 'Allowlist /.well-known/*, /authorize, /token, and /register with your host or CDN.', 'bcs-mcp-manager' );

        if ( empty( $active ) ) {
            return $host_cdn_text . ' ' . __( 'No WordPress setting can fix this.', 'bcs-mcp-manager' );
        }

        $active_html = implode( ', ', array_map( function ( $label ) {
            return '<strong>' . esc_html( $label ) . '</strong>';
        }, $active ) );

        return $host_cdn_text . ' ' . sprintf(
            /* translators: %s: comma-separated list of detected security plugin names, each wrapped in <strong>. */
            __( 'Also check %s\'s firewall settings for the same URLs — it can block requests just as early as a host or CDN.', 'bcs-mcp-manager' ),
            $active_html
        );
    }

    /**
     * Probe the discovery endpoint and classify the response. Cached in a
     * transient so this never runs more than once per TTL per site.
     *
     * Returns one of: 'ok', 'blocked', 'sucuri_cloudproxy_blocked',
     * 'body_is_html', 'unknown'.
     */
    private function check_well_known() {
        $cached = get_transient( self::TRANSIENT_KEY );
        if ( false !== $cached ) { return $cached; }

        $response = wp_remote_get(
            set_url_scheme( home_url( '/.well-known/oauth-authorization-server' ) ),
            [ 'timeout' => 5, 'redirection' => 0, 'user-agent' => 'ByteCoreStack MCP Self-Check' ]
        );

        $ttl = self::TRANSIENT_TTL;

        if ( is_wp_error( $response ) ) {
            $status = 'unknown';
        } else {
            $code    = (int) wp_remote_retrieve_response_code( $response );
            $body    = (string) wp_remote_retrieve_body( $response );
            $headers = wp_remote_retrieve_headers( $response );
            $status  = self::classify_response( $code, $body, is_array( $headers ) ? $headers : (array) $headers );
            if ( self::is_waf_signature_header( is_array( $headers ) ? $headers : (array) $headers ) ) {
                $ttl = self::TRANSIENT_TTL_WAF;
            }
        }

        set_transient( self::TRANSIENT_KEY, $status, $ttl );
        return $status;
    }

    /**
     * Pure classifier — no I/O — so the logic is easy to reason about and
     * test in isolation from the HTTP probe itself.
     */
    public static function classify_response( $code, $body, array $headers ) {
        if ( 200 === $code ) {
            $body_head     = strtolower( ltrim( $body ) );
            $html_prefixes = [ '<!doctype html', '<html', '<head' ];
            foreach ( $html_prefixes as $prefix ) {
                if ( 0 === strpos( $body_head, $prefix ) ) { return 'body_is_html'; }
            }

            $data = json_decode( $body, true );
            return ( is_array( $data ) && isset( $data['authorization_servers'] ) ) ? 'ok' : 'unknown';
        }

        if ( 404 === $code ) {
            // PHP served this 404 → a plugin/rewrite-rule problem, not a
            // host-layer block. Don't misdiagnose it as one.
            if ( self::has_php_fingerprint( $headers ) ) { return 'unknown'; }

            $server = strtolower( (string) self::header( $headers, 'server' ) );
            if ( '' !== $server && ( false !== strpos( $server, 'sucuri' ) || false !== strpos( $server, 'cloudproxy' ) ) ) {
                return 'sucuri_cloudproxy_blocked';
            }

            return 'blocked';
        }

        return 'unknown';
    }

    /**
     * True if these headers came from a response PHP actually generated.
     * Used to tell "WordPress itself returned a 404" (plugin/rewrite-rule
     * problem, fixable in wp-admin) apart from "the request never reached
     * PHP" (host/CDN problem, fixable only outside WordPress).
     */
    public static function has_php_fingerprint( array $headers ) {
        $content_type = strtolower( (string) self::header( $headers, 'content-type' ) );
        if ( false !== strpos( $content_type, 'charset' ) ) { return true; }
        $powered_by = strtolower( (string) self::header( $headers, 'x-powered-by' ) );
        return false !== strpos( $powered_by, 'php' );
    }

    /**
     * True if these headers carry a known WAF/edge-CDN fingerprint — used
     * only to shorten the re-check TTL so allowlist changes on WAF-fronted
     * sites surface within an hour instead of half a day.
     */
    public static function is_waf_signature_header( array $headers ) {
        $server = strtolower( (string) self::header( $headers, 'server' ) );
        if ( false !== strpos( $server, 'sucuri' ) || false !== strpos( $server, 'cloudproxy' ) || false !== strpos( $server, 'cloudflare' ) ) {
            return true;
        }
        return null !== self::header( $headers, 'cf-ray' ) || null !== self::header( $headers, 'cf-cache-status' );
    }

    private static function header( array $headers, $name ) {
        foreach ( $headers as $k => $v ) {
            if ( strtolower( (string) $k ) === $name ) {
                return is_array( $v ) ? implode( ',', $v ) : $v;
            }
        }
        return null;
    }

    /**
     * Probe POST /register and detect a host-side trailing-slash 301.
     * Cached separately from the discovery probe — different URL, different
     * method, different failure mode.
     */
    private function check_register_301() {
        $cached = get_transient( self::REGISTER_301_TRANSIENT );
        if ( false !== $cached ) { return 'redirect' === $cached; }

        $response = wp_remote_post(
            set_url_scheme( home_url( '/register' ) ),
            [
                'timeout'     => 5,
                'redirection' => 0,
                'user-agent'  => 'ByteCoreStack MCP Self-Check',
                'headers'     => [ 'Content-Type' => 'application/json' ],
                'body'        => '{}',
            ]
        );

        $status = 'ok';
        if ( ! is_wp_error( $response ) ) {
            $code     = (int) wp_remote_retrieve_response_code( $response );
            $location = (string) wp_remote_retrieve_header( $response, 'location' );
            if ( 301 === $code && '/register/' === (string) wp_parse_url( $location, PHP_URL_PATH ) ) {
                $status = 'redirect';
            }
        }

        set_transient( self::REGISTER_301_TRANSIENT, $status, self::TRANSIENT_TTL );
        return 'redirect' === $status;
    }

    private function is_dev_host() {
        $host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
        if ( '' === $host || 'localhost' === $host || '127.0.0.1' === $host ) { return true; }
        foreach ( [ '.test', '.local', '.localhost', '.dev' ] as $tld ) {
            if ( substr( $host, -strlen( $tld ) ) === $tld ) { return true; }
        }
        return false;
    }

    public static function invalidate_check() {
        delete_transient( self::TRANSIENT_KEY );
        delete_transient( self::REGISTER_301_TRANSIENT );
    }

    public function maybe_dismiss() {
        if ( ! current_user_can( 'manage_options' ) || ! isset( $_GET['bcs_mcp_dismiss_well_known'], $_GET['_wpnonce'] ) ) { return; }
        $key = sanitize_key( wp_unslash( $_GET['bcs_mcp_dismiss_well_known'] ) );
        if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), 'bcs_mcp_dismiss_well_known_' . $key ) ) { return; }
        update_user_meta( get_current_user_id(), self::DISMISS_KEY_PREFIX . $key, time() );
        wp_safe_redirect( remove_query_arg( [ 'bcs_mcp_dismiss_well_known', '_wpnonce' ] ) );
        exit;
    }

    public function handle_recheck() {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( 'You do not have permission to re-check OAuth discovery.', 'bcs-mcp-manager' ), '', [ 'response' => 403 ] );
        }
        check_admin_referer( self::RECHECK_NONCE );
        self::invalidate_check();
        $redirect = wp_get_referer() ?: admin_url();
        wp_safe_redirect( $redirect );
        exit;
    }

    private function render_notice( $key, $title, $body_html, $fix_html, $primary_url = '', $primary_label = '' ) {
        $user_id = get_current_user_id();
        if ( get_user_meta( $user_id, self::DISMISS_KEY_PREFIX . $key, true ) ) { return; }

        $dismiss_url = wp_nonce_url(
            add_query_arg( 'bcs_mcp_dismiss_well_known', $key ),
            'bcs_mcp_dismiss_well_known_' . $key
        );
        ?>
        <div class="notice notice-warning bcs-mcp-well-known-notice">
            <p><strong><?php echo esc_html( 'ByteCoreStack - MCP Connector for AI Tools: ' . $title ); ?></strong></p>
            <p><?php echo wp_kses( $body_html, [ 'code' => [], 'strong' => [] ] ); ?></p>
            <p><?php echo wp_kses( $fix_html, [ 'code' => [], 'strong' => [] ] ); ?></p>
            <p>
                <?php if ( $primary_url ) : ?>
                    <a href="<?php echo esc_url( $primary_url ); ?>" class="button button-primary"><?php echo esc_html( $primary_label ); ?></a>
                <?php endif; ?>
                <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline;margin-left:0.5rem;">
                    <input type="hidden" name="action" value="<?php echo esc_attr( self::RECHECK_ACTION ); ?>" />
                    <?php wp_nonce_field( self::RECHECK_NONCE ); ?>
                    <button type="submit" class="button"><?php esc_html_e( 'Re-check now', 'bcs-mcp-manager' ); ?></button>
                </form>
                <a href="<?php echo esc_url( $dismiss_url ); ?>" class="button-link" style="margin-left: 1rem;"><?php esc_html_e( 'Dismiss', 'bcs-mcp-manager' ); ?></a>
            </p>
        </div>
        <?php
    }
}
