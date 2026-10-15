<?php
namespace BCS_MCP\OAuth;

if ( ! defined( 'ABSPATH' ) ) { exit; }

class Server {

    private $current_action = 'unknown';

    /**
     * Minimum capability a WordPress user needs to authorize an AI client and
     * to keep using its tokens. Subscriber and Customer accounts are excluded
     * by default so a self-registered account cannot obtain an MCP token.
     * Filterable via `bcs_mcp_connect_capability`.
     */
    public static function connect_capability() {
        $cap = apply_filters( 'bcs_mcp_connect_capability', 'edit_posts' );
        return ( is_string( $cap ) && '' !== $cap && 'read' !== $cap && 'exist' !== $cap ) ? $cap : 'edit_posts';
    }

    /** Whether the given user may hold MCP tokens for this site. */
    public static function user_can_connect( $user_id ) {
        $user_id = (int) $user_id;
        if ( $user_id <= 0 ) { return false; }
        $user = get_userdata( $user_id );
        if ( ! $user || ! $user->exists() ) { return false; }
        if ( is_multisite() && ! is_user_member_of_blog( $user_id ) && ! is_super_admin( $user_id ) ) { return false; }
        return user_can( $user, self::connect_capability() );
    }

    public function dispatch( $action ) {
        $this->current_action = $action;
        $method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : 'GET';

        if ( in_array( $action, [ 'token', 'register', 'metadata', 'protected_resource' ], true ) ) {
            header( 'Access-Control-Allow-Origin: *' );
            header( 'Access-Control-Allow-Methods: GET, POST, OPTIONS' );
            header( 'Access-Control-Allow-Headers: Content-Type, Authorization' );
            if ( 'OPTIONS' === $method ) { status_header( 204 ); exit; }
        }

        switch ( $action ) {
            case 'protected_resource': $this->protected_resource_metadata(); break;
            case 'metadata':           $this->metadata(); break;
            case 'register':           $this->register( $method ); break;
            case 'authorize':
                'POST' === $method ? $this->authorize_post() : $this->authorize_get();
                break;
            case 'token':              $this->token( $method ); break;
            default: status_header( 404 ); exit;
        }
    }

    private function protected_resource_metadata() {
        $base = set_url_scheme( home_url() );
        $this->json_response( [
            'resource'                 => set_url_scheme( rest_url( 'bcs-mcp/v1' ) ),
            'authorization_servers'    => [ $base ],
            'bearer_methods_supported' => [ 'header' ],
            'scopes_supported'         => [ 'mcp:full' ],
        ], 200, [ 'Cache-Control' => 'public, max-age=3600' ] );
    }

    private function metadata() {
        $base = set_url_scheme( home_url() );
        $this->json_response( [
            'issuer'                                => $base,
            'authorization_endpoint'                => $base . '/authorize',
            'token_endpoint'                        => $base . '/token',
            'registration_endpoint'                 => $base . '/register',
            'response_types_supported'              => [ 'code' ],
            'grant_types_supported'                 => [ 'authorization_code', 'refresh_token' ],
            'token_endpoint_auth_methods_supported' => [ 'none', 'client_secret_post' ],
            'code_challenge_methods_supported'      => [ 'S256' ],
            'scopes_supported'                      => [ 'mcp:full' ],
        ], 200, [ 'Cache-Control' => 'public, max-age=3600' ] );
    }

    private function register( $method = 'GET' ) {
        if ( 'POST' !== $method ) { $this->json_error( 'invalid_request', 'POST method required.', 405 ); }

        $ip  = $this->get_client_ip();
        $key = 'bcs_mcp_reg_rate_' . md5( $ip );
        $cnt = (int) get_transient( $key );
        if ( $cnt >= 10 ) { $this->json_error( 'rate_limit', 'Too many registration attempts.', 429 ); }
        set_transient( $key, $cnt + 1, 60 );

        $body = json_decode( file_get_contents( 'php://input' ), true );
        if ( ! is_array( $body ) ) { $this->json_error( 'invalid_request', 'Invalid JSON body.', 400 ); }

        // Sanitize string fields from the decoded body before use.
        if ( isset( $body['client_name'] ) ) {
            $body['client_name'] = sanitize_text_field( $body['client_name'] );
        }
        if ( isset( $body['token_endpoint_auth_method'] ) ) {
            $body['token_endpoint_auth_method'] = sanitize_text_field( $body['token_endpoint_auth_method'] );
        }
        if ( isset( $body['redirect_uris'] ) && is_array( $body['redirect_uris'] ) ) {
            $body['redirect_uris'] = array_map( 'esc_url_raw', $body['redirect_uris'] );
        }
        if ( isset( $body['grant_types'] ) && is_array( $body['grant_types'] ) ) {
            $body['grant_types'] = array_map( 'sanitize_text_field', $body['grant_types'] );
        }

        $redirect_uris = isset( $body['redirect_uris'] ) && is_array( $body['redirect_uris'] ) ? $body['redirect_uris'] : [];
        if ( empty( $redirect_uris ) ) {
            $this->json_error( 'invalid_redirect_uri', 'At least one redirect_uri is required.', 400 );
        }
        foreach ( $redirect_uris as $uri ) {
            if ( ! $this->is_valid_redirect_uri( $uri ) ) {
                $this->json_error( 'invalid_redirect_uri', 'Redirect URIs must be localhost or HTTPS.', 400 );
            }
        }

        $client = Token_Store::register_client( $body );
        if ( is_wp_error( $client ) ) { $this->json_error( 'server_error', $client->get_error_message(), 500 ); }
        $this->json_response( $client, 201 );
    }

    private function authorize_get() {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended
        $response_type         = isset( $_GET['response_type'] ) ? sanitize_text_field( wp_unslash( $_GET['response_type'] ) ) : '';
        $client_id             = isset( $_GET['client_id'] ) ? sanitize_text_field( wp_unslash( $_GET['client_id'] ) ) : '';
        $redirect_uri          = isset( $_GET['redirect_uri'] ) ? sanitize_text_field( wp_unslash( $_GET['redirect_uri'] ) ) : '';
        $code_challenge        = isset( $_GET['code_challenge'] ) ? sanitize_text_field( wp_unslash( $_GET['code_challenge'] ) ) : '';
        $code_challenge_method = isset( $_GET['code_challenge_method'] ) ? sanitize_text_field( wp_unslash( $_GET['code_challenge_method'] ) ) : '';
        $state                 = isset( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : '';
        $scope                 = isset( $_GET['scope'] ) ? sanitize_text_field( wp_unslash( $_GET['scope'] ) ) : 'mcp:full';

        $client = Token_Store::get_client( $client_id );
        if ( ! $client ) {
            wp_die( esc_html__( 'Unknown client_id.', 'bcs-mcp-manager' ), esc_html__( 'Authorization Error', 'bcs-mcp-manager' ), [ 'response' => 400 ] );
        }
        if ( empty( $redirect_uri ) || ! Token_Store::validate_redirect_uri( $redirect_uri, $client ) ) {
            wp_die( esc_html__( 'Invalid redirect_uri.', 'bcs-mcp-manager' ), esc_html__( 'Authorization Error', 'bcs-mcp-manager' ), [ 'response' => 400 ] );
        }
        if ( 'code' !== $response_type ) {
            $this->authorize_error( $redirect_uri, $state, 'unsupported_response_type', 'Only response_type=code is supported.' );
        }
        if ( empty( $code_challenge ) || 'S256' !== $code_challenge_method ) {
            $this->authorize_error( $redirect_uri, $state, 'invalid_request', 'PKCE with code_challenge_method=S256 is required.' );
        }
        if ( ! is_user_logged_in() ) {
            $authorize_url = add_query_arg( [
                'response_type'         => $response_type,
                'client_id'             => $client_id,
                'redirect_uri'          => $redirect_uri,
                'code_challenge'        => $code_challenge,
                'code_challenge_method' => $code_challenge_method,
                'state'                 => $state,
                'scope'                 => $scope,
            ], set_url_scheme( home_url( '/authorize' ) ) );
            wp_safe_redirect( wp_login_url( $authorize_url ) );
            exit;
        }
        if ( ! self::user_can_connect( get_current_user_id() ) ) {
            wp_die( esc_html__( 'Your account does not have permission to connect AI clients to this site. Ask a site administrator for help.', 'bcs-mcp-manager' ), esc_html__( 'Authorization Error', 'bcs-mcp-manager' ), [ 'response' => 403 ] );
        }

        // Shown on the consent screen: where the access will actually go, and a warning when a
        // self-registered client uses a well-known AI product's name but redirects somewhere else.
        $redirect_host = strtolower( (string) wp_parse_url( $redirect_uri, PHP_URL_HOST ) );
        $brand_warning = self::brand_mismatch( (string) ( $client['client_name'] ?? '' ), $redirect_host );

        self::send_consent_headers();
        $current_user = wp_get_current_user();
        $rmcp_oauth   = [
            'client_name'           => $client['client_name'] ?? $client_id,
            'client_id'             => $client_id,
            'redirect_uri'          => $redirect_uri,
            'code_challenge'        => $code_challenge,
            'code_challenge_method' => $code_challenge_method,
            'state'                 => $state,
            'scope'                 => $scope,
            'user_display_name'     => $current_user->display_name,
            'site_name'             => get_bloginfo( 'name' ),
            'nonce'                 => wp_create_nonce( 'bcs_mcp_authorize' ),
        ];
        include BCS_MCP_PLUGIN_DIR . 'templates/admin/authorize.php';
        exit;
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
    }

    private function authorize_post() {
        self::send_consent_headers();
        $nonce = isset( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '';
        if ( ! wp_verify_nonce( $nonce, 'bcs_mcp_authorize' ) ) {
            wp_die( esc_html__( 'Security check failed.', 'bcs-mcp-manager' ), '', [ 'response' => 403 ] );
        }

        $redirect_uri          = isset( $_POST['redirect_uri'] ) ? sanitize_text_field( wp_unslash( $_POST['redirect_uri'] ) ) : '';
        $client_id             = isset( $_POST['client_id'] ) ? sanitize_text_field( wp_unslash( $_POST['client_id'] ) ) : '';
        $code_challenge        = isset( $_POST['code_challenge'] ) ? sanitize_text_field( wp_unslash( $_POST['code_challenge'] ) ) : '';
        $code_challenge_method = isset( $_POST['code_challenge_method'] ) ? sanitize_text_field( wp_unslash( $_POST['code_challenge_method'] ) ) : '';
        $state                 = isset( $_POST['state'] ) ? sanitize_text_field( wp_unslash( $_POST['state'] ) ) : '';
        $scope                 = isset( $_POST['scope'] ) ? sanitize_text_field( wp_unslash( $_POST['scope'] ) ) : 'mcp:full';
        $action                = isset( $_POST['action'] ) ? sanitize_text_field( wp_unslash( $_POST['action'] ) ) : '';

        // Validate the client and its registered redirect URI before redirecting anywhere, including on Cancel.
        $client = Token_Store::get_client( $client_id );
        if ( ! $client ) { wp_die( esc_html__( 'Unknown client.', 'bcs-mcp-manager' ), '', [ 'response' => 400 ] ); }
        if ( empty( $redirect_uri ) || ! Token_Store::validate_redirect_uri( $redirect_uri, $client ) ) {
            wp_die( esc_html__( 'Invalid redirect URI.', 'bcs-mcp-manager' ), '', [ 'response' => 400 ] );
        }
        if ( 'allow' !== $action ) {
            $this->authorize_error( $redirect_uri, $state, 'access_denied', 'The user denied the authorization request.' );
        }
        if ( ! is_user_logged_in() ) {
            wp_die( esc_html__( 'Not authenticated.', 'bcs-mcp-manager' ), '', [ 'response' => 401 ] );
        }
        if ( ! self::user_can_connect( get_current_user_id() ) ) {
            $this->authorize_error( $redirect_uri, $state, 'access_denied', 'This account is not allowed to connect AI clients.' );
        }
        if ( empty( $code_challenge ) || 'S256' !== $code_challenge_method ) {
            $this->authorize_error( $redirect_uri, $state, 'invalid_request', 'PKCE with code_challenge_method=S256 is required.' );
        }

        $code = bin2hex( random_bytes( 32 ) );
        Token_Store::store_auth_code( $code, [
            'user_id'               => get_current_user_id(),
            'client_id'             => $client_id,
            'redirect_uri'          => $redirect_uri,
            'code_challenge'        => $code_challenge,
            'code_challenge_method' => $code_challenge_method,
            'scope'                 => $scope,
        ] );

        // add_query_arg() does not encode values; encode them so state cannot inject extra parameters.
        $redirect = add_query_arg( array_map( 'rawurlencode', [ 'code' => $code, 'state' => $state ] ), $redirect_uri );
        // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- the client's exact pre-registered redirect URI, validated above.
        wp_redirect( $redirect );
        exit;
    }

    /**
     * The consent screen must never be framed (clickjacking would let another
     * site trick a logged-in user into clicking "Allow connection"), cached, or
     * leak its URL (which carries state and the PKCE challenge) via Referer.
     */
    private static function send_consent_headers() {
        if ( headers_sent() ) { return; }
        nocache_headers();
        header( 'X-Frame-Options: DENY' );
        header( "Content-Security-Policy: frame-ancestors 'none'" );
        header( 'Referrer-Policy: no-referrer' );
    }

    /**
     * Clients register themselves and choose their own name, so a client could
     * call itself "Claude" while sending access to an unrelated server. Returns
     * the product name when the name claims a well-known AI product but the
     * redirect host is not one of that product's domains (local apps on
     * localhost are allowed), otherwise ''.
     */
    public static function brand_mismatch( $client_name, $redirect_host ) {
        $host = strtolower( trim( (string) $redirect_host, '[]' ) );
        if ( in_array( $host, [ 'localhost', '127.0.0.1', '::1' ], true ) ) { return ''; }
        $brands = [
            'Claude'  => [ 'claude', 'anthropic' ],
            'ChatGPT' => [ 'chatgpt', 'openai' ],
            'Cursor'  => [ 'cursor' ],
            'Gemini'  => [ 'gemini' ],
            'Copilot' => [ 'copilot' ],
        ];
        $domains = [
            'Claude'  => [ 'claude.ai', 'claude.com', 'anthropic.com' ],
            'ChatGPT' => [ 'chatgpt.com', 'openai.com' ],
            'Cursor'  => [ 'cursor.com', 'cursor.sh' ],
            'Gemini'  => [ 'google.com' ],
            'Copilot' => [ 'github.com', 'microsoft.com', 'githubcopilot.com' ],
        ];
        $name = strtolower( $client_name );
        foreach ( $brands as $label => $words ) {
            $claims = false;
            foreach ( $words as $word ) { if ( false !== strpos( $name, $word ) ) { $claims = true; } }
            if ( ! $claims ) { continue; }
            foreach ( $domains[ $label ] as $domain ) {
                if ( $host === $domain || substr( $host, -strlen( '.' . $domain ) ) === '.' . $domain ) { return ''; }
            }
            return $label;
        }
        return '';
    }

    private function token( $method = 'GET' ) {
        // phpcs:disable WordPress.Security.NonceVerification.Missing
        if ( 'POST' !== $method ) { $this->json_error( 'invalid_request', 'POST method required.', 405 ); }
        $grant_type = isset( $_POST['grant_type'] ) ? sanitize_text_field( wp_unslash( $_POST['grant_type'] ) ) : '';
        switch ( $grant_type ) {
            case 'authorization_code': $this->token_authorization_code(); break;
            case 'refresh_token':      $this->token_refresh(); break;
            default: $this->json_error( 'unsupported_grant_type', 'Supported grant types: authorization_code, refresh_token.', 400 );
        }
        // phpcs:enable WordPress.Security.NonceVerification.Missing
    }

    private function token_authorization_code() {
        // phpcs:disable WordPress.Security.NonceVerification.Missing
        $code          = isset( $_POST['code'] ) ? sanitize_text_field( wp_unslash( $_POST['code'] ) ) : '';
        $redirect_uri  = isset( $_POST['redirect_uri'] ) ? sanitize_text_field( wp_unslash( $_POST['redirect_uri'] ) ) : '';
        $client_id     = isset( $_POST['client_id'] ) ? sanitize_text_field( wp_unslash( $_POST['client_id'] ) ) : '';
        $code_verifier = isset( $_POST['code_verifier'] ) ? sanitize_text_field( wp_unslash( $_POST['code_verifier'] ) ) : '';

        if ( empty( $code ) || empty( $client_id ) || empty( $code_verifier ) || empty( $redirect_uri ) ) {
            $this->json_error( 'invalid_request', 'Missing required parameters.', 400 );
        }

        $code_data = Token_Store::consume_auth_code( $code );
        if ( ! $code_data ) { $this->json_error( 'invalid_grant', 'Authorization code is invalid, expired, or already used.', 400 ); }
        if ( ! hash_equals( $code_data['client_id'], $client_id ) ) { $this->json_error( 'invalid_grant', 'client_id mismatch.', 400 ); }
        if ( $redirect_uri !== $code_data['redirect_uri'] ) { $this->json_error( 'invalid_grant', 'redirect_uri mismatch.', 400 ); }
        if ( ! PKCE::verify( $code_verifier, $code_data['code_challenge'] ) ) { $this->json_error( 'invalid_grant', 'PKCE verification failed.', 400 ); }

        $client = Token_Store::get_client( $client_id );
        if ( ! $client ) { $this->json_error( 'invalid_client', 'Unknown client.', 401 ); }
        $this->authenticate_client( $client );
        if ( ! self::user_can_connect( $code_data['user_id'] ) ) {
            $this->json_error( 'invalid_grant', 'The authorizing account is not allowed to connect AI clients.', 400 );
        }

        $tokens = Token_Store::create_token_pair( $client_id, $code_data['user_id'], $code_data['scope'] ?? '' );
        // phpcs:enable WordPress.Security.NonceVerification.Missing
        $this->json_response( $tokens, 200, [ 'Cache-Control' => 'no-store', 'Pragma' => 'no-cache' ] );
    }

    private function token_refresh() {
        // phpcs:disable WordPress.Security.NonceVerification.Missing
        $refresh_token = isset( $_POST['refresh_token'] ) ? sanitize_text_field( wp_unslash( $_POST['refresh_token'] ) ) : '';
        $client_id     = isset( $_POST['client_id'] ) ? sanitize_text_field( wp_unslash( $_POST['client_id'] ) ) : '';
        // phpcs:enable WordPress.Security.NonceVerification.Missing

        if ( empty( $refresh_token ) || empty( $client_id ) ) {
            $this->json_error( 'invalid_request', 'Missing required parameters.', 400 );
        }

        // Authenticate a confidential client before consuming its refresh token.
        $client = Token_Store::get_client( $client_id );
        if ( ! $client ) { $this->json_error( 'invalid_client', 'Unknown client.', 401 ); }
        $this->authenticate_client( $client );

        $token_data = Token_Store::consume_refresh_token( $refresh_token );
        if ( ! $token_data ) {
            $this->log_refresh_failure( $client, Token_Store::diagnose_refresh_token( $refresh_token ) );
            $this->json_error( 'invalid_grant', 'Refresh token is invalid, expired, or revoked.', 400 );
        }
        if ( ! hash_equals( $token_data['client_id'], $client_id ) ) {
            $this->log_refresh_failure( $client, 'refresh token belongs to a different client' );
            $this->json_error( 'invalid_grant', 'client_id mismatch.', 400 );
        }
        if ( ! self::user_can_connect( (int) $token_data['user_id'] ) ) {
            $this->log_refresh_failure( $client, 'the WordPress account no longer exists or no longer has the capability required to connect AI clients' );
            $this->json_error( 'invalid_grant', 'This account is no longer allowed to connect AI clients.', 400 );
        }

        $tokens = Token_Store::create_token_pair( $client_id, (int) $token_data['user_id'], $token_data['scope'] ?? '' );
        $this->json_response( $tokens, 200, [ 'Cache-Control' => 'no-store', 'Pragma' => 'no-cache' ] );
    }

    /**
     * A failed refresh is what an AI client reports as "connection expired".
     * Record it in the Activity log with the specific reason so the admin can see why.
     */
    private function log_refresh_failure( $client, $reason ) {
        global $wpdb;
        $name = is_array( $client ) && ! empty( $client['client_name'] ) ? \BCS_MCP\MCP\Server::canonicalize_client_name( sanitize_text_field( $client['client_name'] ) ) : 'Unknown';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->insert(
            $wpdb->prefix . 'bcs_mcp_logs',
            [
                'mcp_server'    => $name,
                'action'        => 'oauth_refresh_failed',
                'request_data'  => wp_json_encode( new \stdClass() ),
                'response_data' => wp_json_encode( [ 'reason' => $reason . '. The AI client will ask you to reconnect.' ] ),
                'status'        => 'error',
                'timestamp'     => \BCS_MCP\Log_Time::now(),
            ],
            [ '%s', '%s', '%s', '%s', '%s', '%s' ]
        );
    }

    /** Requires client_secret for clients registered as confidential. */
    private function authenticate_client( array $client ) {
        if ( 'client_secret_post' !== ( $client['token_endpoint_auth_method'] ?? 'none' ) ) { return; }
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- OAuth token endpoint; authenticated by client_secret.
        $client_secret = isset( $_POST['client_secret'] ) ? sanitize_text_field( wp_unslash( $_POST['client_secret'] ) ) : '';
        if ( '' === $client_secret || empty( $client['client_secret_hash'] ) || ! hash_equals( (string) $client['client_secret_hash'], hash( 'sha256', $client_secret ) ) ) {
            $this->json_error( 'invalid_client', 'Client authentication failed.', 401 );
        }
    }

    private function json_response( $data, $status = 200, $extra_headers = [] ) {
        status_header( $status );
        header( 'Content-Type: application/json; charset=utf-8' );
        if ( ! isset( $extra_headers['Cache-Control'] ) ) {
            header( 'Cache-Control: no-store, no-cache, must-revalidate' );
            header( 'Pragma: no-cache' );
        }
        foreach ( $extra_headers as $k => $v ) { header( $k . ': ' . $v ); }
        echo wp_json_encode( $data );
        exit;
    }

    private function json_error( $error, $description, $status = 400 ) {
        $this->json_response( [ 'error' => $error, 'error_description' => $description ], $status );
    }

    private function authorize_error( $redirect_uri, $state, $error, $description ) {
        if ( empty( $redirect_uri ) ) {
            wp_die( esc_html( $description ), esc_html__( 'Authorization Error', 'bcs-mcp-manager' ), [ 'response' => 400 ] );
        }
        $redirect = add_query_arg( array_map( 'rawurlencode', [ 'error' => $error, 'error_description' => $description, 'state' => $state ] ), $redirect_uri );
        // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- only reached with a redirect URI validated against the client's registration.
        wp_redirect( $redirect );
        exit;
    }

    private function is_valid_redirect_uri( $uri ) {
        $parsed = wp_parse_url( $uri );
        if ( ! $parsed || empty( $parsed['scheme'] ) || empty( $parsed['host'] ) ) { return false; }
        $is_localhost = in_array( $parsed['host'], [ 'localhost', '127.0.0.1', '::1' ], true );
        return $is_localhost || 'https' === $parsed['scheme'];
    }

    /**
     * Returns the IP address used for the Dynamic Client Registration rate
     * limit. Deliberately uses only REMOTE_ADDR — see the matching note in
     * MCP\Server::get_client_ip() for why X-Forwarded-For is not trusted
     * here (it is attacker-controlled and would make the rate limit
     * trivially bypassable).
     */
    private function get_client_ip() {
        return isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '0.0.0.0';
    }
}
