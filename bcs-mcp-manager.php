<?php
/**
 * Plugin Name: ByteCoreStack - MCP Connector for AI Tools
 * Plugin URI:  https://bytecorestack.com/plugins/ai-connector/
 * Description: MCP server for WordPress. Connect Claude, ChatGPT, Cursor, and other MCP-compatible AI clients with OAuth 2.0 (PKCE) and use 360 tools for content, WooCommerce, and SEO, with an activity log and admin dashboard.
 * Version:     1.2.5
 * Author:      ByteCore Stack
 * Author URI:  https://bytecorestack.com
 * License:     GPL-2.0+
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: bcs-mcp-manager
 * Domain Path: /languages
 * Requires PHP: 7.4
 * Requires at least: 6.2
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

define( 'BCS_MCP_VERSION',    '1.2.5' );
define( 'BCS_MCP_PLUGIN_FILE', __FILE__ );
define( 'BCS_MCP_PLUGIN_DIR',  plugin_dir_path( __FILE__ ) );
define( 'BCS_MCP_PLUGIN_URL',  plugin_dir_url( __FILE__ ) );
define( 'BCS_MCP_DB_VERSION',  '2.1.2' );

/* ── PSR-4 autoloader ────────────────────────────────────────────────────── */
spl_autoload_register( function ( $class ) {
    $prefix = 'BCS_MCP\\';
    $base   = BCS_MCP_PLUGIN_DIR . 'includes/';
    if ( strncmp( $prefix, $class, strlen( $prefix ) ) !== 0 ) { return; }
    $relative = substr( $class, strlen( $prefix ) );
    $file     = $base . str_replace( '\\', '/', $relative ) . '.php';
    if ( file_exists( $file ) ) { require $file; }
} );

/* ── Activation / Deactivation ───────────────────────────────────────────── */
register_activation_hook( __FILE__, function () {
    \BCS_MCP\OAuth\Token_Store::create_tables();
    \BCS_MCP\MCP\Server::create_log_table();
    \BCS_MCP\MCP\Undo_Store::create_table();
    flush_rewrite_rules();
    if ( ! get_option( 'bcs_mcp_settings' ) ) {
        update_option( 'bcs_mcp_settings', [
            'enabled'  => false,
            'api_key'  => bin2hex( random_bytes( 16 ) ),
        ] );
    }
    update_option( 'bcs_mcp_db_version', BCS_MCP_DB_VERSION );
    if ( ! wp_next_scheduled( 'bcs_mcp_log_cleanup' ) ) {
        wp_schedule_event( time(), 'daily', 'bcs_mcp_log_cleanup' );
    }
} );

register_deactivation_hook( __FILE__, function () {
    wp_clear_scheduled_hook( 'bcs_mcp_log_cleanup' );
    flush_rewrite_rules();
} );

/* ── Init ────────────────────────────────────────────────────────────────── */
add_action( 'plugins_loaded', function () {
    $bcs_mcp_db_from = get_option( 'bcs_mcp_db_version' );
    if ( $bcs_mcp_db_from !== BCS_MCP_DB_VERSION ) {
        // Before 2.1.2 the database clock stamped log rows; convert them once to site-local time.
        if ( $bcs_mcp_db_from && version_compare( $bcs_mcp_db_from, '2.1.2', '<' ) ) {
            \BCS_MCP\Log_Time::migrate_existing_rows();
        }
        \BCS_MCP\OAuth\Token_Store::create_tables();
        \BCS_MCP\MCP\Server::create_log_table();
        \BCS_MCP\MCP\Undo_Store::create_table();
        \BCS_MCP\OAuth\Token_Store::maybe_migrate();
        update_option( 'bcs_mcp_db_version', BCS_MCP_DB_VERSION );
        if ( ! wp_next_scheduled( 'bcs_mcp_log_cleanup' ) ) {
            wp_schedule_event( time(), 'daily', 'bcs_mcp_log_cleanup' );
        }
    }
    // One-time migration: disable all platform connectors that were saved enabled before the default-off fix.
    if ( ! get_option( 'bcs_mcp_platforms_defaulted_off' ) ) {
        $s = get_option( 'bcs_mcp_settings', [] );
        if ( ! empty( $s['platforms'] ) && is_array( $s['platforms'] ) ) {
            foreach ( $s['platforms'] as $slug => &$pcfg ) {
                $pcfg['enabled'] = false;
            }
            unset( $pcfg );
            update_option( 'bcs_mcp_settings', $s );
        }
        update_option( 'bcs_mcp_platforms_defaulted_off', '1' );
    }

    if ( is_admin() ) {
        new \BCS_MCP\Admin\Settings_Page();
        new \BCS_MCP\Admin\Review_Notice();
        new \BCS_MCP\Admin\Well_Known_Notice();
    }
} );

/* ── OAuth authorize page: enqueue stylesheet via wp_enqueue_scripts ─────── */
add_action( 'wp_enqueue_scripts', function () {
    if ( get_query_var( 'bcs_mcp_oauth' ) !== 'authorize' ) {
        return;
    }
    $base    = set_url_scheme( BCS_MCP_PLUGIN_URL );
    $css_ver = file_exists( BCS_MCP_PLUGIN_DIR . 'assets/css/admin.css' )
        ? filemtime( BCS_MCP_PLUGIN_DIR . 'assets/css/admin.css' )
        : BCS_MCP_VERSION;
    wp_enqueue_style( 'bcs-mcp-oauth', $base . 'assets/css/admin.css', [], $css_ver );
} );

/* ── OAuth rewrite rules ─────────────────────────────────────────────────── */
add_action( 'init', function () {
    add_rewrite_tag( '%bcs_mcp_oauth%', '([a-z_]+)' );
    // Trailing `/?` prevents WordPress canonical redirect from 301-ing the URL,
    // which would turn a POST into a GET and break Dynamic Client Registration.
    add_rewrite_rule( '\.well-known/oauth-protected-resource/?$', 'index.php?bcs_mcp_oauth=protected_resource', 'top' );
    add_rewrite_rule( '\.well-known/oauth-authorization-server/?$', 'index.php?bcs_mcp_oauth=metadata', 'top' );
    add_rewrite_rule( '^authorize/?$', 'index.php?bcs_mcp_oauth=authorize', 'top' );
    add_rewrite_rule( '^token/?$', 'index.php?bcs_mcp_oauth=token', 'top' );
    add_rewrite_rule( '^register/?$', 'index.php?bcs_mcp_oauth=register', 'top' );
} );

// Belt-and-suspenders: stop WordPress canonical redirect on all OAuth paths.
add_filter( 'redirect_canonical', function ( $redirect_url, $requested_url ) {
    $oauth_slugs = [ '/.well-known/oauth', '/authorize', '/token', '/register' ];
    foreach ( $oauth_slugs as $slug ) {
        if ( false !== strpos( $requested_url, $slug ) ) {
            return false;
        }
    }
    return $redirect_url;
}, 10, 2 );

// Auto-flush rewrite rules once per plugin version so live-site upgrades take effect
// without requiring the admin to manually visit Settings → Permalinks.
add_action( 'admin_init', function () {
    if ( get_option( 'bcs_mcp_rewrite_version' ) !== BCS_MCP_VERSION ) {
        flush_rewrite_rules( false );
        update_option( 'bcs_mcp_rewrite_version', BCS_MCP_VERSION );
    }
} );

add_action( 'template_redirect', function () {
    $action = get_query_var( 'bcs_mcp_oauth' );
    if ( $action ) {
        ( new \BCS_MCP\OAuth\Server() )->dispatch( $action );
        exit;
    }
} );

/* ── REST API routes ─────────────────────────────────────────────────────── */
add_action( 'rest_api_init', function () {
    $controller = new \BCS_MCP\API\REST_Controller();
    $controller->register_routes();
} );

/* ── Don't let another plugin's blanket REST lockdown block MCP clients ──────
 * Security plugins (Wordfence, All In One WP Security, iThemes/Solid Security,
 * etc.) commonly ship a "restrict the REST API to logged-in users" toggle that
 * hooks rest_authentication_errors and rejects every anonymous REST request.
 * Our MCP/OAuth routes are intentionally anonymous at the WP-login level —
 * they authenticate the caller themselves via OAuth Bearer token inside
 * handle_mcp()/validate_auth(), so a login-session check is the wrong gate for
 * them. Un-set any error a lower-priority filter already attached, but only
 * for our own namespace — every other route stays subject to whatever the
 * security plugin decided.
 */
add_filter( 'rest_authentication_errors', function ( $result ) {
    if ( ! is_wp_error( $result ) ) {
        return $result;
    }
    // Match the REST route being served, never the raw request URI: a URI check could be satisfied by
    // a query string such as ?x=bcs-mcp/v1 on any other route and lift the lockdown for the whole API.
    $route = isset( $GLOBALS['wp']->query_vars['rest_route'] ) ? (string) $GLOBALS['wp']->query_vars['rest_route'] : '';
    if ( '/bcs-mcp/v1' === $route || 0 === strpos( $route, '/bcs-mcp/v1/' ) ) {
        return null;
    }
    return $result;
}, PHP_INT_MAX );

/* ── Log Retention Cron ─────────────────────────────────────────────────── */
add_action( 'bcs_mcp_log_cleanup', function () {
    global $wpdb;
    $table  = $wpdb->prefix . 'bcs_mcp_logs';
    $cutoff = wp_date( 'Y-m-d H:i:s', time() - 90 * DAY_IN_SECONDS ); // Log times are site-local.
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
    $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE timestamp < %s', $table, $cutoff ) );
    \BCS_MCP\OAuth\Token_Store::cleanup_expired();
    \BCS_MCP\MCP\Undo_Store::cleanup_expired();
} );

/* ── Plugin action links ─────────────────────────────────────────────────── */
add_filter( 'plugin_action_links_bcs-mcp-manager/bcs-mcp-manager.php', function ( $links ) {
    $settings_link = sprintf(
        '<a href="%s">%s</a>',
        esc_url( admin_url( 'admin.php?page=bcs-mcp-settings' ) ),
        esc_html__( 'Settings', 'bcs-mcp-manager' )
    );
    array_unshift( $links, $settings_link );
    return $links;
} );

/* ── WP Admin Dashboard Widget (7-day sparkline) ────────────────────────── */
add_action( 'wp_dashboard_setup', function () {
    if ( ! current_user_can( 'manage_options' ) ) { return; }
    wp_add_dashboard_widget(
        'bcs_mcp_sparkline',
        esc_html__( 'ByteCoreStack - MCP Connector for AI Tools — Activity (7 days)', 'bcs-mcp-manager' ),
        function () {
            global $wpdb;
            $table = $wpdb->prefix . 'bcs_mcp_logs';
            // Log times are site-local, so the 7-day window starts at the site's midnight six days ago.
            $since = wp_date( 'Y-m-d', time() - 6 * DAY_IN_SECONDS ) . ' 00:00:00';
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
            $rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT DATE(timestamp) AS day, COUNT(*) AS cnt FROM %i WHERE timestamp >= %s GROUP BY DATE(timestamp) ORDER BY day ASC', $table, $since ), ARRAY_A );
            $data  = [];
            for ( $i = 6; $i >= 0; $i-- ) {
                $data[ wp_date( 'Y-m-d', time() - $i * DAY_IN_SECONDS ) ] = 0;
            }
            foreach ( $rows as $row ) {
                $data[ $row['day'] ] = (int) $row['cnt'];
            }
            $max     = max( array_values( $data ) ) ?: 1;
            $total   = array_sum( array_values( $data ) );
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
            $errors  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE status = 'error' AND timestamp >= %s", $table, $since ) );
            $success = $total - $errors;
            $err_pct = $total > 0 ? round( $errors / $total * 100 ) : 0;
            ?>
            <div style="font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,sans-serif;padding:2px 0 4px">

                <?php /* ── Stat pills ── */ ?>
                <div style="display:flex;gap:10px;margin-bottom:16px">
                    <div style="flex:1;background:#f0f6fc;border:1px solid #c3d3e8;border-radius:8px;padding:10px 14px">
                        <div style="font-size:20px;font-weight:700;color:#1d2327;line-height:1.1"><?php echo esc_html( number_format_i18n( $total ) ); ?></div>
                        <div style="font-size:11px;color:#50575e;margin-top:3px;text-transform:uppercase;letter-spacing:.04em"><?php esc_html_e( 'Total', 'bcs-mcp-manager' ); ?></div>
                    </div>
                    <div style="flex:1;background:#f0faf5;border:1px solid #b8e0cc;border-radius:8px;padding:10px 14px">
                        <div style="font-size:20px;font-weight:700;color:#00a32a;line-height:1.1"><?php echo esc_html( number_format_i18n( $success ) ); ?></div>
                        <div style="font-size:11px;color:#50575e;margin-top:3px;text-transform:uppercase;letter-spacing:.04em"><?php esc_html_e( 'Success', 'bcs-mcp-manager' ); ?></div>
                    </div>
                    <div style="flex:1;background:<?php echo esc_attr( $errors ? '#fdf2f2' : '#f6f7f7' ); ?>;border:1px solid <?php echo esc_attr( $errors ? '#f5c6c6' : '#dcdcde' ); ?>;border-radius:8px;padding:10px 14px">
                        <div style="font-size:20px;font-weight:700;color:<?php echo esc_attr( $errors ? '#d63638' : '#50575e' ); ?>;line-height:1.1"><?php echo esc_html( number_format_i18n( $errors ) ); ?></div>
                        <div style="font-size:11px;color:#50575e;margin-top:3px;text-transform:uppercase;letter-spacing:.04em"><?php esc_html_e( 'Failed', 'bcs-mcp-manager' ); ?></div>
                    </div>
                </div>

                <?php /* ── Success/error ratio bar ── */ ?>
                <?php if ( $total > 0 ) : ?>
                <div style="margin-bottom:14px">
                    <div style="display:flex;justify-content:space-between;font-size:11px;color:#646970;margin-bottom:5px">
                        <span><?php esc_html_e( 'Success rate', 'bcs-mcp-manager' ); ?></span>
                        <span style="font-weight:600;color:<?php echo esc_attr( $err_pct > 10 ? '#d63638' : '#00a32a' ); ?>"><?php echo esc_html( 100 - $err_pct ); ?>%</span>
                    </div>
                    <div style="height:6px;background:#e5e7eb;border-radius:99px;overflow:hidden">
                        <div style="height:100%;width:<?php echo esc_attr( 100 - $err_pct ); ?>%;background:<?php echo esc_attr( $err_pct > 10 ? '#d63638' : '#00a32a' ); ?>;border-radius:99px;transition:width .4s"></div>
                    </div>
                </div>
                <?php endif; ?>

                <?php /* ── Bar chart ── */ ?>
                <div style="display:flex;align-items:flex-end;gap:3px;height:52px;padding-bottom:18px;border-top:1px solid #f0f0f1;padding-top:12px">
                    <?php foreach ( $data as $day => $cnt ) :
                        $bar_h = max( 3, (int) round( $cnt / $max * 40 ) );
                        $is_today = ( $day === wp_date( 'Y-m-d' ) );
                    ?>
                    <div style="flex:1;display:flex;flex-direction:column;align-items:center;cursor:default" title="<?php echo esc_attr( date_i18n( 'D, M j', strtotime( $day ) ) . ': ' . number_format_i18n( $cnt ) . ' calls' ); ?>">
                        <div style="width:100%;background:<?php echo esc_attr( $cnt ? ( $is_today ? '#2271b1' : '#72aee6' ) : '#e5e7eb' ); ?>;border-radius:3px 3px 0 0;height:<?php echo esc_attr( $bar_h ); ?>px"></div>
                        <span style="font-size:8.5px;color:<?php echo esc_attr( $is_today ? '#2271b1' : '#9ca3af' ); ?>;font-weight:<?php echo esc_attr( $is_today ? '700' : '400' ); ?>;white-space:nowrap;transform:rotate(-40deg);transform-origin:top left;margin-top:3px;display:block"><?php echo esc_html( date_i18n( 'M j', strtotime( $day ) ) ); ?></span>
                    </div>
                    <?php endforeach; ?>
                </div>

                <?php /* ── Footer ── */ ?>
                <div style="display:flex;align-items:center;justify-content:space-between;margin-top:6px">
                    <span style="font-size:11px;color:#a7aaad"><?php esc_html_e( 'Last 7 days', 'bcs-mcp-manager' ); ?></span>
                    <div style="display:flex;gap:12px">
                        <a href="<?php echo esc_url( admin_url( 'admin.php?page=bcs-mcp-manager' ) ); ?>" style="font-size:12px;color:#2271b1;text-decoration:none"><?php esc_html_e( 'Dashboard', 'bcs-mcp-manager' ); ?></a>
                        <a href="<?php echo esc_url( admin_url( 'admin.php?page=bcs-mcp-logs' ) ); ?>" style="font-size:12px;color:#2271b1;text-decoration:none"><?php esc_html_e( 'View log →', 'bcs-mcp-manager' ); ?></a>
                    </div>
                </div>

            </div>
            <?php
        }
    );
} );

/* ── Developer Helper: register a custom MCP tool ───────────────────────── */
if ( ! function_exists( 'bcs_mcp_register_tool' ) ) {
    /**
     * Register a custom MCP tool from any plugin or theme.
     *
     * @param string   $name         Tool name (snake_case, e.g. 'my_plugin_tool').
     * @param string   $description  Human-readable description shown to the AI client.
     * @param array    $input_schema JSON Schema object describing the tool's arguments.
     * @param callable $callback     function( array $args ): mixed — return value is JSON-encoded and sent to the client.
     */
    function bcs_mcp_register_tool( $name, $description, $input_schema, $callback ) {
        add_filter( 'bcs_mcp_tools', function ( $tools ) use ( $name, $description, $input_schema ) {
            $tools[] = [ 'name' => $name, 'description' => $description, 'inputSchema' => $input_schema ];
            return $tools;
        } );
        add_filter( 'bcs_mcp_tool_callback_' . sanitize_key( $name ), function () use ( $callback ) {
            return $callback;
        } );
    }
}

/* ── Force Cache-Control: no-store on all bcs-mcp/* responses ───────────── */
add_filter( 'rest_post_dispatch', function ( $result, $server, $request ) {
    if ( strpos( $request->get_route(), '/bcs-mcp/' ) === 0 ) {
        $result->header( 'Cache-Control', 'no-store, no-cache, must-revalidate' );
        $result->header( 'Pragma', 'no-cache' );
    }
    return $result;
}, 10, 3 );
