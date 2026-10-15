<?php
namespace BCS_MCP\MCP;

if ( ! defined( 'ABSPATH' ) ) { exit; }

class Server {

    const RATE_LIMIT = 60;
    private const ALLOWED_USER_META_KEYS = [ 'first_name', 'last_name', 'nickname', 'description', 'locale', 'admin_color', 'show_admin_bar_front' ];

    const MAX_BATCH = 20;
    const BULK_CREATE_LIMIT = 25;
    const BULK_UPDATE_LIMIT = 50;

    private $resolved_client_name = null;
    private $resolved_client_id = '';

    /* ── DB table ──────────────────────────────────────────────────────── */

    public static function create_log_table() {
        global $wpdb;
        $table           = $wpdb->prefix . 'bcs_mcp_logs';
        $charset_collate = $wpdb->get_charset_collate();
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta( "CREATE TABLE IF NOT EXISTS $table (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            timestamp datetime DEFAULT CURRENT_TIMESTAMP NOT NULL,
            mcp_server varchar(100) DEFAULT '' NOT NULL,
            action varchar(255) DEFAULT '' NOT NULL,
            request_data longtext DEFAULT NULL,
            response_data longtext DEFAULT NULL,
            status varchar(20) DEFAULT 'success' NOT NULL,
            PRIMARY KEY  (id),
            KEY action (action(191)),
            KEY status (status),
            KEY timestamp (timestamp)
        ) $charset_collate;" );
    }

    /* ── REST entry points ─────────────────────────────────────────────── */

    /**
     * Shared "is this transport even allowed to run" gate — enforces the
     * server enabled flag and the IP allowlist. Every transport (the main
     * /mcp endpoint as well as the legacy /sse and /messages endpoints)
     * must call this before doing any auth or dispatch work, otherwise a
     * disabled server or an IP-restricted server can still be reached
     * through the legacy routes.
     *
     * @return \WP_REST_Response|null Null when the request may proceed.
     */
    private function check_server_gate() {
        $settings = get_option( 'bcs_mcp_settings', [] );
        if ( empty( $settings['enabled'] ) ) {
            return $this->json_response( [ 'error' => [ 'code' => -32001, 'message' => 'MCP server is disabled.' ] ], 503 );
        }

        if ( ! $this->check_ip_allowlist() ) {
            $this->log_rejection( 'ip_not_allowed', 'Rejected: caller IP is not on the configured allowlist.' );
            return $this->json_response( [ 'error' => [ 'code' => -32001, 'message' => 'IP not allowed.' ] ], 403 );
        }

        return null;
    }

    /**
     * Records a rejected connection attempt to the Activity Log so an admin
     * can actually see *why* an AI client failed to connect, instead of the
     * log staying empty for every failure that never reaches a successful
     * tool call. Deliberately NOT called for the routine "no Authorization
     * header yet" 401 — that's a normal, expected first step of the OAuth
     * discovery handshake for almost every legitimate client and would
     * flood the log with noise rather than signal. Only called for
     * meaningful rejections: a token that was actually presented and
     * rejected, an IP-allowlist block, or a rate limit.
     */
    private function log_rejection( $action, $reason ) {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->insert(
            $wpdb->prefix . 'bcs_mcp_logs',
            [
                'mcp_server'    => $this->detect_client(),
                'action'        => $action,
                'request_data'  => wp_json_encode( new \stdClass() ),
                'response_data' => wp_json_encode( [ 'reason' => $reason ] ),
                'status'        => 'error',
                'timestamp'     => \BCS_MCP\Log_Time::now(),
            ],
            [ '%s', '%s', '%s', '%s', '%s', '%s' ]
        );
    }

    /** Response to send when rest_permission() denies a request; consumed by rest_denied_response(). */
    private $denied_response = null;

    /** Rate-limit result for the current request, so the permission check and the handler count it once. */
    private $rate_limit_ok = null;

    /**
     * REST permission check for the MCP transport routes. Requires the server to be
     * enabled, the caller's IP to be allowed, the per-IP rate limit (POST), and a valid
     * OAuth bearer token whose owner may still connect AI clients.
     */
    public function rest_permission( \WP_REST_Request $request ) {
        $this->denied_response = null;
        $gate = $this->check_server_gate();
        if ( null !== $gate ) {
            return $this->deny( $gate );
        }
        if ( 'POST' === $request->get_method() && ! $this->check_rate_limit( $request ) ) {
            $this->log_rejection( 'rate_limited', 'Rejected: more than 60 requests in one minute from this caller.' );
            return $this->deny( $this->json_response( [ 'error' => [ 'code' => -32029, 'message' => 'Rate limit exceeded. Max 60 requests/minute.' ] ], 429 ) );
        }
        $auth = $this->validate_auth( $request );
        if ( is_wp_error( $auth ) ) {
            $response = $this->json_response( [ 'error' => [ 'code' => -32001, 'message' => $auth->get_error_message() ] ], 401 );
            $response->header( 'WWW-Authenticate', 'Bearer realm="ByteCoreStack - MCP Connector for AI Tools", resource_metadata="' . set_url_scheme( home_url( '/.well-known/oauth-protected-resource' ) ) . '"' );
            return $this->deny( $response );
        }
        return true;
    }

    private function deny( \WP_REST_Response $response ) {
        $this->denied_response = $response;
        return new \WP_Error( 'bcs_mcp_denied', 'Request denied.', [ 'status' => $response->get_status() ] );
    }

    /**
     * rest_post_dispatch: replaces the generic error WordPress builds for a denied
     * permission check with the MCP error body and headers (WWW-Authenticate for OAuth discovery).
     */
    public function rest_denied_response( $result, $server, $request ) {
        if ( null === $this->denied_response || ! $result instanceof \WP_REST_Response ) { return $result; }
        $data = $result->get_data();
        if ( ! is_array( $data ) || ( $data['code'] ?? '' ) !== 'bcs_mcp_denied' ) { return $result; }
        $response = $this->denied_response;
        $this->denied_response = null;
        return $response;
    }

    public function handle_mcp( \WP_REST_Request $request ) {
        $method = $request->get_method();

        if ( 'OPTIONS' === $method ) {
            return $this->options_response();
        }

        $gate = $this->check_server_gate();
        if ( null !== $gate ) {
            return $gate;
        }

        if ( 'DELETE' === $method ) { return $this->handle_delete_session( $request ); }
        if ( 'GET'    === $method ) { return $this->handle_get_stream( $request ); }
        if ( 'POST'   === $method ) { return $this->handle_post_message( $request ); }

        return $this->json_response( [ 'error' => [ 'code' => -32001, 'message' => 'Method not allowed.' ] ], 405 );
    }

    public function handle_info( \WP_REST_Request $request ) {
        return new \WP_REST_Response( [
            'name'       => 'ByteCoreStack - MCP Connector for AI Tools',
            'mcp_url'    => rest_url( 'bcs-mcp/v1/mcp' ),
            'spec'       => '2025-11-25',
            'tools'      => count( $this->get_tools() ),
        ] );
    }

    public function handle_legacy_sse( \WP_REST_Request $request ) {
        $gate = $this->check_server_gate();
        if ( null !== $gate ) {
            return $gate;
        }

        $auth = $this->validate_auth( $request );
        if ( is_wp_error( $auth ) ) {
            $response = $this->json_response( [ 'error' => [ 'code' => -32001, 'message' => $auth->get_error_message() ] ], 401 );
            $response->header( 'WWW-Authenticate', 'Bearer realm="ByteCoreStack - MCP Connector for AI Tools", resource_metadata="' . set_url_scheme( home_url( '/.well-known/oauth-protected-resource' ) ) . '"' );
            return $response;
        }
        // Serve legacy SSE transport to any authenticated client (not just Claude).
        header( 'Content-Type: text/event-stream' );
        header( 'Cache-Control: no-cache' );
        header( 'X-Accel-Buffering: no' ); // Prevent nginx from buffering the SSE stream.
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        echo 'data: ' . wp_json_encode( [ 'type' => 'endpoint', 'endpoint' => esc_url_raw( rest_url( 'bcs-mcp/v1/messages' ) ) ] ) . "\n\n";
        ob_flush(); flush();
        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Squiz.PHP.DiscouragedFunctions.Discouraged
        @set_time_limit( 0 );
        ignore_user_abort( true );
        $started = time();
        while ( ! connection_aborted() && ( time() - $started ) < 3600 ) {
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
            echo ": keepalive\n\n";
            ob_flush(); flush();
            sleep( 15 );
        }
        exit;
    }

    public function handle_legacy_message( \WP_REST_Request $request ) {
        return $this->handle_post_message( $request );
    }

    /* ── MCP method handlers ───────────────────────────────────────────── */

    private function options_response() {
        $response = new \WP_REST_Response( null, 204 );
        $response->header( 'Allow', 'GET, POST, DELETE, OPTIONS' );
        $response->header( 'Access-Control-Allow-Methods', 'GET, POST, DELETE, OPTIONS' );
        $response->header( 'Access-Control-Allow-Headers', 'Content-Type, Authorization, Mcp-Session-Id' );
        return $response;
    }

    private function handle_get_stream( \WP_REST_Request $request ) {
        $auth = $this->validate_auth( $request );
        if ( is_wp_error( $auth ) ) {
            $response = $this->json_response( [
                'error' => [ 'code' => -32001, 'message' => $auth->get_error_message() ],
            ], 401 );
            $response->header( 'WWW-Authenticate', 'Bearer realm="ByteCoreStack - MCP Connector for AI Tools", resource_metadata="' . set_url_scheme( home_url( '/.well-known/oauth-protected-resource' ) ) . '"' );
            return $response;
        }
        return $this->json_response( [ 'error' => [ 'code' => -32001, 'message' => 'Use POST for JSON-RPC requests.' ] ], 405 );
    }

    private function handle_post_message( \WP_REST_Request $request ) {
        $gate = $this->check_server_gate();
        if ( null !== $gate ) {
            return $gate;
        }

        if ( ! $this->check_rate_limit( $request ) ) {
            $this->log_rejection( 'rate_limited', 'Rejected: more than 60 requests in one minute from this caller.' );
            return $this->json_response( [ 'error' => [ 'code' => -32029, 'message' => 'Rate limit exceeded. Max 60 requests/minute.' ] ], 429 );
        }

        $auth = $this->validate_auth( $request );
        if ( is_wp_error( $auth ) ) {
            $response = $this->json_response( [
                'error' => [ 'code' => -32001, 'message' => $auth->get_error_message() ],
            ], 401 );
            $response->header( 'WWW-Authenticate', 'Bearer realm="ByteCoreStack - MCP Connector for AI Tools", resource_metadata="' . set_url_scheme( home_url( '/.well-known/oauth-protected-resource' ) ) . '"' );
            return $response;
        }

        $body = $request->get_json_params();
        if ( empty( $body ) ) {
            return $this->json_response( [ 'jsonrpc' => '2.0', 'id' => null, 'error' => [ 'code' => -32700, 'message' => 'Parse error' ] ], 400 );
        }

        // Batch requests. Capped, because the per-minute rate limit counts an HTTP request once.
        if ( isset( $body[0] ) ) {
            if ( count( $body ) > self::MAX_BATCH ) {
                return $this->json_response( [ 'jsonrpc' => '2.0', 'id' => null, 'error' => [ 'code' => -32600, 'message' => 'Batch too large. At most ' . self::MAX_BATCH . ' requests per batch.' ] ], 400 );
            }
            $responses = [];
            foreach ( $body as $single ) {
                if ( ! is_array( $single ) ) {
                    $responses[] = [ 'jsonrpc' => '2.0', 'id' => null, 'error' => [ 'code' => -32600, 'message' => 'Invalid request' ] ];
                    continue;
                }
                $responses[] = $this->dispatch_jsonrpc( $single, $request );
            }
            $responses = array_filter( $responses );
            return $this->json_response( array_values( $responses ), 200 );
        }

        $result = $this->dispatch_jsonrpc( $body, $request );
        if ( null === $result ) {
            return new \WP_REST_Response( null, 204 );
        }
        $response = $this->json_response( $result, 200 );
        // Per MCP 2025-11-25 spec: include Mcp-Session-Id in the initialize response header.
        // Cursor and other clients use this header to track sessions across requests.
        if ( isset( $result['result']['_meta']['sessionId'] ) ) {
            $response->header( 'Mcp-Session-Id', sanitize_key( $result['result']['_meta']['sessionId'] ) );
        }
        return $response;
    }

    private function handle_delete_session( \WP_REST_Request $request ) {
        $auth = $this->validate_auth( $request );
        if ( is_wp_error( $auth ) ) {
            $response = $this->json_response( [ 'error' => [ 'code' => -32001, 'message' => $auth->get_error_message() ] ], 401 );
            $response->header( 'WWW-Authenticate', 'Bearer realm="ByteCoreStack - MCP Connector for AI Tools", resource_metadata="' . set_url_scheme( home_url( '/.well-known/oauth-protected-resource' ) ) . '"' );
            return $response;
        }
        $session_id = $request->get_header( 'Mcp-Session-Id' );
        if ( $session_id ) {
            delete_transient( 'bcs_mcp_session_' . sanitize_key( $session_id ) );
        }
        return new \WP_REST_Response( null, 204 );
    }

    private function dispatch_jsonrpc( $body, $request ) {
        $id     = $body['id'] ?? null;
        $method = $body['method'] ?? '';
        $params = $body['params'] ?? [];

        if ( empty( $method ) ) {
            return [ 'jsonrpc' => '2.0', 'id' => $id, 'error' => [ 'code' => -32600, 'message' => 'Invalid request' ] ];
        }

        // Notifications (no id) return null.
        $is_notification = ! isset( $body['id'] );

        try {
            switch ( $method ) {
                case 'initialize':
                    $result = $this->handle_initialize( $params );
                    break;
                case 'notifications/initialized':
                    return null;
                case 'ping':
                    $result = new \stdClass();
                    break;
                case 'tools/list':
                    $raw_tools = $this->filter_available_tools( $this->get_tools() );
                    foreach ( $raw_tools as &$_t ) {
                        if ( ! empty( $_t['destructive'] ) ) {
                            if ( isset( $_t['inputSchema']['properties'] ) && is_object( $_t['inputSchema']['properties'] ) ) {
                                $_t['inputSchema']['properties'] = (array) $_t['inputSchema']['properties'];
                            } elseif ( ! isset( $_t['inputSchema']['properties'] ) || ! is_array( $_t['inputSchema']['properties'] ) ) {
                                $_t['inputSchema']['properties'] = [];
                            }
                            $_t['inputSchema']['properties']['confirm'] = [ 'type' => 'boolean', 'description' => 'Set true after reviewing the first-call confirmation preview when destructive confirmation is enabled.' ];
                            unset( $_t['destructive'] );
                        }
                        if ( isset( $_t['inputSchema'] ) ) {
                            $_t['inputSchema'] = $this->normalize_json_schema( $_t['inputSchema'] );
                        }
                    }
                    unset( $_t );
                    $result = [ 'tools' => $raw_tools ];
                    break;
                case 'tools/call':
                    $result = $this->handle_tool_call( $params, $request );
                    break;
                case 'resources/list':
                    $result = [ 'resources' => $this->get_resources() ];
                    break;
                case 'resources/read':
                    $result = $this->handle_resource_read( $params );
                    break;
                case 'prompts/list':
                    $result = [ 'prompts' => $this->get_prompts() ];
                    break;
                case 'prompts/get':
                    $result = $this->handle_prompt_get( $params );
                    break;
                default:
                    if ( $is_notification ) { return null; }
                    return [ 'jsonrpc' => '2.0', 'id' => $id, 'error' => [ 'code' => -32601, 'message' => 'Method not found: ' . esc_html( $method ) ] ];
            }
        } catch ( \Throwable $e ) {
            if ( $is_notification ) { return null; }
            return [ 'jsonrpc' => '2.0', 'id' => $id, 'error' => [ 'code' => -32603, 'message' => $e->getMessage() ] ];
        }

        if ( $is_notification ) { return null; }
        return [ 'jsonrpc' => '2.0', 'id' => $id, 'result' => $result ];
    }

    private function handle_initialize( $params ) {
        $session_id = bin2hex( random_bytes( 16 ) );
        set_transient( 'bcs_mcp_session_' . $session_id, [
            'created'  => time(),
            'protocol' => $params['protocolVersion'] ?? '2025-11-25',
            'client'   => $params['clientInfo'] ?? [],
        ], DAY_IN_SECONDS );

        return [
            'protocolVersion' => '2025-11-25',
            'capabilities'    => [
                'tools'     => [ 'listChanged' => false ],
                'resources' => [ 'listChanged' => false ],
                'prompts'   => [ 'listChanged' => false ],
                'logging'   => new \stdClass(),
            ],
            'serverInfo' => [
                'name'    => 'ByteCoreStack - MCP Connector for AI Tools',
                'version' => BCS_MCP_VERSION,
            ],
            '_meta' => [ 'sessionId' => $session_id ],
        ];
    }

    private function handle_tool_call( $params, $request ) {
        $name = $params['name'] ?? '';
        $args = $params['arguments'] ?? [];

        if ( empty( $name ) ) {
            throw new \Exception( 'Tool name is required.' );
        }
        if ( ! is_array( $args ) ) {
            throw new \Exception( 'Tool arguments must be a JSON object.' );
        }

        $candidates = $this->get_undo_candidates( $name, $args );
        $log_id = $this->log_tool_call( $name, $args );

        // Record what supported tools change so the call can be undone (see Change_Recorder).
        $recorder = ( ! $candidates && Change_Recorder::supports( $name ) ) ? new Change_Recorder( $name ) : null;
        if ( $recorder ) { $recorder->start(); }
        try {
            $result = $this->execute_tool( $name, $args );
        } catch ( \Throwable $e ) {
            if ( $recorder ) { $recorder->stop(); }
            $this->finalize_tool_log( $log_id, 'error', [ 'error' => $e->getMessage() ] );
            throw $e;
        }
        $recorded_changes = $recorder ? $recorder->stop() : [];

        $this->finalize_tool_log( $log_id, 'success', $result );
        $hook_args = 'bcs_undo_operation' === $name ? [ 'undo_token' => '[REDACTED]' ] : $args;
        do_action( 'bcs_mcp_tool_called', $name, $hook_args, $result );

        // Never put the bearer-like undo token in the activity log or action hook.
        if ( $candidates && is_array( $result ) && empty( $result['requires_confirmation'] ) ) {
            $trashed = [];
            foreach ( $candidates as $item ) {
                if ( 'post' === $item['kind'] ) {
                    $post = get_post( $item['id'] );
                    if ( $post && 'trash' === $post->post_status ) { $trashed[] = $item; }
                } elseif ( 'post_update' === $item['kind'] ) {
                    $post = get_post( $item['id'] );
                    if ( $post && Undo_Store::post_fingerprint( $post ) !== $item['before_hash'] ) {
                        $item['after_hash'] = Undo_Store::post_fingerprint( $post );
                        unset( $item['before_hash'] );
                        $trashed[] = $item;
                    }
                } else {
                    $comment = get_comment( $item['id'] );
                    if ( $comment && 'trash' === $comment->comment_approved ) { $trashed[] = $item; }
                }
            }
            if ( $trashed ) {
                $undo = Undo_Store::issue( $name, $trashed, $this->resolved_client_id, (int) $log_id );
                $result = array_merge( $result, $undo ?: [ 'undo_available' => false ] );
            }
        }

        if ( $recorded_changes && is_array( $result ) && empty( $result['requires_confirmation'] ) ) {
            $undo   = Undo_Store::issue( $name, [ [ 'kind' => 'changeset', 'id' => 0, 'changes' => $recorded_changes ] ], $this->resolved_client_id, (int) $log_id );
            $result = array_merge( $result, $undo ?: [ 'undo_available' => false ] );
        }

        return [
            'content' => [
                [ 'type' => 'text', 'text' => wp_json_encode( $result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) ],
            ],
        ];
    }

    /** Only previously live items that a tool can move to WordPress Trash. */
    private function get_undo_candidates( $name, $args ) {
        if ( ! empty( $args['force'] ) ) { return []; }
        $update_tools = [ 'wp_update_post', 'wp_update_page', 'wp_schedule_post', 'wp_set_post_password' ];
        $post_tools = [ 'wp_delete_post', 'wp_delete_page', 'wc_delete_product', 'wc_delete_variation', 'wc_delete_coupon', 'tec_delete_event', 'wp_bulk_trash_posts' ];
        $comment_tools = [ 'wp_delete_comment', 'wp_trash_comment', 'wp_bulk_delete_comments' ];
        if ( in_array( $name, $update_tools, true ) ) {
            $ids = [ 'wp_set_post_password' === $name ? ( $args['post_id'] ?? 0 ) : ( $args['id'] ?? 0 ) ];
            $kind = 'post_update';
        } elseif ( in_array( $name, $post_tools, true ) ) {
            $ids = 'wp_bulk_trash_posts' === $name ? ( $args['post_ids'] ?? [] ) : [ 'wc_delete_variation' === $name ? ( $args['variation_id'] ?? 0 ) : ( $args['id'] ?? 0 ) ];
            $kind = 'post';
        } elseif ( in_array( $name, $comment_tools, true ) ) {
            $ids = 'wp_bulk_delete_comments' === $name ? ( $args['comment_ids'] ?? [] ) : [ 'wp_trash_comment' === $name ? ( $args['comment_id'] ?? 0 ) : ( $args['id'] ?? 0 ) ];
            $kind = 'comment';
        } else {
            return [];
        }
        if ( 'post_update' !== $kind && defined( 'EMPTY_TRASH_DAYS' ) && EMPTY_TRASH_DAYS < 7 ) {
            return []; // WordPress would purge the item before the 7-day undo window ends.
        }
        if ( ! is_array( $ids ) ) { return []; }
        $items = [];
        foreach ( array_unique( array_map( 'intval', $ids ) ) as $id ) {
            if ( $id <= 0 ) { continue; }
            $object = 'comment' === $kind ? get_comment( $id ) : get_post( $id );
            if ( ! $object ) { continue; }
            if ( 'post_update' === $kind ) {
                $items[] = [ 'kind' => $kind, 'id' => $id, 'before' => Undo_Store::post_fields( $object ), 'before_hash' => Undo_Store::post_fingerprint( $object ) ];
            } else {
                $status = 'post' === $kind ? $object->post_status : $object->comment_approved;
                if ( 'trash' !== $status ) { $items[] = [ 'kind' => $kind, 'id' => $id ]; }
            }
        }
        return $items;
    }

    /* ── Auth & Security ───────────────────────────────────────────────── */

    private function validate_auth( $request ) {
        $auth_header = $request->get_header( 'Authorization' );
        if ( $auth_header && strpos( $auth_header, 'Bearer ' ) === 0 ) {
            $token = substr( $auth_header, 7 );
            return $this->validate_bearer_token( $token );
        }
        return new \WP_Error( 'unauthorized', 'Authentication required.' );
    }

    private function validate_bearer_token( $token ) {
        $token_data = \BCS_MCP\OAuth\Token_Store::validate_token( $token );
        if ( ! $token_data ) {
            $this->log_rejection( 'invalid_token', \BCS_MCP\OAuth\Token_Store::diagnose_invalid_token( $token ) );
            return new \WP_Error( 'invalid_token', 'Invalid or expired bearer token.' );
        }
        // Resolve the OAuth client first so even a rejection below is logged under the right client name.
        $this->resolved_client_id = '';
        $this->resolved_client_name = null;
        if ( ! empty( $token_data['client_id'] ) ) {
            $this->resolved_client_id = (string) $token_data['client_id'];
            $client = \BCS_MCP\OAuth\Token_Store::get_client( $token_data['client_id'] );
            if ( $client && ! empty( $client['client_name'] ) ) {
                $this->resolved_client_name = sanitize_text_field( $client['client_name'] );
            }
        }
        // Re-check on every request so a deleted or demoted account loses access immediately.
        if ( ! \BCS_MCP\OAuth\Server::user_can_connect( (int) $token_data['user_id'] ) ) {
            $this->log_rejection( 'invalid_token', 'token owner no longer exists or lacks the capability required to connect AI clients' );
            return new \WP_Error( 'invalid_token', 'This account is not allowed to use the MCP server.' );
        }
        wp_set_current_user( (int) $token_data['user_id'] );
        return true;
    }

    private function check_rate_limit( $request ) {
        if ( null !== $this->rate_limit_ok ) { return $this->rate_limit_ok; }
        $this->rate_limit_ok = $this->count_rate_limit();
        return $this->rate_limit_ok;
    }

    private function count_rate_limit() {
        $ip  = $this->get_client_ip();
        $key = 'bcs_mcp_rl_' . md5( $ip );
        $cnt = (int) get_transient( $key );
        if ( $cnt >= self::RATE_LIMIT ) { return false; }
        set_transient( $key, $cnt + 1, 60 );
        return true;
    }

    /**
     * Returns the IP address used for rate limiting and the IP allowlist.
     *
     * Deliberately uses only REMOTE_ADDR. Headers such as X-Forwarded-For
     * are set by the connecting client itself unless a trusted reverse
     * proxy overwrites them, so trusting them here would let any client
     * spoof its way around the rate limiter and the IP allowlist by
     * sending a different fake header value on every request.
     */
    private function get_client_ip() {
        return isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '0.0.0.0';
    }

    /* ── Logging ───────────────────────────────────────────────────────── */

    private function log_tool_call( $tool_name, $args ) {
        global $wpdb;
        $log_args = [];
        $large_fields = [ 'content_base64', 'content', 'message', 'css' ];
        if ( is_array( $args ) ) {
            foreach ( $args as $key => $value ) {
                if ( $this->is_sensitive_key( $key ) ) {
                    $log_args[ $key ] = '[REDACTED]';
                } elseif ( in_array( $key, $large_fields, true ) && is_string( $value ) && strlen( $value ) > 300 ) {
                    $log_args[ $key ] = '[content truncated — ' . strlen( $value ) . ' chars]';
                } else {
                    $log_args[ $key ] = $value;
                }
            }
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->insert(
            $wpdb->prefix . 'bcs_mcp_logs',
            [
                'mcp_server'    => $this->detect_client(),
                'action'        => sanitize_text_field( $tool_name ),
                'request_data'  => wp_json_encode( empty( $log_args ) ? new \stdClass() : $log_args ),
                'response_data' => null,
                'status'        => 'pending',
                'timestamp'     => \BCS_MCP\Log_Time::now(),
            ],
            [ '%s', '%s', '%s', '%s', '%s', '%s' ]
        );
        return (int) $wpdb->insert_id;
    }

    private function finalize_tool_log( $log_id, $status, $result ) {
        if ( ! $log_id ) return;
        global $wpdb;
        $response = wp_json_encode( $result );
        if ( strlen( $response ) > 10000 ) {
            $response = wp_json_encode( [ '_truncated' => true, 'size' => strlen( $response ) ] );
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->update(
            $wpdb->prefix . 'bcs_mcp_logs',
            [ 'status' => $status, 'response_data' => $response ],
            [ 'id' => $log_id ],
            [ '%s', '%s' ],
            [ '%d' ]
        );
    }

    private function sanitize_elementor_data( $data ) {
        if ( is_array( $data ) ) {
            // Elementor's own editor requires the `unfiltered_html` capability before it
            // will let a user save these two controls, because they're raw CSS / raw HTML
            // attribute injection points. Tools here run without that gate, so the keys are
            // stripped outright rather than merely escaped, at any nesting depth.
            unset( $data['custom_css'], $data['custom_attributes'] );
            return array_map( [ $this, 'sanitize_elementor_data' ], $data );
        }
        if ( is_string( $data ) ) {
            return wp_kses_post( $data );
        }
        return $data;
    }

    /**
     * Sanitizes an incoming ACF value according to the target field's type before
     * it is saved, so callers can never smuggle raw <script>/event-handler markup
     * into a plain text/select/etc. field, or an unescaped payload into a
     * wysiwyg/textarea/repeater/group field.
     */
    private function sanitize_acf_value( $value, $field_type ) {
        $plain_text_types = [ 'text', 'email', 'password', 'url', 'select', 'radio', 'button_group', 'color_picker', 'post_object', 'page_link', 'relationship', 'taxonomy', 'user', 'oembed', 'date_picker', 'date_time_picker', 'time_picker' ];

        if ( in_array( $field_type, $plain_text_types, true ) ) {
            return $this->map_acf_value_recursive( $value, 'sanitize_text_field' );
        }

        if ( in_array( $field_type, [ 'number', 'range' ], true ) ) {
            return is_numeric( $value ) ? $value + 0 : $this->map_acf_value_recursive( $value, 'sanitize_text_field' );
        }

        if ( $field_type === 'true_false' ) {
            return (bool) $value;
        }

        // wysiwyg, textarea, repeater, group, flexible_content, gallery, clone, and any
        // unrecognized/custom field type: strip scripts and event-handler attributes but
        // keep safe HTML intact.
        return $this->map_acf_value_recursive( $value, 'wp_kses_post' );
    }

    private function map_acf_value_recursive( $value, $callback ) {
        if ( is_array( $value ) ) {
            return array_map( function( $v ) use ( $callback ) {
                return $this->map_acf_value_recursive( $v, $callback );
            }, $value );
        }
        if ( is_string( $value ) ) {
            return call_user_func( $callback, $value );
        }
        return $value;
    }

    private function detect_client() {
        // Prefer the name from OAuth Dynamic Client Registration (most reliable)
        if ( $this->resolved_client_name ) {
            return self::canonicalize_client_name( $this->resolved_client_name );
        }
        $ua = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
        if ( $ua ) {
            $canon = self::canonicalize_client_name( $ua );
            if ( $canon !== $ua ) { return $canon; }
            $parts = explode( '/', strtolower( $ua ) );
            return ucfirst( trim( $parts[0] ) );
        }
        return 'Unknown';
    }

    /**
     * Maps a raw client/user-agent string to the short canonical name used
     * throughout the dashboard (Claude, ChatGPT, etc.), so the "connected
     * clients" list (keyed by OAuth client_name) and the activity log
     * (keyed by detect_client()'s output) can be correlated by the same name.
     */
    public static function canonicalize_client_name( $name ) {
        $n = strtolower( (string) $name );
        if ( strpos( $n, 'claude' ) !== false || strpos( $n, 'anthropic' ) !== false ) return 'Claude';
        if ( strpos( $n, 'chatgpt' ) !== false || strpos( $n, 'openai' ) !== false ) return 'ChatGPT';
        if ( strpos( $n, 'cursor' ) !== false ) return 'Cursor';
        if ( strpos( $n, 'windsurf' ) !== false ) return 'Windsurf';
        if ( strpos( $n, 'gemini' ) !== false || strpos( $n, 'google' ) !== false ) return 'Gemini';
        return $name;
    }

    /**
     * Clients currently holding a valid session (from Token_Store), each
     * enriched with a 'last_seen' timestamp pulled from the activity log —
     * matched via canonicalize_client_name() since the log only stores the
     * detected short name, not the OAuth client_id. Shared by the dashboard
     * and diagnostics pages so both show identical connection state.
     */
    public static function get_active_clients_with_activity() {
        global $wpdb;
        $active_clients = \BCS_MCP\OAuth\Token_Store::get_active_clients();
        if ( ! $active_clients ) { return []; }
        $log_table = $wpdb->prefix . 'bcs_mcp_logs';
        foreach ( $active_clients as &$ac ) {
            $canon = self::canonicalize_client_name( $ac['client_name'] );
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
            $ac['last_seen'] = $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(timestamp) FROM %i WHERE mcp_server = %s', $log_table, $canon ) );
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
            $ac['total_calls'] = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE mcp_server = %s', $log_table, $canon ) );
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
            $ac['calls_today'] = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE mcp_server = %s AND DATE(timestamp) = %s', $log_table, $canon, current_time( 'Y-m-d' ) ) );
        }
        unset( $ac );
        return $active_clients;
    }

    /* ── Tool Definitions ──────────────────────────────────────────────── */

    public function get_tools() {
        $tools = [
            [ 'name' => 'bcs_undo_operation', 'description' => 'Undo a change made by an earlier tool call, within 7 days, using the single-use undo_token that call returned. Supported: post and page edits, Trash actions, and most content, WooCommerce, comment, term, media, menu, widget, ACF, user, and plugin changes. The same WordPress user and OAuth client must call this tool. A site administrator can also undo from the Activity page.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'undo_token' => [ 'type' => 'string' ] ], 'required' => [ 'undo_token' ] ] ],
            // POSTS
            [ 'name' => 'wp_get_posts', 'description' => 'List WordPress posts with optional filters.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'post_type' => [ 'type' => 'string' ], 'status' => [ 'type' => 'string' ], 'per_page' => [ 'type' => 'integer' ], 'search' => [ 'type' => 'string' ], 'author' => [ 'type' => 'integer' ], 'category_id' => [ 'type' => 'integer' ] ] ] ],
            [ 'name' => 'wp_get_post', 'description' => 'Get a single WordPress post by ID.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'id' => [ 'type' => 'integer' ] ], 'required' => [ 'id' ] ] ],
            [ 'name' => 'wp_create_post', 'description' => 'Create a new WordPress post or custom post type.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'title' => [ 'type' => 'string' ], 'content' => [ 'type' => 'string' ], 'status' => [ 'type' => 'string', 'enum' => [ 'draft', 'publish', 'private', 'pending', 'future' ] ], 'post_type' => [ 'type' => 'string' ], 'excerpt' => [ 'type' => 'string' ], 'author' => [ 'type' => 'integer' ], 'date' => [ 'type' => 'string' ] ], 'required' => [ 'title' ] ] ],
            [ 'name' => 'wp_update_post', 'description' => 'Update an existing WordPress post.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'id' => [ 'type' => 'integer' ], 'title' => [ 'type' => 'string' ], 'content' => [ 'type' => 'string' ], 'status' => [ 'type' => 'string' ], 'excerpt' => [ 'type' => 'string' ] ], 'required' => [ 'id' ] ] ],
            [ 'name' => 'wp_delete_post', 'destructive' => true, 'description' => 'Delete or trash a WordPress post.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'id' => [ 'type' => 'integer' ], 'force' => [ 'type' => 'boolean' ] ], 'required' => [ 'id' ] ] ],
            [ 'name' => 'wp_count_posts', 'description' => 'Count posts by type and status.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'post_type' => [ 'type' => 'string' ] ] ] ],
            [ 'name' => 'wp_get_post_types', 'description' => 'List all registered post types.', 'inputSchema' => [ 'type' => 'object', 'properties' => [] ] ],
            [ 'name' => 'wp_duplicate_post', 'description' => 'Duplicate a post as a draft.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'id' => [ 'type' => 'integer' ] ], 'required' => [ 'id' ] ] ],
            [ 'name' => 'wp_schedule_post', 'description' => 'Schedule a post for future publishing.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'id' => [ 'type' => 'integer' ], 'date' => [ 'type' => 'string', 'description' => 'ISO 8601 datetime, e.g. 2025-12-31T09:00:00' ] ], 'required' => [ 'id', 'date' ] ] ],
            // PAGES
            [ 'name' => 'wp_get_pages', 'description' => 'List WordPress pages.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'per_page' => [ 'type' => 'integer' ], 'search' => [ 'type' => 'string' ], 'parent' => [ 'type' => 'integer' ] ] ] ],
            [ 'name' => 'wp_get_page', 'description' => 'Get a single page by ID.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'id' => [ 'type' => 'integer' ] ], 'required' => [ 'id' ] ] ],
            [ 'name' => 'wp_create_page', 'description' => 'Create a new WordPress page.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'title' => [ 'type' => 'string' ], 'content' => [ 'type' => 'string' ], 'status' => [ 'type' => 'string' ], 'parent' => [ 'type' => 'integer' ] ], 'required' => [ 'title' ] ] ],
            [ 'name' => 'wp_update_page', 'description' => 'Update an existing WordPress page.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'id' => [ 'type' => 'integer' ], 'title' => [ 'type' => 'string' ], 'content' => [ 'type' => 'string' ], 'status' => [ 'type' => 'string' ] ], 'required' => [ 'id' ] ] ],
            [ 'name' => 'wp_delete_page', 'destructive' => true, 'description' => 'Delete or trash a WordPress page.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'id' => [ 'type' => 'integer' ], 'force' => [ 'type' => 'boolean' ] ], 'required' => [ 'id' ] ] ],
            // MEDIA
            [ 'name' => 'wp_get_media', 'description' => 'List media library items.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'per_page' => [ 'type' => 'integer' ], 'mime_type' => [ 'type' => 'string' ] ] ] ],
            [ 'name' => 'wp_get_media_item', 'description' => 'Get a single media item by ID.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'id' => [ 'type' => 'integer' ] ], 'required' => [ 'id' ] ] ],
            [ 'name' => 'wp_upload_media_from_url', 'description' => 'Upload an image from a public URL to the media library.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'url' => [ 'type' => 'string' ], 'title' => [ 'type' => 'string' ], 'alt_text' => [ 'type' => 'string' ] ], 'required' => [ 'url' ] ] ],
            [ 'name' => 'wp_upload_media', 'description' => 'Upload a file from base64-encoded content.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'filename' => [ 'type' => 'string' ], 'content_base64' => [ 'type' => 'string' ], 'title' => [ 'type' => 'string' ], 'alt_text' => [ 'type' => 'string' ] ], 'required' => [ 'filename', 'content_base64' ] ] ],
            [ 'name' => 'wp_set_featured_image', 'description' => 'Set the featured image on a post using a media ID or URL.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'post_id' => [ 'type' => 'integer' ], 'media_id' => [ 'type' => 'integer' ], 'image_url' => [ 'type' => 'string' ] ], 'required' => [ 'post_id' ] ] ],
            [ 'name' => 'wp_update_media', 'description' => 'Update media item title, caption, alt text, or description.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'id' => [ 'type' => 'integer' ], 'title' => [ 'type' => 'string' ], 'caption' => [ 'type' => 'string' ], 'alt_text' => [ 'type' => 'string' ], 'description' => [ 'type' => 'string' ] ], 'required' => [ 'id' ] ] ],
            [ 'name' => 'wp_delete_media', 'destructive' => true, 'description' => 'Delete a media item.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'id' => [ 'type' => 'integer' ], 'force' => [ 'type' => 'boolean' ] ], 'required' => [ 'id' ] ] ],
            [ 'name' => 'wp_count_media', 'description' => 'Count media items by MIME type.', 'inputSchema' => [ 'type' => 'object', 'properties' => [] ] ],
            // TAXONOMIES & TERMS
            [ 'name' => 'wp_get_categories', 'description' => 'List all categories.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'per_page' => [ 'type' => 'integer' ] ] ] ],
            [ 'name' => 'wp_get_tags', 'description' => 'List all tags.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'per_page' => [ 'type' => 'integer' ] ] ] ],
            [ 'name' => 'wp_get_taxonomies', 'description' => 'List all registered taxonomies.', 'inputSchema' => [ 'type' => 'object', 'properties' => [] ] ],
            [ 'name' => 'wp_create_term', 'description' => 'Create a term in a taxonomy.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'taxonomy' => [ 'type' => 'string' ], 'name' => [ 'type' => 'string' ], 'slug' => [ 'type' => 'string' ], 'description' => [ 'type' => 'string' ], 'parent' => [ 'type' => 'integer' ] ], 'required' => [ 'taxonomy', 'name' ] ] ],
            [ 'name' => 'wp_update_term', 'description' => 'Update a term.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'id' => [ 'type' => 'integer' ], 'taxonomy' => [ 'type' => 'string' ], 'name' => [ 'type' => 'string' ], 'slug' => [ 'type' => 'string' ], 'description' => [ 'type' => 'string' ] ], 'required' => [ 'id', 'taxonomy' ] ] ],
            [ 'name' => 'wp_delete_term', 'destructive' => true, 'description' => 'Delete a term from a taxonomy.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'id' => [ 'type' => 'integer' ], 'taxonomy' => [ 'type' => 'string' ] ], 'required' => [ 'id', 'taxonomy' ] ] ],
            [ 'name' => 'wp_add_post_terms', 'description' => 'Add terms to a post.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'post_id' => [ 'type' => 'integer' ], 'taxonomy' => [ 'type' => 'string' ], 'terms' => [ 'type' => 'array', 'items' => [ 'type' => 'integer' ] ] ], 'required' => [ 'post_id', 'taxonomy', 'terms' ] ] ],
            [ 'name' => 'wp_count_terms', 'description' => 'Count terms in a taxonomy.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'taxonomy' => [ 'type' => 'string' ] ] ] ],
            [ 'name' => 'wp_get_term_meta', 'description' => 'Get term meta.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'term_id' => [ 'type' => 'integer' ], 'key' => [ 'type' => 'string' ] ], 'required' => [ 'term_id' ] ] ],
            [ 'name' => 'wp_update_term_meta', 'description' => 'Update term meta.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'term_id' => [ 'type' => 'integer' ], 'key' => [ 'type' => 'string' ], 'value' => [ ] ], 'required' => [ 'term_id', 'key', 'value' ] ] ],
            [ 'name' => 'wp_delete_term_meta', 'destructive' => true, 'description' => 'Delete term meta.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'term_id' => [ 'type' => 'integer' ], 'key' => [ 'type' => 'string' ] ], 'required' => [ 'term_id', 'key' ] ] ],
            // COMMENTS
            [ 'name' => 'wp_get_comments', 'description' => 'List comments.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'post_id' => [ 'type' => 'integer' ], 'status' => [ 'type' => 'string' ], 'per_page' => [ 'type' => 'integer' ] ] ] ],
            [ 'name' => 'wp_create_comment', 'description' => 'Create a new comment on a post.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'post_id' => [ 'type' => 'integer' ], 'content' => [ 'type' => 'string' ], 'author' => [ 'type' => 'string' ], 'author_email' => [ 'type' => 'string' ] ], 'required' => [ 'post_id', 'content' ] ] ],
            [ 'name' => 'wp_delete_comment', 'destructive' => true, 'description' => 'Delete or trash a comment.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'id' => [ 'type' => 'integer' ], 'force' => [ 'type' => 'boolean' ] ], 'required' => [ 'id' ] ] ],
            [ 'name' => 'wp_get_pending_comments', 'description' => 'Get pending comments awaiting moderation.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'limit' => [ 'type' => 'integer' ], 'post_id' => [ 'type' => 'integer' ] ] ] ],
            [ 'name' => 'wp_approve_comment', 'description' => 'Approve a pending comment.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'comment_id' => [ 'type' => 'integer' ] ], 'required' => [ 'comment_id' ] ] ],
            [ 'name' => 'wp_spam_comment', 'description' => 'Mark a comment as spam.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'comment_id' => [ 'type' => 'integer' ] ], 'required' => [ 'comment_id' ] ] ],
            [ 'name' => 'wp_trash_comment', 'description' => 'Trash a comment.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'comment_id' => [ 'type' => 'integer' ] ], 'required' => [ 'comment_id' ] ] ],
            [ 'name' => 'wp_bulk_delete_comments', 'destructive' => true, 'description' => 'Delete or trash multiple comments by ID in one call.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'comment_ids' => [ 'type' => 'array', 'items' => [ 'type' => 'integer' ] ], 'force' => [ 'type' => 'boolean', 'description' => 'True to permanently delete instead of trash.' ] ], 'required' => [ 'comment_ids' ] ] ],
            // USERS
            [ 'name' => 'wp_get_users', 'description' => 'List WordPress users.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'per_page' => [ 'type' => 'integer' ], 'role' => [ 'type' => 'string' ] ] ] ],
            [ 'name' => 'wp_get_user', 'description' => 'Get a single user by ID.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'id' => [ 'type' => 'integer' ] ], 'required' => [ 'id' ] ] ],
            [ 'name' => 'wp_update_user', 'description' => 'Update an existing WordPress user\'s profile fields (email, name, display name). Use wp_assign_user_role to change roles.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'id' => [ 'type' => 'integer' ], 'email' => [ 'type' => 'string' ], 'first_name' => [ 'type' => 'string' ], 'last_name' => [ 'type' => 'string' ], 'display_name' => [ 'type' => 'string' ] ], 'required' => [ 'id' ] ] ],
            [ 'name' => 'wp_delete_user', 'destructive' => true, 'description' => 'Delete a WordPress user.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'id' => [ 'type' => 'integer' ], 'reassign' => [ 'type' => 'integer', 'description' => 'User ID to reassign posts to.' ] ], 'required' => [ 'id' ] ] ],
            // UTILITY
            [ 'name' => 'wp_send_email', 'description' => 'Send an email using wp_mail.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'to' => [ 'type' => 'string' ], 'subject' => [ 'type' => 'string' ], 'message' => [ 'type' => 'string' ], 'html' => [ 'type' => 'boolean' ] ], 'required' => [ 'to', 'subject', 'message' ] ] ],
            [ 'name' => 'wp_list_cron_jobs', 'description' => 'List all scheduled WP-Cron jobs.', 'inputSchema' => [ 'type' => 'object', 'properties' => [] ] ],
            [ 'name' => 'wp_schedule_cron_event', 'description' => 'Schedule a new WP-Cron event, either a one-off event at a given time or a recurring event.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'hook' => [ 'type' => 'string', 'description' => 'The action hook name to fire.' ], 'timestamp' => [ 'type' => 'integer', 'description' => 'Unix timestamp for the first run. Default: now.' ], 'recurrence' => [ 'type' => 'string', 'description' => 'A registered schedule name (e.g. hourly, twicedaily, daily). Omit to schedule a single one-off event.' ], 'args' => [ 'type' => 'array', 'description' => 'Arguments to pass to the hook callback.' ] ], 'required' => [ 'hook' ] ] ],
            [ 'name' => 'wp_delete_cron_event', 'destructive' => true, 'description' => 'Unschedule a WP-Cron event by hook (and optionally a specific timestamp/args), useful for clearing a stuck or duplicated job.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'hook' => [ 'type' => 'string' ], 'timestamp' => [ 'type' => 'integer', 'description' => 'If given, unschedules only the single event at this timestamp. If omitted, removes every scheduled event for this hook.' ], 'args' => [ 'type' => 'array' ] ], 'required' => [ 'hook' ] ] ],
            // REUSABLE BLOCKS
            [ 'name' => 'wp_get_reusable_blocks', 'description' => 'List reusable blocks (wp_block post type).', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'per_page' => [ 'type' => 'integer' ] ] ] ],
            [ 'name' => 'wp_create_reusable_block', 'description' => 'Create a new reusable block.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'title' => [ 'type' => 'string' ], 'content' => [ 'type' => 'string' ] ], 'required' => [ 'title', 'content' ] ] ],
            // POST META
            [ 'name' => 'wp_get_post_meta', 'description' => 'Get post meta value(s).', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'post_id' => [ 'type' => 'integer' ], 'key' => [ 'type' => 'string' ] ], 'required' => [ 'post_id' ] ] ],
            [ 'name' => 'wp_update_post_meta', 'description' => 'Update a post meta value.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'post_id' => [ 'type' => 'integer' ], 'key' => [ 'type' => 'string' ], 'value' => [ ] ], 'required' => [ 'post_id', 'key', 'value' ] ] ],
            [ 'name' => 'wp_delete_post_meta', 'destructive' => true, 'description' => 'Delete a post meta key.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'post_id' => [ 'type' => 'integer' ], 'key' => [ 'type' => 'string' ] ], 'required' => [ 'post_id', 'key' ] ] ],
            // SITE & SEARCH
            [ 'name' => 'wp_get_site_info', 'description' => 'Get basic WordPress site information.', 'inputSchema' => [ 'type' => 'object', 'properties' => [] ] ],
            [ 'name' => 'wp_search', 'description' => 'Search WordPress content.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'query' => [ 'type' => 'string' ], 'post_type' => [ 'type' => 'string' ] ], 'required' => [ 'query' ] ] ],
            [ 'name' => 'wp_get_site_health', 'description' => 'Get basic WordPress site health info.', 'inputSchema' => [ 'type' => 'object', 'properties' => [] ] ],
            [ 'name' => 'wp_get_multisite_info', 'description' => 'Get WordPress multisite status and, if enabled, the list of network sites.', 'inputSchema' => [ 'type' => 'object', 'properties' => [] ] ],
            // OPTIONS
            [ 'name' => 'wp_get_option', 'description' => 'Get a WordPress option value (allowlisted).', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'name' => [ 'type' => 'string' ] ], 'required' => [ 'name' ] ] ],
            [ 'name' => 'wp_get_plugin_settings', 'description' => 'Get a plugin\'s option values by slug.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'plugin_slug' => [ 'type' => 'string' ] ], 'required' => [ 'plugin_slug' ] ] ],
            // MENUS
            [ 'name' => 'wp_get_menus', 'description' => 'List all nav menus.', 'inputSchema' => [ 'type' => 'object', 'properties' => [] ] ],
            [ 'name' => 'wp_get_menu_items', 'description' => 'List items in a nav menu.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'menu_id' => [ 'type' => 'integer' ] ], 'required' => [ 'menu_id' ] ] ],
            [ 'name' => 'wp_create_menu_item', 'description' => 'Create a new menu item.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'menu_id' => [ 'type' => 'integer' ], 'title' => [ 'type' => 'string' ], 'url' => [ 'type' => 'string' ], 'parent_id' => [ 'type' => 'integer' ] ], 'required' => [ 'menu_id', 'title' ] ] ],
            [ 'name' => 'wp_update_menu_item', 'description' => 'Update a menu item.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'menu_item_id' => [ 'type' => 'integer' ], 'title' => [ 'type' => 'string' ], 'url' => [ 'type' => 'string' ], 'position' => [ 'type' => 'integer' ] ], 'required' => [ 'menu_item_id' ] ] ],
            [ 'name' => 'wp_delete_menu_item', 'destructive' => true, 'description' => 'Delete a menu item.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'menu_item_id' => [ 'type' => 'integer' ] ], 'required' => [ 'menu_item_id' ] ] ],
            [ 'name' => 'wp_reorder_menu_items', 'description' => 'Reorder menu items.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'menu_id' => [ 'type' => 'integer' ], 'item_order' => [ 'type' => 'array', 'items' => [ 'type' => 'integer' ] ] ], 'required' => [ 'menu_id', 'item_order' ] ] ],
            [ 'name' => 'wp_duplicate_menu', 'description' => 'Duplicate a nav menu, including all of its items.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'menu_id' => [ 'type' => 'integer' ], 'new_name' => [ 'type' => 'string', 'description' => 'Default: "<original name> (Copy)".' ] ], 'required' => [ 'menu_id' ] ] ],
            // PLUGINS & THEMES
            [ 'name' => 'wp_get_plugins', 'description' => 'List all installed plugins.', 'inputSchema' => [ 'type' => 'object', 'properties' => [] ] ],
            [ 'name' => 'wp_get_themes', 'description' => 'List all installed themes.', 'inputSchema' => [ 'type' => 'object', 'properties' => [] ] ],
            [ 'name' => 'wp_get_active_theme', 'description' => 'Get info about the active theme.', 'inputSchema' => [ 'type' => 'object', 'properties' => [] ] ],
            [ 'name' => 'wp_get_theme_mods', 'description' => 'Get all theme mods for the active theme.', 'inputSchema' => [ 'type' => 'object', 'properties' => [] ] ],
            [ 'name' => 'wp_get_custom_css', 'description' => 'Get the active theme\'s custom CSS.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'theme_slug' => [ 'type' => 'string' ] ] ] ],
            // SEO
            [ 'name' => 'wp_get_seo_meta', 'description' => 'Get SEO meta for a post (Yoast SEO, Rank Math, AIOSEO, SEOPress, Slim SEO, or The SEO Framework).', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'post_id' => [ 'type' => 'integer' ] ], 'required' => [ 'post_id' ] ] ],
            [ 'name' => 'wp_update_seo_meta', 'description' => 'Update SEO meta for a post (Yoast SEO, Rank Math, AIOSEO, SEOPress, Slim SEO, or The SEO Framework).', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'post_id' => [ 'type' => 'integer' ], 'title' => [ 'type' => 'string' ], 'description' => [ 'type' => 'string' ], 'focus_keyword' => [ 'type' => 'string' ], 'noindex' => [ 'type' => 'boolean' ] ], 'required' => [ 'post_id' ] ] ],
            // PERMALINKS
            [ 'name' => 'wp_get_permalink_structure', 'description' => 'Get the permalink structure.', 'inputSchema' => [ 'type' => 'object', 'properties' => [] ] ],
            // REVISIONS
            [ 'name' => 'wp_get_post_revisions', 'description' => 'List revisions for a post.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'post_id' => [ 'type' => 'integer' ], 'limit' => [ 'type' => 'integer' ] ], 'required' => [ 'post_id' ] ] ],
            [ 'name' => 'wp_restore_revision', 'description' => 'Restore a post to a previous revision.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'revision_id' => [ 'type' => 'integer' ] ], 'required' => [ 'revision_id' ] ] ],
        ];

        // ── USER META ──────────────────────────────────────────────────────
        $tools[] = [ 'name' => 'wp_get_user_meta',    'description' => 'Get allowed user profile fields.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'user_id' => [ 'type' => 'integer' ], 'key' => [ 'type' => 'string', 'enum' => self::ALLOWED_USER_META_KEYS ] ], 'required' => [ 'user_id' ] ] ];
        $tools[] = [ 'name' => 'wp_update_user_meta', 'description' => 'Update an allowed user profile field. Requires permission to promote users.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'user_id' => [ 'type' => 'integer' ], 'key' => [ 'type' => 'string', 'enum' => self::ALLOWED_USER_META_KEYS ], 'value' => [ 'type' => 'string' ] ], 'required' => [ 'user_id', 'key', 'value' ] ] ];
        $tools[] = [ 'name' => 'wp_delete_user_meta', 'destructive' => true, 'description' => 'Delete an allowed user profile field. Requires permission to promote users.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'user_id' => [ 'type' => 'integer' ], 'key' => [ 'type' => 'string', 'enum' => self::ALLOWED_USER_META_KEYS ] ], 'required' => [ 'user_id', 'key' ] ] ];

        // ── MENU CRUD ──────────────────────────────────────────────────────
        $tools[] = [ 'name' => 'wp_create_menu', 'description' => 'Create a new navigation menu.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'name' => [ 'type' => 'string' ] ], 'required' => [ 'name' ] ] ];
        $tools[] = [ 'name' => 'wp_delete_menu', 'destructive' => true, 'description' => 'Delete a navigation menu and all its items.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'menu_id' => [ 'type' => 'integer' ] ], 'required' => [ 'menu_id' ] ] ];

        // ── COMMENT UPDATE ────────────────────────────────────────────────
        $tools[] = [ 'name' => 'wp_update_comment', 'description' => 'Update a comment\'s content, author, or email.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'comment_id' => [ 'type' => 'integer' ], 'content' => [ 'type' => 'string' ], 'author' => [ 'type' => 'string' ], 'author_email' => [ 'type' => 'string' ] ], 'required' => [ 'comment_id' ] ] ];

        // ── PAGE DUPLICATE ────────────────────────────────────────────────
        $tools[] = [ 'name' => 'wp_duplicate_page', 'description' => 'Duplicate a page as a draft, copying its template and meta.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'id' => [ 'type' => 'integer' ] ], 'required' => [ 'id' ] ] ];

        // ── POST FORMAT ───────────────────────────────────────────────────
        $tools[] = [ 'name' => 'wp_get_post_format', 'description' => 'Get the format of a post (standard, aside, video, etc.).', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'post_id' => [ 'type' => 'integer' ] ], 'required' => [ 'post_id' ] ] ];
        $tools[] = [ 'name' => 'wp_set_post_format', 'description' => 'Set the format of a post.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'post_id' => [ 'type' => 'integer' ], 'format' => [ 'type' => 'string', 'enum' => [ 'standard', 'aside', 'chat', 'gallery', 'link', 'image', 'quote', 'status', 'video', 'audio' ] ] ], 'required' => [ 'post_id', 'format' ] ] ];

        // ── PAGE TEMPLATE ─────────────────────────────────────────────────
        $tools[] = [ 'name' => 'wp_get_page_template', 'description' => 'Get the page template assigned to a page, plus available templates.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'page_id' => [ 'type' => 'integer' ] ], 'required' => [ 'page_id' ] ] ];
        $tools[] = [ 'name' => 'wp_set_page_template', 'description' => 'Set the page template for a page. Use "default" for the theme default.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'page_id' => [ 'type' => 'integer' ], 'template' => [ 'type' => 'string', 'description' => 'Template filename (e.g. page-full-width.php) or "default".' ] ], 'required' => [ 'page_id', 'template' ] ] ];

        // ── TRANSIENTS ────────────────────────────────────────────────────
        $tools[] = [ 'name' => 'wp_get_transient',    'description' => 'Get a WordPress transient value.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'key' => [ 'type' => 'string' ] ], 'required' => [ 'key' ] ] ];
        $tools[] = [ 'name' => 'wp_set_transient',    'description' => 'Set a WordPress transient with an expiration.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'key' => [ 'type' => 'string' ], 'value' => [], 'expiration' => [ 'type' => 'integer', 'description' => 'TTL in seconds. 0 = no expiry.' ] ], 'required' => [ 'key', 'value' ] ] ];
        $tools[] = [ 'name' => 'wp_delete_transient', 'destructive' => true, 'description' => 'Delete a WordPress transient.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'key' => [ 'type' => 'string' ] ], 'required' => [ 'key' ] ] ];
        $tools[] = [ 'name' => 'wp_flush_cache',      'description' => 'Flush the WordPress object cache.', 'inputSchema' => [ 'type' => 'object', 'properties' => [] ] ];

        // ── USER SESSIONS ─────────────────────────────────────────────────
        $tools[] = [ 'name' => 'wp_get_user_sessions',     'description' => 'List all active sessions for a user.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'user_id' => [ 'type' => 'integer' ] ], 'required' => [ 'user_id' ] ] ];
        $tools[] = [ 'name' => 'wp_destroy_user_sessions', 'destructive' => true, 'description' => 'Destroy all sessions for a user, forcing re-login.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'user_id' => [ 'type' => 'integer' ] ], 'required' => [ 'user_id' ] ] ];

        // ── BLOCK EDITOR ──────────────────────────────────────────────────
        $tools[] = [ 'name' => 'wp_parse_blocks',      'description' => 'Parse a post\'s Gutenberg block structure. Returns block names, attributes, and nesting.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'post_id' => [ 'type' => 'integer' ], 'content' => [ 'type' => 'string', 'description' => 'Raw block HTML to parse (optional; uses post_id content if omitted).' ] ] ] ];
        $tools[] = [ 'name' => 'wp_get_block_patterns', 'description' => 'List all registered block patterns.', 'inputSchema' => [ 'type' => 'object', 'properties' => [] ] ];

        // ── CACHE PURGE ───────────────────────────────────────────────────
        $tools[] = [ 'name' => 'wp_purge_cache', 'description' => 'Purge the full-page cache (WP Rocket, W3TC, LiteSpeed Cache, WP Super Cache, Autoptimize) and flush the WP object cache.', 'inputSchema' => [ 'type' => 'object', 'properties' => [] ] ];

        // ── WOOCOMMERCE ───────────────────────────────────────────────────
        $tools[] = [ 'name' => 'wc_get_products',      'description' => 'List WooCommerce products. Requires WooCommerce.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'per_page' => [ 'type' => 'integer' ], 'status' => [ 'type' => 'string', 'enum' => [ 'any', 'publish', 'draft', 'private' ] ], 'category' => [ 'type' => 'string' ], 'search' => [ 'type' => 'string' ] ] ] ];
        $tools[] = [ 'name' => 'wc_create_product',    'description' => 'Create a new WooCommerce product. Requires WooCommerce.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'name' => [ 'type' => 'string' ], 'type' => [ 'type' => 'string', 'enum' => [ 'simple', 'variable', 'grouped', 'external' ], 'description' => 'Product type. Defaults to simple.' ], 'status' => [ 'type' => 'string', 'enum' => [ 'publish', 'draft', 'private' ] ], 'regular_price' => [ 'type' => 'string' ], 'sale_price' => [ 'type' => 'string' ], 'description' => [ 'type' => 'string' ], 'short_description' => [ 'type' => 'string' ], 'sku' => [ 'type' => 'string' ], 'stock_quantity' => [ 'type' => 'integer' ], 'manage_stock' => [ 'type' => 'boolean' ] ], 'required' => [ 'name' ] ] ];
        $tools[] = [ 'name' => 'wc_update_product',    'description' => 'Update a WooCommerce product. Requires WooCommerce.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'id' => [ 'type' => 'integer' ], 'name' => [ 'type' => 'string' ], 'type' => [ 'type' => 'string', 'enum' => [ 'simple', 'variable', 'grouped', 'external' ], 'description' => 'Change product type. Updates the product_type taxonomy term.' ], 'status' => [ 'type' => 'string' ], 'regular_price' => [ 'type' => 'string' ], 'sale_price' => [ 'type' => 'string' ], 'description' => [ 'type' => 'string' ], 'short_description' => [ 'type' => 'string' ], 'sku' => [ 'type' => 'string' ], 'stock_quantity' => [ 'type' => 'integer' ], 'manage_stock' => [ 'type' => 'boolean' ] ], 'required' => [ 'id' ] ] ];
        $tools[] = [ 'name' => 'wc_delete_product',    'destructive' => true, 'description' => 'Delete a WooCommerce product. Requires WooCommerce.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'id' => [ 'type' => 'integer' ], 'force' => [ 'type' => 'boolean' ] ], 'required' => [ 'id' ] ] ];
        $tools[] = [ 'name' => 'wc_get_orders',        'description' => 'List WooCommerce orders. Requires WooCommerce.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'per_page' => [ 'type' => 'integer' ], 'status' => [ 'type' => 'string', 'description' => 'pending, processing, on-hold, completed, cancelled, refunded, failed, or any' ], 'customer_id' => [ 'type' => 'integer' ] ] ] ];
        $tools[] = [ 'name' => 'wc_update_order_status', 'description' => 'Update the status of a WooCommerce order. Requires WooCommerce.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'order_id' => [ 'type' => 'integer' ], 'status' => [ 'type' => 'string', 'enum' => [ 'pending', 'processing', 'on-hold', 'completed', 'cancelled', 'refunded', 'failed' ] ], 'note' => [ 'type' => 'string' ] ], 'required' => [ 'order_id', 'status' ] ] ];
        $tools[] = [ 'name' => 'wc_refund_order',      'description' => 'Create a refund for a WooCommerce order. Requires WooCommerce.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'order_id' => [ 'type' => 'integer' ], 'amount' => [ 'type' => 'string', 'description' => 'Refund amount (e.g. "9.99"). Omit for full order total.' ], 'reason' => [ 'type' => 'string' ] ], 'required' => [ 'order_id' ] ] ];
        $tools[] = [ 'name' => 'wc_get_customers',     'description' => 'List WooCommerce customers. Requires WooCommerce.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'per_page' => [ 'type' => 'integer' ], 'search' => [ 'type' => 'string' ] ] ] ];
        $tools[] = [ 'name' => 'wc_get_coupons',       'description' => 'List WooCommerce coupons. Requires WooCommerce.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'per_page' => [ 'type' => 'integer' ] ] ] ];
        $tools[] = [ 'name' => 'wc_create_coupon',     'description' => 'Create a WooCommerce coupon. Requires WooCommerce.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'code' => [ 'type' => 'string' ], 'discount_type' => [ 'type' => 'string', 'enum' => [ 'percent', 'fixed_cart', 'fixed_product' ] ], 'amount' => [ 'type' => 'string' ], 'expiry_date' => [ 'type' => 'string', 'description' => 'YYYY-MM-DD' ], 'usage_limit' => [ 'type' => 'integer' ], 'individual_use' => [ 'type' => 'boolean' ], 'free_shipping' => [ 'type' => 'boolean' ] ], 'required' => [ 'code', 'discount_type', 'amount' ] ] ];
        $tools[] = [ 'name' => 'wc_get_inventory',     'description' => 'Get stock levels for WooCommerce products. Requires WooCommerce.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'low_stock_only' => [ 'type' => 'boolean' ], 'per_page' => [ 'type' => 'integer' ] ] ] ];
        $tools[] = [ 'name' => 'wc_update_stock',      'description' => 'Update stock quantity for a WooCommerce product. Requires WooCommerce.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'product_id' => [ 'type' => 'integer' ], 'stock_quantity' => [ 'type' => 'integer' ], 'operation' => [ 'type' => 'string', 'enum' => [ 'set', 'increase', 'decrease' ], 'description' => 'set = absolute value; increase/decrease = relative.' ] ], 'required' => [ 'product_id', 'stock_quantity' ] ] ];

        // ── ADVANCED CUSTOM FIELDS ────────────────────────────────────────
        $tools[] = [ 'name' => 'wp_get_acf_fields',       'description' => 'Get all ACF field values for a post. Requires Advanced Custom Fields.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'post_id' => [ 'type' => 'integer' ] ], 'required' => [ 'post_id' ] ] ];
        $tools[] = [ 'name' => 'wp_update_acf_field',     'description' => 'Update a single ACF field value for a post. Requires Advanced Custom Fields.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'post_id' => [ 'type' => 'integer' ], 'field_name' => [ 'type' => 'string' ], 'value' => [] ], 'required' => [ 'post_id', 'field_name', 'value' ] ] ];
        $tools[] = [ 'name' => 'wp_get_acf_field_groups', 'description' => 'List all ACF field groups with their fields. Requires Advanced Custom Fields.', 'inputSchema' => [ 'type' => 'object', 'properties' => [] ] ];

        // ── GRAVITY FORMS ─────────────────────────────────────────────────
        $tools[] = [ 'name' => 'gf_get_forms',   'description' => 'List all Gravity Forms. Requires Gravity Forms plugin.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'active_only' => [ 'type' => 'boolean' ] ] ] ];
        $tools[] = [ 'name' => 'gf_get_entries', 'description' => 'Get entries for a Gravity Forms form. Requires Gravity Forms plugin.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'form_id' => [ 'type' => 'integer' ], 'per_page' => [ 'type' => 'integer' ], 'status' => [ 'type' => 'string', 'enum' => [ 'active', 'spam', 'trash' ] ] ], 'required' => [ 'form_id' ] ] ];

        // ── WOOCOMMERCE EXTENDED: VARIATIONS ─────────────────────────────
        $tools[] = [ 'name' => 'wc_get_product_variations',  'description' => 'List all variations of a variable WooCommerce product. Requires WooCommerce.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'product_id' => [ 'type' => 'integer' ], 'per_page' => [ 'type' => 'integer', 'default' => 20 ] ], 'required' => [ 'product_id' ] ] ];
        $tools[] = [ 'name' => 'wc_get_variation',           'description' => 'Get a single product variation by ID. Requires WooCommerce.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'product_id' => [ 'type' => 'integer' ], 'variation_id' => [ 'type' => 'integer' ] ], 'required' => [ 'product_id', 'variation_id' ] ] ];
        $tools[] = [ 'name' => 'wc_create_variation',        'description' => 'Create a new variation on a variable WooCommerce product. Requires WooCommerce.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'product_id' => [ 'type' => 'integer' ], 'regular_price' => [ 'type' => 'string' ], 'sale_price' => [ 'type' => 'string' ], 'sku' => [ 'type' => 'string' ], 'stock_quantity' => [ 'type' => 'integer' ], 'manage_stock' => [ 'type' => 'boolean' ], 'attributes' => [ 'type' => 'array', 'description' => 'Array of {name, option} objects.', 'items' => [ 'type' => 'object' ] ] ], 'required' => [ 'product_id' ] ] ];
        $tools[] = [ 'name' => 'wc_update_variation',        'description' => 'Update price, stock, status, or attributes on a WooCommerce product variation. Requires WooCommerce.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'product_id' => [ 'type' => 'integer' ], 'variation_id' => [ 'type' => 'integer' ], 'regular_price' => [ 'type' => 'string' ], 'sale_price' => [ 'type' => 'string' ], 'sku' => [ 'type' => 'string' ], 'stock_quantity' => [ 'type' => 'integer' ], 'manage_stock' => [ 'type' => 'boolean' ], 'status' => [ 'type' => 'string', 'enum' => [ 'publish', 'private' ] ], 'attributes' => [ 'type' => 'array', 'items' => [ 'type' => 'object' ] ] ], 'required' => [ 'product_id', 'variation_id' ] ] ];
        $tools[] = [ 'name' => 'wc_delete_variation',        'destructive' => true, 'description' => 'Delete a WooCommerce product variation. Requires WooCommerce.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'product_id' => [ 'type' => 'integer' ], 'variation_id' => [ 'type' => 'integer' ], 'force' => [ 'type' => 'boolean', 'description' => 'Permanently delete (true) or trash (false).' ] ], 'required' => [ 'product_id', 'variation_id' ] ] ];
        $tools[] = [ 'name' => 'wc_batch_update_variations', 'description' => 'Bulk-update multiple variations on a variable WooCommerce product. Requires WooCommerce.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'product_id' => [ 'type' => 'integer' ], 'updates' => [ 'type' => 'array', 'description' => 'Array of {variation_id, regular_price?, sale_price?, stock_quantity?, manage_stock?, status?} objects.', 'items' => [ 'type' => 'object' ] ] ], 'required' => [ 'product_id', 'updates' ] ] ];

        // ── WOOCOMMERCE EXTENDED: ATTRIBUTES ─────────────────────────────
        $tools[] = [ 'name' => 'wc_get_product_attributes',  'description' => 'List all global WooCommerce product attributes. Requires WooCommerce.', 'inputSchema' => [ 'type' => 'object', 'properties' => [] ] ];
        $tools[] = [ 'name' => 'wc_create_product_attribute','description' => 'Create a new global WooCommerce product attribute. Requires WooCommerce.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'name' => [ 'type' => 'string' ], 'slug' => [ 'type' => 'string' ], 'type' => [ 'type' => 'string', 'enum' => [ 'select', 'text' ] ], 'order_by' => [ 'type' => 'string', 'enum' => [ 'menu_order', 'name', 'name_num', 'id' ] ], 'has_archives' => [ 'type' => 'boolean' ] ], 'required' => [ 'name' ] ] ];
        $tools[] = [ 'name' => 'wc_get_attribute_terms',     'description' => 'List terms (values) for a WooCommerce global product attribute. Requires WooCommerce.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'attribute_id' => [ 'type' => 'integer' ] ], 'required' => [ 'attribute_id' ] ] ];
        $tools[] = [ 'name' => 'wc_delete_product_attribute','destructive' => true, 'description' => 'Delete a global WooCommerce product attribute. Requires WooCommerce.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'attribute_id' => [ 'type' => 'integer' ] ], 'required' => [ 'attribute_id' ] ] ];
        $tools[] = [ 'name' => 'wc_set_product_attributes',  'description' => 'Set attributes on a WooCommerce product. Requires WooCommerce.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'product_id' => [ 'type' => 'integer' ], 'attributes' => [ 'type' => 'array', 'description' => 'Array of {id?, name?, options[], visible, variation} objects. Use id for global taxonomy attributes, name for custom.', 'items' => [ 'type' => 'object' ] ] ], 'required' => [ 'product_id', 'attributes' ] ] ];

        // ── WOOCOMMERCE EXTENDED: SINGLE ORDER + COUPON CRUD ─────────────
        $tools[] = [ 'name' => 'wc_get_order',    'description' => 'Get full details of a single WooCommerce order including line items, billing, and shipping. Requires WooCommerce.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'order_id' => [ 'type' => 'integer' ] ], 'required' => [ 'order_id' ] ] ];
        $tools[] = [ 'name' => 'wc_get_coupon',   'description' => 'Get details of a single WooCommerce coupon by ID or code. Requires WooCommerce.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'id' => [ 'type' => 'integer' ], 'code' => [ 'type' => 'string', 'description' => 'Coupon code (used if id is not provided).' ] ] ] ];
        $tools[] = [ 'name' => 'wc_update_coupon','description' => 'Update an existing WooCommerce coupon. Requires WooCommerce.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'id' => [ 'type' => 'integer' ], 'code' => [ 'type' => 'string' ], 'discount_type' => [ 'type' => 'string', 'enum' => [ 'percent', 'fixed_cart', 'fixed_product' ] ], 'amount' => [ 'type' => 'string' ], 'expiry_date' => [ 'type' => 'string', 'description' => 'YYYY-MM-DD' ], 'usage_limit' => [ 'type' => 'integer' ], 'individual_use' => [ 'type' => 'boolean' ], 'free_shipping' => [ 'type' => 'boolean' ] ], 'required' => [ 'id' ] ] ];
        $tools[] = [ 'name' => 'wc_delete_coupon','destructive' => true, 'description' => 'Delete a WooCommerce coupon. Requires WooCommerce.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'id' => [ 'type' => 'integer' ], 'force' => [ 'type' => 'boolean', 'description' => 'Permanently delete (true) or trash (false).' ] ], 'required' => [ 'id' ] ] ];

        // ── ELEMENTOR ─────────────────────────────────────────────────────
        $tools[] = [ 'name' => 'elementor_list_templates',   'description' => 'List all saved Elementor templates. Requires Elementor plugin.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'type' => [ 'type' => 'string', 'enum' => [ 'page', 'section', 'container', 'popup' ], 'description' => 'Filter by template type.' ], 'per_page' => [ 'type' => 'integer' ] ] ] ];
        $tools[] = [ 'name' => 'elementor_clone_page',       'description' => 'Clone a page or post and its Elementor data as a new draft. Requires Elementor plugin.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'page_id' => [ 'type' => 'integer' ] ], 'required' => [ 'page_id' ] ] ];
        $tools[] = [ 'name' => 'elementor_get_page_outline', 'description' => 'Get the Elementor structure (sections/columns/widgets) of a page as a readable tree. Requires Elementor plugin.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'page_id' => [ 'type' => 'integer' ] ], 'required' => [ 'page_id' ] ] ];
        $tools[] = [ 'name' => 'elementor_bulk_replace_text','description' => 'Find and replace text across all Elementor pages. Requires Elementor plugin.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'search' => [ 'type' => 'string' ], 'replace' => [ 'type' => 'string' ], 'post_ids' => [ 'type' => 'array', 'description' => 'Limit to specific page IDs. Empty = all Elementor pages.', 'items' => [ 'type' => 'integer' ] ] ], 'required' => [ 'search', 'replace' ] ] ];
        $tools[] = [ 'name' => 'elementor_swap_image',       'description' => 'Replace one image URL with another across all Elementor pages. Requires Elementor plugin.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'old_url' => [ 'type' => 'string' ], 'new_url' => [ 'type' => 'string' ], 'new_id' => [ 'type' => 'integer', 'description' => 'Media library ID of the new image (optional metadata update).' ] ], 'required' => [ 'old_url', 'new_url' ] ] ];
        $tools[] = [ 'name' => 'elementor_import_template',  'description' => 'Import an Elementor template from a JSON content string. Requires Elementor plugin.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'title' => [ 'type' => 'string' ], 'type' => [ 'type' => 'string', 'enum' => [ 'page', 'section', 'container' ] ], 'content' => [ 'type' => 'string', 'description' => 'JSON string of Elementor template data (the elements array).' ] ], 'required' => [ 'title', 'content' ] ] ];

        // ── PLUGIN MANAGEMENT ─────────────────────────────────────────────
        $tools[] = [ 'name' => 'wp_activate_plugin',   'description' => 'Activate an installed WordPress plugin by its plugin file path.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'plugin' => [ 'type' => 'string', 'description' => 'Plugin file relative to wp-content/plugins, e.g. woocommerce/woocommerce.php.' ] ], 'required' => [ 'plugin' ] ] ];
        $tools[] = [ 'name' => 'wp_deactivate_plugin', 'description' => 'Deactivate an active WordPress plugin by its plugin file path.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'plugin' => [ 'type' => 'string', 'description' => 'Plugin file relative to wp-content/plugins.' ] ], 'required' => [ 'plugin' ] ] ];
        $tools[] = [ 'name' => 'wp_install_plugin', 'description' => 'Install a plugin from the WordPress.org plugin directory by slug, optionally activating it. Does not accept arbitrary download URLs.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'slug' => [ 'type' => 'string', 'description' => 'The WordPress.org plugin slug, e.g. "akismet".' ], 'activate' => [ 'type' => 'boolean', 'description' => 'Activate the plugin immediately after install. Default false.' ] ], 'required' => [ 'slug' ] ] ];
        $tools[] = [ 'name' => 'wp_update_plugin', 'description' => 'Update an already-installed plugin to the latest version available from WordPress.org.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'plugin' => [ 'type' => 'string', 'description' => 'Plugin file relative to wp-content/plugins, e.g. akismet/akismet.php — see wp_get_plugins.' ] ], 'required' => [ 'plugin' ] ] ];
        $tools[] = [ 'name' => 'wp_install_theme', 'description' => 'Install a theme from the WordPress.org theme directory by slug, optionally activating it. Does not accept arbitrary download URLs.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'slug' => [ 'type' => 'string', 'description' => 'The WordPress.org theme slug.' ], 'activate' => [ 'type' => 'boolean', 'description' => 'Activate the theme immediately after install. Default false.' ] ], 'required' => [ 'slug' ] ] ];
        $tools[] = [ 'name' => 'wp_update_theme', 'description' => 'Update an already-installed theme to the latest version available from WordPress.org.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'slug' => [ 'type' => 'string', 'description' => 'Theme stylesheet slug — see wp_get_themes.' ] ], 'required' => [ 'slug' ] ] ];

        // ── USER ROLES ────────────────────────────────────────────────────
        $tools[] = [ 'name' => 'wp_get_user_roles',    'description' => 'List all registered WordPress user roles and their capabilities.', 'inputSchema' => [ 'type' => 'object', 'properties' => [] ] ];
        $tools[] = [ 'name' => 'wp_assign_user_role',  'description' => 'Change a WordPress user\'s role.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'user_id' => [ 'type' => 'integer' ], 'role' => [ 'type' => 'string', 'description' => 'Role slug, e.g. editor, author, subscriber.' ] ], 'required' => [ 'user_id', 'role' ] ] ];
        $tools[] = [ 'name' => 'wp_get_users_by_role', 'description' => 'List WordPress users filtered by a specific role.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'role' => [ 'type' => 'string' ], 'per_page' => [ 'type' => 'integer' ] ], 'required' => [ 'role' ] ] ];
        $tools[] = [ 'name' => 'wp_reset_user_password','description' => 'Generate a password reset key and send the reset email to a user.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'user_id' => [ 'type' => 'integer' ] ], 'required' => [ 'user_id' ] ] ];

        // ── MENU LOCATIONS ────────────────────────────────────────────────
        $tools[] = [ 'name' => 'wp_get_nav_menu_locations',  'description' => 'List all registered theme menu locations and which menu is assigned to each.', 'inputSchema' => [ 'type' => 'object', 'properties' => [] ] ];
        $tools[] = [ 'name' => 'wp_assign_menu_to_location', 'description' => 'Assign a navigation menu to a registered theme location.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'menu_id' => [ 'type' => 'integer' ], 'location' => [ 'type' => 'string', 'description' => 'Theme location slug.' ] ], 'required' => [ 'menu_id', 'location' ] ] ];

        // ── WIDGETS ───────────────────────────────────────────────────────
        $tools[] = [ 'name' => 'wp_get_registered_sidebars', 'description' => 'List all registered WordPress widget areas (sidebars).', 'inputSchema' => [ 'type' => 'object', 'properties' => [] ] ];
        $tools[] = [ 'name' => 'wp_get_sidebar_widgets',     'description' => 'Get the widgets currently active in a specific sidebar/widget area.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'sidebar_id' => [ 'type' => 'string', 'description' => 'Sidebar ID, e.g. sidebar-1 or footer-1.' ] ], 'required' => [ 'sidebar_id' ] ] ];
        $tools[] = [ 'name' => 'wp_add_widget',    'description' => 'Add a classic widget to a sidebar/widget area.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'sidebar_id' => [ 'type' => 'string', 'description' => 'Target sidebar ID, e.g. sidebar-1 — see wp_get_registered_sidebars.' ], 'widget_type' => [ 'type' => 'string', 'description' => 'Widget base ID, e.g. "text", "custom_html", "search", "recent-posts".' ], 'title' => [ 'type' => 'string' ], 'settings' => [ 'type' => 'object', 'description' => 'Widget-specific settings, e.g. {"content": "..."} for a Text widget.' ] ], 'required' => [ 'sidebar_id', 'widget_type' ] ] ];
        $tools[] = [ 'name' => 'wp_remove_widget', 'destructive' => true, 'description' => 'Remove a classic widget from whichever sidebar it is currently in.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'widget_id' => [ 'type' => 'string', 'description' => 'Full widget ID, e.g. "text-2" — see wp_get_sidebar_widgets.' ] ], 'required' => [ 'widget_id' ] ] ];

        // ── BULK POST + PASSWORD ──────────────────────────────────────────
        $tools[] = [ 'name' => 'wp_bulk_trash_posts',  'destructive' => true, 'description' => 'Trash multiple posts by their IDs in a single call.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'post_ids' => [ 'type' => 'array', 'items' => [ 'type' => 'integer' ] ] ], 'required' => [ 'post_ids' ] ] ];
        $tools[] = [ 'name' => 'wp_set_post_password', 'description' => 'Set or clear the password on a post. Pass empty string to remove the password.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'post_id' => [ 'type' => 'integer' ], 'password' => [ 'type' => 'string', 'description' => 'New password. Pass empty string to clear.' ] ], 'required' => [ 'post_id' ] ] ];

        // ── MEDIA EXTENDED ────────────────────────────────────────────────
        $tools[] = [ 'name' => 'wp_get_image_sizes',         'description' => 'List all registered WordPress image sizes with their dimensions and crop settings.', 'inputSchema' => [ 'type' => 'object', 'properties' => [] ] ];
        $tools[] = [ 'name' => 'wp_regenerate_thumbnails',   'description' => 'Regenerate image thumbnails for one attachment or all images (limited by per_page).', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'attachment_id' => [ 'type' => 'integer', 'description' => 'Specific media ID. Omit to regenerate all.' ], 'per_page' => [ 'type' => 'integer', 'description' => 'Max items when regenerating all. Default 20, max 100.' ] ] ] ];
        $tools[] = [ 'name' => 'wp_get_attachment_metadata', 'description' => 'Get full metadata for a media attachment: dimensions, alt text, EXIF data, all generated sizes.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'attachment_id' => [ 'type' => 'integer' ] ], 'required' => [ 'attachment_id' ] ] ];

        // ── DEVELOPER UTILITIES ───────────────────────────────────────────
        $tools[] = [ 'name' => 'wp_flush_rewrite_rules',    'description' => 'Flush and regenerate WordPress rewrite rules (equivalent to saving Permalinks settings).', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'hard' => [ 'type' => 'boolean', 'description' => 'Hard flush also regenerates .htaccess. Default true.' ] ] ] ];
        $tools[] = [ 'name' => 'wp_get_server_info',        'description' => 'Get PHP version, memory limits, upload size, WordPress version, and environment details.', 'inputSchema' => [ 'type' => 'object', 'properties' => [] ] ];
        $tools[] = [ 'name' => 'wp_get_database_size',      'description' => 'Get size in KB and row count for every WordPress database table.', 'inputSchema' => [ 'type' => 'object', 'properties' => [] ] ];
        $tools[] = [ 'name' => 'wp_optimize_tables',        'description' => 'Run OPTIMIZE TABLE on all WordPress database tables to reclaim space and reduce fragmentation.', 'inputSchema' => [ 'type' => 'object', 'properties' => [] ] ];
        $tools[] = [ 'name' => 'wp_run_shortcode',          'description' => 'Execute a WordPress shortcode string and return the rendered HTML output. Administrators only (manage_options).', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'shortcode' => [ 'type' => 'string', 'description' => 'Full shortcode string, e.g. [gallery ids="1,2,3"].' ] ], 'required' => [ 'shortcode' ] ] ];
        $tools[] = [ 'name' => 'wp_search_replace_content', 'description' => 'Find and replace text across post content in bulk. Use dry_run:true to preview matches without saving.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'search' => [ 'type' => 'string' ], 'replace' => [ 'type' => 'string' ], 'post_type' => [ 'type' => 'string', 'description' => 'Limit to a post type slug. Default: all types.' ], 'dry_run' => [ 'type' => 'boolean', 'description' => 'Return matches without making changes.' ] ], 'required' => [ 'search', 'replace' ] ] ];
        $tools[] = [ 'name' => 'wp_get_debug_log',          'description' => 'Read the last N lines from wp-content/debug.log. Requires WP_DEBUG_LOG to be enabled.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'lines' => [ 'type' => 'integer', 'description' => 'Lines to return from the end of the log. Default 50, max 200.' ] ] ] ];
        $tools[] = [ 'name' => 'wp_get_post_statuses',      'description' => 'List all registered WordPress post statuses including custom ones added by plugins.', 'inputSchema' => [ 'type' => 'object', 'properties' => [] ] ];

        // ── WOOCOMMERCE: STORE SETUP + ANALYTICS ─────────────────────────
        $tools[] = [ 'name' => 'wc_get_product_categories', 'description' => 'List WooCommerce product categories with product counts and thumbnails. Requires WooCommerce.', 'inputSchema' => [ 'type' => 'object', 'properties' => [] ] ];
        $tools[] = [ 'name' => 'wc_get_store_stats',        'description' => 'Get WooCommerce store statistics: total orders, revenue, products, and customers (all-time and last 30 days). Requires WooCommerce.', 'inputSchema' => [ 'type' => 'object', 'properties' => [] ] ];
        $tools[] = [ 'name' => 'wc_get_order_notes',        'description' => 'List all notes and history for a specific WooCommerce order. Requires WooCommerce.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'order_id' => [ 'type' => 'integer' ] ], 'required' => [ 'order_id' ] ] ];
        $tools[] = [ 'name' => 'wc_add_order_note',         'description' => 'Add a private or customer-visible note to a WooCommerce order. Requires WooCommerce.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'order_id' => [ 'type' => 'integer' ], 'note' => [ 'type' => 'string' ], 'customer_note' => [ 'type' => 'boolean', 'description' => 'True = visible to customer. Default false (private).' ] ], 'required' => [ 'order_id', 'note' ] ] ];
        $tools[] = [ 'name' => 'wc_get_shipping_zones',     'description' => 'List all WooCommerce shipping zones with their regions and shipping methods. Requires WooCommerce.', 'inputSchema' => [ 'type' => 'object', 'properties' => [] ] ];
        $tools[] = [ 'name' => 'wc_get_payment_gateways',   'description' => 'List all configured WooCommerce payment gateways and their enabled status. Requires WooCommerce.', 'inputSchema' => [ 'type' => 'object', 'properties' => [] ] ];
        $tools[] = [ 'name' => 'wc_get_tax_rates',          'description' => 'List all WooCommerce tax rates and classes. Requires WooCommerce.', 'inputSchema' => [ 'type' => 'object', 'properties' => [] ] ];

        // ── SEO EXTENDED (YOAST / RANK MATH / AIOSEO / SEOPRESS / SLIM SEO / THE SEO FRAMEWORK) ─────────────────────────────
        $tools[] = [ 'name' => 'seo_bulk_get_meta',    'description' => 'Get SEO title, meta description, focus keyword, and noindex status for multiple posts at once. Supports Yoast SEO, Rank Math, AIOSEO, SEOPress, Slim SEO, and The SEO Framework. Useful for SEO audits.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'post_type' => [ 'type' => 'string', 'description' => 'Limit to a post type slug. Default: post.' ], 'per_page' => [ 'type' => 'integer', 'description' => 'Default 20, max 100.' ] ] ] ];
        $tools[] = [ 'name' => 'seo_get_site_settings', 'description' => 'Get site-wide SEO settings: title separator and homepage title/description template. Supports Yoast SEO, Rank Math, AIOSEO, SEOPress, Slim SEO, and The SEO Framework.', 'inputSchema' => [ 'type' => 'object', 'properties' => [] ] ];

        // ── CONTACT FORM 7 / WPFORMS ──────────────────────────────────────
        $tools[] = [ 'name' => 'cf7_get_forms',      'description' => 'List all Contact Form 7 forms. Requires Contact Form 7.', 'inputSchema' => [ 'type' => 'object', 'properties' => [] ] ];
        $tools[] = [ 'name' => 'cf7_get_form',        'description' => 'Get a single Contact Form 7 form\'s fields and mail settings. Requires Contact Form 7.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'form_id' => [ 'type' => 'integer' ] ], 'required' => [ 'form_id' ] ] ];
        $tools[] = [ 'name' => 'wpforms_get_forms',   'description' => 'List all WPForms forms. Requires WPForms.', 'inputSchema' => [ 'type' => 'object', 'properties' => [] ] ];
        $tools[] = [ 'name' => 'wpforms_get_entries', 'description' => 'Get entries for a WPForms form. Requires WPForms with entry storage (Pro, or Lite entries enabled).', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'form_id' => [ 'type' => 'integer' ], 'per_page' => [ 'type' => 'integer', 'description' => 'Default 20, max 100.' ] ], 'required' => [ 'form_id' ] ] ];

        // ── MEMBERPRESS ────────────────────────────────────────────────────
        $tools[] = [ 'name' => 'memberpress_get_memberships', 'description' => 'List all MemberPress membership products. Requires MemberPress.', 'inputSchema' => [ 'type' => 'object', 'properties' => [] ] ];
        $tools[] = [ 'name' => 'memberpress_get_members',     'description' => 'List MemberPress members with their active subscriptions. Requires MemberPress.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'per_page' => [ 'type' => 'integer', 'description' => 'Default 20, max 100.' ] ] ] ];
        $tools[] = [ 'name' => 'memberpress_get_member',      'description' => 'Get a single MemberPress member\'s subscriptions and transaction history. Requires MemberPress.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'user_id' => [ 'type' => 'integer' ] ], 'required' => [ 'user_id' ] ] ];

        // ── LEARNDASH ──────────────────────────────────────────────────────
        $tools[] = [ 'name' => 'learndash_get_courses',         'description' => 'List all LearnDash courses. Requires LearnDash.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'per_page' => [ 'type' => 'integer', 'description' => 'Default 20, max 100.' ] ] ] ];
        $tools[] = [ 'name' => 'learndash_get_course_progress',  'description' => 'Get a user\'s progress (percent complete, completed lessons) on a LearnDash course. Requires LearnDash.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'course_id' => [ 'type' => 'integer' ], 'user_id' => [ 'type' => 'integer' ] ], 'required' => [ 'course_id', 'user_id' ] ] ];
        $tools[] = [ 'name' => 'learndash_enroll_user',          'description' => 'Enroll or unenroll a user in a LearnDash course. Requires LearnDash.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'course_id' => [ 'type' => 'integer' ], 'user_id' => [ 'type' => 'integer' ], 'enroll' => [ 'type' => 'boolean', 'description' => 'true to enroll, false to remove access. Default true.' ] ], 'required' => [ 'course_id', 'user_id' ] ] ];

        // ── EASY DIGITAL DOWNLOADS ─────────────────────────────────────────
        $tools[] = [ 'name' => 'edd_get_products',    'description' => 'List Easy Digital Downloads products. Requires Easy Digital Downloads.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'per_page' => [ 'type' => 'integer', 'description' => 'Default 20, max 100.' ] ] ] ];
        $tools[] = [ 'name' => 'edd_get_orders',      'description' => 'List Easy Digital Downloads orders. Requires Easy Digital Downloads.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'status' => [ 'type' => 'string', 'description' => 'e.g. complete, pending, refunded. Default: any.' ], 'per_page' => [ 'type' => 'integer', 'description' => 'Default 20, max 100.' ] ] ] ];
        $tools[] = [ 'name' => 'edd_get_order',       'description' => 'Get full details of a single Easy Digital Downloads order. Requires Easy Digital Downloads.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'order_id' => [ 'type' => 'integer' ] ], 'required' => [ 'order_id' ] ] ];
        $tools[] = [ 'name' => 'edd_get_customers',   'description' => 'List Easy Digital Downloads customers. Requires Easy Digital Downloads.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'per_page' => [ 'type' => 'integer', 'description' => 'Default 20, max 100.' ] ] ] ];
        $tools[] = [ 'name' => 'edd_get_store_stats',  'description' => 'Get Easy Digital Downloads store statistics: total earnings and sales (all-time and today). Requires Easy Digital Downloads.', 'inputSchema' => [ 'type' => 'object', 'properties' => [] ] ];
        $tools[] = [ 'name' => 'edd_refund_order', 'description' => 'Refund an Easy Digital Downloads order. Requires Easy Digital Downloads 3.0+.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'order_id' => [ 'type' => 'integer' ] ], 'required' => [ 'order_id' ] ] ];

        // ── BRICKS BUILDER / DIVI ──────────────────────────────────────────
        $tools[] = [ 'name' => 'bricks_get_page_data', 'description' => 'Get the raw Bricks Builder element tree for a page. Requires Bricks theme.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'post_id' => [ 'type' => 'integer' ] ], 'required' => [ 'post_id' ] ] ];
        $tools[] = [ 'name' => 'bricks_clone_page',    'description' => 'Duplicate a page including its Bricks Builder content. Requires Bricks theme.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'post_id' => [ 'type' => 'integer' ], 'new_title' => [ 'type' => 'string' ] ], 'required' => [ 'post_id' ] ] ];
        $tools[] = [ 'name' => 'divi_get_page_data',   'description' => 'Get the raw Divi Builder shortcode content for a page. Requires Divi theme or Divi Builder plugin.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'post_id' => [ 'type' => 'integer' ] ], 'required' => [ 'post_id' ] ] ];
        $tools[] = [ 'name' => 'divi_clone_page',      'description' => 'Duplicate a page including its Divi Builder content. Requires Divi theme or Divi Builder plugin.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'post_id' => [ 'type' => 'integer' ], 'new_title' => [ 'type' => 'string' ] ], 'required' => [ 'post_id' ] ] ];

        // ── REDIRECTION ────────────────────────────────────────────────────
        $tools[] = [ 'name' => 'redirection_get_redirects',   'description' => 'List all URL redirects. Requires the Redirection plugin.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'per_page' => [ 'type' => 'integer', 'description' => 'Default 20, max 100.' ] ] ] ];
        $tools[] = [ 'name' => 'redirection_create_redirect', 'description' => 'Create a new URL redirect. Requires the Redirection plugin.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'source_url' => [ 'type' => 'string', 'description' => 'Relative source path, e.g. /old-page/.' ], 'target_url' => [ 'type' => 'string', 'description' => 'Destination URL or path.' ], 'status_code' => [ 'type' => 'integer', 'enum' => [ 301, 302 ], 'description' => 'Default 301.' ] ], 'required' => [ 'source_url', 'target_url' ] ] ];
        $tools[] = [ 'name' => 'redirection_delete_redirect', 'destructive' => true, 'description' => 'Delete a URL redirect by ID. Requires the Redirection plugin.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'id' => [ 'type' => 'integer' ] ], 'required' => [ 'id' ] ] ];
        $tools[] = [ 'name' => 'redirection_update_redirect', 'description' => 'Update an existing URL redirect. Requires the Redirection plugin.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'id' => [ 'type' => 'integer' ], 'source_url' => [ 'type' => 'string' ], 'target_url' => [ 'type' => 'string' ], 'status_code' => [ 'type' => 'integer', 'enum' => [ 301, 302 ] ], 'enabled' => [ 'type' => 'boolean' ] ], 'required' => [ 'id' ] ] ];

        // ── CACHE STATUS ────────────────────────────────────────────────────
        $tools[] = [ 'name' => 'wp_get_cache_status', 'description' => 'Detect which page-caching and object-caching plugins are active on this site.', 'inputSchema' => [ 'type' => 'object', 'properties' => [] ] ];

        // ── USERS EXPORT ────────────────────────────────────────────────────
        $tools[] = [ 'name' => 'wp_export_users_csv', 'description' => 'Export all WordPress users (ID, username, email, registered date, roles) as CSV text.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'role' => [ 'type' => 'string', 'description' => 'Limit to a single role slug.' ] ] ] ];

        // ── SITE HEALTH (FULL DIAGNOSTICS) ─────────────────────────────────
        $tools[] = [ 'name' => 'wp_get_site_health_tests', 'description' => 'Run the full WordPress Site Health diagnostic tests (the same ones shown under Tools → Site Health) and return a summary with counts of critical, recommended, and passed checks.', 'inputSchema' => [ 'type' => 'object', 'properties' => [] ] ];

        // ── BACKUP & MIGRATION (UPDRAFTPLUS) ───────────────────────────────
        $tools[] = [ 'name' => 'backup_list_backups', 'description' => 'List UpdraftPlus backup sets with their date and included components. Requires UpdraftPlus.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'per_page' => [ 'type' => 'integer', 'description' => 'Default 20, max 100.' ] ] ] ];
        $tools[] = [ 'name' => 'backup_run_backup',   'description' => 'Queue a new UpdraftPlus backup; it runs in the background on the next WP-Cron run. Requires UpdraftPlus.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'include' => [ 'type' => 'array', 'items' => [ 'type' => 'string', 'enum' => [ 'db', 'plugins', 'themes', 'uploads', 'others' ] ], 'description' => 'Components to back up. Default: db, plugins, themes, uploads.' ] ] ] ];
        $tools[] = [ 'name' => 'backup_get_status',   'description' => 'Check whether an UpdraftPlus backup job is currently running and when the last backup completed. Requires UpdraftPlus.', 'inputSchema' => [ 'type' => 'object', 'properties' => [] ] ];

        // ── EMAIL / CRM (FLUENTCRM) ─────────────────────────────────────────
        $tools[] = [ 'name' => 'fluentcrm_get_contacts',  'description' => 'List FluentCRM contacts. Requires FluentCRM.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'per_page' => [ 'type' => 'integer', 'description' => 'Default 20, max 100.' ] ] ] ];
        $tools[] = [ 'name' => 'fluentcrm_add_contact',   'description' => 'Create or update a FluentCRM contact by email. Requires FluentCRM.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'email' => [ 'type' => 'string' ], 'first_name' => [ 'type' => 'string' ], 'last_name' => [ 'type' => 'string' ], 'status' => [ 'type' => 'string', 'description' => 'e.g. subscribed, pending, unsubscribed. Default subscribed.' ] ], 'required' => [ 'email' ] ] ];
        $tools[] = [ 'name' => 'fluentcrm_get_campaigns', 'description' => 'List FluentCRM email campaigns. Requires FluentCRM.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'per_page' => [ 'type' => 'integer', 'description' => 'Default 20, max 100.' ] ] ] ];

        // ── NINJA FORMS ─────────────────────────────────────────────────────
        $tools[] = [ 'name' => 'ninjaforms_get_forms',   'description' => 'List all Ninja Forms forms. Requires Ninja Forms.', 'inputSchema' => [ 'type' => 'object', 'properties' => [] ] ];
        $tools[] = [ 'name' => 'ninjaforms_get_entries', 'description' => 'Get submissions for a Ninja Forms form. Requires Ninja Forms.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'form_id' => [ 'type' => 'integer' ], 'per_page' => [ 'type' => 'integer', 'description' => 'Default 20, max 100.' ] ], 'required' => [ 'form_id' ] ] ];

        // ── WOOCOMMERCE: SUBSCRIPTIONS + BOOKINGS ───────────────────────────
        $tools[] = [ 'name' => 'wc_get_subscriptions',    'description' => 'List WooCommerce Subscriptions with billing period and next payment date. Requires WooCommerce Subscriptions.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'status' => [ 'type' => 'string', 'description' => 'e.g. active, on-hold, cancelled. Default: any.' ], 'per_page' => [ 'type' => 'integer', 'description' => 'Default 20, max 100.' ] ] ] ];
        $tools[] = [ 'name' => 'wc_cancel_subscription',  'description' => 'Cancel a WooCommerce subscription by ID. Requires WooCommerce Subscriptions.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'id' => [ 'type' => 'integer' ] ], 'required' => [ 'id' ] ] ];
        $tools[] = [ 'name' => 'wc_get_bookings',          'description' => 'List WooCommerce Bookings with their product, status, and time slot. Requires WooCommerce Bookings.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'per_page' => [ 'type' => 'integer', 'description' => 'Default 20, max 100.' ] ] ] ];

        // ── BUDDYPRESS ────────────────────────────────────────────────────
        $tools[] = [ 'name' => 'bp_get_members',       'description' => 'List BuddyPress community members with their display name and last-active time. Requires BuddyPress.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'per_page' => [ 'type' => 'integer', 'description' => 'Default 20, max 100.' ] ] ] ];
        $tools[] = [ 'name' => 'bp_get_member_profile', 'description' => 'Get a member\'s BuddyPress extended profile (xProfile) field values. Requires BuddyPress.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'user_id' => [ 'type' => 'integer' ] ], 'required' => [ 'user_id' ] ] ];
        $tools[] = [ 'name' => 'bp_get_activity',       'description' => 'List recent BuddyPress activity stream items. Requires BuddyPress.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'user_id' => [ 'type' => 'integer', 'description' => 'Limit to one user\'s activity.' ], 'per_page' => [ 'type' => 'integer', 'description' => 'Default 20, max 100.' ] ] ] ];
        $tools[] = [ 'name' => 'bp_post_activity',      'description' => 'Post a new BuddyPress activity update, optionally on a user\'s profile. Requires BuddyPress.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'content' => [ 'type' => 'string' ], 'user_id' => [ 'type' => 'integer', 'description' => 'Author of the update. Defaults to the connecting user.' ] ], 'required' => [ 'content' ] ] ];
        $tools[] = [ 'name' => 'bp_get_groups',         'description' => 'List BuddyPress groups with member counts and privacy status. Requires BuddyPress with the Groups component.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'per_page' => [ 'type' => 'integer', 'description' => 'Default 20, max 100.' ] ] ] ];
        $tools[] = [ 'name' => 'bp_create_group',       'description' => 'Create a new BuddyPress group. Requires BuddyPress with the Groups component.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'name' => [ 'type' => 'string' ], 'description' => [ 'type' => 'string' ], 'status' => [ 'type' => 'string', 'enum' => [ 'public', 'private', 'hidden' ], 'description' => 'Default public.' ] ], 'required' => [ 'name' ] ] ];
        $tools[] = [ 'name' => 'bp_get_group_members',  'description' => 'List the members of a BuddyPress group. Requires BuddyPress with the Groups component.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'group_id' => [ 'type' => 'integer' ], 'per_page' => [ 'type' => 'integer', 'description' => 'Default 20, max 100.' ] ], 'required' => [ 'group_id' ] ] ];
        $tools[] = [ 'name' => 'bp_get_friends',        'description' => 'List a user\'s BuddyPress friend connections. Requires BuddyPress with the Friends component.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'user_id' => [ 'type' => 'integer' ] ], 'required' => [ 'user_id' ] ] ];

        // ── THE EVENTS CALENDAR ───────────────────────────────────────────
        $tools[] = [ 'name' => 'tec_get_events',      'description' => 'List events from The Events Calendar with date, venue, and organizer. Requires The Events Calendar.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'upcoming_only' => [ 'type' => 'boolean', 'description' => 'Default true.' ], 'per_page' => [ 'type' => 'integer', 'description' => 'Default 20, max 100.' ] ] ] ];
        $tools[] = [ 'name' => 'tec_get_event',       'description' => 'Get full details of a single event: dates, venue, organizer, cost. Requires The Events Calendar.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'id' => [ 'type' => 'integer' ] ], 'required' => [ 'id' ] ] ];
        $tools[] = [ 'name' => 'tec_create_event',    'description' => 'Create a new event. Requires The Events Calendar.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'title' => [ 'type' => 'string' ], 'content' => [ 'type' => 'string' ], 'start_date' => [ 'type' => 'string', 'description' => 'ISO 8601 datetime, e.g. 2025-12-31T09:00:00.' ], 'end_date' => [ 'type' => 'string', 'description' => 'ISO 8601 datetime.' ], 'venue_id' => [ 'type' => 'integer' ], 'organizer_id' => [ 'type' => 'integer' ] ], 'required' => [ 'title', 'start_date', 'end_date' ] ] ];
        $tools[] = [ 'name' => 'tec_update_event',    'description' => 'Update an existing event\'s title, content, or dates. Requires The Events Calendar.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'id' => [ 'type' => 'integer' ], 'title' => [ 'type' => 'string' ], 'content' => [ 'type' => 'string' ], 'start_date' => [ 'type' => 'string' ], 'end_date' => [ 'type' => 'string' ] ], 'required' => [ 'id' ] ] ];
        $tools[] = [ 'name' => 'tec_delete_event',    'destructive' => true, 'description' => 'Delete or trash an event. Requires The Events Calendar.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'id' => [ 'type' => 'integer' ], 'force' => [ 'type' => 'boolean' ] ], 'required' => [ 'id' ] ] ];
        $tools[] = [ 'name' => 'tec_get_venues',      'description' => 'List venues registered in The Events Calendar. Requires The Events Calendar.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'per_page' => [ 'type' => 'integer', 'description' => 'Default 20, max 100.' ] ] ] ];
        $tools[] = [ 'name' => 'tec_create_venue',    'description' => 'Create a new venue. Requires The Events Calendar.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'name' => [ 'type' => 'string' ], 'address' => [ 'type' => 'string' ], 'city' => [ 'type' => 'string' ], 'country' => [ 'type' => 'string' ] ], 'required' => [ 'name' ] ] ];
        $tools[] = [ 'name' => 'tec_get_organizers',  'description' => 'List organizers registered in The Events Calendar. Requires The Events Calendar.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'per_page' => [ 'type' => 'integer', 'description' => 'Default 20, max 100.' ] ] ] ];
        $tools[] = [ 'name' => 'tec_get_categories',  'description' => 'List event categories. Requires The Events Calendar.', 'inputSchema' => [ 'type' => 'object', 'properties' => [] ] ];

        // ── WPML / POLYLANG (MULTILINGUAL) ──────────────────────────────────
        $tools[] = [ 'name' => 'wpml_get_languages',    'description' => 'List active site languages. Requires WPML or Polylang.', 'inputSchema' => [ 'type' => 'object', 'properties' => [] ] ];
        $tools[] = [ 'name' => 'wpml_get_translations', 'description' => 'Get all translations of a post across languages. Requires WPML or Polylang.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'post_id' => [ 'type' => 'integer' ] ], 'required' => [ 'post_id' ] ] ];
        $tools[] = [ 'name' => 'wpml_translate_post',    'description' => 'Create or update a post\'s translation in another language and link it to the source post. Requires WPML or Polylang.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'post_id' => [ 'type' => 'integer' ], 'target_language' => [ 'type' => 'string', 'description' => 'Language code, e.g. es, fr, de.' ], 'title' => [ 'type' => 'string' ], 'content' => [ 'type' => 'string' ] ], 'required' => [ 'post_id', 'target_language', 'title' ] ] ];
        $tools[] = [ 'name' => 'wpml_get_post_language',  'description' => 'Get a single post\'s language code. Requires WPML or Polylang.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'post_id' => [ 'type' => 'integer' ] ], 'required' => [ 'post_id' ] ] ];
        $tools[] = [ 'name' => 'wpml_set_post_language',  'description' => 'Set or change a post\'s language directly, without creating a new translation. Requires WPML or Polylang.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'post_id' => [ 'type' => 'integer' ], 'language' => [ 'type' => 'string', 'description' => 'Language code, e.g. es, fr, de.' ] ], 'required' => [ 'post_id', 'language' ] ] ];
        $tools[] = [ 'name' => 'wpml_get_term_translations', 'description' => 'Get a taxonomy term\'s translations across languages. Requires WPML or Polylang.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'term_id' => [ 'type' => 'integer' ], 'taxonomy' => [ 'type' => 'string' ] ], 'required' => [ 'term_id', 'taxonomy' ] ] ];
        $tools[] = [ 'name' => 'polylang_translate_string',           'description' => 'Translate a registered UI/string translation into a language (Polylang String Translations feature — not post content). Requires Polylang.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'string' => [ 'type' => 'string', 'description' => 'The original registered string text.' ], 'language' => [ 'type' => 'string', 'description' => 'Target language code. Defaults to the current language.' ] ], 'required' => [ 'string' ] ] ];
        $tools[] = [ 'name' => 'polylang_get_translatable_post_types', 'description' => 'List the post types and taxonomies Polylang is currently configured to translate. Requires Polylang.', 'inputSchema' => [ 'type' => 'object', 'properties' => [] ] ];

        // ── TRANSLATEPRESS ────────────────────────────────────────────────
        $tools[] = [ 'name' => 'translatepress_get_languages', 'description' => 'Get the default language and configured translation languages from TranslatePress. Requires TranslatePress.', 'inputSchema' => [ 'type' => 'object', 'properties' => [] ] ];
        $tools[] = [ 'name' => 'translatepress_search_translations', 'description' => 'Search TranslatePress string translations for a target language, optionally filtered by original text. Requires TranslatePress.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'language' => [ 'type' => 'string', 'description' => 'Target language code, e.g. es_ES, fr_FR.' ], 'search' => [ 'type' => 'string', 'description' => 'Substring to match against the original text.' ], 'per_page' => [ 'type' => 'integer', 'description' => 'Default 20, max 100.' ] ], 'required' => [ 'language' ] ] ];

        // ── BBPRESS (FORUMS) ──────────────────────────────────────────────
        $tools[] = [ 'name' => 'bbp_get_forums',  'description' => 'List bbPress forums. Requires bbPress.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'per_page' => [ 'type' => 'integer', 'description' => 'Default 20, max 100.' ] ] ] ];
        $tools[] = [ 'name' => 'bbp_get_topics',  'description' => 'List bbPress topics, optionally within one forum. Requires bbPress.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'forum_id' => [ 'type' => 'integer' ], 'per_page' => [ 'type' => 'integer', 'description' => 'Default 20, max 100.' ] ] ] ];
        $tools[] = [ 'name' => 'bbp_get_replies', 'description' => 'List replies to a bbPress topic. Requires bbPress.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'topic_id' => [ 'type' => 'integer' ], 'per_page' => [ 'type' => 'integer', 'description' => 'Default 20, max 100.' ] ], 'required' => [ 'topic_id' ] ] ];
        $tools[] = [ 'name' => 'bbp_create_topic', 'description' => 'Create a new bbPress topic in a forum. Requires bbPress.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'forum_id' => [ 'type' => 'integer' ], 'title' => [ 'type' => 'string' ], 'content' => [ 'type' => 'string' ] ], 'required' => [ 'forum_id', 'title', 'content' ] ] ];
        $tools[] = [ 'name' => 'bbp_create_reply', 'description' => 'Post a reply to a bbPress topic. Requires bbPress.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'topic_id' => [ 'type' => 'integer' ], 'content' => [ 'type' => 'string' ] ], 'required' => [ 'topic_id', 'content' ] ] ];
        $tools[] = [ 'name' => 'bbp_moderate_reply', 'description' => 'Moderate a bbPress reply: mark as spam/not spam, trash/untrash, or permanently delete. Requires bbPress.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'reply_id' => [ 'type' => 'integer' ], 'action' => [ 'type' => 'string', 'enum' => [ 'spam', 'unspam', 'trash', 'untrash', 'delete' ] ] ], 'required' => [ 'reply_id', 'action' ] ] ];

        // ── RESTRICT CONTENT PRO ─────────────────────────────────────────
        $tools[] = [ 'name' => 'rcp_get_members',             'description' => 'List Restrict Content Pro members with their membership status. Requires Restrict Content Pro.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'per_page' => [ 'type' => 'integer', 'description' => 'Default 20, max 100.' ], 'status' => [ 'type' => 'string', 'description' => 'e.g. active, expired, cancelled.' ] ] ] ];
        $tools[] = [ 'name' => 'rcp_get_membership_levels',   'description' => 'List Restrict Content Pro membership levels. Requires Restrict Content Pro.', 'inputSchema' => [ 'type' => 'object', 'properties' => [] ] ];
        $tools[] = [ 'name' => 'rcp_get_member_subscription', 'description' => 'Get a single user\'s Restrict Content Pro membership details. Requires Restrict Content Pro.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'user_id' => [ 'type' => 'integer' ] ], 'required' => [ 'user_id' ] ] ];

        // ── AFFILIATEWP ────────────────────────────────────────────────────
        $tools[] = [ 'name' => 'affwp_get_affiliates', 'description' => 'List AffiliateWP affiliates with earnings and referral counts. Requires AffiliateWP.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'per_page' => [ 'type' => 'integer', 'description' => 'Default 20, max 100.' ], 'status' => [ 'type' => 'string', 'description' => 'e.g. active, pending, rejected.' ] ] ] ];
        $tools[] = [ 'name' => 'affwp_get_referrals',  'description' => 'List AffiliateWP referrals, optionally for one affiliate. Requires AffiliateWP.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'affiliate_id' => [ 'type' => 'integer' ], 'per_page' => [ 'type' => 'integer', 'description' => 'Default 20, max 100.' ], 'status' => [ 'type' => 'string', 'description' => 'e.g. paid, unpaid, pending, rejected.' ] ] ] ];
        $tools[] = [ 'name' => 'affwp_get_creatives',  'description' => 'List AffiliateWP creatives (promotional banners/links). Requires AffiliateWP.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'per_page' => [ 'type' => 'integer', 'description' => 'Default 20, max 100.' ] ] ] ];
        $tools[] = [ 'name' => 'affwp_set_affiliate_status', 'description' => 'Approve, reject, or otherwise change the status of an AffiliateWP affiliate application. Requires AffiliateWP.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'affiliate_id' => [ 'type' => 'integer' ], 'status' => [ 'type' => 'string', 'enum' => [ 'active', 'pending', 'rejected', 'inactive' ], 'description' => 'Use "active" to approve.' ] ], 'required' => [ 'affiliate_id', 'status' ] ] ];

        // ── MAILCHIMP FOR WP (MC4WP) ────────────────────────────────────────
        $tools[] = [ 'name' => 'mc4wp_get_lists',       'description' => 'List Mailchimp audiences/lists connected via Mailchimp for WP. Requires Mailchimp for WP.', 'inputSchema' => [ 'type' => 'object', 'properties' => [] ] ];
        $tools[] = [ 'name' => 'mc4wp_get_subscribers', 'description' => 'List subscribers on a Mailchimp list. Requires Mailchimp for WP.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'list_id' => [ 'type' => 'string' ], 'per_page' => [ 'type' => 'integer', 'description' => 'Default 20, max 100.' ] ], 'required' => [ 'list_id' ] ] ];
        $tools[] = [ 'name' => 'mc4wp_add_subscriber',  'description' => 'Add a subscriber to a Mailchimp list. By default Mailchimp emails the person to confirm (double opt-in). Requires Mailchimp for WP.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'list_id' => [ 'type' => 'string' ], 'email' => [ 'type' => 'string' ], 'merge_fields' => [ 'type' => 'object', 'description' => 'e.g. {"FNAME": "Jane"}.' ], 'skip_confirmation' => [ 'type' => 'boolean', 'description' => 'Subscribe immediately without the confirmation email. Only use when the person has already given consent. Default false.' ] ], 'required' => [ 'list_id', 'email' ] ] ];

        // ── WOOCOMMERCE: REPORTS ─────────────────────────────────────────
        $tools[] = [ 'name' => 'wc_get_sales_report',       'description' => 'Get WooCommerce sales totals for a period. Requires WooCommerce.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'period' => [ 'type' => 'string', 'enum' => [ 'today', 'week', 'month', 'year' ], 'description' => 'Default month.' ] ] ] ];
        $tools[] = [ 'name' => 'wc_get_top_sellers',        'description' => 'Get the best-selling WooCommerce products by units sold in a period. Requires WooCommerce.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'period' => [ 'type' => 'string', 'enum' => [ 'week', 'month', 'year' ], 'description' => 'Default month.' ], 'limit' => [ 'type' => 'integer', 'description' => 'Default 10, max 50.' ] ] ] ];
        $tools[] = [ 'name' => 'wc_get_low_stock_products', 'description' => 'List WooCommerce products at or below a stock threshold. Requires WooCommerce.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'threshold' => [ 'type' => 'integer', 'description' => 'Default: each product\'s own low-stock amount, or 5.' ] ] ] ];
        $tools[] = [ 'name' => 'wc_refund_order_items',     'description' => 'Refund specific line items on a WooCommerce order (partial refund by item). Requires WooCommerce.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'order_id' => [ 'type' => 'integer' ], 'items' => [ 'type' => 'array', 'description' => 'Array of {item_id, refund_total, refund_qty?}.', 'items' => [ 'type' => 'object' ] ], 'reason' => [ 'type' => 'string' ] ], 'required' => [ 'order_id', 'items' ] ] ];

        // ── ACF OPTIONS PAGES ────────────────────────────────────────────
        $tools[] = [ 'name' => 'wp_get_acf_options_page',    'description' => 'Get ACF field values from an options page. Requires Advanced Custom Fields Pro (or ACF with an options page registered).', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'page' => [ 'type' => 'string', 'description' => 'Options page slug. Default "options".' ] ] ] ];
        $tools[] = [ 'name' => 'wp_update_acf_options_page', 'description' => 'Update a single ACF field on an options page. Requires Advanced Custom Fields Pro.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'page' => [ 'type' => 'string', 'description' => 'Options page slug. Default "options".' ], 'field_name' => [ 'type' => 'string' ], 'value' => [] ], 'required' => [ 'field_name', 'value' ] ] ];
        $tools[] = [ 'name' => 'wp_get_acf_options_pages',   'description' => 'List all registered ACF options pages (menu slug and title). Requires Advanced Custom Fields Pro.', 'inputSchema' => [ 'type' => 'object', 'properties' => [] ] ];
        $tools[] = [ 'name' => 'wp_get_acf_field_group',     'description' => 'Get one ACF field group with its full field definitions (labels, types, sub-fields, conditional logic). Requires Advanced Custom Fields.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'field_group' => [ 'type' => 'string', 'description' => 'Field group key (e.g. group_123abc) or numeric ID.' ] ], 'required' => [ 'field_group' ] ] ];
        $tools[] = [ 'name' => 'wp_create_acf_field_group',  'description' => 'Create a new ACF field group with location rules and field definitions. Requires Advanced Custom Fields.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'title' => [ 'type' => 'string' ], 'fields' => [ 'type' => 'array', 'description' => 'Array of ACF field definitions, e.g. {name, label, type, ...}. A key is auto-generated per field if omitted.', 'items' => [ 'type' => 'object' ] ], 'location' => [ 'type' => 'array', 'description' => 'ACF location rules, e.g. [[{param:"post_type",operator:"==",value:"post"}]]. Defaults to post_type == post.', 'items' => [ 'type' => 'array' ] ] ], 'required' => [ 'title', 'fields' ] ] ];
        $tools[] = [ 'name' => 'wp_update_acf_field_group',  'description' => 'Update an existing ACF field group\'s title, location rules, or fields. Requires Advanced Custom Fields.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'field_group' => [ 'type' => 'string', 'description' => 'Field group key or numeric ID.' ], 'title' => [ 'type' => 'string' ], 'fields' => [ 'type' => 'array', 'description' => 'Replaces all fields on the group if provided.', 'items' => [ 'type' => 'object' ] ], 'location' => [ 'type' => 'array', 'items' => [ 'type' => 'array' ] ] ], 'required' => [ 'field_group' ] ] ];
        $tools[] = [ 'name' => 'wp_delete_acf_field_group',  'destructive' => true, 'description' => 'Delete an ACF field group by key or ID. Requires Advanced Custom Fields.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'field_group' => [ 'type' => 'string', 'description' => 'Field group key or numeric ID.' ] ], 'required' => [ 'field_group' ] ] ];
        $tools[] = [ 'name' => 'wp_duplicate_acf_field_group', 'description' => 'Duplicate an existing ACF field group. Requires Advanced Custom Fields.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'field_group' => [ 'type' => 'string', 'description' => 'Field group key or numeric ID.' ], 'new_title' => [ 'type' => 'string' ] ], 'required' => [ 'field_group' ] ] ];
        $tools[] = [ 'name' => 'wp_acf_repeater_add_row',    'description' => 'Append a row to an ACF repeater or flexible content field. Requires Advanced Custom Fields.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'post_id' => [ 'type' => 'integer' ], 'field_name' => [ 'type' => 'string' ], 'row' => [ 'type' => 'object', 'description' => 'Map of sub-field name to value.' ] ], 'required' => [ 'post_id', 'field_name', 'row' ] ] ];
        $tools[] = [ 'name' => 'wp_acf_repeater_delete_row', 'destructive' => true, 'description' => 'Delete a row from an ACF repeater or flexible content field by its 1-based row index. Requires Advanced Custom Fields.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'post_id' => [ 'type' => 'integer' ], 'field_name' => [ 'type' => 'string' ], 'row_index' => [ 'type' => 'integer' ] ], 'required' => [ 'post_id', 'field_name', 'row_index' ] ] ];
        $tools[] = [ 'name' => 'wp_get_acf_json_sync_status', 'description' => 'List ACF field groups and whether their Local JSON file is newer than the database (out of sync), only in the database, or only in a JSON file. Requires Advanced Custom Fields.', 'inputSchema' => [ 'type' => 'object', 'properties' => [] ] ];

        // ── ELEMENTOR: GLOBAL WIDGETS ─────────────────────────────────────
        $tools[] = [ 'name' => 'elementor_get_global_widgets', 'description' => 'List Elementor global widgets/templates saved to the site library. Requires Elementor.', 'inputSchema' => [ 'type' => 'object', 'properties' => [] ] ];

        // ── GRAVITY FORMS: ENTRY WRITE ─────────────────────────────────────
        $tools[] = [ 'name' => 'gf_create_entry', 'description' => 'Create a new Gravity Forms entry with field values. Requires Gravity Forms.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'form_id' => [ 'type' => 'integer' ], 'field_values' => [ 'type' => 'object', 'description' => 'Map of field ID to value, e.g. {"1": "Jane Doe", "2": "jane@example.com"}.' ] ], 'required' => [ 'form_id', 'field_values' ] ] ];
        $tools[] = [ 'name' => 'gf_update_entry', 'description' => 'Update field values on an existing Gravity Forms entry. Requires Gravity Forms.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'entry_id' => [ 'type' => 'integer' ], 'field_values' => [ 'type' => 'object' ] ], 'required' => [ 'entry_id', 'field_values' ] ] ];
        $tools[] = [ 'name' => 'gf_delete_entry', 'destructive' => true, 'description' => 'Permanently delete a Gravity Forms entry. Requires Gravity Forms.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'entry_id' => [ 'type' => 'integer' ] ], 'required' => [ 'entry_id' ] ] ];

        // ── SITE OPS & DIAGNOSTICS ─────────────────────────────────────────
        $tools[] = [ 'name' => 'wp_get_error_log',                'description' => 'Tail the PHP error log (wp-content/debug.log) with an optional text filter.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'lines' => [ 'type' => 'integer', 'description' => 'Default 50, max 500.' ], 'filter' => [ 'type' => 'string', 'description' => 'Only return lines containing this text, e.g. "PHP Fatal".' ] ] ] ];
        $tools[] = [ 'name' => 'wp_get_plugin_updates_available', 'description' => 'List installed plugins that have an update available.', 'inputSchema' => [ 'type' => 'object', 'properties' => [] ] ];
        $tools[] = [ 'name' => 'wp_get_core_update_status',       'description' => 'Check whether a WordPress core update is available.', 'inputSchema' => [ 'type' => 'object', 'properties' => [] ] ];
        $tools[] = [ 'name' => 'wp_update_core', 'description' => 'Update WordPress core to the latest available version. No-op if already up to date.', 'inputSchema' => [ 'type' => 'object', 'properties' => [] ] ];
        $tools[] = [ 'name' => 'wp_get_php_info',                 'description' => 'Get PHP version and key runtime settings (memory_limit, max_execution_time, upload_max_filesize, loaded extensions).', 'inputSchema' => [ 'type' => 'object', 'properties' => [] ] ];
        $tools[] = [ 'name' => 'wp_get_ssl_status',               'description' => 'Check whether the site is served over HTTPS and, if possible, the SSL certificate\'s expiry date.', 'inputSchema' => [ 'type' => 'object', 'properties' => [] ] ];

        // ── CONTENT / AI-WORKFLOW AUDITS ────────────────────────────────────
        $tools[] = [ 'name' => 'wp_get_media_missing_alt_text', 'description' => 'List image media library items that have no alt text set, so an AI client can generate and fill it in.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'per_page' => [ 'type' => 'integer', 'description' => 'Default 20, max 100.' ] ] ] ];
        $tools[] = [ 'name' => 'wp_find_broken_links',          'description' => 'Scan a post (or the most recently published posts) for links that return a 4xx/5xx or fail to resolve. Bounded to a small number of links per call to avoid timeouts.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'post_id' => [ 'type' => 'integer', 'description' => 'Scan only this post. Omit to scan recent posts.' ], 'post_limit' => [ 'type' => 'integer', 'description' => 'Recent posts to scan when post_id is omitted. Default 5, max 10.' ] ] ] ];
        $tools[] = [ 'name' => 'wp_get_orphaned_media',         'description' => 'List media library attachments that are not attached to any post and are not referenced in any post content.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'per_page' => [ 'type' => 'integer', 'description' => 'Default 50, max 200.' ] ] ] ];
        $tools[] = [ 'name' => 'wp_get_content_gaps',           'description' => 'Audit recent posts for missing featured image, excerpt, categories, or SEO meta and return the gaps found per post.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'post_type' => [ 'type' => 'string', 'description' => 'Default post.' ], 'per_page' => [ 'type' => 'integer', 'description' => 'Default 20, max 100.' ] ] ] ];

        // ── WOOCOMMERCE MEMBERSHIPS ──────────────────────────────────────────
        $tools[] = [ 'name' => 'wcm_get_membership_plans', 'description' => 'List WooCommerce Memberships plans. Requires WooCommerce Memberships.', 'inputSchema' => [ 'type' => 'object', 'properties' => [] ] ];
        $tools[] = [ 'name' => 'wcm_get_user_memberships', 'description' => 'Get a user\'s WooCommerce Memberships. Requires WooCommerce Memberships.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'user_id' => [ 'type' => 'integer' ] ], 'required' => [ 'user_id' ] ] ];
        $tools[] = [ 'name' => 'wcm_grant_membership',     'description' => 'Grant a user a WooCommerce Memberships plan. Requires WooCommerce Memberships.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'user_id' => [ 'type' => 'integer' ], 'plan_id' => [ 'type' => 'integer' ], 'expiration' => [ 'type' => 'string', 'description' => 'YYYY-MM-DD. Omit for the plan\'s default access length.' ] ], 'required' => [ 'user_id', 'plan_id' ] ] ];

        // ── GIVEWP ────────────────────────────────────────────────────────────
        $tools[] = [ 'name' => 'givewp_get_forms',     'description' => 'List GiveWP donation forms. Requires GiveWP.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'per_page' => [ 'type' => 'integer', 'description' => 'Default 20, max 100.' ] ] ] ];
        $tools[] = [ 'name' => 'givewp_get_donations',  'description' => 'List GiveWP donations. Requires GiveWP.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'per_page' => [ 'type' => 'integer', 'description' => 'Default 20, max 100.' ], 'status' => [ 'type' => 'string', 'description' => 'Donation post status. Default publish.' ] ] ] ];
        $tools[] = [ 'name' => 'givewp_get_donors',     'description' => 'List GiveWP donors. Requires GiveWP.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'per_page' => [ 'type' => 'integer', 'description' => 'Default 20, max 100.' ] ] ] ];
        $tools[] = [ 'name' => 'givewp_get_stats',      'description' => 'Get GiveWP total earnings and donation count. Requires GiveWP.', 'inputSchema' => [ 'type' => 'object', 'properties' => [] ] ];
        $tools[] = [ 'name' => 'givewp_create_donation', 'description' => 'Manually record a GiveWP donation (e.g. an offline/check donation). Requires GiveWP.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'form_id' => [ 'type' => 'integer' ], 'amount' => [ 'type' => 'number' ], 'email' => [ 'type' => 'string' ], 'first_name' => [ 'type' => 'string' ], 'last_name' => [ 'type' => 'string' ] ], 'required' => [ 'form_id', 'amount', 'email' ] ] ];
        $tools[] = [ 'name' => 'givewp_refund_donation', 'description' => 'Mark a GiveWP donation as refunded. Requires GiveWP.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'donation_id' => [ 'type' => 'integer' ] ], 'required' => [ 'donation_id' ] ] ];

        // ── WP SIMPLE PAY ─────────────────────────────────────────────────────
        $tools[] = [ 'name' => 'wpsp_get_forms', 'description' => 'List WP Simple Pay payment forms. Requires WP Simple Pay.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'per_page' => [ 'type' => 'integer', 'description' => 'Default 20, max 100.' ] ] ] ];

        // ── WOOCOMMERCE: DEEPER ANALYTICS ────────────────────────────────────
        $tools[] = [ 'name' => 'wc_get_customer_lifetime_value', 'description' => 'Get a customer\'s total orders and lifetime spend. Requires WooCommerce.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'customer_id' => [ 'type' => 'integer' ] ], 'required' => [ 'customer_id' ] ] ];
        $tools[] = [ 'name' => 'wc_get_product_performance',     'description' => 'Get units sold and revenue for a product over a period. Requires WooCommerce.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'product_id' => [ 'type' => 'integer' ], 'period' => [ 'type' => 'string', 'enum' => [ 'week', 'month', 'year' ], 'description' => 'Default month.' ] ], 'required' => [ 'product_id' ] ] ];

        // ── GOOGLE SITE KIT ───────────────────────────────────────────────────
        $tools[] = [ 'name' => 'sitekit_get_analytics_report',       'description' => 'Get a Google Analytics report via Site Kit (pageviews, users, etc.). Requires Google Site Kit connected to Analytics.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'start_date' => [ 'type' => 'string', 'description' => 'YYYY-MM-DD. Default 28 days ago.' ], 'end_date' => [ 'type' => 'string', 'description' => 'YYYY-MM-DD. Default today.' ], 'metric' => [ 'type' => 'string', 'description' => 'GA4 metric name, e.g. totalUsers, screenPageViews. Default totalUsers.' ] ] ] ];
        $tools[] = [ 'name' => 'sitekit_get_search_console_queries', 'description' => 'Get top Search Console queries via Site Kit. Requires Google Site Kit connected to Search Console.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'start_date' => [ 'type' => 'string', 'description' => 'YYYY-MM-DD. Default 28 days ago.' ], 'end_date' => [ 'type' => 'string', 'description' => 'YYYY-MM-DD. Default today.' ], 'limit' => [ 'type' => 'integer', 'description' => 'Default 20, max 100.' ] ] ] ];
        $tools[] = [ 'name' => 'sitekit_get_top_pages',      'description' => 'Get top pages by pageviews via Site Kit Analytics. Requires Google Site Kit connected to Analytics.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'start_date' => [ 'type' => 'string', 'description' => 'YYYY-MM-DD. Default 28 days ago.' ], 'end_date' => [ 'type' => 'string', 'description' => 'YYYY-MM-DD. Default today.' ], 'limit' => [ 'type' => 'integer', 'description' => 'Default 10, max 100.' ] ] ] ];
        $tools[] = [ 'name' => 'sitekit_get_adsense_report', 'description' => 'Get AdSense earnings via Site Kit. Requires Google Site Kit connected to AdSense.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'start_date' => [ 'type' => 'string', 'description' => 'YYYY-MM-DD. Default 28 days ago.' ], 'end_date' => [ 'type' => 'string', 'description' => 'YYYY-MM-DD. Default today.' ] ] ] ];

        // ── WP STATISTICS ─────────────────────────────────────────────────────
        $tools[] = [ 'name' => 'wpstatistics_get_summary', 'description' => 'Get visit counts for today and the last 7 days from WP Statistics. Requires WP Statistics.', 'inputSchema' => [ 'type' => 'object', 'properties' => [] ] ];
        $tools[] = [ 'name' => 'wpstatistics_get_top_pages',         'description' => 'Get the most-viewed pages over a period from WP Statistics. Requires WP Statistics.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'days' => [ 'type' => 'integer', 'description' => 'Lookback window in days. Default 7, max 90.' ], 'limit' => [ 'type' => 'integer', 'description' => 'Default 10, max 50.' ] ] ] ];
        $tools[] = [ 'name' => 'wpstatistics_get_online_users',      'description' => 'Get the current count of online visitors from WP Statistics. Requires WP Statistics.', 'inputSchema' => [ 'type' => 'object', 'properties' => [] ] ];
        $tools[] = [ 'name' => 'wpstatistics_get_referrers',         'description' => 'Get top external referrer domains over a period from WP Statistics. Requires WP Statistics.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'days' => [ 'type' => 'integer', 'description' => 'Lookback window in days. Default 7, max 90.' ], 'limit' => [ 'type' => 'integer', 'description' => 'Default 10, max 50.' ] ] ] ];
        $tools[] = [ 'name' => 'wpstatistics_get_visitor_breakdown', 'description' => 'Get a browser, platform, and country breakdown of visitors over a period from WP Statistics. Requires WP Statistics.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'days' => [ 'type' => 'integer', 'description' => 'Lookback window in days. Default 7, max 90.' ] ] ] ];

        // ── MONSTERINSIGHTS ───────────────────────────────────────────────────
        $tools[] = [ 'name' => 'monsterinsights_get_status',   'description' => 'Get MonsterInsights Google Analytics connection status. Requires MonsterInsights.', 'inputSchema' => [ 'type' => 'object', 'properties' => [] ] ];
        $tools[] = [ 'name' => 'monsterinsights_get_settings', 'description' => 'Get MonsterInsights plugin settings (tracking options, excluded roles, etc). Requires MonsterInsights.', 'inputSchema' => [ 'type' => 'object', 'properties' => [] ] ];

        // ── BROKEN LINK CHECKER ──────────────────────────────────────────────
        $tools[] = [ 'name' => 'blc_get_broken_links', 'description' => 'List links already flagged broken by the Broken Link Checker plugin\'s own scan. Requires Broken Link Checker.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'per_page' => [ 'type' => 'integer', 'description' => 'Default 20, max 100.' ] ] ] ];

        // ── BACKUP: DUPLICATOR / ALL-IN-ONE WP MIGRATION ─────────────────────
        $tools[] = [ 'name' => 'duplicator_list_packages', 'description' => 'List Duplicator backup packages on disk. Requires Duplicator or Duplicator Pro.', 'inputSchema' => [ 'type' => 'object', 'properties' => [] ] ];
        $tools[] = [ 'name' => 'ai1wm_list_backups',       'description' => 'List All-in-One WP Migration backup files on disk. Requires All-in-One WP Migration.', 'inputSchema' => [ 'type' => 'object', 'properties' => [] ] ];

        // ── WP MAIL SMTP ──────────────────────────────────────────────────────
        $tools[] = [ 'name' => 'wpmailsmtp_get_status', 'description' => 'Get the configured mailer and from-address for WP Mail SMTP. Requires WP Mail SMTP.', 'inputSchema' => [ 'type' => 'object', 'properties' => [] ] ];

        // ── WP ALL IMPORT / WP ALL EXPORT ───────────────────────────────────────
        $tools[] = [ 'name' => 'wpai_get_imports', 'description' => 'List saved WP All Import import definitions and their last run counts. Requires WP All Import.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'per_page' => [ 'type' => 'integer', 'description' => 'Default 20, max 100.' ] ] ] ];
        $tools[] = [ 'name' => 'wpaex_get_exports', 'description' => 'List saved WP All Export export definitions. Requires WP All Export.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'per_page' => [ 'type' => 'integer', 'description' => 'Default 20, max 100.' ] ] ] ];

        // ── CUSTOM POST TYPE UI ───────────────────────────────────────────────
        $tools[] = [ 'name' => 'cptui_get_post_types', 'description' => 'List post types registered through Custom Post Type UI. Requires Custom Post Type UI.', 'inputSchema' => [ 'type' => 'object', 'properties' => [] ] ];
        $tools[] = [ 'name' => 'cptui_get_taxonomies', 'description' => 'List taxonomies registered through Custom Post Type UI. Requires Custom Post Type UI.', 'inputSchema' => [ 'type' => 'object', 'properties' => [] ] ];
        $tools[] = [ 'name' => 'cptui_create_post_type', 'description' => 'Register a new custom post type through Custom Post Type UI. Requires Custom Post Type UI.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'name' => [ 'type' => 'string', 'description' => 'Post type slug (lowercase, no spaces).' ], 'label' => [ 'type' => 'string', 'description' => 'Plural label, e.g. "Books".' ], 'singular_label' => [ 'type' => 'string', 'description' => 'Singular label, e.g. "Book".' ], 'description' => [ 'type' => 'string' ], 'public' => [ 'type' => 'boolean', 'description' => 'Default true.' ], 'has_archive' => [ 'type' => 'boolean', 'description' => 'Default false.' ], 'show_in_rest' => [ 'type' => 'boolean', 'description' => 'Default true.' ], 'menu_icon' => [ 'type' => 'string', 'description' => 'Dashicons class, e.g. dashicons-book.' ], 'supports' => [ 'type' => 'array', 'items' => [ 'type' => 'string' ], 'description' => 'Default ["title","editor"].' ], 'taxonomies' => [ 'type' => 'array', 'items' => [ 'type' => 'string' ], 'description' => 'Existing taxonomy slugs to attach.' ] ], 'required' => [ 'name', 'label', 'singular_label' ] ] ];
        $tools[] = [ 'name' => 'cptui_delete_post_type', 'destructive' => true, 'description' => 'Remove a custom post type registered through Custom Post Type UI. Requires Custom Post Type UI.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'name' => [ 'type' => 'string', 'description' => 'Post type slug.' ] ], 'required' => [ 'name' ] ] ];
        $tools[] = [ 'name' => 'cptui_create_taxonomy', 'description' => 'Register a new custom taxonomy through Custom Post Type UI. Requires Custom Post Type UI.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'name' => [ 'type' => 'string', 'description' => 'Taxonomy slug (lowercase, no spaces).' ], 'label' => [ 'type' => 'string', 'description' => 'Plural label, e.g. "Genres".' ], 'singular_label' => [ 'type' => 'string', 'description' => 'Singular label, e.g. "Genre".' ], 'description' => [ 'type' => 'string' ], 'post_types' => [ 'type' => 'array', 'items' => [ 'type' => 'string' ], 'description' => 'Post type slugs this taxonomy attaches to.' ], 'hierarchical' => [ 'type' => 'boolean', 'description' => 'Default false (tag-like). true = category-like.' ], 'public' => [ 'type' => 'boolean', 'description' => 'Default true.' ], 'show_in_rest' => [ 'type' => 'boolean', 'description' => 'Default true.' ] ], 'required' => [ 'name', 'label', 'singular_label', 'post_types' ] ] ];
        $tools[] = [ 'name' => 'cptui_delete_taxonomy', 'destructive' => true, 'description' => 'Remove a custom taxonomy registered through Custom Post Type UI. Requires Custom Post Type UI.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'name' => [ 'type' => 'string', 'description' => 'Taxonomy slug.' ] ], 'required' => [ 'name' ] ] ];

        // ── CODE SNIPPETS ─────────────────────────────────────────────────────
        $tools[] = [ 'name' => 'code_snippets_get_snippets', 'description' => 'List Code Snippets plugin snippets with name, active status, and a truncated code preview, for auditing custom code running on the site. Requires Code Snippets.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'per_page' => [ 'type' => 'integer', 'description' => 'Default 20, max 100.' ], 'active_only' => [ 'type' => 'boolean' ] ] ] ];
        $tools[] = [ 'name' => 'code_snippets_set_active', 'description' => 'Activate or deactivate a Code Snippets plugin snippet by ID. Requires Code Snippets.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'id' => [ 'type' => 'integer' ], 'active' => [ 'type' => 'boolean' ] ], 'required' => [ 'id', 'active' ] ] ];

        // ── FORMIDABLE FORMS ──────────────────────────────────────────────────
        $tools[] = [ 'name' => 'frm_get_forms',   'description' => 'List Formidable Forms. Requires Formidable Forms.', 'inputSchema' => [ 'type' => 'object', 'properties' => [] ] ];
        $tools[] = [ 'name' => 'frm_get_entries', 'description' => 'List entries for a Formidable Forms form. Requires Formidable Forms.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'form_id' => [ 'type' => 'integer' ], 'per_page' => [ 'type' => 'integer', 'description' => 'Default 20, max 100.' ] ], 'required' => [ 'form_id' ] ] ];

        // ── ULTIMATE MEMBER ───────────────────────────────────────────────────
        $tools[] = [ 'name' => 'um_get_forms',       'description' => 'List Ultimate Member registration/login/profile forms. Requires Ultimate Member.', 'inputSchema' => [ 'type' => 'object', 'properties' => [] ] ];
        $tools[] = [ 'name' => 'um_get_form_fields', 'description' => 'Get the custom fields on an Ultimate Member form. Requires Ultimate Member.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'form_id' => [ 'type' => 'integer' ] ], 'required' => [ 'form_id' ] ] ];

        // ── USER REGISTRATION ─────────────────────────────────────────────────
        $tools[] = [ 'name' => 'urm_get_forms', 'description' => 'List User Registration plugin forms. Requires User Registration.', 'inputSchema' => [ 'type' => 'object', 'properties' => [] ] ];

        // ── WORDFENCE ─────────────────────────────────────────────────────────
        $tools[] = [ 'name' => 'wordfence_get_scan_results',    'description' => 'List open Wordfence scan issues. Requires Wordfence.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'per_page' => [ 'type' => 'integer', 'description' => 'Default 20, max 100.' ] ] ] ];
        $tools[] = [ 'name' => 'wordfence_get_firewall_status', 'description' => 'Get Wordfence firewall (WAF) status and last scan time. Requires Wordfence.', 'inputSchema' => [ 'type' => 'object', 'properties' => [] ] ];

        // ── TWO-FACTOR AUTHENTICATION ─────────────────────────────────────────
        $tools[] = [ 'name' => 'wp_get_2fa_status', 'description' => 'Check which users have two-factor authentication enabled. Requires the Two Factor plugin.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'user_id' => [ 'type' => 'integer', 'description' => 'Check a single user. Omit to list all users.' ] ] ] ];
        $tools[] = [ 'name' => 'wp_reset_2fa', 'description' => 'Disable and reset two-factor authentication for a user (e.g. after a lost device), so they can log in with just their password and set 2FA up again. Requires the Two Factor plugin.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'user_id' => [ 'type' => 'integer' ] ], 'required' => [ 'user_id' ] ] ];

        // ── COOKIE CONSENT ────────────────────────────────────────────────────
        $tools[] = [ 'name' => 'cookieyes_get_status', 'description' => 'Get CookieYes cookie banner status and settings. Requires CookieYes.', 'inputSchema' => [ 'type' => 'object', 'properties' => [] ] ];
        $tools[] = [ 'name' => 'complianz_get_status', 'description' => 'Get Complianz cookie/privacy compliance status and region settings. Requires Complianz.', 'inputSchema' => [ 'type' => 'object', 'properties' => [] ] ];

        // ── AKISMET ───────────────────────────────────────────────────────────
        $tools[] = [ 'name' => 'akismet_get_stats', 'description' => 'Get Akismet spam-filtering statistics. Requires Akismet with a configured API key.', 'inputSchema' => [ 'type' => 'object', 'properties' => [] ] ];

        // ── JETPACK ───────────────────────────────────────────────────────────
        $tools[] = [ 'name' => 'jetpack_get_status', 'description' => 'Get Jetpack connection status and active modules. Requires Jetpack.', 'inputSchema' => [ 'type' => 'object', 'properties' => [] ] ];

        // ── SUCURI SECURITY ───────────────────────────────────────────────────
        $tools[] = [ 'name' => 'sucuri_get_scan_status',     'description' => 'Get the last Sucuri malware scan time and configured scan frequency. Requires Sucuri Security.', 'inputSchema' => [ 'type' => 'object', 'properties' => [] ] ];
        $tools[] = [ 'name' => 'sucuri_get_firewall_status', 'description' => 'Check whether the Sucuri Firewall (CloudProxy WAF) is connected via an API key. Requires Sucuri Security.', 'inputSchema' => [ 'type' => 'object', 'properties' => [] ] ];

        // ── BLOCK EDITING (single blocks inside a post) ──────────────────
        $block_markup_desc = 'Serialized block markup, e.g. <!-- wp:paragraph --><p>Hello</p><!-- /wp:paragraph -->. Scripts and unsafe attributes are removed.';
        $tools[] = [ 'name' => 'wp_get_post_blocks', 'description' => 'List the blocks of a post or page as a tree with a "path" for each block ("2" = third top-level block, "2.0" = its first inner block). Pass path to get one block\'s full markup. Use these paths with wp_insert_block, wp_update_block, wp_move_block, and wp_delete_block.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'post_id' => [ 'type' => 'integer' ], 'path' => [ 'type' => 'string', 'description' => 'Optional block path. Returns that block with its full serialized markup.' ] ], 'required' => [ 'post_id' ] ] ];
        $tools[] = [ 'name' => 'wp_insert_block', 'description' => 'Insert one or more blocks into a post at a given position, without rewriting the rest of the content.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'post_id' => [ 'type' => 'integer' ], 'block' => [ 'type' => 'string', 'description' => $block_markup_desc ], 'parent_path' => [ 'type' => 'string', 'description' => 'Path of the container block to insert into (for example a Group or Column). Omit for the top level.' ], 'index' => [ 'type' => 'integer', 'description' => 'Position within the parent, 0 = first. Omit to append at the end.' ] ], 'required' => [ 'post_id', 'block' ] ] ];
        $tools[] = [ 'name' => 'wp_update_block', 'description' => 'Replace a single block in a post with new block markup. Get the current markup first with wp_get_post_blocks and path.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'post_id' => [ 'type' => 'integer' ], 'path' => [ 'type' => 'string' ], 'block' => [ 'type' => 'string', 'description' => 'Exactly one block. ' . $block_markup_desc ] ], 'required' => [ 'post_id', 'path', 'block' ] ] ];
        $tools[] = [ 'name' => 'wp_move_block', 'description' => 'Move a block (with its inner blocks) to another position in the same post.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'post_id' => [ 'type' => 'integer' ], 'path' => [ 'type' => 'string', 'description' => 'Path of the block to move.' ], 'to_parent_path' => [ 'type' => 'string', 'description' => 'Path of the destination container, as it is before the move. Omit for the top level.' ], 'to_index' => [ 'type' => 'integer', 'description' => 'Final position within the destination, 0 = first. Omit to move to the end.' ] ], 'required' => [ 'post_id', 'path' ] ] ];
        $tools[] = [ 'name' => 'wp_delete_block', 'destructive' => true, 'description' => 'Remove a single block (and its inner blocks) from a post. The previous content is kept as a revision.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'post_id' => [ 'type' => 'integer' ], 'path' => [ 'type' => 'string' ] ], 'required' => [ 'post_id', 'path' ] ] ];

        // ── SITE EDITOR (block themes, read-only) ────────────────────────
        // Writing templates, template parts, or Global Styles is deliberately not offered: they change
        // site-wide HTML and CSS, the same reason is_blocked_post_type() keeps them out of the post tools.
        $template_type_prop = [ 'type' => 'string', 'enum' => [ 'wp_template', 'wp_template_part' ], 'description' => 'wp_template (page templates such as home, single, 404) or wp_template_part (header, footer, and other parts). Default wp_template.' ];
        $template_id_prop   = [ 'type' => 'string', 'description' => 'Template ID in the form "theme-slug//template-slug", as returned by wp_get_templates.' ];
        $tools[] = [ 'name' => 'wp_get_templates', 'description' => 'List the Site Editor templates or template parts of the active block theme, including which ones have been customized. Requires edit_theme_options.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'template_type' => $template_type_prop, 'area' => [ 'type' => 'string', 'description' => 'Template parts only: filter by area (header, footer, uncategorized).' ] ] ] ];
        $tools[] = [ 'name' => 'wp_get_template', 'description' => 'Get one Site Editor template or template part, including its block markup. Requires edit_theme_options.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'id' => $template_id_prop, 'template_type' => $template_type_prop ], 'required' => [ 'id' ] ] ];
        $tools[] = [ 'name' => 'wp_get_global_styles', 'description' => 'Get the site-wide Global Styles (colors, typography, spacing, and per-block styles) saved in the Site Editor for the active theme. Requires edit_theme_options.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'include_theme' => [ 'type' => 'boolean', 'description' => 'Also return the theme\'s own theme.json styles and settings (can be large). Default false.' ] ] ] ];

        // ── BULK CONTENT & CALENDAR ──────────────────────────────────────
        $bulk_post_item = [ 'type' => 'object', 'properties' => [ 'title' => [ 'type' => 'string' ], 'content' => [ 'type' => 'string' ], 'status' => [ 'type' => 'string', 'enum' => [ 'draft', 'publish', 'private', 'pending', 'future' ] ], 'post_type' => [ 'type' => 'string' ], 'excerpt' => [ 'type' => 'string' ], 'author' => [ 'type' => 'integer' ], 'date' => [ 'type' => 'string' ] ], 'required' => [ 'title' ] ];
        $tools[] = [ 'name' => 'wp_bulk_create_posts', 'description' => 'Create up to ' . self::BULK_CREATE_LIMIT . ' posts or pages in one call. Each item takes the same fields as wp_create_post and is checked separately; one failure does not stop the others.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'posts' => [ 'type' => 'array', 'items' => $bulk_post_item ] ], 'required' => [ 'posts' ] ] ];
        $tools[] = [ 'name' => 'wp_bulk_update_posts', 'description' => 'Update up to ' . self::BULK_UPDATE_LIMIT . ' posts or pages in one call. Each item takes the same fields as wp_update_post and is checked separately; one failure does not stop the others.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'posts' => [ 'type' => 'array', 'items' => [ 'type' => 'object', 'properties' => [ 'id' => [ 'type' => 'integer' ], 'title' => [ 'type' => 'string' ], 'content' => [ 'type' => 'string' ], 'status' => [ 'type' => 'string' ], 'excerpt' => [ 'type' => 'string' ] ], 'required' => [ 'id' ] ] ] ], 'required' => [ 'posts' ] ] ];
        $tools[] = [ 'name' => 'wp_get_content_calendar', 'description' => 'Show published, scheduled, draft, and pending content between two dates, grouped by day. Up to 366 days and 500 items per call.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'start_date' => [ 'type' => 'string', 'description' => 'YYYY-MM-DD. Default: today.' ], 'end_date' => [ 'type' => 'string', 'description' => 'YYYY-MM-DD. Default: 30 days after start_date.' ], 'post_type' => [ 'type' => 'string', 'description' => 'A post type, or "any". Default post.' ], 'statuses' => [ 'type' => 'array', 'items' => [ 'type' => 'string', 'enum' => [ 'publish', 'future', 'draft', 'pending', 'private' ] ], 'description' => 'Default: publish, future, draft, pending.' ] ] ] ];

        // ── WOOCOMMERCE: ORDERS, REVIEWS, SHIPPING, TAX ──────────────────
        $wc_address = [ 'type' => 'object', 'description' => 'Keys: first_name, last_name, company, address_1, address_2, city, state, postcode, country, email, phone.' ];
        $tools[] = [ 'name' => 'wc_create_order', 'description' => 'Create a WooCommerce order (for example a phone or manual order) with products, addresses, shipping, and coupons. No payment is taken. Requires WooCommerce.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'customer_id' => [ 'type' => 'integer', 'description' => 'Existing customer user ID. Omit for a guest order.' ], 'line_items' => [ 'type' => 'array', 'items' => [ 'type' => 'object', 'properties' => [ 'product_id' => [ 'type' => 'integer' ], 'variation_id' => [ 'type' => 'integer' ], 'quantity' => [ 'type' => 'integer' ] ], 'required' => [ 'product_id' ] ] ], 'billing' => $wc_address, 'shipping' => $wc_address, 'shipping_lines' => [ 'type' => 'array', 'items' => [ 'type' => 'object', 'properties' => [ 'method_title' => [ 'type' => 'string' ], 'method_id' => [ 'type' => 'string' ], 'total' => [ 'type' => 'string' ] ], 'required' => [ 'method_title' ] ] ], 'coupon_codes' => [ 'type' => 'array', 'items' => [ 'type' => 'string' ] ], 'payment_method' => [ 'type' => 'string', 'description' => 'Payment gateway ID from wc_get_payment_gateways.' ], 'status' => [ 'type' => 'string', 'enum' => [ 'pending', 'on-hold', 'processing', 'completed' ], 'description' => 'Default pending.' ], 'customer_note' => [ 'type' => 'string' ] ], 'required' => [ 'line_items' ] ] ];
        $tools[] = [ 'name' => 'wc_get_product_reviews', 'description' => 'List WooCommerce product reviews with rating and verified-owner status. Requires WooCommerce.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'product_id' => [ 'type' => 'integer' ], 'status' => [ 'type' => 'string', 'enum' => [ 'all', 'approved', 'hold', 'spam', 'trash' ], 'description' => 'Default all (approved and pending).' ], 'rating' => [ 'type' => 'integer', 'description' => 'Only reviews with this star rating (1-5).' ], 'per_page' => [ 'type' => 'integer' ] ] ] ];
        $tools[] = [ 'name' => 'wc_moderate_product_review', 'description' => 'Approve, unapprove, spam, or trash a WooCommerce product review. Requires WooCommerce.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'review_id' => [ 'type' => 'integer' ], 'action' => [ 'type' => 'string', 'enum' => [ 'approve', 'hold', 'spam', 'trash' ] ] ], 'required' => [ 'review_id', 'action' ] ] ];
        $tools[] = [ 'name' => 'wc_reply_to_product_review', 'description' => 'Post a public reply to a WooCommerce product review as the connected account. Requires WooCommerce.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'review_id' => [ 'type' => 'integer' ], 'content' => [ 'type' => 'string' ] ], 'required' => [ 'review_id', 'content' ] ] ];
        $wc_regions = [ 'type' => 'array', 'description' => 'Zone regions. type is country (code "US"), state (code "US:CA"), continent (code "EU"), or postcode (code "90210", "902*", or "90210...90299").', 'items' => [ 'type' => 'object', 'properties' => [ 'type' => [ 'type' => 'string', 'enum' => [ 'country', 'state', 'continent', 'postcode' ] ], 'code' => [ 'type' => 'string' ] ], 'required' => [ 'type', 'code' ] ] ];
        $wc_method_settings = [ 'type' => 'object', 'description' => 'Method settings by key, for example {"title":"Standard","cost":"5.00","tax_status":"taxable"} for flat_rate or {"min_amount":"50","requires":"min_amount"} for free_shipping. Unknown keys are rejected.' ];
        $tools[] = [ 'name' => 'wc_create_shipping_zone', 'description' => 'Create a WooCommerce shipping zone with its regions. Requires WooCommerce.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'name' => [ 'type' => 'string' ], 'regions' => $wc_regions, 'order' => [ 'type' => 'integer', 'description' => 'Sort order; lower zones are matched first.' ] ], 'required' => [ 'name' ] ] ];
        $tools[] = [ 'name' => 'wc_update_shipping_zone', 'description' => 'Rename or reorder a WooCommerce shipping zone, or replace its regions. Requires WooCommerce.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'zone_id' => [ 'type' => 'integer' ], 'name' => [ 'type' => 'string' ], 'regions' => $wc_regions, 'order' => [ 'type' => 'integer' ] ], 'required' => [ 'zone_id' ] ] ];
        $tools[] = [ 'name' => 'wc_delete_shipping_zone', 'destructive' => true, 'description' => 'Delete a WooCommerce shipping zone and its shipping methods. The "Rest of the World" zone cannot be deleted. Requires WooCommerce.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'zone_id' => [ 'type' => 'integer' ] ], 'required' => [ 'zone_id' ] ] ];
        $tools[] = [ 'name' => 'wc_add_shipping_method', 'description' => 'Add a shipping method (such as flat_rate, free_shipping, or local_pickup) to a WooCommerce shipping zone. Use zone_id 0 for "Rest of the World". Requires WooCommerce.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'zone_id' => [ 'type' => 'integer' ], 'method_id' => [ 'type' => 'string' ], 'settings' => $wc_method_settings, 'enabled' => [ 'type' => 'boolean', 'description' => 'Default true.' ] ], 'required' => [ 'zone_id', 'method_id' ] ] ];
        $tools[] = [ 'name' => 'wc_update_shipping_method', 'description' => 'Change the settings of a shipping method in a WooCommerce shipping zone, or enable or disable it. Requires WooCommerce.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'zone_id' => [ 'type' => 'integer' ], 'instance_id' => [ 'type' => 'integer', 'description' => 'The method instance ID from wc_get_shipping_zones.' ], 'settings' => $wc_method_settings, 'enabled' => [ 'type' => 'boolean' ] ], 'required' => [ 'zone_id', 'instance_id' ] ] ];
        $tools[] = [ 'name' => 'wc_delete_shipping_method', 'destructive' => true, 'description' => 'Remove a shipping method from a WooCommerce shipping zone. Requires WooCommerce.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'zone_id' => [ 'type' => 'integer' ], 'instance_id' => [ 'type' => 'integer' ] ], 'required' => [ 'zone_id', 'instance_id' ] ] ];
        $wc_tax_props = [ 'country' => [ 'type' => 'string', 'description' => 'Two-letter country code, or empty for all countries.' ], 'state' => [ 'type' => 'string', 'description' => 'State code, or empty for all states.' ], 'postcodes' => [ 'type' => 'array', 'items' => [ 'type' => 'string' ], 'description' => 'Postcodes; wildcards (902*) and ranges (90210...90299) are allowed. Replaces existing postcodes.' ], 'cities' => [ 'type' => 'array', 'items' => [ 'type' => 'string' ], 'description' => 'Replaces existing cities.' ], 'rate' => [ 'type' => 'string', 'description' => 'Percentage, e.g. "20.0000".' ], 'name' => [ 'type' => 'string' ], 'priority' => [ 'type' => 'integer' ], 'compound' => [ 'type' => 'boolean' ], 'shipping' => [ 'type' => 'boolean', 'description' => 'Also apply to shipping. Default true.' ], 'tax_class' => [ 'type' => 'string', 'description' => 'Tax class slug, empty for Standard.' ] ];
        $tools[] = [ 'name' => 'wc_create_tax_rate', 'description' => 'Create a WooCommerce tax rate. Requires WooCommerce.', 'inputSchema' => [ 'type' => 'object', 'properties' => $wc_tax_props, 'required' => [ 'rate', 'name' ] ] ];
        $tools[] = [ 'name' => 'wc_update_tax_rate', 'description' => 'Change an existing WooCommerce tax rate. Only the fields you pass are changed. Requires WooCommerce.', 'inputSchema' => [ 'type' => 'object', 'properties' => array_merge( [ 'id' => [ 'type' => 'integer' ] ], $wc_tax_props ), 'required' => [ 'id' ] ] ];
        $tools[] = [ 'name' => 'wc_delete_tax_rate', 'destructive' => true, 'description' => 'Delete a WooCommerce tax rate. Requires WooCommerce.', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'id' => [ 'type' => 'integer' ] ], 'required' => [ 'id' ] ] ];

        return apply_filters( 'bcs_mcp_tools', $tools );
    }

    /**
     * Strips out addon-gated tools whose required plugin isn't active, so a
     * connected AI client's tools/list only ever advertises what will actually
     * work on this site — matching each tool's own "Requires X" description
     * instead of letting the client discover the gap via a failed tool call.
     */
    private function filter_available_tools( $tools ) {
        $wc_active = class_exists( 'WooCommerce' );
        $availability = [
            'wc_get_subscriptions'    => function_exists( 'wcs_get_subscriptions' ),
            'wc_cancel_subscription'  => function_exists( 'wcs_get_subscription' ),
            'wc_get_bookings'         => post_type_exists( 'wc_booking' ),

            'wp_get_acf_fields'       => function_exists( 'get_fields' ),
            'wp_update_acf_field'     => function_exists( 'update_field' ),
            'wp_get_acf_field_groups' => function_exists( 'acf_get_field_groups' ),

            'elementor_list_templates'    => post_type_exists( 'elementor_library' ),
            'elementor_clone_page'        => post_type_exists( 'elementor_library' ),
            'elementor_get_page_outline'  => post_type_exists( 'elementor_library' ),
            'elementor_bulk_replace_text' => post_type_exists( 'elementor_library' ),
            'elementor_swap_image'        => post_type_exists( 'elementor_library' ),
            'elementor_import_template'   => post_type_exists( 'elementor_library' ),

            'gf_get_forms'  => class_exists( 'GFAPI' ),
            'gf_get_entries' => class_exists( 'GFAPI' ),

            'cf7_get_forms' => class_exists( 'WPCF7_ContactForm' ),
            'cf7_get_form'  => class_exists( 'WPCF7_ContactForm' ),

            'wpforms_get_forms'   => function_exists( 'wpforms' ),
            'wpforms_get_entries' => function_exists( 'wpforms' ),

            'ninjaforms_get_forms'   => function_exists( 'Ninja_Forms' ),
            'ninjaforms_get_entries' => function_exists( 'Ninja_Forms' ),

            'memberpress_get_memberships' => class_exists( 'MeprProduct' ),
            'memberpress_get_members'     => class_exists( 'MeprUser' ),
            'memberpress_get_member'      => class_exists( 'MeprUser' ),

            'learndash_get_courses'         => post_type_exists( 'sfwd-courses' ),
            'learndash_get_course_progress' => function_exists( 'learndash_course_progress' ),
            'learndash_enroll_user'         => function_exists( 'ld_update_course_access' ),

            'edd_get_products'    => class_exists( 'Easy_Digital_Downloads' ),
            'edd_get_orders'      => function_exists( 'edd_get_orders' ),
            'edd_get_order'       => function_exists( 'edd_get_order' ),
            'edd_get_customers'   => function_exists( 'edd_get_customers' ),
            'edd_get_store_stats' => class_exists( '\EDD\Stats' ) || function_exists( 'edd_get_total_earnings' ),
            'edd_refund_order'    => function_exists( 'edd_refund_order' ),

            'bricks_get_page_data' => defined( 'BRICKS_VERSION' ),
            'bricks_clone_page'    => defined( 'BRICKS_VERSION' ),

            'divi_get_page_data' => defined( 'ET_BUILDER_VERSION' ),
            'divi_clone_page'    => defined( 'ET_BUILDER_VERSION' ),

            'redirection_get_redirects'   => defined( 'REDIRECTION_VERSION' ),
            'redirection_create_redirect' => defined( 'REDIRECTION_VERSION' ),
            'redirection_delete_redirect' => defined( 'REDIRECTION_VERSION' ),
            'redirection_update_redirect' => defined( 'REDIRECTION_VERSION' ),

            'backup_list_backups' => class_exists( 'UpdraftPlus' ),
            'backup_run_backup'   => class_exists( 'UpdraftPlus' ),
            'backup_get_status'   => class_exists( 'UpdraftPlus' ),

            'fluentcrm_get_contacts'  => function_exists( 'FluentCrmApi' ),
            'fluentcrm_add_contact'   => function_exists( 'FluentCrmApi' ),
            'fluentcrm_get_campaigns' => function_exists( 'FluentCrmApi' ),

            'bp_get_members'       => class_exists( 'BuddyPress' ),
            'bp_get_member_profile' => class_exists( 'BuddyPress' ) && function_exists( 'bp_is_active' ) && bp_is_active( 'xprofile' ),
            'bp_get_activity'      => function_exists( 'bp_activity_get' ),
            'bp_post_activity'     => function_exists( 'bp_activity_add' ),
            'bp_get_groups'        => class_exists( 'BuddyPress' ) && function_exists( 'groups_get_groups' ),
            'bp_create_group'      => class_exists( 'BuddyPress' ) && function_exists( 'groups_create_group' ),
            'bp_get_group_members' => class_exists( 'BuddyPress' ) && function_exists( 'groups_get_group_members' ),
            'bp_get_friends'       => class_exists( 'BuddyPress' ) && function_exists( 'friends_get_friend_user_ids' ),

            'tec_get_events'      => class_exists( 'Tribe__Events__Main' ),
            'tec_get_event'       => class_exists( 'Tribe__Events__Main' ),
            'tec_create_event'    => class_exists( 'Tribe__Events__Main' ),
            'tec_update_event'    => class_exists( 'Tribe__Events__Main' ),
            'tec_delete_event'    => class_exists( 'Tribe__Events__Main' ),
            'tec_get_venues'      => class_exists( 'Tribe__Events__Main' ),
            'tec_create_venue'    => class_exists( 'Tribe__Events__Main' ),
            'tec_get_organizers'  => class_exists( 'Tribe__Events__Main' ),
            'tec_get_categories'  => class_exists( 'Tribe__Events__Main' ),

            'wpml_get_languages'    => defined( 'ICL_SITEPRESS_VERSION' ) || function_exists( 'pll_languages_list' ),
            'wpml_get_translations' => defined( 'ICL_SITEPRESS_VERSION' ) || function_exists( 'pll_get_post_translations' ),
            'wpml_translate_post'   => defined( 'ICL_SITEPRESS_VERSION' ) || function_exists( 'pll_save_post_translations' ),
            'wpml_get_post_language'  => defined( 'ICL_SITEPRESS_VERSION' ) || function_exists( 'pll_get_post_language' ),
            'wpml_set_post_language'  => defined( 'ICL_SITEPRESS_VERSION' ) || function_exists( 'pll_set_post_language' ),
            'wpml_get_term_translations' => defined( 'ICL_SITEPRESS_VERSION' ) || function_exists( 'pll_get_term_translations' ),

            'polylang_translate_string'           => function_exists( 'pll_translate_string' ),
            'polylang_get_translatable_post_types' => function_exists( 'pll_get_post_types' ),

            'translatepress_get_languages'        => defined( 'TRP_PLUGIN_VERSION' ),
            'translatepress_search_translations'  => defined( 'TRP_PLUGIN_VERSION' ),

            'bbp_get_forums'  => function_exists( 'bbp_get_forum_post_type' ),
            'bbp_get_topics'  => function_exists( 'bbp_get_topic_post_type' ),
            'bbp_get_replies' => function_exists( 'bbp_get_reply_post_type' ),
            'bbp_create_topic' => function_exists( 'bbp_insert_topic' ),
            'bbp_create_reply' => function_exists( 'bbp_insert_reply' ),
            'bbp_moderate_reply' => function_exists( 'bbp_get_reply_post_type' ),

            'rcp_get_members'             => function_exists( 'rcp_get_customer' ) || class_exists( 'RCP_Member' ),
            'rcp_get_membership_levels'   => function_exists( 'rcp_get_membership_levels' ),
            'rcp_get_member_subscription' => function_exists( 'rcp_get_customer_by_user_id' ) || class_exists( 'RCP_Member' ),

            'affwp_get_affiliates' => function_exists( 'affwp_get_affiliates' ),
            'affwp_get_referrals'  => function_exists( 'affwp_get_referrals' ),
            'affwp_get_creatives'  => function_exists( 'affwp_get_creatives' ),
            'affwp_set_affiliate_status' => function_exists( 'affwp_set_affiliate_status' ),

            'mc4wp_get_lists'       => function_exists( 'mc4wp' ),
            'mc4wp_get_subscribers' => function_exists( 'mc4wp' ),
            'mc4wp_add_subscriber'  => function_exists( 'mc4wp' ),

            'wp_get_acf_options_page'    => function_exists( 'get_fields' ) && function_exists( 'acf_get_setting' ),
            'wp_update_acf_options_page' => function_exists( 'update_field' ) && function_exists( 'acf_get_setting' ),
            'wp_get_acf_options_pages'   => function_exists( 'acf_get_options_pages' ),

            'wp_get_acf_field_group'      => function_exists( 'acf_get_field_group' ),
            'wp_create_acf_field_group'   => function_exists( 'acf_update_field_group' ),
            'wp_update_acf_field_group'   => function_exists( 'acf_update_field_group' ),
            'wp_delete_acf_field_group'   => function_exists( 'acf_delete_field_group' ),
            'wp_duplicate_acf_field_group' => function_exists( 'acf_duplicate_field_group' ),

            'wp_acf_repeater_add_row'    => function_exists( 'add_row' ),
            'wp_acf_repeater_delete_row' => function_exists( 'delete_row' ),

            'wp_get_acf_json_sync_status' => function_exists( 'acf_get_local_json_files' ),

            'elementor_get_global_widgets' => post_type_exists( 'elementor_library' ),

            'gf_create_entry' => class_exists( 'GFAPI' ),
            'gf_update_entry' => class_exists( 'GFAPI' ),
            'gf_delete_entry' => class_exists( 'GFAPI' ),

            'wcm_get_membership_plans' => function_exists( 'wc_memberships_get_membership_plans' ),
            'wcm_get_user_memberships' => function_exists( 'wc_memberships_get_user_memberships' ),
            'wcm_grant_membership'     => function_exists( 'wc_memberships_create_user_membership' ),

            'givewp_get_forms'     => class_exists( 'Give' ),
            'givewp_get_donations' => class_exists( 'Give' ),
            'givewp_get_donors'    => class_exists( 'Give_Donors_DB' ),
            'givewp_get_stats'     => class_exists( 'Give' ),
            'givewp_create_donation' => class_exists( 'Give_Payment' ),
            'givewp_refund_donation' => class_exists( 'Give_Payment' ),

            'wpsp_get_forms' => post_type_exists( 'simple-pay' ),

            'wc_get_customer_lifetime_value' => class_exists( 'WooCommerce' ),
            'wc_get_product_performance'     => class_exists( 'WooCommerce' ),

            'sitekit_get_analytics_report'       => defined( 'GOOGLESITEKIT_VERSION' ),
            'sitekit_get_search_console_queries' => defined( 'GOOGLESITEKIT_VERSION' ),

            'wpstatistics_get_summary'           => class_exists( 'WP_Statistics' ),
            'wpstatistics_get_top_pages'         => class_exists( 'WP_Statistics' ),
            'wpstatistics_get_online_users'      => class_exists( 'WP_Statistics' ),
            'wpstatistics_get_referrers'         => class_exists( 'WP_Statistics' ),
            'wpstatistics_get_visitor_breakdown' => class_exists( 'WP_Statistics' ),

            'sitekit_get_top_pages'      => defined( 'GOOGLESITEKIT_VERSION' ),
            'sitekit_get_adsense_report' => defined( 'GOOGLESITEKIT_VERSION' ),

            'blc_get_broken_links' => class_exists( 'Blc_Plugin' ),

            'duplicator_list_packages' => defined( 'DUPLICATOR_VERSION' ) || defined( 'DUPLICATOR_PRO_VERSION' ),
            'ai1wm_list_backups'       => defined( 'AI1WM_PLUGIN_NAME' ),

            'wpmailsmtp_get_status' => defined( 'WPMS_PLUGIN_VER' ),

            'wpai_get_imports'  => class_exists( 'PMXI_Plugin' ),
            'wpaex_get_exports' => class_exists( 'PMXE_Plugin' ),

            'cptui_get_post_types'   => function_exists( 'cptui_get_post_type_settings' ),
            'cptui_get_taxonomies'   => function_exists( 'cptui_get_taxonomy_settings' ),
            'cptui_create_post_type' => function_exists( 'cptui_get_post_type_settings' ),
            'cptui_delete_post_type' => function_exists( 'cptui_get_post_type_settings' ),
            'cptui_create_taxonomy'  => function_exists( 'cptui_get_taxonomy_settings' ),
            'cptui_delete_taxonomy'  => function_exists( 'cptui_get_taxonomy_settings' ),

            'code_snippets_get_snippets' => defined( 'CODE_SNIPPETS_FILE' ),
            'code_snippets_set_active'   => defined( 'CODE_SNIPPETS_FILE' ),

            'frm_get_forms'   => class_exists( 'FrmForm' ),
            'frm_get_entries' => class_exists( 'FrmEntry' ),

            'um_get_forms'       => function_exists( 'UM' ),
            'um_get_form_fields' => function_exists( 'UM' ),

            'urm_get_forms' => function_exists( 'UR' ),

            'wordfence_get_scan_results'    => class_exists( 'wfConfig' ),
            'wordfence_get_firewall_status' => class_exists( 'wfConfig' ),

            'wp_get_2fa_status' => class_exists( 'Two_Factor_Core' ),
            'wp_reset_2fa'      => class_exists( 'Two_Factor_Core' ),

            'cookieyes_get_status' => class_exists( 'Cookie_Law_Info' ),
            'complianz_get_status' => defined( 'cmplz_plugin_version' ),

            'akismet_get_stats' => class_exists( 'Akismet' ),

            'jetpack_get_status' => class_exists( 'Jetpack' ),

            'sucuri_get_scan_status'     => defined( 'SUCURISCAN' ),
            'sucuri_get_firewall_status' => defined( 'SUCURISCAN' ),

            'monsterinsights_get_status'   => defined( 'MONSTERINSIGHTS_VERSION' ),
            'monsterinsights_get_settings' => defined( 'MONSTERINSIGHTS_VERSION' ),
        ];

        foreach ( [
            'wc_get_products', 'wc_create_product', 'wc_update_product', 'wc_delete_product', 'wc_get_orders',
            'wc_update_order_status', 'wc_refund_order', 'wc_get_customers', 'wc_get_coupons', 'wc_create_coupon',
            'wc_get_inventory', 'wc_update_stock', 'wc_get_product_categories', 'wc_get_store_stats',
            'wc_get_shipping_zones', 'wc_get_payment_gateways', 'wc_get_tax_rates', 'wc_get_order',
            'wc_get_order_notes', 'wc_add_order_note', 'wc_get_coupon', 'wc_update_coupon', 'wc_delete_coupon',
            'wc_get_product_variations', 'wc_get_variation', 'wc_create_variation', 'wc_update_variation',
            'wc_delete_variation', 'wc_batch_update_variations', 'wc_get_product_attributes',
            'wc_create_product_attribute', 'wc_get_attribute_terms', 'wc_set_product_attributes',
            'wc_delete_product_attribute', 'wc_get_sales_report', 'wc_get_top_sellers',
            'wc_get_low_stock_products', 'wc_refund_order_items', 'wc_create_order', 'wc_get_product_reviews',
            'wc_moderate_product_review', 'wc_reply_to_product_review', 'wc_create_shipping_zone', 'wc_update_shipping_zone',
            'wc_delete_shipping_zone', 'wc_add_shipping_method', 'wc_update_shipping_method', 'wc_delete_shipping_method',
            'wc_create_tax_rate', 'wc_update_tax_rate', 'wc_delete_tax_rate',
        ] as $wc_tool_name ) {
            $availability[ $wc_tool_name ] = $wc_active;
        }

        // Templates and template parts exist only for block themes; Global Styles also work for classic themes with a theme.json.
        $block_theme = function_exists( 'wp_is_block_theme' ) && wp_is_block_theme();
        $availability['wp_get_templates']     = $block_theme;
        $availability['wp_get_template']      = $block_theme;
        $availability['wp_get_global_styles'] = $block_theme || ( function_exists( 'wp_theme_has_theme_json' ) && wp_theme_has_theme_json() );

        return array_values( array_filter( $tools, function ( $tool ) use ( $availability ) {
            return ! array_key_exists( $tool['name'], $availability ) || $availability[ $tool['name'] ];
        } ) );
    }

    /* ── Tool Execution ────────────────────────────────────────────────── */

    /** @var array<string,bool>|null Lazily built name => true map of tools flagged 'destructive' in get_tools(). */
    private static $destructive_tools_cache = null;

    /** @var array<string,string[]>|null Lazily built name => required argument names, from each tool's inputSchema. */
    private static $required_args_cache = null;

    /**
     * Rejects a call whose arguments are not an object or lack an argument the
     * tool's inputSchema marks as required, before any tool code runs.
     */
    private function assert_required_args( $name, $args ) {
        if ( ! is_array( $args ) ) {
            throw new \Exception( 'Tool arguments must be a JSON object.' );
        }
        if ( null === self::$required_args_cache ) {
            self::$required_args_cache = [];
            foreach ( $this->get_tools() as $tool ) {
                self::$required_args_cache[ $tool['name'] ] = (array) ( $tool['inputSchema']['required'] ?? [] );
            }
        }
        foreach ( self::$required_args_cache[ $name ] ?? [] as $key ) {
            if ( ! array_key_exists( $key, $args ) || null === $args[ $key ] ) {
                throw new \Exception( esc_html( "Missing required argument: {$key}." ) );
            }
        }
    }

    private function is_destructive_tool( $name ) {
        if ( self::$destructive_tools_cache === null ) {
            self::$destructive_tools_cache = [];
            foreach ( $this->get_tools() as $tool ) {
                if ( ! empty( $tool['destructive'] ) ) {
                    self::$destructive_tools_cache[ $tool['name'] ] = true;
                }
            }
        }
        return isset( self::$destructive_tools_cache[ $name ] );
    }

    /**
     * When enabled in Settings, a destructive tool's first call (without
     * "confirm": true) returns a preview instead of executing, so the
     * connecting AI client must explicitly re-call with confirmation before
     * anything is actually deleted.
     */
    private function tool_confirmation_response( $name, $args ) {
        if ( ! empty( $args['confirm'] ) ) {
            return null;
        }
        if ( ! $this->is_destructive_tool( $name ) ) {
            return null;
        }
        $settings = get_option( 'bcs_mcp_settings', [] );
        if ( empty( $settings['require_confirmation_for_destructive'] ) ) {
            return null;
        }
        return [
            'requires_confirmation' => true,
            'tool'                  => $name,
            'arguments'             => $args,
            /* translators: %s: tool name, e.g. wp_delete_post */
            'message'               => sprintf( __( 'This action ("%s") is destructive and was not performed. Re-run this exact tool call with an additional "confirm": true argument to proceed.', 'bcs-mcp-manager' ), $name ),
        ];
    }

    private function execute_tool( $name, $args ) {
        // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exceptions are internal, never rendered as HTML
        $this->assert_required_args( $name, $args );
        $confirmation = $this->tool_confirmation_response( $name, $args );
        if ( null !== $confirmation ) {
            return $confirmation;
        }
        switch ( $name ) {

            case 'bcs_undo_operation':
                return Undo_Store::restore( $args['undo_token'] ?? '', $this->resolved_client_id );

            // ==================== POSTS ====================
            case 'wp_get_posts':
                if ( ! current_user_can( 'edit_posts' ) ) throw new \Exception( 'Permission denied.' );
                $q = [
                    'post_type'      => $this->listable_post_type( $args['post_type'] ?? 'post' ),
                    'post_status'    => sanitize_key( $args['status'] ?? 'publish' ),
                    'numberposts'    => min( intval( $args['per_page'] ?? 10 ), 100 ),
                    'suppress_filters' => false,
                ];
                if ( ! empty( $args['search'] ) )      $q['s']         = sanitize_text_field( $args['search'] );
                if ( ! empty( $args['author'] ) )       $q['author']    = intval( $args['author'] );
                if ( ! empty( $args['category_id'] ) )  $q['cat']       = intval( $args['category_id'] );
                // Non-public statuses of other authors need edit_others_posts, as in wp-admin.
                if ( 'publish' !== $q['post_status'] ) {
                    $gp_type_obj = 'any' === $q['post_type'] ? get_post_type_object( 'post' ) : get_post_type_object( $q['post_type'] );
                    if ( ! $gp_type_obj || ! current_user_can( $gp_type_obj->cap->edit_others_posts ) ) $q['author'] = get_current_user_id();
                }
                $posts = get_posts( $q );
                $posts = array_filter( $posts, function( $p ) { return $this->can_see_post( $p ); } );
                return array_values( array_map( function( $p ) {
                    return [ 'id' => $p->ID, 'title' => $p->post_title, 'status' => $p->post_status, 'type' => $p->post_type, 'date' => $p->post_date, 'url' => get_permalink( $p ) ];
                }, $posts ) );

            case 'wp_get_post':
                $post = $this->get_readable_post( $args['id'] );
                return [ 'id' => $post->ID, 'title' => $post->post_title, 'content' => $post->post_content, 'excerpt' => $post->post_excerpt, 'status' => $post->post_status, 'type' => $post->post_type, 'date' => $post->post_date, 'author' => $post->post_author, 'url' => get_permalink( $post ) ];

            case 'wp_create_post':
                $id = $this->create_post_from_args( $args );
                return [ 'id' => $id, 'url' => get_permalink( $id ), 'message' => 'Post created.' ];

            case 'wp_update_post':
                $id = $this->update_post_from_args( $args );
                return [ 'id' => $id, 'message' => 'Post updated.' ];

            case 'wp_bulk_create_posts':
                $bc_items = $args['posts'] ?? null;
                if ( ! is_array( $bc_items ) || ! $bc_items ) throw new \Exception( 'posts must be a non-empty list.' );
                if ( count( $bc_items ) > self::BULK_CREATE_LIMIT ) throw new \Exception( 'At most ' . self::BULK_CREATE_LIMIT . ' posts can be created per call.' );
                $bc_results = [];
                foreach ( array_values( $bc_items ) as $bc_i => $bc_item ) {
                    try {
                        if ( ! is_array( $bc_item ) || ! isset( $bc_item['title'] ) ) throw new \Exception( 'title is required.' );
                        $bc_id = $this->create_post_from_args( $bc_item );
                        $bc_results[] = [ 'index' => $bc_i, 'ok' => true, 'id' => $bc_id, 'url' => get_permalink( $bc_id ) ];
                    } catch ( \Exception $bc_e ) {
                        $bc_results[] = [ 'index' => $bc_i, 'ok' => false, 'error' => $bc_e->getMessage() ];
                    }
                }
                $bc_ok = count( array_filter( wp_list_pluck( $bc_results, 'ok' ) ) );
                return [ 'created' => $bc_ok, 'failed' => count( $bc_results ) - $bc_ok, 'results' => $bc_results ];

            case 'wp_bulk_update_posts':
                $bu_items = $args['posts'] ?? null;
                if ( ! is_array( $bu_items ) || ! $bu_items ) throw new \Exception( 'posts must be a non-empty list.' );
                if ( count( $bu_items ) > self::BULK_UPDATE_LIMIT ) throw new \Exception( 'At most ' . self::BULK_UPDATE_LIMIT . ' posts can be updated per call.' );
                $bu_results = [];
                foreach ( array_values( $bu_items ) as $bu_i => $bu_item ) {
                    try {
                        if ( ! is_array( $bu_item ) || empty( $bu_item['id'] ) ) throw new \Exception( 'id is required.' );
                        $bu_results[] = [ 'index' => $bu_i, 'ok' => true, 'id' => $this->update_post_from_args( $bu_item ) ];
                    } catch ( \Exception $bu_e ) {
                        $bu_results[] = [ 'index' => $bu_i, 'ok' => false, 'id' => intval( $bu_item['id'] ?? 0 ), 'error' => $bu_e->getMessage() ];
                    }
                }
                $bu_ok = count( array_filter( wp_list_pluck( $bu_results, 'ok' ) ) );
                return [ 'updated' => $bu_ok, 'failed' => count( $bu_results ) - $bu_ok, 'results' => $bu_results ];

            case 'wp_get_content_calendar':
                if ( ! current_user_can( 'edit_posts' ) ) throw new \Exception( 'Permission denied.' );
                $cal_tz    = wp_timezone();
                $cal_start = $this->parse_calendar_date( $args['start_date'] ?? '', new \DateTimeImmutable( 'today', $cal_tz ) );
                $cal_end   = $this->parse_calendar_date( $args['end_date'] ?? '', $cal_start->modify( '+30 days' ) );
                if ( $cal_end < $cal_start ) throw new \Exception( 'end_date must not be before start_date.' );
                if ( $cal_start->diff( $cal_end )->days > 366 ) throw new \Exception( 'The date range can be at most 366 days.' );
                $cal_type = sanitize_key( $args['post_type'] ?? 'post' );
                if ( 'any' !== $cal_type && ! post_type_exists( $cal_type ) ) throw new \Exception( 'Unknown post type.' );
                $cal_allowed  = [ 'publish', 'future', 'draft', 'pending', 'private' ];
                $cal_statuses = isset( $args['statuses'] ) && is_array( $args['statuses'] ) ? array_values( array_intersect( array_map( 'sanitize_key', $args['statuses'] ), $cal_allowed ) ) : [ 'publish', 'future', 'draft', 'pending' ];
                if ( ! $cal_statuses ) throw new \Exception( 'Use one or more of: ' . implode( ', ', $cal_allowed ) . '.' );
                $cal_posts = get_posts( [
                    'post_type'        => $cal_type,
                    'post_status'      => $cal_statuses,
                    'numberposts'      => 500,
                    'orderby'          => 'date',
                    'order'            => 'ASC',
                    'date_query'       => [ [ 'after' => $cal_start->format( 'Y-m-d 00:00:00' ), 'before' => $cal_end->format( 'Y-m-d 23:59:59' ), 'inclusive' => true ] ],
                    'suppress_filters' => false,
                ] );
                $cal_days  = [];
                $cal_count = 0;
                foreach ( $cal_posts as $cal_p ) {
                    // Published items need read access; anything else (drafts, scheduled, private) needs edit access, as in wp-admin.
                    if ( ! $this->can_see_post( $cal_p ) ) continue;
                    $cal_day = mysql2date( 'Y-m-d', $cal_p->post_date );
                    $cal_days[ $cal_day ][] = [
                        'id'          => $cal_p->ID,
                        'title'       => get_the_title( $cal_p ),
                        'type'        => $cal_p->post_type,
                        'status'      => $cal_p->post_status,
                        'time'        => mysql2date( 'H:i', $cal_p->post_date ),
                        'author'      => get_the_author_meta( 'display_name', $cal_p->post_author ),
                        // Drafts without a chosen date carry their last-saved date and will publish "immediately".
                        'date_is_set' => '0000-00-00 00:00:00' !== $cal_p->post_date_gmt,
                    ];
                    $cal_count++;
                }
                return [ 'start_date' => $cal_start->format( 'Y-m-d' ), 'end_date' => $cal_end->format( 'Y-m-d' ), 'timezone' => wp_timezone_string(), 'total' => $cal_count, 'truncated' => count( $cal_posts ) >= 500, 'days' => (object) $cal_days ];

            case 'wp_delete_post':
                $id = intval( $args['id'] );
                if ( ! get_post( $id ) ) throw new \Exception( 'Post not found.' );
                if ( ! current_user_can( 'delete_post', $id ) ) throw new \Exception( 'Permission denied.' );
                $force  = ! empty( $args['force'] );
                $result = wp_delete_post( $id, $force );
                if ( ! $result ) throw new \Exception( 'Failed to delete post.' );
                return [ 'message' => $force ? 'Post permanently deleted.' : 'Post moved to trash.' ];

            case 'wp_count_posts':
                if ( ! current_user_can( 'edit_posts' ) ) throw new \Exception( 'Permission denied.' );
                $type = sanitize_text_field( $args['post_type'] ?? 'post' );
                return (array) wp_count_posts( $type );

            case 'wp_get_post_types':
                if ( ! current_user_can( 'edit_posts' ) ) throw new \Exception( 'Permission denied.' );
                $types = get_post_types( [ 'public' => true ], 'objects' );
                return array_map( function( $t ) { return [ 'name' => $t->name, 'label' => $t->label, 'hierarchical' => $t->hierarchical ]; }, $types );

            case 'wp_duplicate_post':
                $id = intval( $args['id'] );
                $post = get_post( $id );
                if ( ! $post ) throw new \Exception( 'Post not found.' );
                if ( $this->is_blocked_post_type( $post->post_type ) ) throw new \Exception( "Duplicating posts of type '{$post->post_type}' is not allowed." );
                if ( ! current_user_can( 'edit_post', $id ) ) throw new \Exception( 'Permission denied.' );
                $new_post = [
                    'post_title'   => $post->post_title . ' (Copy)',
                    'post_content' => $post->post_content,
                    'post_excerpt' => $post->post_excerpt,
                    'post_type'    => $post->post_type,
                    'post_status'  => 'draft',
                    'post_author'  => get_current_user_id(),
                ];
                // WordPress unslashes post and meta data on save; slash copies so backslashes survive.
                $new_id = wp_insert_post( wp_slash( $new_post ), true );
                if ( is_wp_error( $new_id ) ) throw new \Exception( esc_html( $new_id->get_error_message() ) );
                // Copy post meta.
                $meta = get_post_meta( $id );
                foreach ( $meta as $key => $values ) {
                    if ( strpos( $key, '_' ) === 0 ) continue;
                    foreach ( $values as $value ) { add_post_meta( $new_id, $key, wp_slash( maybe_unserialize( $value ) ) ); }
                }
                return [ 'id' => $new_id, 'message' => 'Post duplicated as draft.' ];

            case 'wp_schedule_post':
                $id = intval( $args['id'] );
                $sp_post = get_post( $id );
                if ( ! $sp_post ) throw new \Exception( 'Post not found.' );
                if ( $this->is_blocked_post_type( $sp_post->post_type ) ) throw new \Exception( "Scheduling posts of type '{$sp_post->post_type}' is not allowed." );
                if ( ! current_user_can( 'edit_post', $id ) ) throw new \Exception( 'Permission denied.' );
                $this->assert_can_set_post_status( $sp_post->post_type, 'future', $sp_post->post_status );
                $date = sanitize_text_field( $args['date'] ?? '' );
                if ( empty( $date ) ) throw new \Exception( 'date is required (ISO 8601).' );
                $result = wp_update_post( [ 'ID' => $id, 'post_status' => 'future', 'post_date' => get_date_from_gmt( $date ) ], true );
                if ( is_wp_error( $result ) ) throw new \Exception( esc_html( $result->get_error_message() ) );
                return [ 'id' => $id, 'scheduled_for' => $date, 'message' => 'Post scheduled.' ];

            // ==================== PAGES ====================
            case 'wp_get_pages':
                if ( ! current_user_can( 'edit_pages' ) ) throw new \Exception( 'Permission denied.' );
                $q = [ 'post_type' => 'page', 'post_status' => 'any', 'numberposts' => min( intval( $args['per_page'] ?? 20 ), 100 ) ];
                if ( ! empty( $args['search'] ) ) $q['s']           = sanitize_text_field( $args['search'] );
                if ( ! empty( $args['parent'] ) ) $q['post_parent'] = intval( $args['parent'] );
                $pages = array_filter( get_posts( $q ), function( $p ) { return $this->can_see_post( $p ); } );
                return array_values( array_map( function( $p ) { return [ 'id' => $p->ID, 'title' => $p->post_title, 'status' => $p->post_status, 'parent' => $p->post_parent, 'url' => get_permalink( $p ) ]; }, $pages ) );

            case 'wp_get_page':
                $page = get_post( intval( $args['id'] ) );
                if ( ! $page || $page->post_type !== 'page' ) throw new \Exception( 'Page not found.' );
                if ( ! $this->can_read_post_content( $page ) ) throw new \Exception( 'Permission denied.' );
                return [ 'id' => $page->ID, 'title' => $page->post_title, 'content' => $page->post_content, 'status' => $page->post_status, 'parent' => $page->post_parent, 'url' => get_permalink( $page ) ];

            case 'wp_create_page':
                if ( ! current_user_can( 'publish_pages' ) ) throw new \Exception( 'Permission denied.' );
                $cpg_status = sanitize_key( $args['status'] ?? 'draft' );
                $this->assert_can_set_post_status( 'page', $cpg_status );
                $data = [ 'post_title' => sanitize_text_field( $args['title'] ), 'post_type' => 'page', 'post_status' => $cpg_status ];
                if ( isset( $args['content'] ) ) $data['post_content'] = wp_kses_post( $args['content'] );
                if ( isset( $args['parent'] ) )  $data['post_parent']  = intval( $args['parent'] );
                $id = wp_insert_post( wp_slash( $data ), true );
                if ( is_wp_error( $id ) ) throw new \Exception( esc_html( $id->get_error_message() ) );
                return [ 'id' => $id, 'url' => get_permalink( $id ), 'message' => 'Page created.' ];

            case 'wp_update_page':
                $id = intval( $args['id'] );
                $page = get_post( $id );
                if ( ! $page || $page->post_type !== 'page' ) throw new \Exception( 'Page not found.' );
                if ( ! current_user_can( 'edit_post', $id ) ) throw new \Exception( 'Permission denied.' );
                $data = [ 'ID' => $id ];
                if ( isset( $args['title'] ) )   $data['post_title']   = sanitize_text_field( $args['title'] );
                if ( isset( $args['content'] ) ) $data['post_content'] = wp_kses_post( $args['content'] );
                if ( isset( $args['status'] ) ) {
                    $data['post_status'] = sanitize_key( $args['status'] );
                    $this->assert_can_set_post_status( 'page', $data['post_status'], $page->post_status );
                }
                $result = wp_update_post( wp_slash( $data ), true );
                if ( is_wp_error( $result ) ) throw new \Exception( esc_html( $result->get_error_message() ) );
                return [ 'id' => $id, 'message' => 'Page updated.' ];

            case 'wp_delete_page':
                $id = intval( $args['id'] );
                $page = get_post( $id );
                if ( ! $page || $page->post_type !== 'page' ) throw new \Exception( 'Page not found.' );
                if ( ! current_user_can( 'delete_post', $id ) ) throw new \Exception( 'Permission denied.' );
                $result = wp_delete_post( $id, ! empty( $args['force'] ) );
                if ( ! $result ) throw new \Exception( 'Failed to delete page.' );
                return [ 'message' => 'Page deleted.' ];

            // ==================== MEDIA ====================
            case 'wp_get_media':
                if ( ! current_user_can( 'upload_files' ) ) throw new \Exception( 'Permission denied.' );
                $q = [ 'post_type' => 'attachment', 'numberposts' => min( intval( $args['per_page'] ?? 10 ), 100 ), 'post_status' => 'inherit' ];
                if ( ! empty( $args['mime_type'] ) ) $q['post_mime_type'] = sanitize_text_field( $args['mime_type'] );
                $media = get_posts( $q );
                return array_map( function( $m ) { return [ 'id' => $m->ID, 'title' => $m->post_title, 'url' => wp_get_attachment_url( $m->ID ), 'mime_type' => $m->post_mime_type, 'alt' => get_post_meta( $m->ID, '_wp_attachment_image_alt', true ) ]; }, $media );

            case 'wp_get_media_item':
                $media = get_post( intval( $args['id'] ) );
                if ( ! $media || $media->post_type !== 'attachment' ) throw new \Exception( 'Media not found.' );
                if ( ! current_user_can( 'read_post', $media->ID ) ) throw new \Exception( 'Permission denied.' );
                return [ 'id' => $media->ID, 'title' => $media->post_title, 'url' => wp_get_attachment_url( $media->ID ), 'mime_type' => $media->post_mime_type, 'alt' => get_post_meta( $media->ID, '_wp_attachment_image_alt', true ), 'caption' => $media->post_excerpt, 'description' => $media->post_content ];

            case 'wp_upload_media_from_url':
                if ( ! current_user_can( 'upload_files' ) ) throw new \Exception( 'Permission denied.' );
                $url = esc_url_raw( trim( $args['url'] ?? '' ) );
                if ( empty( $url ) ) throw new \Exception( 'url is required.' );
                $id = $this->sideload_image_from_url( $url, $args['filename'] ?? '', $args['title'] ?? '', $args['caption'] ?? '', $args['alt_text'] ?? '' );
                return [ 'id' => $id, 'url' => wp_get_attachment_url( $id ), 'message' => 'Image uploaded.' ];

            case 'wp_upload_media':
                if ( ! current_user_can( 'upload_files' ) ) throw new \Exception( 'Permission denied.' );
                $filename = sanitize_file_name( $args['filename'] ?? '' );
                $b64      = (string) ( $args['content_base64'] ?? '' );
                if ( empty( $filename ) || empty( $b64 ) ) throw new \Exception( 'filename and content_base64 required.' );
                if ( strpos( $b64, 'base64,' ) !== false ) { $b64 = substr( $b64, strpos( $b64, 'base64,' ) + 7 ); }
                $bytes = base64_decode( $b64, true );
                if ( $bytes === false ) throw new \Exception( 'content_base64 is not valid base64.' );
                $id = $this->sideload_image_from_bytes( $bytes, $filename, $args['title'] ?? '', $args['caption'] ?? '', $args['alt_text'] ?? '' );
                return [ 'id' => $id, 'url' => wp_get_attachment_url( $id ), 'message' => 'Image uploaded.' ];

            case 'wp_set_featured_image':
                $post_id = intval( $args['post_id'] ?? 0 );
                if ( ! get_post( $post_id ) ) throw new \Exception( 'Post not found.' );
                if ( ! current_user_can( 'edit_post', $post_id ) ) throw new \Exception( 'Permission denied.' );
                if ( ! empty( $args['image_url'] ) ) {
                    if ( ! current_user_can( 'upload_files' ) ) throw new \Exception( 'Permission denied.' );
                    $media_id = $this->sideload_image_from_url( esc_url_raw( $args['image_url'] ), '', '', '', $args['alt_text'] ?? '' );
                } else {
                    $media_id = isset( $args['media_id'] ) ? intval( $args['media_id'] ) : -1;
                    if ( $media_id < 0 ) throw new \Exception( 'Provide media_id or image_url.' );
                }
                $this->apply_featured_media( $post_id, $media_id );
                return [ 'post_id' => $post_id, 'media_id' => $media_id, 'url' => $media_id > 0 ? wp_get_attachment_url( $media_id ) : null, 'message' => $media_id > 0 ? 'Featured image set.' : 'Featured image removed.' ];

            case 'wp_update_media':
                $mid   = intval( $args['id'] ?? 0 );
                $media = $mid > 0 ? get_post( $mid ) : null;
                if ( ! $media || $media->post_type !== 'attachment' ) throw new \Exception( 'Media not found.' );
                if ( ! current_user_can( 'edit_post', $mid ) ) throw new \Exception( 'Permission denied.' );
                $update = [ 'ID' => $mid ];
                if ( isset( $args['title'] ) )       $update['post_title']   = sanitize_text_field( $args['title'] );
                if ( isset( $args['caption'] ) )     $update['post_excerpt'] = sanitize_text_field( $args['caption'] );
                if ( isset( $args['description'] ) ) $update['post_content'] = wp_kses_post( $args['description'] );
                if ( count( $update ) > 1 ) { $r = wp_update_post( wp_slash( $update ), true ); if ( is_wp_error( $r ) ) throw new \Exception( esc_html( $r->get_error_message() ) ); }
                if ( isset( $args['alt_text'] ) ) update_post_meta( $mid, '_wp_attachment_image_alt', wp_slash( sanitize_text_field( $args['alt_text'] ) ) );
                return [ 'id' => $mid, 'message' => 'Media updated.' ];

            case 'wp_delete_media':
                $mid   = intval( $args['id'] );
                $media = $mid > 0 ? get_post( $mid ) : null;
                if ( ! $media || $media->post_type !== 'attachment' ) throw new \Exception( 'Media not found.' );
                if ( ! current_user_can( 'delete_post', $mid ) ) throw new \Exception( 'Permission denied.' );
                $result = wp_delete_attachment( $mid, ! empty( $args['force'] ) );
                if ( ! $result ) throw new \Exception( 'Failed to delete media.' );
                return [ 'message' => 'Media deleted.' ];

            case 'wp_count_media':
                if ( ! current_user_can( 'upload_files' ) ) throw new \Exception( 'Permission denied.' );
                return (array) wp_count_attachments();

            // ==================== TAXONOMIES & TERMS ====================
            case 'wp_get_categories':
                if ( ! current_user_can( 'read' ) ) throw new \Exception( 'Permission denied.' );
                $cats = get_categories( [ 'number' => min( intval( $args['per_page'] ?? 100 ), 100 ), 'hide_empty' => false ] );
                return array_map( function( $c ) { return [ 'id' => $c->term_id, 'name' => $c->name, 'slug' => $c->slug, 'count' => $c->count, 'parent' => $c->parent ]; }, $cats );

            case 'wp_get_tags':
                if ( ! current_user_can( 'read' ) ) throw new \Exception( 'Permission denied.' );
                $tags = get_tags( [ 'number' => min( intval( $args['per_page'] ?? 100 ), 100 ), 'hide_empty' => false ] );
                return array_map( function( $t ) { return [ 'id' => $t->term_id, 'name' => $t->name, 'slug' => $t->slug, 'count' => $t->count ]; }, $tags ?: [] );

            case 'wp_get_taxonomies':
                if ( ! current_user_can( 'read' ) ) throw new \Exception( 'Permission denied.' );
                $taxes = get_taxonomies( [], 'objects' );
                return array_map( function( $t ) { return [ 'name' => $t->name, 'label' => $t->label, 'hierarchical' => $t->hierarchical, 'public' => $t->public ]; }, $taxes );

            case 'wp_create_term':
                $taxonomy = sanitize_text_field( $args['taxonomy'] );
                if ( ! taxonomy_exists( $taxonomy ) ) throw new \Exception( 'Unknown taxonomy: ' . esc_html( $taxonomy ) );
                $tax_obj        = get_taxonomy( $taxonomy );
                $edit_terms_cap = $tax_obj && ! empty( $tax_obj->cap->edit_terms ) ? $tax_obj->cap->edit_terms : 'manage_categories';
                if ( ! current_user_can( $edit_terms_cap ) ) throw new \Exception( 'Permission denied.' );
                $term_args = [];
                if ( ! empty( $args['description'] ) ) $term_args['description'] = sanitize_text_field( $args['description'] );
                if ( ! empty( $args['slug'] ) )        $term_args['slug']        = sanitize_title( $args['slug'] );
                if ( ! empty( $args['parent'] ) && $tax_obj && $tax_obj->hierarchical ) $term_args['parent'] = intval( $args['parent'] );
                $result = wp_insert_term( sanitize_text_field( $args['name'] ), $taxonomy, $term_args );
                if ( is_wp_error( $result ) ) throw new \Exception( esc_html( $result->get_error_message() ) );
                return [ 'id' => $result['term_id'], 'taxonomy' => $taxonomy, 'message' => 'Term created.' ];

            case 'wp_update_term':
                $taxonomy = sanitize_text_field( $args['taxonomy'] );
                if ( ! taxonomy_exists( $taxonomy ) ) throw new \Exception( 'Unknown taxonomy: ' . esc_html( $taxonomy ) );
                $term_id = intval( $args['id'] );
                if ( ! get_term( $term_id, $taxonomy ) ) throw new \Exception( 'Term not found.' );
                if ( ! current_user_can( 'edit_term', $term_id ) ) throw new \Exception( 'Permission denied.' );
                $update_args = [];
                if ( isset( $args['name'] ) )        $update_args['name']        = sanitize_text_field( $args['name'] );
                if ( isset( $args['slug'] ) )        $update_args['slug']        = sanitize_title( $args['slug'] );
                if ( isset( $args['description'] ) ) $update_args['description'] = sanitize_text_field( $args['description'] );
                $result = wp_update_term( $term_id, $taxonomy, $update_args );
                if ( is_wp_error( $result ) ) throw new \Exception( esc_html( $result->get_error_message() ) );
                return [ 'id' => $term_id, 'message' => 'Term updated.' ];

            case 'wp_delete_term':
                $taxonomy = sanitize_text_field( $args['taxonomy'] );
                if ( ! taxonomy_exists( $taxonomy ) ) throw new \Exception( 'Unknown taxonomy: ' . esc_html( $taxonomy ) );
                $term_id = intval( $args['id'] );
                if ( ! get_term( $term_id, $taxonomy ) ) throw new \Exception( 'Term not found.' );
                if ( ! current_user_can( 'delete_term', $term_id ) ) throw new \Exception( 'Permission denied.' );
                $result = wp_delete_term( $term_id, $taxonomy );
                if ( is_wp_error( $result ) ) throw new \Exception( esc_html( $result->get_error_message() ) );
                if ( ! $result ) throw new \Exception( 'Failed to delete term.' );
                return [ 'message' => 'Term deleted.' ];

            case 'wp_add_post_terms':
                $taxonomy = sanitize_text_field( $args['taxonomy'] );
                if ( ! taxonomy_exists( $taxonomy ) ) throw new \Exception( 'Unknown taxonomy.' );
                $post_id = intval( $args['post_id'] );
                if ( ! get_post( $post_id ) ) throw new \Exception( 'Post not found.' );
                if ( ! current_user_can( 'edit_post', $post_id ) ) throw new \Exception( 'Permission denied.' );
                // Same checks as the REST API: the taxonomy must belong to this post type and the user must be allowed to assign its terms.
                if ( ! is_object_in_taxonomy( get_post_type( $post_id ), $taxonomy ) ) throw new \Exception( 'This taxonomy is not used by this post type.' );
                if ( ! current_user_can( get_taxonomy( $taxonomy )->cap->assign_terms ) ) throw new \Exception( 'Permission denied.' );
                if ( ! is_array( $args['terms'] ?? null ) || ! $args['terms'] ) throw new \Exception( 'terms must be a non-empty list of term IDs.' );
                $apt_ids = array_values( array_filter( array_map( 'intval', $args['terms'] ) ) );
                foreach ( $apt_ids as $apt_id ) {
                    if ( ! term_exists( $apt_id, $taxonomy ) ) throw new \Exception( esc_html( "Term {$apt_id} does not exist in {$taxonomy}." ) );
                }
                $result = wp_set_post_terms( $post_id, $apt_ids, $taxonomy, true );
                if ( is_wp_error( $result ) ) throw new \Exception( esc_html( $result->get_error_message() ) );
                return [ 'message' => 'Terms added.' ];

            case 'wp_count_terms':
                if ( ! current_user_can( 'read' ) ) throw new \Exception( 'Permission denied.' );
                $taxonomy = sanitize_text_field( $args['taxonomy'] ?? 'category' );
                return [ 'taxonomy' => $taxonomy, 'count' => wp_count_terms( [ 'taxonomy' => $taxonomy, 'hide_empty' => false ] ) ];

            case 'wp_get_term_meta':
                $term_id = intval( $args['term_id'] );
                if ( ! get_term( $term_id ) ) throw new \Exception( 'Term not found.' );
                if ( ! current_user_can( 'manage_categories' ) ) throw new \Exception( 'Permission denied.' );
                if ( ! empty( $args['key'] ) ) {
                    $gtm_key = $this->require_meta_key( $args['key'] );
                    $gtm_value = $this->is_sensitive_key( $gtm_key ) ? '[REDACTED]' : $this->redact_sensitive_keys( get_term_meta( $term_id, $gtm_key, true ) );
                    return [ 'term_id' => $term_id, 'key' => $gtm_key, 'value' => $gtm_value ];
                }
                $gtm_out = [];
                foreach ( (array) get_term_meta( $term_id ) as $gtm_k => $gtm_v ) {
                    $gtm_out[ $gtm_k ] = $this->is_sensitive_key( $gtm_k ) ? '[REDACTED]' : $this->redact_sensitive_keys( array_map( 'maybe_unserialize', (array) $gtm_v ) );
                }
                return [ 'term_id' => $term_id, 'meta' => $gtm_out ];

            case 'wp_update_term_meta':
                $term_id = intval( $args['term_id'] );
                if ( ! get_term( $term_id ) ) throw new \Exception( 'Term not found.' );
                if ( ! current_user_can( 'edit_term', $term_id ) ) throw new \Exception( 'Permission denied.' );
                $utm_key = $this->require_meta_key( $args['key'] ?? '' );
                $this->assert_meta_write_allowed( 'term', $term_id, $utm_key, 'edit' );
                $meta_value = $this->sanitize_meta_input_value( $args['value'] ?? null );
                update_term_meta( $term_id, $utm_key, $meta_value );
                return [ 'term_id' => $term_id, 'message' => 'Term meta updated.' ];

            case 'wp_delete_term_meta':
                $term_id = intval( $args['term_id'] );
                if ( ! get_term( $term_id ) ) throw new \Exception( 'Term not found.' );
                if ( ! current_user_can( 'edit_term', $term_id ) ) throw new \Exception( 'Permission denied.' );
                $dtm_key = $this->require_meta_key( $args['key'] ?? '' );
                $this->assert_meta_write_allowed( 'term', $term_id, $dtm_key, 'delete' );
                delete_term_meta( $term_id, $dtm_key );
                return [ 'message' => 'Term meta deleted.' ];

            // ==================== COMMENTS ====================
            case 'wp_get_comments':
                if ( ! current_user_can( 'read' ) ) throw new \Exception( 'Permission denied.' );
                $comment_args = [ 'number' => min( intval( $args['per_page'] ?? 10 ), 100 ) ];
                if ( ! empty( $args['post_id'] ) ) $comment_args['post_id'] = intval( $args['post_id'] );
                if ( ! empty( $args['status'] ) ) {
                    $status = sanitize_text_field( $args['status'] );
                    if ( ! in_array( $status, [ 'approve' ], true ) && ! current_user_can( 'moderate_comments' ) ) throw new \Exception( 'Permission denied for comment status: ' . esc_html( $status ) );
                    $comment_args['status'] = $status;
                } elseif ( ! current_user_can( 'moderate_comments' ) ) {
                    // get_comments() defaults to approved + pending; only moderators may see pending comments.
                    $comment_args['status'] = 'approve';
                }
                $comments = get_comments( $comment_args );
                if ( ! current_user_can( 'moderate_comments' ) ) {
                    // Drop comments on posts the caller cannot read (private posts, others' drafts).
                    $comments = array_values( array_filter( $comments, function( $c ) { return $this->can_read_post_content( get_post( (int) $c->comment_post_ID ) ); } ) );
                }
                $wgc_status_map = [ '0' => 'pending', '1' => 'approved', 'spam' => 'spam', 'trash' => 'trash' ];
                return array_map( function( $c ) use ( $wgc_status_map ) {
                    $status = $wgc_status_map[ (string) $c->comment_approved ] ?? $c->comment_approved;
                    return [ 'id' => $c->comment_ID, 'post_id' => $c->comment_post_ID, 'author' => $c->comment_author, 'content' => $c->comment_content, 'date' => $c->comment_date, 'status' => $status ];
                }, $comments );

            case 'wp_create_comment':
                if ( ! current_user_can( 'read' ) ) throw new \Exception( 'Permission denied.' );
                $cpost = get_post( intval( $args['post_id'] ) );
                if ( ! $cpost ) throw new \Exception( 'Post not found.' );
                if ( 'open' !== $cpost->comment_status && ! current_user_can( 'edit_post', $cpost->ID ) ) throw new \Exception( 'Comments are closed on this post.' );
                if ( ! $this->can_read_post_content( $cpost ) ) throw new \Exception( 'Permission denied.' );
                // Comments are attributed to the connected account; only moderators may set a different display name/email.
                $cc_user      = wp_get_current_user();
                $comment_data = [ 'comment_post_ID' => $cpost->ID, 'comment_content' => sanitize_text_field( $args['content'] ), 'user_id' => $cc_user->ID, 'comment_author' => $cc_user->display_name, 'comment_author_email' => $cc_user->user_email, 'comment_author_url' => $cc_user->user_url ];
                if ( current_user_can( 'moderate_comments' ) ) {
                    if ( ! empty( $args['author'] ) )       $comment_data['comment_author']       = sanitize_text_field( $args['author'] );
                    if ( ! empty( $args['author_email'] ) ) $comment_data['comment_author_email'] = sanitize_email( $args['author_email'] );
                }
                // wp_allow_comment() expects the full field set that wp_new_comment() would normally supply.
                $comment_data += [
                    'comment_parent'    => 0,
                    'comment_type'      => 'comment',
                    'comment_author_IP' => $this->get_client_ip(),
                    'comment_agent'     => 'MCP',
                    'comment_date'      => current_time( 'mysql' ),
                    'comment_date_gmt'  => current_time( 'mysql', true ),
                ];
                // Passing true makes duplicate/flood checks return an error instead of ending the request with wp_die().
                $cc_approved = wp_allow_comment( wp_slash( $comment_data ), true );
                if ( is_wp_error( $cc_approved ) ) throw new \Exception( esc_html( $cc_approved->get_error_message() ) );
                $comment_data['comment_approved'] = $cc_approved;
                // wp_insert_comment() unslashes its input.
                $cid = wp_insert_comment( wp_slash( $comment_data ) );
                if ( ! $cid ) throw new \Exception( 'Failed to create comment.' );
                return [ 'id' => $cid, 'message' => 'Comment created.' ];

            case 'wp_delete_comment':
                $cid = intval( $args['id'] );
                if ( ! get_comment( $cid ) ) throw new \Exception( 'Comment not found.' );
                if ( ! current_user_can( 'edit_comment', $cid ) ) throw new \Exception( 'Permission denied.' );
                $result = wp_delete_comment( $cid, ! empty( $args['force'] ) );
                if ( ! $result ) throw new \Exception( 'Failed to delete comment.' );
                return [ 'message' => 'Comment deleted.' ];

            case 'wp_bulk_delete_comments':
                $bdc_ids = array_map( 'intval', $args['comment_ids'] ?? [] );
                if ( empty( $bdc_ids ) ) throw new \Exception( 'comment_ids must be a non-empty array.' );
                $bdc_results = [];
                foreach ( $bdc_ids as $bdc_id ) {
                    if ( ! current_user_can( 'edit_comment', $bdc_id ) ) {
                        $bdc_results[] = [ 'comment_id' => $bdc_id, 'deleted' => false, 'error' => 'Permission denied.' ];
                        continue;
                    }
                    $bdc_results[] = [ 'comment_id' => $bdc_id, 'deleted' => (bool) wp_delete_comment( $bdc_id, ! empty( $args['force'] ) ) ];
                }
                return [ 'results' => $bdc_results, 'deleted' => count( array_filter( $bdc_results, fn( $r ) => $r['deleted'] ) ) ];

            case 'wp_get_pending_comments':
                if ( ! current_user_can( 'moderate_comments' ) ) throw new \Exception( 'Permission denied.' );
                $limit = min( intval( $args['limit'] ?? 20 ), 100 );
                $get_args = [ 'status' => 'hold', 'number' => $limit ];
                if ( ! empty( $args['post_id'] ) ) $get_args['post_id'] = intval( $args['post_id'] );
                $comments = get_comments( $get_args );
                return array_map( function( $c ) { return [ 'id' => (int) $c->comment_ID, 'post_id' => (int) $c->comment_post_ID, 'post_title' => get_the_title( $c->comment_post_ID ), 'author' => $c->comment_author, 'content' => wp_strip_all_tags( $c->comment_content ), 'status' => 'pending', 'date' => $c->comment_date ]; }, $comments );

            case 'wp_approve_comment':
                $cid = $this->get_moderatable_comment_id( $args );
                $result = wp_set_comment_status( $cid, 'approve' );
                if ( ! $result ) throw new \Exception( 'Failed to approve comment.' );
                return [ 'comment_id' => $cid, 'new_status' => 'approved' ];

            case 'wp_spam_comment':
                $cid = $this->get_moderatable_comment_id( $args );
                $result = wp_set_comment_status( $cid, 'spam' );
                if ( ! $result ) throw new \Exception( 'Failed to mark as spam.' );
                return [ 'comment_id' => $cid, 'new_status' => 'spam' ];

            case 'wp_trash_comment':
                $cid = $this->get_moderatable_comment_id( $args );
                $result = wp_trash_comment( $cid );
                if ( ! $result ) throw new \Exception( 'Failed to trash comment.' );
                return [ 'comment_id' => $cid, 'new_status' => 'trash' ];

            // ==================== USERS ====================
            case 'wp_get_users':
                if ( ! current_user_can( 'list_users' ) ) throw new \Exception( 'Permission denied.' );
                $user_args = [ 'number' => min( intval( $args['per_page'] ?? 10 ), 100 ) ];
                if ( ! empty( $args['role'] ) ) $user_args['role'] = sanitize_text_field( $args['role'] );
                $users = get_users( $user_args );
                return array_map( function( $u ) { return [ 'id' => $u->ID, 'display_name' => $u->display_name, 'roles' => $u->roles ]; }, $users );

            case 'wp_get_user':
                if ( ! current_user_can( 'list_users' ) ) throw new \Exception( 'Permission denied.' );
                $user = get_user_by( 'ID', intval( $args['id'] ) );
                if ( ! $user ) throw new \Exception( 'User not found.' );
                return [ 'id' => $user->ID, 'display_name' => $user->display_name, 'roles' => $user->roles, 'registered' => $user->user_registered ];

            case 'wp_update_user':
                $uid  = intval( $args['id'] ?? 0 );
                $user = get_user_by( 'ID', $uid );
                if ( ! $user ) throw new \Exception( 'User not found.' );
                if ( ! current_user_can( 'edit_user', $uid ) ) throw new \Exception( 'Permission denied.' );
                $data = [ 'ID' => $uid ];
                // Changing an email address (including your own) needs edit_users: wp-admin requires email confirmation for self-changes, and a direct change here would skip it.
                if ( isset( $args['email'] ) && ! current_user_can( 'edit_users' ) ) throw new \Exception( 'Permission denied: changing an email address requires the edit_users capability.' );
                if ( isset( $args['email'] ) )        $data['user_email']    = sanitize_email( $args['email'] );
                if ( isset( $args['display_name'] ) ) $data['display_name']  = sanitize_text_field( $args['display_name'] );
                if ( isset( $args['first_name'] ) )   $data['first_name']    = sanitize_text_field( $args['first_name'] );
                if ( isset( $args['last_name'] ) )    $data['last_name']     = sanitize_text_field( $args['last_name'] );
                $result = wp_update_user( $data );
                if ( is_wp_error( $result ) ) throw new \Exception( esc_html( $result->get_error_message() ) );
                return [ 'id' => $uid, 'message' => 'User updated.' ];

            case 'wp_delete_user':
                $uid = intval( $args['id'] ?? 0 );
                if ( ! get_user_by( 'ID', $uid ) ) throw new \Exception( 'User not found.' );
                if ( ! current_user_can( 'delete_user', $uid ) ) throw new \Exception( 'Permission denied.' );
                if ( $uid === get_current_user_id() ) throw new \Exception( 'Cannot delete the currently authenticated user.' );
                require_once ABSPATH . 'wp-admin/includes/user.php';
                $reassign = ! empty( $args['reassign'] ) ? intval( $args['reassign'] ) : null;
                $result   = wp_delete_user( $uid, $reassign );
                if ( ! $result ) throw new \Exception( 'Failed to delete user.' );
                return [ 'message' => 'User deleted.' ];

            // ==================== UTILITY ====================
            case 'wp_send_email':
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                $to      = sanitize_email( $args['to'] ?? '' );
                $subject = sanitize_text_field( $args['subject'] ?? '' );
                $message = $args['message'] ?? '';
                if ( empty( $to ) || empty( $subject ) || empty( $message ) ) throw new \Exception( 'to, subject, and message are required.' );
                $headers = [];
                if ( ! empty( $args['html'] ) ) {
                    $headers[]  = 'Content-Type: text/html; charset=UTF-8';
                } else {
                    $message = sanitize_textarea_field( $message );
                }
                $sent = wp_mail( $to, $subject, $message, $headers );
                return [ 'sent' => (bool) $sent, 'to' => $to, 'subject' => $subject ];

            case 'wp_list_cron_jobs':
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                $crons  = _get_cron_array();
                $jobs   = [];
                if ( ! empty( $crons ) ) {
                    foreach ( $crons as $timestamp => $cron ) {
                        foreach ( $cron as $hook => $events ) {
                            foreach ( $events as $key => $event ) {
                                $jobs[] = [
                                    'hook'      => $hook,
                                    'next_run'  => gmdate( 'Y-m-d H:i:s', $timestamp ),
                                    'schedule'  => $event['schedule'] ?? 'single',
                                    'interval'  => $event['interval'] ?? null,
                                    // Plugins sometimes pass keys or tokens as cron arguments.
                                    'args'      => $this->redact_sensitive_keys( $event['args'] ?? [], true ),
                                ];
                            }
                        }
                    }
                }
                usort( $jobs, function( $a, $b ) { return strcmp( $a['next_run'], $b['next_run'] ); } );
                return $jobs;

            case 'wp_schedule_cron_event':
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                $sce_hook = sanitize_text_field( $args['hook'] ?? '' );
                if ( ! $sce_hook ) throw new \Exception( 'hook is required.' );
                $sce_time      = ! empty( $args['timestamp'] ) ? intval( $args['timestamp'] ) : time();
                $sce_cron_args = is_array( $args['args'] ?? null ) ? array_values( $args['args'] ) : [];
                $sce_recurrence = sanitize_key( $args['recurrence'] ?? '' );
                if ( $sce_recurrence ) {
                    $sce_schedules = wp_get_schedules();
                    if ( ! isset( $sce_schedules[ $sce_recurrence ] ) ) throw new \Exception( 'Unknown recurrence. Valid options: ' . esc_html( implode( ', ', array_keys( $sce_schedules ) ) ) . '.' );
                    $sce_result = wp_schedule_event( $sce_time, $sce_recurrence, $sce_hook, $sce_cron_args );
                } else {
                    $sce_result = wp_schedule_single_event( $sce_time, $sce_hook, $sce_cron_args );
                }
                if ( false === $sce_result || is_wp_error( $sce_result ) ) throw new \Exception( 'Failed to schedule event (it may already be scheduled).' );
                return [ 'hook' => $sce_hook, 'timestamp' => $sce_time, 'recurrence' => $sce_recurrence ?: 'single', 'message' => 'Cron event scheduled.' ];

            case 'wp_delete_cron_event':
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                $dce_hook = sanitize_text_field( $args['hook'] ?? '' );
                if ( ! $dce_hook ) throw new \Exception( 'hook is required.' );
                $dce_cron_args = is_array( $args['args'] ?? null ) ? array_values( $args['args'] ) : [];
                if ( isset( $args['timestamp'] ) && '' !== $args['timestamp'] ) {
                    $dce_ts     = intval( $args['timestamp'] );
                    $dce_result = wp_unschedule_event( $dce_ts, $dce_hook, $dce_cron_args );
                    if ( false === $dce_result || is_wp_error( $dce_result ) ) throw new \Exception( 'No matching cron event found at that timestamp.' );
                    return [ 'hook' => $dce_hook, 'timestamp' => $dce_ts, 'message' => 'Cron event unscheduled.' ];
                }
                $dce_count = wp_clear_scheduled_hook( $dce_hook, $dce_cron_args );
                if ( ! $dce_count ) throw new \Exception( 'No scheduled events found for that hook.' );
                return [ 'hook' => $dce_hook, 'events_removed' => intval( $dce_count ), 'message' => 'All scheduled events removed for hook.' ];

            // ==================== REUSABLE BLOCKS ====================
            case 'wp_get_reusable_blocks':
                if ( ! current_user_can( 'edit_posts' ) ) throw new \Exception( 'Permission denied.' );
                $blocks = get_posts( [ 'post_type' => 'wp_block', 'post_status' => 'publish', 'numberposts' => min( intval( $args['per_page'] ?? 20 ), 100 ) ] );
                return array_map( function( $b ) { return [ 'id' => $b->ID, 'title' => $b->post_title, 'content' => $b->post_content, 'date' => $b->post_date ]; }, $blocks );

            case 'wp_create_reusable_block':
                // Reusable blocks are created published, so require the wp_block type's own create permission
                // (publish_posts in core), as the block editor does. Contributors cannot create them.
                $rb_type = get_post_type_object( 'wp_block' );
                if ( ! $rb_type || ! current_user_can( $rb_type->cap->create_posts ) ) throw new \Exception( 'Permission denied.' );
                $bid = wp_insert_post( wp_slash( [
                    'post_title'   => sanitize_text_field( $args['title'] ),
                    'post_content' => wp_kses_post( $args['content'] ),
                    'post_type'    => 'wp_block',
                    'post_status'  => 'publish',
                ] ), true );
                if ( is_wp_error( $bid ) ) throw new \Exception( esc_html( $bid->get_error_message() ) );
                return [ 'id' => $bid, 'message' => 'Reusable block created.' ];

            // ==================== POST META ====================
            case 'wp_get_post_meta':
                $post_id = intval( $args['post_id'] );
                $this->get_readable_post( $post_id );
                $gpm_can_edit = current_user_can( 'edit_post', $post_id );
                if ( ! empty( $args['key'] ) ) {
                    $gpm_key = $this->require_meta_key( $args['key'] );
                    if ( is_protected_meta( $gpm_key, 'post' ) && ! $gpm_can_edit ) throw new \Exception( 'Permission denied for this meta key.' );
                    $gpm_value = $this->is_sensitive_key( $gpm_key ) ? '[REDACTED]' : $this->redact_sensitive_keys( get_post_meta( $post_id, $gpm_key, true ) );
                    return [ 'key' => $gpm_key, 'value' => $gpm_value ];
                }
                $gpm_out = [];
                foreach ( (array) get_post_meta( $post_id ) as $gpm_k => $gpm_v ) {
                    if ( is_protected_meta( $gpm_k, 'post' ) && ! $gpm_can_edit ) continue;
                    $gpm_out[ $gpm_k ] = $this->is_sensitive_key( $gpm_k ) ? '[REDACTED]' : $this->redact_sensitive_keys( array_map( 'maybe_unserialize', (array) $gpm_v ) );
                }
                return $gpm_out;

            case 'wp_update_post_meta':
                $post_id = intval( $args['post_id'] );
                if ( ! get_post( $post_id ) ) throw new \Exception( 'Post not found.' );
                if ( $this->is_blocked_post_type( get_post_type( $post_id ) ) ) throw new \Exception( 'Meta operations on this post type are not allowed.' );
                if ( ! current_user_can( 'edit_post', $post_id ) ) throw new \Exception( 'Permission denied.' );
                $upm_key = $this->require_meta_key( $args['key'] ?? '' );
                $this->assert_meta_write_allowed( 'post', $post_id, $upm_key, 'edit' );
                $meta_value = $this->sanitize_meta_input_value( $args['value'] ?? null );
                $result = update_post_meta( $post_id, $upm_key, $meta_value );
                return [ 'message' => 'Post meta updated.', 'result' => $result ];

            case 'wp_delete_post_meta':
                $post_id = intval( $args['post_id'] );
                if ( ! get_post( $post_id ) ) throw new \Exception( 'Post not found.' );
                if ( $this->is_blocked_post_type( get_post_type( $post_id ) ) ) throw new \Exception( 'Meta operations on this post type are not allowed.' );
                if ( ! current_user_can( 'edit_post', $post_id ) ) throw new \Exception( 'Permission denied.' );
                $dpm_key = $this->require_meta_key( $args['key'] ?? '' );
                $this->assert_meta_write_allowed( 'post', $post_id, $dpm_key, 'delete' );
                $result = delete_post_meta( $post_id, $dpm_key );
                if ( ! $result ) throw new \Exception( 'Failed to delete post meta.' );
                return [ 'message' => 'Post meta deleted.' ];

            // ==================== SITE & SEARCH ====================
            case 'wp_get_site_info':
                if ( ! current_user_can( 'read' ) ) throw new \Exception( 'Permission denied.' );
                return [ 'name' => get_bloginfo( 'name' ), 'description' => get_bloginfo( 'description' ), 'url' => home_url(), 'language' => get_locale(), 'timezone' => wp_timezone_string(), 'wp_version' => get_bloginfo( 'version' ) ];

            case 'wp_search':
                if ( ! current_user_can( 'read' ) ) throw new \Exception( 'Permission denied.' );
                $posts = get_posts( [ 's' => sanitize_text_field( $args['query'] ), 'post_type' => $this->listable_post_type( $args['post_type'] ?? 'any' ), 'numberposts' => 20 ] );
                $posts = array_filter( $posts, function( $p ) { return $this->can_see_post( $p ); } );
                return array_values( array_map( function( $p ) { return [ 'id' => $p->ID, 'title' => $p->post_title, 'type' => $p->post_type, 'url' => get_permalink( $p ) ]; }, $posts ) );

            case 'wp_get_site_health':
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                return [
                    'wp_version'      => get_bloginfo( 'version' ),
                    'php_version'     => PHP_VERSION,
                    'active_plugins'  => count( get_option( 'active_plugins', [] ) ),
                    'active_theme'    => get_stylesheet(),
                    'is_multisite'    => is_multisite(),
                    'memory_limit'    => WP_MEMORY_LIMIT,
                    'debug_mode'      => defined( 'WP_DEBUG' ) && WP_DEBUG,
                    'ssl'             => is_ssl(),
                    'uploads_dir'     => wp_upload_dir()['basedir'],
                ];

            case 'wp_get_multisite_info':
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                if ( ! is_multisite() ) {
                    return [ 'is_multisite' => false ];
                }
                $ms_sites = get_sites( [ 'number' => 100 ] );
                return [
                    'is_multisite' => true,
                    'site_count'   => count( $ms_sites ),
                    'sites'        => array_map( function ( $s ) {
                        return [ 'blog_id' => (int) $s->blog_id, 'domain' => $s->domain, 'path' => $s->path, 'url' => get_site_url( $s->blog_id ) ];
                    }, $ms_sites ),
                ];

            // ==================== OPTIONS ====================
            case 'wp_get_option':
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                $allowed = [ 'blogname', 'blogdescription', 'siteurl', 'home', 'admin_email', 'posts_per_page', 'date_format', 'time_format', 'timezone_string' ];
                $name    = sanitize_text_field( $args['name'] );
                if ( ! in_array( $name, $allowed, true ) ) throw new \Exception( 'Option not allowed: ' . esc_html( $name ) );
                return [ 'name' => $name, 'value' => $this->redact_sensitive_keys( get_option( $name ) ) ];

            case 'wp_get_plugin_settings':
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                $slug = sanitize_text_field( $args['plugin_slug'] ?? '' );
                if ( empty( $slug ) ) throw new \Exception( 'plugin_slug required.' );
                return [ 'slug' => $slug, 'options' => $this->find_plugin_options( $slug ) ];

            // ==================== MENUS ====================
            case 'wp_get_menus':
                if ( ! current_user_can( 'edit_theme_options' ) ) throw new \Exception( 'Permission denied.' );
                $menus = wp_get_nav_menus();
                return array_map( function( $m ) { return [ 'id' => $m->term_id, 'name' => $m->name, 'slug' => $m->slug ]; }, $menus );

            case 'wp_get_menu_items':
                if ( ! current_user_can( 'edit_theme_options' ) ) throw new \Exception( 'Permission denied.' );
                $items = wp_get_nav_menu_items( intval( $args['menu_id'] ) );
                if ( ! $items ) return [];
                return array_map( function( $i ) { return [ 'id' => $i->ID, 'title' => $i->title, 'url' => $i->url, 'parent' => $i->menu_item_parent, 'order' => $i->menu_order ]; }, $items );

            case 'wp_duplicate_menu':
                if ( ! current_user_can( 'edit_theme_options' ) ) throw new \Exception( 'Permission denied.' );
                $dm_src_id = intval( $args['menu_id'] );
                $dm_src    = wp_get_nav_menu_object( $dm_src_id );
                if ( ! $dm_src ) throw new \Exception( 'Menu not found.' );
                $dm_name   = sanitize_text_field( $args['new_name'] ?? $dm_src->name . ' (Copy)' );
                $dm_new_id = wp_create_nav_menu( $dm_name );
                if ( is_wp_error( $dm_new_id ) ) throw new \Exception( esc_html( $dm_new_id->get_error_message() ) );
                foreach ( (array) wp_get_nav_menu_items( $dm_src_id ) as $dm_item ) {
                    wp_update_nav_menu_item( $dm_new_id, 0, [
                        'menu-item-title'     => $dm_item->title,
                        'menu-item-url'       => $dm_item->url,
                        'menu-item-status'    => 'publish',
                        'menu-item-type'      => $dm_item->type,
                        'menu-item-object'    => $dm_item->object,
                        'menu-item-object-id' => $dm_item->object_id,
                        'menu-item-position'  => $dm_item->menu_order,
                    ] );
                }
                return [ 'id' => $dm_new_id, 'name' => $dm_name, 'message' => 'Menu duplicated.' ];

            case 'wp_create_menu_item':
                if ( ! current_user_can( 'edit_theme_options' ) ) throw new \Exception( 'Permission denied.' );
                $menu_id = intval( $args['menu_id'] );
                if ( ! wp_get_nav_menu_object( $menu_id ) ) throw new \Exception( 'Menu not found.' );
                $item_args = [
                    'menu-item-title'     => sanitize_text_field( $args['title'] ),
                    'menu-item-url'       => esc_url_raw( $args['url'] ?? '' ),
                    'menu-item-status'    => 'publish',
                    'menu-item-type'      => 'custom',
                    'menu-item-parent-id' => intval( $args['parent_id'] ?? 0 ),
                    'menu-item-position'  => intval( $args['position'] ?? 0 ),
                ];
                $item_id = wp_update_nav_menu_item( $menu_id, 0, $item_args );
                if ( is_wp_error( $item_id ) ) throw new \Exception( esc_html( $item_id->get_error_message() ) );
                return [ 'menu_item_id' => (int) $item_id, 'menu_id' => $menu_id ];

            case 'wp_update_menu_item':
                if ( ! current_user_can( 'edit_theme_options' ) ) throw new \Exception( 'Permission denied.' );
                $item_id  = intval( $args['menu_item_id'] );
                $existing = get_post( $item_id );
                if ( ! $existing || $existing->post_type !== 'nav_menu_item' ) throw new \Exception( 'Menu item not found.' );
                $menus   = wp_get_post_terms( $item_id, 'nav_menu', [ 'fields' => 'ids' ] );
                $menu_id = ( ! empty( $menus ) && ! is_wp_error( $menus ) ) ? (int) $menus[0] : 0;
                $overrides = [];
                if ( isset( $args['title'] ) )     $overrides['menu-item-title']     = sanitize_text_field( $args['title'] );
                if ( isset( $args['url'] ) )       $overrides['menu-item-url']       = esc_url_raw( $args['url'] );
                if ( isset( $args['parent_id'] ) ) $overrides['menu-item-parent-id'] = intval( $args['parent_id'] );
                if ( isset( $args['position'] ) )  $overrides['menu-item-position']  = intval( $args['position'] );
                $merged = $this->build_safe_menu_item_args( $item_id, $overrides );
                if ( is_wp_error( $merged ) ) throw new \Exception( esc_html( $merged->get_error_message() ) );
                $result = wp_update_nav_menu_item( $menu_id, $item_id, $merged );
                if ( is_wp_error( $result ) ) throw new \Exception( esc_html( $result->get_error_message() ) );
                return [ 'menu_item_id' => $item_id, 'menu_id' => $menu_id ];

            case 'wp_delete_menu_item':
                if ( ! current_user_can( 'edit_theme_options' ) ) throw new \Exception( 'Permission denied.' );
                $item_id  = intval( $args['menu_item_id'] );
                $existing = get_post( $item_id );
                if ( ! $existing || $existing->post_type !== 'nav_menu_item' ) throw new \Exception( 'Menu item not found.' );
                $result = wp_delete_post( $item_id, true );
                if ( ! $result ) throw new \Exception( 'Failed to delete menu item.' );
                return [ 'success' => true, 'menu_item_id' => $item_id ];

            case 'wp_reorder_menu_items':
                if ( ! current_user_can( 'edit_theme_options' ) ) throw new \Exception( 'Permission denied.' );
                $menu_id = intval( $args['menu_id'] );
                if ( ! wp_get_nav_menu_object( $menu_id ) ) throw new \Exception( 'Menu not found.' );
                $order    = $args['item_order'] ?? [];
                $position = 1; $reordered = []; $skipped = [];
                foreach ( $order as $iid ) {
                    $iid    = intval( $iid );
                    $merged = $this->build_safe_menu_item_args( $iid, [ 'menu-item-position' => $position ] );
                    if ( is_wp_error( $merged ) ) { $skipped[] = [ 'menu_item_id' => $iid, 'reason' => $merged->get_error_message() ]; continue; }
                    $r = wp_update_nav_menu_item( $menu_id, $iid, $merged );
                    if ( is_wp_error( $r ) ) { $skipped[] = [ 'menu_item_id' => $iid, 'reason' => $r->get_error_message() ]; continue; }
                    $reordered[] = $iid; $position++;
                }
                return [ 'success' => true, 'menu_id' => $menu_id, 'reordered' => count( $reordered ) ];

            // ==================== PLUGINS & THEMES ====================
            case 'wp_get_plugins':
                if ( ! current_user_can( 'activate_plugins' ) ) throw new \Exception( 'Permission denied.' );
                if ( ! function_exists( 'get_plugins' ) ) require_once ABSPATH . 'wp-admin/includes/plugin.php';
                $plugins = get_plugins();
                $active  = get_option( 'active_plugins', [] );
                $result  = [];
                foreach ( $plugins as $path => $data ) {
                    $result[] = [ 'name' => $data['Name'], 'version' => $data['Version'], 'active' => in_array( $path, $active, true ), 'author' => $data['Author'] ];
                }
                return $result;

            case 'wp_get_themes':
                if ( ! current_user_can( 'switch_themes' ) ) throw new \Exception( 'Permission denied.' );
                $themes = wp_get_themes(); $active = get_stylesheet(); $result = [];
                foreach ( $themes as $slug => $theme ) {
                    $result[] = [ 'name' => $theme->get( 'Name' ), 'version' => $theme->get( 'Version' ), 'active' => $slug === $active, 'author' => $theme->get( 'Author' ) ];
                }
                return $result;

            case 'wp_get_active_theme':
                if ( ! current_user_can( 'read' ) ) throw new \Exception( 'Permission denied.' );
                $theme  = wp_get_theme();
                $parent = $theme->parent();
                return [ 'name' => $theme->get( 'Name' ), 'slug' => $theme->get_stylesheet(), 'version' => $theme->get( 'Version' ), 'author' => wp_strip_all_tags( (string) $theme->get( 'Author' ) ), 'description' => wp_strip_all_tags( (string) $theme->get( 'Description' ) ), 'parent_slug' => $parent ? $parent->get_stylesheet() : null ];

            case 'wp_get_theme_mods':
                if ( ! current_user_can( 'edit_theme_options' ) ) throw new \Exception( 'Permission denied.' );
                $mods = get_theme_mods();
                if ( ! is_array( $mods ) ) return [];
                // Some themes/customizer partials leave stray non-string-keyed entries
                // (e.g. "0" => false) in the theme_mods option; filter those out.
                // Themes sometimes keep API keys (maps, analytics) in theme mods; mask those.
                return $this->redact_sensitive_keys( array_filter( $mods, function ( $k ) { return is_string( $k ) && $k !== ''; }, ARRAY_FILTER_USE_KEY ) );

            case 'wp_get_custom_css':
                if ( ! current_user_can( 'read' ) ) throw new \Exception( 'Permission denied.' );
                $slug = isset( $args['theme_slug'] ) ? sanitize_key( $args['theme_slug'] ) : get_stylesheet();
                $post = wp_get_custom_css_post( $slug );
                return [ 'css' => (string) wp_get_custom_css( $slug ), 'theme_slug' => $slug, 'post_id' => $post ? (int) $post->ID : 0 ];

            // ==================== SEO ====================
            case 'wp_get_seo_meta':
                $post_id = intval( $args['post_id'] ?? 0 );
                $this->get_readable_post( $post_id );
                $plugin = $this->detect_seo_plugin();
                if ( 'none' === $plugin ) {
                    return [ 'plugin' => 'none', 'post_id' => $post_id, 'note' => 'No supported SEO plugin detected (Yoast SEO, Rank Math, AIOSEO, SEOPress, Slim SEO, or The SEO Framework).' ];
                }
                return array_merge( [ 'plugin' => $plugin, 'post_id' => $post_id ], $this->get_seo_meta_for_post( $post_id, $plugin ) );

            case 'wp_update_seo_meta':
                $post_id = intval( $args['post_id'] ?? 0 );
                if ( ! get_post( $post_id ) ) throw new \Exception( 'Post not found.' );
                if ( ! current_user_can( 'edit_post', $post_id ) ) throw new \Exception( 'Permission denied.' );
                $plugin = $this->detect_seo_plugin();
                if ( 'none' === $plugin ) throw new \Exception( 'No SEO plugin active.' );

                if ( 'aioseo' === $plugin ) {
                    $usm_fields = [];
                    if ( array_key_exists( 'title', $args ) )       $usm_fields['title']       = sanitize_text_field( (string) $args['title'] );
                    if ( array_key_exists( 'description', $args ) ) $usm_fields['description'] = sanitize_text_field( (string) $args['description'] );
                    if ( array_key_exists( 'focus_keyword', $args ) ) {
                        $usm_fields['keyphrases'] = wp_json_encode( [ 'focus' => [ 'keyphrase' => sanitize_text_field( (string) $args['focus_keyword'] ) ] ] );
                    }
                    if ( $usm_fields ) { $this->upsert_aioseo_post_row( $post_id, $usm_fields ); }
                    return [ 'plugin' => 'aioseo', 'post_id' => $post_id, 'updated' => array_keys( $usm_fields ) ];
                }

                if ( 'slimseo' === $plugin ) {
                    $usm_ss = get_post_meta( $post_id, 'slim_seo', true );
                    $usm_ss = is_array( $usm_ss ) ? $usm_ss : [];
                    $usm_updated = [];
                    if ( array_key_exists( 'title', $args ) )       { $usm_ss['title']       = sanitize_text_field( (string) $args['title'] );       $usm_updated[] = 'title'; }
                    if ( array_key_exists( 'description', $args ) ) { $usm_ss['description'] = sanitize_text_field( (string) $args['description'] ); $usm_updated[] = 'description'; }
                    update_post_meta( $post_id, 'slim_seo', $usm_ss );
                    return [ 'plugin' => 'slimseo', 'post_id' => $post_id, 'updated' => $usm_updated ];
                }

                $field_map = [
                    'yoast'        => [ 'title' => '_yoast_wpseo_title', 'description' => '_yoast_wpseo_metadesc', 'focus_keyword' => '_yoast_wpseo_focuskw', 'og_title' => '_yoast_wpseo_opengraph-title', 'og_description' => '_yoast_wpseo_opengraph-description' ],
                    'rankmath'     => [ 'title' => 'rank_math_title', 'description' => 'rank_math_description', 'focus_keyword' => 'rank_math_focus_keyword' ],
                    'seopress'     => [ 'title' => '_seopress_titles_title', 'description' => '_seopress_titles_desc', 'focus_keyword' => '_seopress_analysis_target_kw' ],
                    'seoframework' => [ 'title' => '_genesis_title', 'description' => '_genesis_description' ],
                ][ $plugin ] ?? [];
                $updated = [];
                foreach ( $field_map as $arg_key => $meta_key ) {
                    if ( array_key_exists( $arg_key, $args ) ) { $v = sanitize_text_field( (string) $args[ $arg_key ] ); update_post_meta( $post_id, $meta_key, $v ); $updated[ $arg_key ] = $v; }
                }
                return [ 'plugin' => $plugin, 'post_id' => $post_id, 'updated' => $updated ];

            // ==================== PERMALINKS ====================
            case 'wp_get_permalink_structure':
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                return [ 'permalink_structure' => (string) get_option( 'permalink_structure', '' ), 'category_base' => (string) get_option( 'category_base', '' ), 'tag_base' => (string) get_option( 'tag_base', '' ) ];

            // ==================== REVISIONS ====================
            case 'wp_get_post_revisions':
                $post_id = intval( $args['post_id'] ?? 0 );
                if ( ! get_post( $post_id ) ) throw new \Exception( 'Post not found.' );
                // Revisions hold earlier (possibly unpublished) content, so the editor's access is required, as in wp-admin.
                if ( ! current_user_can( 'edit_post', $post_id ) ) throw new \Exception( 'Permission denied.' );
                $limit     = min( intval( $args['limit'] ?? 20 ), 100 );
                $revisions = wp_get_post_revisions( $post_id, [ 'number' => $limit ] );
                return array_map( function( $r ) { return [ 'revision_id' => (int) $r->ID, 'parent_id' => (int) $r->post_parent, 'author_name' => get_the_author_meta( 'display_name', $r->post_author ), 'date' => $r->post_date, 'title' => $r->post_title ]; }, array_values( $revisions ) );

            case 'wp_restore_revision':
                $revision_id = intval( $args['revision_id'] ?? 0 );
                $revision    = wp_get_post_revision( $revision_id );
                if ( ! $revision ) throw new \Exception( 'Revision not found.' );
                if ( $this->is_blocked_post_type( get_post_type( $revision->post_parent ) ) ) throw new \Exception( 'Restoring revisions for this post type is not allowed.' );
                if ( ! current_user_can( 'edit_post', $revision->post_parent ) ) throw new \Exception( 'Permission denied.' );
                $result = wp_restore_post_revision( $revision_id );
                if ( ! $result ) throw new \Exception( 'Failed to restore revision.' );
                return [ 'success' => true, 'parent_id' => (int) $revision->post_parent, 'restored_revision_id' => $revision_id ];

            // ==================== USER META ====================
            case 'wp_get_user_meta':
                $uid = intval( $args['user_id'] );
                if ( ! get_user_by( 'ID', $uid ) ) throw new \Exception( 'User not found.' );
                if ( ! current_user_can( 'edit_user', $uid ) ) throw new \Exception( 'Permission denied.' );
                if ( ! empty( $args['key'] ) ) {
                    $key = $args['key'];
                    if ( ! is_string( $key ) || ! $this->is_allowed_user_meta_key( $key ) ) throw new \Exception( 'That meta key cannot be read via this tool.' );
                    $value = get_user_meta( $uid, $key, true );
                    return [ 'user_id' => $uid, 'key' => $key, 'value' => $value ];
                }
                $raw = get_user_meta( $uid );
                $out = [];
                foreach ( $raw as $mk => $mv ) {
                    if ( $this->is_allowed_user_meta_key( $mk ) ) $out[ $mk ] = count( $mv ) === 1 ? $mv[0] : $mv;
                }
                return [ 'user_id' => $uid, 'meta' => $out ];

            case 'wp_update_user_meta':
                $uid = intval( $args['user_id'] );
                if ( ! get_user_by( 'ID', $uid ) ) throw new \Exception( 'User not found.' );
                if ( ! current_user_can( 'promote_users' ) || ! current_user_can( 'edit_user', $uid ) ) throw new \Exception( 'Permission denied.' );
                $umk = $args['key'] ?? '';
                if ( ! is_string( $umk ) || ! $this->is_allowed_user_meta_key( $umk ) ) throw new \Exception( 'That meta key cannot be modified via this tool.' );
                if ( ! isset( $args['value'] ) || ! is_string( $args['value'] ) ) throw new \Exception( 'User meta value must be a string.' );
                $umv = sanitize_text_field( $args['value'] );
                update_user_meta( $uid, $umk, $umv );
                return [ 'user_id' => $uid, 'key' => $umk, 'message' => 'User meta updated.' ];

            case 'wp_delete_user_meta':
                $uid = intval( $args['user_id'] );
                if ( ! get_user_by( 'ID', $uid ) ) throw new \Exception( 'User not found.' );
                if ( ! current_user_can( 'promote_users' ) || ! current_user_can( 'edit_user', $uid ) ) throw new \Exception( 'Permission denied.' );
                $umk = $args['key'] ?? '';
                if ( ! is_string( $umk ) || ! $this->is_allowed_user_meta_key( $umk ) ) throw new \Exception( 'That meta key cannot be deleted via this tool.' );
                delete_user_meta( $uid, $umk );
                return [ 'user_id' => $uid, 'key' => $umk, 'message' => 'User meta deleted.' ];

            // ==================== MENU CRUD ====================
            case 'wp_create_menu':
                if ( ! current_user_can( 'edit_theme_options' ) ) throw new \Exception( 'Permission denied.' );
                $menu_name = sanitize_text_field( $args['name'] ?? '' );
                if ( empty( $menu_name ) ) throw new \Exception( 'name is required.' );
                $menu_result = wp_create_nav_menu( $menu_name );
                if ( is_wp_error( $menu_result ) ) throw new \Exception( esc_html( $menu_result->get_error_message() ) );
                return [ 'menu_id' => (int) $menu_result, 'name' => $menu_name, 'message' => 'Menu created.' ];

            case 'wp_delete_menu':
                if ( ! current_user_can( 'edit_theme_options' ) ) throw new \Exception( 'Permission denied.' );
                $del_menu_id = intval( $args['menu_id'] );
                if ( ! wp_get_nav_menu_object( $del_menu_id ) ) throw new \Exception( 'Menu not found.' );
                $del_result = wp_delete_nav_menu( $del_menu_id );
                if ( is_wp_error( $del_result ) ) throw new \Exception( esc_html( $del_result->get_error_message() ) );
                if ( ! $del_result ) throw new \Exception( 'Failed to delete menu.' );
                return [ 'message' => 'Menu deleted.' ];

            // ==================== COMMENT UPDATE ====================
            case 'wp_update_comment':
                if ( ! current_user_can( 'moderate_comments' ) ) throw new \Exception( 'Permission denied.' );
                $uc_id = intval( $args['comment_id'] );
                if ( ! get_comment( $uc_id ) ) throw new \Exception( 'Comment not found.' );
                if ( ! current_user_can( 'edit_comment', $uc_id ) ) throw new \Exception( 'Permission denied.' );
                $uc_data = [ 'comment_ID' => $uc_id ];
                if ( isset( $args['content'] ) )      $uc_data['comment_content']      = wp_kses_post( $args['content'] );
                if ( isset( $args['author'] ) )        $uc_data['comment_author']       = sanitize_text_field( $args['author'] );
                if ( isset( $args['author_email'] ) )  $uc_data['comment_author_email'] = sanitize_email( $args['author_email'] );
                // wp_update_comment() unslashes its input; it returns 0 when nothing changed, which is not a failure.
                $uc_result = wp_update_comment( wp_slash( $uc_data ), true );
                if ( is_wp_error( $uc_result ) || false === $uc_result ) throw new \Exception( 'Failed to update comment.' );
                return [ 'comment_id' => $uc_id, 'message' => 'Comment updated.' ];

            // ==================== PAGE DUPLICATE ====================
            case 'wp_duplicate_page':
                $dp_id   = intval( $args['id'] );
                $dp_page = get_post( $dp_id );
                if ( ! $dp_page || $dp_page->post_type !== 'page' ) throw new \Exception( 'Page not found.' );
                if ( ! current_user_can( 'edit_post', $dp_id ) ) throw new \Exception( 'Permission denied.' );
                $dp_new = wp_insert_post( wp_slash( [
                    'post_title'   => $dp_page->post_title . ' (Copy)',
                    'post_content' => $dp_page->post_content,
                    'post_excerpt' => $dp_page->post_excerpt,
                    'post_type'    => 'page',
                    'post_status'  => 'draft',
                    'post_author'  => get_current_user_id(),
                    'post_parent'  => $dp_page->post_parent,
                ] ), true );
                if ( is_wp_error( $dp_new ) ) throw new \Exception( esc_html( $dp_new->get_error_message() ) );
                $dp_template = get_page_template_slug( $dp_id );
                if ( $dp_template ) update_post_meta( $dp_new, '_wp_page_template', $dp_template );
                $dp_meta = get_post_meta( $dp_id );
                foreach ( $dp_meta as $dp_mk => $dp_mv ) {
                    if ( strpos( $dp_mk, '_' ) === 0 && $dp_mk !== '_wp_page_template' ) continue;
                    foreach ( $dp_mv as $dp_mv_single ) { add_post_meta( $dp_new, $dp_mk, wp_slash( maybe_unserialize( $dp_mv_single ) ) ); }
                }
                return [ 'id' => $dp_new, 'message' => 'Page duplicated as draft.' ];

            // ==================== POST FORMAT ====================
            case 'wp_get_post_format':
                $pf_id = intval( $args['post_id'] );
                if ( ! get_post( $pf_id ) ) throw new \Exception( 'Post not found.' );
                if ( ! $this->can_see_post( get_post( $pf_id ) ) ) throw new \Exception( 'Permission denied.' );
                return [ 'post_id' => $pf_id, 'format' => get_post_format( $pf_id ) ?: 'standard' ];

            case 'wp_set_post_format':
                $pf_id     = intval( $args['post_id'] );
                $pf_format = sanitize_text_field( $args['format'] ?? 'standard' );
                if ( ! get_post( $pf_id ) ) throw new \Exception( 'Post not found.' );
                if ( ! current_user_can( 'edit_post', $pf_id ) ) throw new \Exception( 'Permission denied.' );
                $pf_result = set_post_format( $pf_id, $pf_format === 'standard' ? false : $pf_format );
                if ( is_wp_error( $pf_result ) ) throw new \Exception( esc_html( $pf_result->get_error_message() ) );
                return [ 'post_id' => $pf_id, 'format' => $pf_format, 'message' => 'Post format set.' ];

            // ==================== PAGE TEMPLATE ====================
            case 'wp_get_page_template':
                $pt_id   = intval( $args['page_id'] );
                $pt_page = get_post( $pt_id );
                if ( ! $pt_page || $pt_page->post_type !== 'page' ) throw new \Exception( 'Page not found.' );
                if ( ! current_user_can( 'read_post', $pt_id ) ) throw new \Exception( 'Permission denied.' );
                return [
                    'page_id'             => $pt_id,
                    'template'            => get_page_template_slug( $pt_id ) ?: 'default',
                    'available_templates' => array_keys( wp_get_theme()->get_page_templates() ),
                ];

            case 'wp_set_page_template':
                $pt_id  = intval( $args['page_id'] );
                $pt_tpl = sanitize_text_field( $args['template'] ?? 'default' );
                $pt_page = get_post( $pt_id );
                if ( ! $pt_page || $pt_page->post_type !== 'page' ) throw new \Exception( 'Page not found.' );
                if ( ! current_user_can( 'edit_post', $pt_id ) ) throw new \Exception( 'Permission denied.' );
                if ( $pt_tpl !== 'default' ) {
                    $pt_available = array_keys( wp_get_theme()->get_page_templates() );
                    if ( ! in_array( $pt_tpl, $pt_available, true ) ) throw new \Exception( 'Template not found. Available: ' . implode( ', ', $pt_available ) );
                }
                update_post_meta( $pt_id, '_wp_page_template', $pt_tpl === 'default' ? '' : $pt_tpl );
                return [ 'page_id' => $pt_id, 'template' => $pt_tpl, 'message' => 'Page template set.' ];

            // ==================== TRANSIENTS ====================
            case 'wp_get_transient':
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                $tr_key_raw = sanitize_text_field( $args['key'] );
                $tr_val     = get_transient( 'bcs_mcp_custom_' . $tr_key_raw );
                return [ 'key' => $tr_key_raw, 'value' => $tr_val, 'exists' => $tr_val !== false ];

            case 'wp_set_transient':
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                $tr_key_raw = sanitize_text_field( $args['key'] );
                $tr_exp     = max( 0, intval( $args['expiration'] ?? 3600 ) );
                set_transient( 'bcs_mcp_custom_' . $tr_key_raw, $args['value'], $tr_exp );
                return [ 'key' => $tr_key_raw, 'expiration' => $tr_exp, 'message' => 'Transient set.' ];

            case 'wp_delete_transient':
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                $tr_key_raw = sanitize_text_field( $args['key'] );
                delete_transient( 'bcs_mcp_custom_' . $tr_key_raw );
                return [ 'key' => $tr_key_raw, 'message' => 'Transient deleted.' ];

            case 'wp_flush_cache':
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                wp_cache_flush();
                return [ 'message' => 'Object cache flushed.' ];

            // ==================== USER SESSIONS ====================
            case 'wp_get_user_sessions':
                if ( ! current_user_can( 'edit_users' ) ) throw new \Exception( 'Permission denied.' );
                $us_uid  = intval( $args['user_id'] );
                if ( ! get_user_by( 'ID', $us_uid ) ) throw new \Exception( 'User not found.' );
                if ( ! current_user_can( 'edit_user', $us_uid ) ) throw new \Exception( 'Permission denied.' );
                $us_mgr      = \WP_Session_Tokens::get_instance( $us_uid );
                $us_sessions = $us_mgr->get_all();
                $us_result   = [];
                foreach ( $us_sessions as $us_token => $us_session ) {
                    $us_result[] = [
                        'token_prefix' => substr( hash( 'sha256', $us_token ), 0, 8 ) . '…',
                        'expiration'   => isset( $us_session['expiration'] ) ? gmdate( 'Y-m-d H:i:s', $us_session['expiration'] ) : 'N/A',
                        'ip'           => $us_session['ip'] ?? 'N/A',
                        'user_agent'   => isset( $us_session['ua'] ) ? substr( $us_session['ua'], 0, 120 ) : 'N/A',
                        'login'        => isset( $us_session['login'] ) ? gmdate( 'Y-m-d H:i:s', $us_session['login'] ) : 'N/A',
                    ];
                }
                return [ 'user_id' => $us_uid, 'session_count' => count( $us_result ), 'sessions' => $us_result ];

            case 'wp_destroy_user_sessions':
                if ( ! current_user_can( 'edit_users' ) ) throw new \Exception( 'Permission denied.' );
                $us_uid = intval( $args['user_id'] );
                if ( ! get_user_by( 'ID', $us_uid ) ) throw new \Exception( 'User not found.' );
                if ( ! current_user_can( 'edit_user', $us_uid ) ) throw new \Exception( 'Permission denied.' );
                \WP_Session_Tokens::get_instance( $us_uid )->destroy_all();
                return [ 'user_id' => $us_uid, 'message' => 'All sessions destroyed.' ];

            // ==================== BLOCK EDITOR ====================
            case 'wp_parse_blocks':
                if ( ! current_user_can( 'edit_posts' ) ) throw new \Exception( 'Permission denied.' );
                if ( ! empty( $args['post_id'] ) ) {
                    $pb_post    = $this->get_readable_post( $args['post_id'] );
                    $pb_content = $pb_post->post_content;
                } elseif ( ! empty( $args['content'] ) ) {
                    $pb_content = (string) $args['content'];
                } else {
                    throw new \Exception( 'Provide post_id or content.' );
                }
                $pb_raw = parse_blocks( $pb_content );
                $pb_simplify = function( $blocks ) use ( &$pb_simplify ) {
                    $out = [];
                    foreach ( $blocks as $b ) {
                        if ( empty( $b['blockName'] ) ) continue;
                        $out[] = [ 'blockName' => $b['blockName'], 'attrs' => $b['attrs'], 'innerBlocks' => $pb_simplify( $b['innerBlocks'] ) ];
                    }
                    return $out;
                };
                $pb_blocks = $pb_simplify( $pb_raw );
                return [ 'block_count' => count( $pb_blocks ), 'blocks' => $pb_blocks ];

            case 'wp_get_block_patterns':
                if ( ! current_user_can( 'edit_posts' ) ) throw new \Exception( 'Permission denied.' );
                $bp_registry = \WP_Block_Patterns_Registry::get_instance();
                $bp_patterns = $bp_registry->get_all_registered();
                return array_map( function( $p ) {
                    return [ 'name' => $p['name'], 'title' => $p['title'], 'description' => $p['description'] ?? '', 'categories' => $p['categories'] ?? [], 'keywords' => $p['keywords'] ?? [] ];
                }, $bp_patterns );

            // ==================== BLOCK EDITING ====================
            case 'wp_get_post_blocks':
                $gb_post = $this->get_block_post( $args, 'read' );
                $gb_root = $this->block_root( $gb_post->post_content );
                if ( isset( $args['path'] ) && '' !== (string) $args['path'] ) {
                    $gb_path  = $this->parse_block_path( $args['path'] );
                    $gb_block = $this->block_at( $gb_root, $gb_path );
                    return [ 'post_id' => $gb_post->ID, 'path' => implode( '.', $gb_path ), 'name' => $gb_block['blockName'] ?? 'core/freeform', 'attrs' => (object) ( $gb_block['attrs'] ?? [] ), 'markup' => serialize_block( $gb_block ) ];
                }
                return [ 'post_id' => $gb_post->ID, 'block_count' => count( $gb_root['innerBlocks'] ), 'blocks' => $this->block_outline( $gb_root['innerBlocks'], [] ) ];

            case 'wp_insert_block':
                $ib_post   = $this->get_block_post( $args, 'edit' );
                $ib_root   = $this->block_root( $ib_post->post_content );
                $ib_new    = $this->parse_new_blocks( $args['block'] ?? '' );
                $ib_parent = $this->parse_block_path( $args['parent_path'] ?? '', true );
                $ib_count  = count( $this->block_at( $ib_root, $ib_parent )['innerBlocks'] );
                $ib_index  = isset( $args['index'] ) ? intval( $args['index'] ) : $ib_count;
                $ib_root   = $this->block_tree_update( $ib_root, $ib_parent, function ( $node ) use ( $ib_new, $ib_index ) {
                    foreach ( $ib_new['blocks'] as $offset => $new_block ) {
                        $node = $this->block_children_insert( $node, $ib_index + $offset, $new_block );
                    }
                    return $node;
                } );
                $this->save_block_root( $ib_post, $ib_root );
                $ib_paths = [];
                foreach ( array_keys( $ib_new['blocks'] ) as $offset ) { $ib_paths[] = implode( '.', array_merge( $ib_parent, [ $ib_index + $offset ] ) ); }
                return [ 'post_id' => $ib_post->ID, 'inserted_paths' => $ib_paths, 'warnings' => $ib_new['warnings'], 'message' => 'Block inserted.' ];

            case 'wp_update_block':
                $ub_post = $this->get_block_post( $args, 'edit' );
                $ub_root = $this->block_root( $ub_post->post_content );
                $ub_path = $this->parse_block_path( $args['path'] ?? '' );
                $ub_new  = $this->parse_new_blocks( $args['block'] ?? '' );
                if ( 1 !== count( $ub_new['blocks'] ) ) throw new \Exception( 'block must contain exactly one block. Use wp_insert_block to add more.' );
                $this->block_at( $ub_root, $ub_path );
                $ub_index = array_pop( $ub_path );
                $ub_root  = $this->block_tree_update( $ub_root, $ub_path, function ( $node ) use ( $ub_index, $ub_new ) {
                    $node['innerBlocks'][ $ub_index ] = $ub_new['blocks'][0];
                    return $node;
                } );
                $this->save_block_root( $ub_post, $ub_root );
                return [ 'post_id' => $ub_post->ID, 'path' => implode( '.', array_merge( $ub_path, [ $ub_index ] ) ), 'warnings' => $ub_new['warnings'], 'message' => 'Block updated.' ];

            case 'wp_move_block':
                $mb_post = $this->get_block_post( $args, 'edit' );
                $mb_root = $this->block_root( $mb_post->post_content );
                $mb_from = $this->parse_block_path( $args['path'] ?? '' );
                $mb_to   = $this->parse_block_path( $args['to_parent_path'] ?? '', true );
                $mb_block = $this->block_at( $mb_root, $mb_from );
                $this->block_at( $mb_root, $mb_to );
                if ( array_slice( $mb_to, 0, count( $mb_from ) ) === $mb_from ) throw new \Exception( 'A block cannot be moved into itself.' );
                $mb_from_parent = $mb_from;
                $mb_from_index  = array_pop( $mb_from_parent );
                $mb_root = $this->block_tree_update( $mb_root, $mb_from_parent, function ( $node ) use ( $mb_from_index ) {
                    return $this->block_children_remove( $node, $mb_from_index );
                } );
                // Removing the block shifts later siblings up by one, which can change the destination's path.
                $mb_depth = count( $mb_from_parent );
                if ( count( $mb_to ) > $mb_depth && array_slice( $mb_to, 0, $mb_depth ) === $mb_from_parent && $mb_to[ $mb_depth ] > $mb_from_index ) {
                    $mb_to[ $mb_depth ]--;
                }
                $mb_count = count( $this->block_at( $mb_root, $mb_to )['innerBlocks'] );
                $mb_index = isset( $args['to_index'] ) ? intval( $args['to_index'] ) : $mb_count;
                $mb_root  = $this->block_tree_update( $mb_root, $mb_to, function ( $node ) use ( $mb_index, $mb_block ) {
                    return $this->block_children_insert( $node, $mb_index, $mb_block );
                } );
                $this->save_block_root( $mb_post, $mb_root );
                return [ 'post_id' => $mb_post->ID, 'new_path' => implode( '.', array_merge( $mb_to, [ $mb_index ] ) ), 'message' => 'Block moved.' ];

            case 'wp_delete_block':
                $db_post = $this->get_block_post( $args, 'edit' );
                $db_root = $this->block_root( $db_post->post_content );
                $db_path = $this->parse_block_path( $args['path'] ?? '' );
                $db_name = $this->block_at( $db_root, $db_path )['blockName'] ?? 'core/freeform';
                $db_index = array_pop( $db_path );
                $db_root  = $this->block_tree_update( $db_root, $db_path, function ( $node ) use ( $db_index ) {
                    return $this->block_children_remove( $node, $db_index );
                } );
                $this->save_block_root( $db_post, $db_root );
                return [ 'post_id' => $db_post->ID, 'removed' => $db_name, 'message' => 'Block removed. The previous content is saved as a revision.' ];

            // ==================== SITE EDITOR ====================
            case 'wp_get_templates':
                $gt_type = $this->template_type_arg( $args );
                $gt_query = [];
                if ( 'wp_template_part' === $gt_type && ! empty( $args['area'] ) ) $gt_query['area'] = sanitize_key( $args['area'] );
                return array_map( function ( $t ) {
                    return [ 'id' => $t->id, 'slug' => $t->slug, 'title' => $t->title, 'description' => $t->description, 'area' => $t->area ?? null, 'source' => $t->source, 'customized' => 'custom' === $t->source, 'has_theme_file' => (bool) $t->has_theme_file, 'post_id' => $t->wp_id ?: null ];
                }, array_values( get_block_templates( $gt_query, $gt_type ) ) );

            case 'wp_get_template':
                $gt1_type = $this->template_type_arg( $args );
                $gt1      = get_block_template( $this->template_id_arg( $args ), $gt1_type );
                if ( ! $gt1 ) throw new \Exception( 'Template not found.' );
                return [ 'id' => $gt1->id, 'slug' => $gt1->slug, 'title' => $gt1->title, 'description' => $gt1->description, 'area' => $gt1->area ?? null, 'source' => $gt1->source, 'customized' => 'custom' === $gt1->source, 'has_theme_file' => (bool) $gt1->has_theme_file, 'content' => $gt1->content ];

            case 'wp_get_global_styles':
                if ( ! current_user_can( 'edit_theme_options' ) ) throw new \Exception( 'Permission denied.' );
                $gs_config = $this->get_user_global_styles();
                $gs_out    = [ 'theme' => get_stylesheet(), 'post_id' => $gs_config['id'], 'styles' => (object) $gs_config['styles'], 'settings' => (object) $gs_config['settings'] ];
                if ( ! empty( $args['include_theme'] ) ) {
                    $gs_theme = \WP_Theme_JSON_Resolver::get_theme_data()->get_raw_data();
                    $gs_out['theme_styles']   = (object) ( $gs_theme['styles'] ?? [] );
                    $gs_out['theme_settings'] = (object) ( $gs_theme['settings'] ?? [] );
                }
                return $gs_out;

            // ==================== WOOCOMMERCE ====================
            case 'wc_get_products':
                if ( ! class_exists( 'WooCommerce' ) ) throw new \Exception( 'WooCommerce is not active.' );
                if ( ! current_user_can( 'edit_products' ) ) throw new \Exception( 'Permission denied.' );
                $wc_q = [ 'limit' => min( intval( $args['per_page'] ?? 10 ), 100 ), 'status' => sanitize_text_field( $args['status'] ?? 'publish' ) ];
                if ( ! empty( $args['search'] ) )   $wc_q['s']        = sanitize_text_field( $args['search'] );
                if ( ! empty( $args['category'] ) ) $wc_q['category'] = [ sanitize_text_field( $args['category'] ) ];
                $wc_products = wc_get_products( $wc_q );
                return array_map( function( $p ) {
                    return [ 'id' => $p->get_id(), 'name' => $p->get_name(), 'status' => $p->get_status(), 'type' => $p->get_type(), 'sku' => $p->get_sku(), 'regular_price' => $p->get_regular_price(), 'sale_price' => $p->get_sale_price(), 'stock_status' => $p->get_stock_status(), 'stock_quantity' => $p->get_stock_quantity(), 'url' => get_permalink( $p->get_id() ) ];
                }, $wc_products );

            case 'wc_create_product':
                if ( ! class_exists( 'WooCommerce' ) ) throw new \Exception( 'WooCommerce is not active.' );
                if ( ! current_user_can( 'edit_products' ) ) throw new \Exception( 'Permission denied.' );
                $wc_p_type   = $this->wc_valid_product_type( $args['type'] ?? 'simple' );
                $wc_p_class  = \WC_Product_Factory::get_classname_from_product_type( $wc_p_type );
                $wc_p        = class_exists( $wc_p_class ) ? new $wc_p_class() : new \WC_Product_Simple();
                $wc_p_status = sanitize_key( $args['status'] ?? 'draft' );
                $this->assert_can_set_post_status( 'product', $wc_p_status );
                $wc_p->set_name( sanitize_text_field( $args['name'] ) );
                $wc_p->set_status( $wc_p_status );
                if ( isset( $args['regular_price'] ) )    $wc_p->set_regular_price( wc_format_decimal( $args['regular_price'] ) );
                if ( isset( $args['sale_price'] ) )       $wc_p->set_sale_price( wc_format_decimal( $args['sale_price'] ) );
                if ( isset( $args['description'] ) )      $wc_p->set_description( wp_kses_post( $args['description'] ) );
                if ( isset( $args['short_description'] ) ) $wc_p->set_short_description( wp_kses_post( $args['short_description'] ) );
                if ( isset( $args['sku'] ) )              $wc_p->set_sku( sanitize_text_field( $args['sku'] ) );
                if ( isset( $args['manage_stock'] ) )     $wc_p->set_manage_stock( (bool) $args['manage_stock'] );
                if ( isset( $args['stock_quantity'] ) )   $wc_p->set_stock_quantity( intval( $args['stock_quantity'] ) );
                $wc_pid = $wc_p->save();
                wp_set_object_terms( $wc_pid, $wc_p_type, 'product_type' );
                wc_delete_product_transients( $wc_pid );
                return [ 'id' => $wc_pid, 'type' => $wc_p_type, 'message' => 'Product created.' ];

            case 'wc_update_product':
                if ( ! class_exists( 'WooCommerce' ) ) throw new \Exception( 'WooCommerce is not active.' );
                if ( ! current_user_can( 'edit_products' ) ) throw new \Exception( 'Permission denied.' );
                $wc_p = wc_get_product( intval( $args['id'] ) );
                if ( ! $wc_p ) throw new \Exception( 'Product not found.' );
                if ( ! current_user_can( 'edit_post', $wc_p->get_id() ) ) throw new \Exception( 'Permission denied.' );
                $wc_up_type = ! empty( $args['type'] ) ? $this->wc_valid_product_type( $args['type'] ) : '';
                if ( isset( $args['name'] ) )             $wc_p->set_name( sanitize_text_field( $args['name'] ) );
                if ( isset( $args['status'] ) ) {
                    $wc_up_status = sanitize_key( $args['status'] );
                    $this->assert_can_set_post_status( 'product', $wc_up_status, $wc_p->get_status() );
                    $wc_p->set_status( $wc_up_status );
                }
                if ( isset( $args['regular_price'] ) )    $wc_p->set_regular_price( wc_format_decimal( $args['regular_price'] ) );
                if ( isset( $args['sale_price'] ) )       $wc_p->set_sale_price( wc_format_decimal( $args['sale_price'] ) );
                if ( isset( $args['description'] ) )      $wc_p->set_description( wp_kses_post( $args['description'] ) );
                if ( isset( $args['short_description'] ) ) $wc_p->set_short_description( wp_kses_post( $args['short_description'] ) );
                if ( isset( $args['sku'] ) )              $wc_p->set_sku( sanitize_text_field( $args['sku'] ) );
                if ( isset( $args['manage_stock'] ) )     $wc_p->set_manage_stock( (bool) $args['manage_stock'] );
                if ( isset( $args['stock_quantity'] ) )   $wc_p->set_stock_quantity( intval( $args['stock_quantity'] ) );
                $wc_p->save();
                if ( $wc_up_type ) {
                    wp_set_object_terms( $wc_p->get_id(), $wc_up_type, 'product_type' );
                    wc_delete_product_transients( $wc_p->get_id() );
                    clean_post_cache( $wc_p->get_id() );
                }
                return [ 'id' => $wc_p->get_id(), 'message' => 'Product updated.' ];

            case 'wc_delete_product':
                if ( ! class_exists( 'WooCommerce' ) ) throw new \Exception( 'WooCommerce is not active.' );
                if ( ! current_user_can( 'delete_products' ) ) throw new \Exception( 'Permission denied.' );
                $wc_p = wc_get_product( intval( $args['id'] ) );
                if ( ! $wc_p ) throw new \Exception( 'Product not found.' );
                if ( ! current_user_can( 'delete_post', $wc_p->get_id() ) ) throw new \Exception( 'Permission denied.' );
                $result = wp_delete_post( $wc_p->get_id(), ! empty( $args['force'] ) );
                if ( ! $result ) throw new \Exception( 'Failed to delete product.' );
                return [ 'message' => empty( $args['force'] ) ? 'Product moved to trash.' : 'Product permanently deleted.' ];

            case 'wc_get_orders':
                if ( ! class_exists( 'WooCommerce' ) ) throw new \Exception( 'WooCommerce is not active.' );
                if ( ! current_user_can( 'edit_shop_orders' ) ) throw new \Exception( 'Permission denied.' );
                $wc_oq = [ 'limit' => min( intval( $args['per_page'] ?? 10 ), 100 ) ];
                if ( ! empty( $args['status'] ) )      $wc_oq['status']      = sanitize_text_field( $args['status'] );
                if ( ! empty( $args['customer_id'] ) ) $wc_oq['customer_id'] = intval( $args['customer_id'] );
                $wc_orders = wc_get_orders( $wc_oq );
                return array_map( function( $o ) {
                    return [ 'id' => $o->get_id(), 'status' => $o->get_status(), 'total' => $o->get_total(), 'currency' => $o->get_currency(), 'customer' => trim( $o->get_billing_first_name() . ' ' . $o->get_billing_last_name() ), 'email' => $o->get_billing_email(), 'date' => $o->get_date_created() ? $o->get_date_created()->date( 'Y-m-d H:i:s' ) : '', 'items_count' => $o->get_item_count() ];
                }, $wc_orders );

            case 'wc_update_order_status':
                if ( ! class_exists( 'WooCommerce' ) ) throw new \Exception( 'WooCommerce is not active.' );
                if ( ! current_user_can( 'edit_shop_orders' ) ) throw new \Exception( 'Permission denied.' );
                $wc_order = wc_get_order( intval( $args['order_id'] ) );
                if ( ! $wc_order ) throw new \Exception( 'Order not found.' );
                // update_status() silently turns an unknown status into "pending"; reject it instead.
                $wc_new_status = 'wc-' === substr( (string) $args['status'], 0, 3 ) ? substr( sanitize_key( $args['status'] ), 3 ) : sanitize_key( $args['status'] );
                if ( ! array_key_exists( 'wc-' . $wc_new_status, wc_get_order_statuses() ) ) throw new \Exception( 'Invalid status. Use one of: ' . esc_html( implode( ', ', array_map( function ( $s ) { return substr( $s, 3 ); }, array_keys( wc_get_order_statuses() ) ) ) ) . '.' );
                $wc_order->update_status( $wc_new_status, sanitize_text_field( $args['note'] ?? '' ) );
                return [ 'order_id' => $wc_order->get_id(), 'status' => $wc_order->get_status(), 'message' => 'Order status updated.' ];

            case 'wc_refund_order':
                if ( ! class_exists( 'WooCommerce' ) ) throw new \Exception( 'WooCommerce is not active.' );
                if ( ! current_user_can( 'edit_shop_orders' ) ) throw new \Exception( 'Permission denied.' );
                $wc_order = wc_get_order( intval( $args['order_id'] ) );
                if ( ! $wc_order ) throw new \Exception( 'Order not found.' );
                $wc_amount = ( isset( $args['amount'] ) && $args['amount'] !== '' ) ? wc_format_decimal( $args['amount'] ) : $wc_order->get_total();
                $wc_refund = wc_create_refund( [ 'order_id' => $wc_order->get_id(), 'amount' => $wc_amount, 'reason' => sanitize_text_field( $args['reason'] ?? '' ) ] );
                if ( is_wp_error( $wc_refund ) ) throw new \Exception( esc_html( $wc_refund->get_error_message() ) );
                return [ 'order_id' => $wc_order->get_id(), 'refund_id' => $wc_refund->get_id(), 'amount' => $wc_amount, 'message' => 'Refund created.' ];

            case 'wc_get_customers':
                if ( ! class_exists( 'WooCommerce' ) ) throw new \Exception( 'WooCommerce is not active.' );
                if ( ! current_user_can( 'list_users' ) ) throw new \Exception( 'Permission denied.' );
                $wc_uargs = [ 'role' => 'customer', 'number' => min( intval( $args['per_page'] ?? 10 ), 100 ) ];
                if ( ! empty( $args['search'] ) ) $wc_uargs['search'] = '*' . sanitize_text_field( $args['search'] ) . '*';
                return array_map( function( $u ) {
                    return [ 'id' => $u->ID, 'name' => $u->display_name, 'email' => $u->user_email, 'registered' => $u->user_registered, 'orders_count' => wc_get_customer_order_count( $u->ID ), 'total_spent' => wc_get_customer_total_spent( $u->ID ) ];
                }, get_users( $wc_uargs ) );

            case 'wc_get_coupons':
                if ( ! class_exists( 'WooCommerce' ) ) throw new \Exception( 'WooCommerce is not active.' );
                if ( ! current_user_can( 'manage_woocommerce' ) ) throw new \Exception( 'Permission denied.' );
                $wc_coupons = get_posts( [ 'post_type' => 'shop_coupon', 'numberposts' => min( intval( $args['per_page'] ?? 20 ), 100 ), 'post_status' => 'publish' ] );
                return array_map( function( $c ) {
                    $wc_c = new \WC_Coupon( $c->ID );
                    return [ 'id' => $c->ID, 'code' => $c->post_title, 'discount_type' => $wc_c->get_discount_type(), 'amount' => $wc_c->get_amount(), 'expiry_date' => $wc_c->get_date_expires() ? $wc_c->get_date_expires()->date( 'Y-m-d' ) : null, 'usage_count' => $wc_c->get_usage_count(), 'usage_limit' => $wc_c->get_usage_limit() ];
                }, $wc_coupons );

            case 'wc_create_coupon':
                if ( ! class_exists( 'WooCommerce' ) ) throw new \Exception( 'WooCommerce is not active.' );
                if ( ! current_user_can( 'manage_woocommerce' ) ) throw new \Exception( 'Permission denied.' );
                $wc_code = sanitize_text_field( strtolower( $args['code'] ) );
                if ( wc_get_coupon_id_by_code( $wc_code ) ) throw new \Exception( 'Coupon code already exists.' );
                $wc_coupon = new \WC_Coupon();
                $wc_coupon->set_code( $wc_code );
                $wc_coupon->set_discount_type( sanitize_text_field( $args['discount_type'] ) );
                $wc_coupon->set_amount( wc_format_decimal( $args['amount'] ) );
                if ( ! empty( $args['expiry_date'] ) )    $wc_coupon->set_date_expires( sanitize_text_field( $args['expiry_date'] ) );
                if ( isset( $args['usage_limit'] ) )      $wc_coupon->set_usage_limit( intval( $args['usage_limit'] ) );
                if ( isset( $args['individual_use'] ) )   $wc_coupon->set_individual_use( (bool) $args['individual_use'] );
                if ( isset( $args['free_shipping'] ) )    $wc_coupon->set_free_shipping( (bool) $args['free_shipping'] );
                $wc_cid = $wc_coupon->save();
                return [ 'id' => $wc_cid, 'code' => $wc_code, 'message' => 'Coupon created.' ];

            case 'wc_get_inventory':
                if ( ! class_exists( 'WooCommerce' ) ) throw new \Exception( 'WooCommerce is not active.' );
                if ( ! current_user_can( 'edit_products' ) ) throw new \Exception( 'Permission denied.' );
                $wc_inv_products = wc_get_products( [ 'limit' => min( intval( $args['per_page'] ?? 50 ), 200 ), 'status' => 'publish' ] );
                $wc_threshold    = absint( get_option( 'woocommerce_notify_low_stock_amount', 2 ) );
                $wc_low_only     = ! empty( $args['low_stock_only'] );
                $wc_inv_result   = [];
                foreach ( $wc_inv_products as $wc_ip ) {
                    if ( ! $wc_ip->managing_stock() ) continue;
                    $wc_qty = (int) $wc_ip->get_stock_quantity();
                    if ( $wc_low_only && $wc_qty > $wc_threshold ) continue;
                    $wc_inv_result[] = [ 'id' => $wc_ip->get_id(), 'name' => $wc_ip->get_name(), 'sku' => $wc_ip->get_sku(), 'stock_quantity' => $wc_qty, 'stock_status' => $wc_ip->get_stock_status(), 'low_stock' => $wc_qty <= $wc_threshold ];
                }
                return $wc_inv_result;

            case 'wc_update_stock':
                if ( ! class_exists( 'WooCommerce' ) ) throw new \Exception( 'WooCommerce is not active.' );
                if ( ! current_user_can( 'edit_products' ) ) throw new \Exception( 'Permission denied.' );
                $wc_p = wc_get_product( intval( $args['product_id'] ) );
                if ( ! $wc_p ) throw new \Exception( 'Product not found.' );
                if ( ! current_user_can( 'edit_post', $wc_p->get_parent_id() ?: $wc_p->get_id() ) ) throw new \Exception( 'Permission denied.' );
                $wc_qty  = intval( $args['stock_quantity'] );
                $wc_op   = sanitize_text_field( $args['operation'] ?? 'set' );
                $wc_prev = (int) $wc_p->get_stock_quantity();
                $wc_new  = $wc_op === 'increase' ? $wc_prev + $wc_qty : ( $wc_op === 'decrease' ? max( 0, $wc_prev - $wc_qty ) : $wc_qty );
                $wc_p->set_manage_stock( true );
                $wc_p->set_stock_quantity( $wc_new );
                $wc_p->set_stock_status( $wc_new > 0 ? 'instock' : 'outofstock' );
                $wc_p->save();
                return [ 'product_id' => $wc_p->get_id(), 'previous_quantity' => $wc_prev, 'new_quantity' => $wc_new, 'message' => 'Stock updated.' ];

            // ==================== ADVANCED CUSTOM FIELDS ====================
            case 'wp_get_acf_fields':
                if ( ! function_exists( 'get_fields' ) ) throw new \Exception( 'Advanced Custom Fields is not active.' );
                if ( ! current_user_can( 'edit_posts' ) ) throw new \Exception( 'Permission denied.' );
                $acf_pid = intval( $args['post_id'] );
                $this->get_readable_post( $acf_pid );
                $acf_fields = get_fields( $acf_pid );
                return [ 'post_id' => $acf_pid, 'fields' => $acf_fields ? $this->redact_sensitive_keys( $acf_fields ) : [] ];

            case 'wp_update_acf_field':
                if ( ! function_exists( 'update_field' ) ) throw new \Exception( 'Advanced Custom Fields is not active.' );
                $acf_pid  = intval( $args['post_id'] );
                $acf_name = sanitize_text_field( $args['field_name'] );
                if ( ! get_post( $acf_pid ) ) throw new \Exception( 'Post not found.' );
                if ( $this->is_blocked_post_type( get_post_type( $acf_pid ) ) ) throw new \Exception( 'Meta operations on this post type are not allowed.' );
                if ( ! current_user_can( 'edit_post', $acf_pid ) ) throw new \Exception( 'Permission denied.' );
                // Only real ACF fields: update_field() with an unknown name writes raw post meta under that name,
                // which would bypass the protected-meta rules (for example "_wp_attached_file").
                $acf_field_obj = function_exists( 'get_field_object' ) ? get_field_object( $acf_name, $acf_pid, false, false ) : false;
                if ( ! is_array( $acf_field_obj ) || empty( $acf_field_obj['key'] ) || empty( $acf_field_obj['name'] ) ) throw new \Exception( 'ACF field not found for this post.' );
                $this->assert_meta_write_allowed( 'post', $acf_pid, $this->require_meta_key( $acf_field_obj['name'] ), 'edit' );
                $acf_field_type = $acf_field_obj['type'] ?? '';
                $acf_value      = $this->sanitize_acf_value( $args['value'], $acf_field_type );
                $acf_result     = update_field( $acf_name, $acf_value, $acf_pid );
                if ( $acf_result === false ) throw new \Exception( 'ACF field not found or value unchanged.' );
                return [ 'post_id' => $acf_pid, 'field_name' => $acf_name, 'message' => 'ACF field updated.' ];

            case 'wp_get_acf_field_groups':
                if ( ! function_exists( 'acf_get_field_groups' ) ) throw new \Exception( 'Advanced Custom Fields is not active.' );
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                $acf_groups = acf_get_field_groups();
                return array_map( function( $g ) {
                    return [
                        'key'    => $g['key'],
                        'title'  => $g['title'],
                        'active' => (bool) ( $g['active'] ?? true ),
                        'fields' => array_map( function( $f ) {
                            return [ 'key' => $f['key'], 'label' => $f['label'], 'name' => $f['name'], 'type' => $f['type'] ];
                        }, acf_get_fields( $g['key'] ) ?: [] ),
                    ];
                }, $acf_groups );

            // ==================== GRAVITY FORMS ====================
            case 'gf_get_forms':
                if ( ! class_exists( 'GFAPI' ) ) throw new \Exception( 'Gravity Forms is not active.' );
                if ( ! current_user_can( 'manage_options' ) && ! current_user_can( 'gform_full_access' ) ) throw new \Exception( 'Permission denied.' );
                $gf_forms = \GFAPI::get_forms( ! empty( $args['active_only'] ) );
                if ( is_wp_error( $gf_forms ) ) throw new \Exception( esc_html( $gf_forms->get_error_message() ) );
                return array_map( function( $f ) {
                    return [ 'id' => $f['id'], 'title' => $f['title'], 'entry_count' => \GFAPI::count_entries( $f['id'] ), 'date_created' => $f['date_created'], 'is_active' => (bool) $f['is_active'] ];
                }, $gf_forms );

            case 'gf_get_entries':
                if ( ! class_exists( 'GFAPI' ) ) throw new \Exception( 'Gravity Forms is not active.' );
                if ( ! current_user_can( 'manage_options' ) && ! current_user_can( 'gform_full_access' ) ) throw new \Exception( 'Permission denied.' );
                $gf_entries = \GFAPI::get_entries(
                    intval( $args['form_id'] ),
                    [ 'status' => sanitize_text_field( $args['status'] ?? 'active' ) ],
                    null,
                    [ 'offset' => 0, 'page_size' => min( intval( $args['per_page'] ?? 20 ), 100 ) ]
                );
                if ( is_wp_error( $gf_entries ) ) throw new \Exception( esc_html( $gf_entries->get_error_message() ) );
                return array_map( function( $e ) {
                    $clean = [];
                    foreach ( $e as $ek => $ev ) { if ( strpos( (string) $ek, '_' ) !== 0 ) $clean[ $ek ] = $ev; }
                    return $clean;
                }, $gf_entries );

            // ==================== CACHE PURGE ====================
            case 'wp_purge_cache':
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                $pc_purged = [];
                if ( function_exists( 'rocket_clean_domain' ) )   { rocket_clean_domain();       $pc_purged[] = 'WP Rocket'; }
                if ( function_exists( 'w3tc_flush_all' ) )         { w3tc_flush_all();             $pc_purged[] = 'W3 Total Cache'; }
                if ( function_exists( 'wp_cache_clear_cache' ) )   { wp_cache_clear_cache();       $pc_purged[] = 'WP Super Cache'; }
                if ( class_exists( 'LiteSpeed\Purge' ) )           { do_action( 'litespeed_purge_all' ); $pc_purged[] = 'LiteSpeed Cache'; } // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
                if ( class_exists( 'autoptimizeCache' ) )          { \autoptimizeCache::clearall(); $pc_purged[] = 'Autoptimize'; }
                wp_cache_flush();
                $pc_purged[] = 'WP Object Cache';
                return [ 'message' => 'Cache purged.', 'purged' => $pc_purged ];

            // ==================== WOOCOMMERCE EXTENDED: VARIATIONS ====================
            case 'wc_get_product_variations':
                if ( ! class_exists( 'WooCommerce' ) ) throw new \Exception( 'WooCommerce is not active.' );
                if ( ! current_user_can( 'edit_products' ) ) throw new \Exception( 'Permission denied.' );
                $wcv_pid  = intval( $args['product_id'] );
                $wcv_per  = intval( $args['per_page'] ?? 20 );
                $wcv_prod = wc_get_product( $wcv_pid );
                if ( ! $wcv_prod ) throw new \Exception( "Product {$wcv_pid} not found." );
                if ( ! $wcv_prod->is_type( 'variable' ) ) throw new \Exception( "Product {$wcv_pid} is not a variable product." );
                $wcv_ids  = $wcv_prod->get_children();
                $wcv_list = [];
                foreach ( array_slice( $wcv_ids, 0, $wcv_per ) as $wcv_vid ) {
                    $wcv_v = wc_get_product( $wcv_vid );
                    if ( ! $wcv_v ) continue;
                    $wcv_attrs = [];
                    foreach ( $wcv_v->get_variation_attributes() as $k => $val ) {
                        $wcv_attrs[ str_replace( 'attribute_', '', $k ) ] = $val;
                    }
                    $wcv_list[] = [
                        'id'            => $wcv_v->get_id(),
                        'sku'           => $wcv_v->get_sku(),
                        'status'        => $wcv_v->get_status(),
                        'regular_price' => $wcv_v->get_regular_price(),
                        'sale_price'    => $wcv_v->get_sale_price(),
                        'stock_qty'     => $wcv_v->get_stock_quantity(),
                        'manage_stock'  => $wcv_v->get_manage_stock(),
                        'attributes'    => $wcv_attrs,
                    ];
                }
                return [ 'product_id' => $wcv_pid, 'total' => count( $wcv_ids ), 'variations' => $wcv_list ];

            case 'wc_get_variation':
                if ( ! class_exists( 'WooCommerce' ) ) throw new \Exception( 'WooCommerce is not active.' );
                if ( ! current_user_can( 'edit_products' ) ) throw new \Exception( 'Permission denied.' );
                $wgv_vid = intval( $args['variation_id'] );
                $wgv_v   = wc_get_product( $wgv_vid );
                if ( ! $wgv_v || ! $wgv_v->is_type( 'variation' ) ) throw new \Exception( "Variation {$wgv_vid} not found." );
                $wgv_attrs = [];
                foreach ( $wgv_v->get_variation_attributes() as $k => $val ) {
                    $wgv_attrs[ str_replace( 'attribute_', '', $k ) ] = $val;
                }
                return [
                    'id'            => $wgv_v->get_id(),
                    'parent_id'     => $wgv_v->get_parent_id(),
                    'sku'           => $wgv_v->get_sku(),
                    'status'        => $wgv_v->get_status(),
                    'regular_price' => $wgv_v->get_regular_price(),
                    'sale_price'    => $wgv_v->get_sale_price(),
                    'stock_qty'     => $wgv_v->get_stock_quantity(),
                    'manage_stock'  => $wgv_v->get_manage_stock(),
                    'weight'        => $wgv_v->get_weight(),
                    'attributes'    => $wgv_attrs,
                ];

            case 'wc_create_variation':
                if ( ! class_exists( 'WooCommerce' ) ) throw new \Exception( 'WooCommerce is not active.' );
                if ( ! current_user_can( 'edit_products' ) ) throw new \Exception( 'Permission denied.' );
                $wcr_pid  = intval( $args['product_id'] );
                $wcr_prod = wc_get_product( $wcr_pid );
                if ( ! $wcr_prod || ! $wcr_prod->is_type( 'variable' ) ) throw new \Exception( "Variable product {$wcr_pid} not found." );
                if ( ! current_user_can( 'edit_post', $wcr_pid ) ) throw new \Exception( 'Permission denied.' );
                $wcr_post = wp_insert_post( [
                    'post_title'  => 'Product #' . $wcr_pid . ' Variation',
                    'post_status' => 'publish',
                    'post_parent' => $wcr_pid,
                    'post_type'   => 'product_variation',
                ] );
                if ( is_wp_error( $wcr_post ) ) throw new \Exception( $wcr_post->get_error_message() );
                $wcr_v = new \WC_Product_Variation( $wcr_post );
                if ( isset( $args['regular_price'] ) ) $wcr_v->set_regular_price( wc_format_decimal( $args['regular_price'] ) );
                if ( isset( $args['sale_price'] ) )    $wcr_v->set_sale_price( wc_format_decimal( $args['sale_price'] ) );
                if ( isset( $args['sku'] ) )            $wcr_v->set_sku( sanitize_text_field( $args['sku'] ) );
                if ( isset( $args['manage_stock'] ) )   $wcr_v->set_manage_stock( (bool) $args['manage_stock'] );
                if ( isset( $args['stock_quantity'] ) ) $wcr_v->set_stock_quantity( intval( $args['stock_quantity'] ) );
                if ( ! empty( $args['attributes'] ) && is_array( $args['attributes'] ) ) {
                    $wcr_vattrs = [];
                    foreach ( $args['attributes'] as $wcr_a ) {
                        if ( ! empty( $wcr_a['name'] ) ) {
                            [ $wcr_key, $wcr_val ] = $this->resolve_variation_attribute_value( $wcr_prod, $wcr_a['name'], $wcr_a['option'] ?? '' );
                            $wcr_vattrs[ $wcr_key ] = $wcr_val;
                        }
                    }
                    $wcr_v->set_attributes( $wcr_vattrs );
                }
                $wcr_v->save();
                return [ 'variation_id' => $wcr_post, 'product_id' => $wcr_pid, 'message' => 'Variation created.' ];

            case 'wc_update_variation':
                if ( ! class_exists( 'WooCommerce' ) ) throw new \Exception( 'WooCommerce is not active.' );
                if ( ! current_user_can( 'edit_products' ) ) throw new \Exception( 'Permission denied.' );
                $wuv_vid = intval( $args['variation_id'] );
                $wuv_v   = wc_get_product( $wuv_vid );
                if ( ! $wuv_v || ! $wuv_v->is_type( 'variation' ) ) throw new \Exception( "Variation {$wuv_vid} not found." );
                if ( ! current_user_can( 'edit_post', $wuv_v->get_parent_id() ) ) throw new \Exception( 'Permission denied.' );
                // Variations are either enabled (publish) or disabled (private), as in the product editor.
                if ( isset( $args['status'] ) && ! in_array( $args['status'], [ 'publish', 'private' ], true ) ) throw new \Exception( 'status must be publish (enabled) or private (disabled).' );
                if ( isset( $args['regular_price'] ) )  $wuv_v->set_regular_price( wc_format_decimal( $args['regular_price'] ) );
                if ( isset( $args['sale_price'] ) )     $wuv_v->set_sale_price( wc_format_decimal( $args['sale_price'] ) );
                if ( isset( $args['sku'] ) )             $wuv_v->set_sku( sanitize_text_field( $args['sku'] ) );
                if ( isset( $args['manage_stock'] ) )   $wuv_v->set_manage_stock( (bool) $args['manage_stock'] );
                if ( isset( $args['stock_quantity'] ) ) $wuv_v->set_stock_quantity( intval( $args['stock_quantity'] ) );
                if ( isset( $args['status'] ) )          $wuv_v->set_status( sanitize_key( $args['status'] ) );
                if ( ! empty( $args['attributes'] ) && is_array( $args['attributes'] ) ) {
                    $wuv_parent = wc_get_product( $wuv_v->get_parent_id() );
                    if ( ! $wuv_parent ) throw new \Exception( 'Parent product for variation ' . $wuv_vid . ' not found.' );
                    $wuv_attrs = [];
                    foreach ( $args['attributes'] as $wuv_a ) {
                        if ( ! empty( $wuv_a['name'] ) ) {
                            [ $wuv_key, $wuv_val ] = $this->resolve_variation_attribute_value( $wuv_parent, $wuv_a['name'], $wuv_a['option'] ?? '' );
                            $wuv_attrs[ $wuv_key ] = $wuv_val;
                        }
                    }
                    $wuv_v->set_attributes( $wuv_attrs );
                }
                $wuv_v->save();
                return [ 'variation_id' => $wuv_vid, 'message' => 'Variation updated.' ];

            case 'wc_delete_variation':
                if ( ! class_exists( 'WooCommerce' ) ) throw new \Exception( 'WooCommerce is not active.' );
                if ( ! current_user_can( 'delete_products' ) ) throw new \Exception( 'Permission denied.' );
                $wdv_vid = intval( $args['variation_id'] );
                $wdv_v   = wc_get_product( $wdv_vid );
                if ( ! $wdv_v || ! $wdv_v->is_type( 'variation' ) ) throw new \Exception( "Variation {$wdv_vid} not found." );
                if ( ! current_user_can( 'edit_post', $wdv_v->get_parent_id() ) ) throw new \Exception( 'Permission denied.' );
                $wdv_force = ! empty( $args['force'] );
                if ( ! wp_delete_post( $wdv_vid, $wdv_force ) ) throw new \Exception( "Failed to delete variation {$wdv_vid}." );
                return [ 'deleted' => true, 'variation_id' => $wdv_vid, 'force' => $wdv_force ];

            case 'wc_batch_update_variations':
                if ( ! class_exists( 'WooCommerce' ) ) throw new \Exception( 'WooCommerce is not active.' );
                if ( ! current_user_can( 'edit_products' ) ) throw new \Exception( 'Permission denied.' );
                $wbv_pid  = intval( $args['product_id'] );
                $wbv_upds = $args['updates'] ?? [];
                if ( ! is_array( $wbv_upds ) || empty( $wbv_upds ) ) throw new \Exception( 'updates must be a non-empty array.' );
                if ( count( $wbv_upds ) > 100 ) throw new \Exception( 'At most 100 variations can be updated per call.' );
                $wbv_prod = wc_get_product( $wbv_pid );
                if ( ! $wbv_prod || ! $wbv_prod->is_type( 'variable' ) ) throw new \Exception( "Variable product {$wbv_pid} not found." );
                if ( ! current_user_can( 'edit_post', $wbv_pid ) ) throw new \Exception( 'Permission denied.' );
                $wbv_results = [];
                foreach ( $wbv_upds as $wbv_u ) {
                    $wbv_vid = is_array( $wbv_u ) ? intval( $wbv_u['variation_id'] ?? 0 ) : 0;
                    if ( ! $wbv_vid ) { $wbv_results[] = [ 'error' => 'Missing variation_id' ]; continue; }
                    $wbv_v = wc_get_product( $wbv_vid );
                    // Only variations of the product named in product_id.
                    if ( ! $wbv_v || ! $wbv_v->is_type( 'variation' ) || $wbv_v->get_parent_id() !== $wbv_pid ) { $wbv_results[] = [ 'variation_id' => $wbv_vid, 'error' => 'Not found in this product' ]; continue; }
                    if ( isset( $wbv_u['status'] ) && ! in_array( $wbv_u['status'], [ 'publish', 'private' ], true ) ) { $wbv_results[] = [ 'variation_id' => $wbv_vid, 'error' => 'status must be publish or private' ]; continue; }
                    if ( isset( $wbv_u['regular_price'] ) )  $wbv_v->set_regular_price( wc_format_decimal( $wbv_u['regular_price'] ) );
                    if ( isset( $wbv_u['sale_price'] ) )     $wbv_v->set_sale_price( wc_format_decimal( $wbv_u['sale_price'] ) );
                    if ( isset( $wbv_u['stock_quantity'] ) ) $wbv_v->set_stock_quantity( intval( $wbv_u['stock_quantity'] ) );
                    if ( isset( $wbv_u['manage_stock'] ) )   $wbv_v->set_manage_stock( (bool) $wbv_u['manage_stock'] );
                    if ( isset( $wbv_u['status'] ) )          $wbv_v->set_status( sanitize_key( $wbv_u['status'] ) );
                    $wbv_v->save();
                    $wbv_results[] = [ 'variation_id' => $wbv_vid, 'updated' => true ];
                }
                return [ 'product_id' => $wbv_pid, 'results' => $wbv_results ];

            // ==================== WOOCOMMERCE EXTENDED: ATTRIBUTES ====================
            case 'wc_get_product_attributes':
                if ( ! class_exists( 'WooCommerce' ) ) throw new \Exception( 'WooCommerce is not active.' );
                if ( ! current_user_can( 'manage_woocommerce' ) ) throw new \Exception( 'Permission denied.' );
                $wpa_list = [];
                foreach ( wc_get_attribute_taxonomies() as $wpa_tax ) {
                    $wpa_list[] = [
                        'id'           => intval( $wpa_tax->attribute_id ),
                        'name'         => $wpa_tax->attribute_label,
                        'slug'         => $wpa_tax->attribute_name,
                        'type'         => $wpa_tax->attribute_type,
                        'order_by'     => $wpa_tax->attribute_orderby,
                        'has_archives' => (bool) $wpa_tax->attribute_public,
                        'taxonomy'     => 'pa_' . $wpa_tax->attribute_name,
                    ];
                }
                return [ 'attributes' => $wpa_list, 'total' => count( $wpa_list ) ];

            case 'wc_create_product_attribute':
                if ( ! class_exists( 'WooCommerce' ) ) throw new \Exception( 'WooCommerce is not active.' );
                if ( ! current_user_can( 'manage_woocommerce' ) ) throw new \Exception( 'Permission denied.' );
                $wca_name = sanitize_text_field( $args['name'] ?? '' );
                if ( ! $wca_name ) throw new \Exception( 'Attribute name is required.' );
                $wca_slug = sanitize_title( $args['slug'] ?? $wca_name );
                $wca_id   = wc_create_attribute( [
                    'name'         => $wca_name,
                    'slug'         => $wca_slug,
                    'type'         => sanitize_key( $args['type'] ?? 'select' ),
                    'order_by'     => sanitize_key( $args['order_by'] ?? 'menu_order' ),
                    'has_archives' => ! empty( $args['has_archives'] ),
                ] );
                if ( is_wp_error( $wca_id ) ) throw new \Exception( $wca_id->get_error_message() );
                return [ 'attribute_id' => $wca_id, 'name' => $wca_name, 'slug' => $wca_slug, 'taxonomy' => 'pa_' . $wca_slug ];

            case 'wc_delete_product_attribute':
                if ( ! class_exists( 'WooCommerce' ) ) throw new \Exception( 'WooCommerce is not active.' );
                if ( ! current_user_can( 'manage_woocommerce' ) ) throw new \Exception( 'Permission denied.' );
                $wda_id   = intval( $args['attribute_id'] );
                $wda_attr = wc_get_attribute( $wda_id );
                if ( ! $wda_attr ) throw new \Exception( "Attribute {$wda_id} not found." );
                $wda_ok = wc_delete_attribute( $wda_id );
                if ( ! $wda_ok ) throw new \Exception( "Failed to delete attribute {$wda_id}." );
                return [ 'deleted' => true, 'attribute_id' => $wda_id ];

            case 'wc_get_attribute_terms':
                if ( ! class_exists( 'WooCommerce' ) ) throw new \Exception( 'WooCommerce is not active.' );
                if ( ! current_user_can( 'manage_woocommerce' ) ) throw new \Exception( 'Permission denied.' );
                $wat_id  = intval( $args['attribute_id'] );
                $wat_attr = wc_get_attribute( $wat_id );
                if ( ! $wat_attr ) throw new \Exception( "Attribute {$wat_id} not found." );
                $wat_terms = get_terms( [ 'taxonomy' => $wat_attr->slug, 'hide_empty' => false ] );
                if ( is_wp_error( $wat_terms ) ) throw new \Exception( $wat_terms->get_error_message() );
                $wat_list = [];
                foreach ( $wat_terms as $wat_t ) {
                    $wat_list[] = [
                        'id'          => $wat_t->term_id,
                        'name'        => $wat_t->name,
                        'slug'        => $wat_t->slug,
                        'description' => $wat_t->description,
                        'count'       => $wat_t->count,
                    ];
                }
                return [ 'attribute_id' => $wat_id, 'attribute_name' => $wat_attr->name, 'taxonomy' => $wat_attr->slug, 'terms' => $wat_list ];

            case 'wc_set_product_attributes':
                if ( ! class_exists( 'WooCommerce' ) ) throw new \Exception( 'WooCommerce is not active.' );
                if ( ! current_user_can( 'edit_products' ) ) throw new \Exception( 'Permission denied.' );
                $wsa_pid  = intval( $args['product_id'] );
                $wsa_prod = wc_get_product( $wsa_pid );
                if ( ! $wsa_prod ) throw new \Exception( "Product {$wsa_pid} not found." );
                $wsa_input = $args['attributes'] ?? [];
                if ( ! is_array( $wsa_input ) ) throw new \Exception( 'attributes must be an array.' );
                $wsa_attrs = [];
                foreach ( $wsa_input as $wsa_d ) {
                    $wsa_a = new \WC_Product_Attribute();
                    $wsa_attr_id = intval( $wsa_d['id'] ?? 0 );
                    if ( $wsa_attr_id > 0 ) {
                        $wsa_global = wc_get_attribute( $wsa_attr_id );
                        if ( ! $wsa_global ) continue;
                        $wsa_a->set_id( $wsa_attr_id );
                        $wsa_a->set_name( $wsa_global->slug );
                        $wsa_term_ids = [];
                        foreach ( array_map( 'sanitize_text_field', $wsa_d['options'] ?? [] ) as $wsa_opt ) {
                            $wsa_term = get_term_by( 'name', $wsa_opt, $wsa_global->slug ) ?: get_term_by( 'slug', $wsa_opt, $wsa_global->slug );
                            if ( $wsa_term ) $wsa_term_ids[] = $wsa_term->term_id;
                        }
                        $wsa_a->set_options( $wsa_term_ids );
                    } else {
                        $wsa_a->set_id( 0 );
                        $wsa_a->set_name( sanitize_text_field( $wsa_d['name'] ?? '' ) );
                        $wsa_a->set_options( array_map( 'sanitize_text_field', $wsa_d['options'] ?? [] ) );
                    }
                    $wsa_a->set_visible( ! empty( $wsa_d['visible'] ) );
                    $wsa_a->set_variation( ! empty( $wsa_d['variation'] ) );
                    $wsa_attrs[] = $wsa_a;
                }
                $wsa_prod->set_attributes( $wsa_attrs );
                $wsa_prod->save();
                return [ 'product_id' => $wsa_pid, 'attributes_set' => count( $wsa_attrs ), 'message' => 'Attributes updated.' ];

            // ==================== WOOCOMMERCE EXTENDED: SINGLE ORDER + COUPON CRUD ====================
            case 'wc_get_order':
                if ( ! class_exists( 'WooCommerce' ) ) throw new \Exception( 'WooCommerce is not active.' );
                // Full order details (addresses, phone, email) need the same access as the Orders screen, not just reports.
                if ( ! current_user_can( 'edit_shop_orders' ) ) throw new \Exception( 'Permission denied.' );
                $wgo_order = wc_get_order( intval( $args['order_id'] ) );
                if ( ! $wgo_order || ! $wgo_order instanceof \WC_Order || $wgo_order instanceof \WC_Order_Refund ) throw new \Exception( 'Order not found.' );
                $wgo_items = [];
                foreach ( $wgo_order->get_items() as $wgo_iid => $wgo_item ) {
                    $wgo_items[] = [
                        'id'         => $wgo_iid,
                        'name'       => $wgo_item->get_name(),
                        'product_id' => $wgo_item->get_product_id(),
                        'qty'        => $wgo_item->get_quantity(),
                        'subtotal'   => $wgo_item->get_subtotal(),
                        'total'      => $wgo_item->get_total(),
                    ];
                }
                $wgo_shipping = [];
                foreach ( $wgo_order->get_items( 'shipping' ) as $wgo_s ) {
                    $wgo_shipping[] = [ 'method' => $wgo_s->get_method_title(), 'total' => $wgo_s->get_total() ];
                }
                return [
                    'id'             => $wgo_order->get_id(),
                    'status'         => $wgo_order->get_status(),
                    'currency'       => $wgo_order->get_currency(),
                    'total'          => $wgo_order->get_total(),
                    'subtotal'       => $wgo_order->get_subtotal(),
                    'total_tax'      => $wgo_order->get_total_tax(),
                    'shipping_total' => $wgo_order->get_shipping_total(),
                    'discount_total' => $wgo_order->get_discount_total(),
                    'payment_method' => $wgo_order->get_payment_method_title(),
                    'date_created'   => $wgo_order->get_date_created() ? $wgo_order->get_date_created()->date( 'c' ) : null,
                    'date_modified'  => $wgo_order->get_date_modified() ? $wgo_order->get_date_modified()->date( 'c' ) : null,
                    'customer_id'    => $wgo_order->get_customer_id(),
                    'customer_note'  => $wgo_order->get_customer_note(),
                    'billing'        => [
                        'first_name' => $wgo_order->get_billing_first_name(),
                        'last_name'  => $wgo_order->get_billing_last_name(),
                        'email'      => $wgo_order->get_billing_email(),
                        'phone'      => $wgo_order->get_billing_phone(),
                        'address_1'  => $wgo_order->get_billing_address_1(),
                        'city'       => $wgo_order->get_billing_city(),
                        'country'    => $wgo_order->get_billing_country(),
                    ],
                    'shipping'       => [
                        'first_name' => $wgo_order->get_shipping_first_name(),
                        'last_name'  => $wgo_order->get_shipping_last_name(),
                        'address_1'  => $wgo_order->get_shipping_address_1(),
                        'city'       => $wgo_order->get_shipping_city(),
                        'country'    => $wgo_order->get_shipping_country(),
                    ],
                    'line_items'     => $wgo_items,
                    'shipping_lines' => $wgo_shipping,
                ];

            case 'wc_get_coupon':
                if ( ! class_exists( 'WooCommerce' ) ) throw new \Exception( 'WooCommerce is not active.' );
                if ( ! current_user_can( 'manage_woocommerce' ) ) throw new \Exception( 'Permission denied.' );
                if ( ! empty( $args['id'] ) ) {
                    $wgc_post = get_post( intval( $args['id'] ) );
                    if ( ! $wgc_post || $wgc_post->post_type !== 'shop_coupon' ) throw new \Exception( 'Coupon not found.' );
                    $wgc_c = new \WC_Coupon( $wgc_post->ID );
                } elseif ( ! empty( $args['code'] ) ) {
                    $wgc_c = new \WC_Coupon( sanitize_text_field( $args['code'] ) );
                    if ( ! $wgc_c->get_id() ) throw new \Exception( 'Coupon not found.' );
                } else {
                    throw new \Exception( 'Provide id or code.' );
                }
                return [
                    'id'             => $wgc_c->get_id(),
                    'code'           => $wgc_c->get_code(),
                    'discount_type'  => $wgc_c->get_discount_type(),
                    'amount'         => $wgc_c->get_amount(),
                    'expiry_date'    => $wgc_c->get_date_expires() ? $wgc_c->get_date_expires()->date( 'Y-m-d' ) : null,
                    'usage_limit'    => $wgc_c->get_usage_limit(),
                    'usage_count'    => $wgc_c->get_usage_count(),
                    'individual_use' => $wgc_c->get_individual_use(),
                    'free_shipping'  => $wgc_c->get_free_shipping(),
                    'minimum_amount' => $wgc_c->get_minimum_amount(),
                    'maximum_amount' => $wgc_c->get_maximum_amount(),
                ];

            case 'wc_update_coupon':
                if ( ! class_exists( 'WooCommerce' ) ) throw new \Exception( 'WooCommerce is not active.' );
                if ( ! current_user_can( 'manage_woocommerce' ) ) throw new \Exception( 'Permission denied.' );
                $wuc_id = intval( $args['id'] );
                $wuc_c  = new \WC_Coupon( $wuc_id );
                if ( ! $wuc_c->get_id() ) throw new \Exception( "Coupon {$wuc_id} not found." );
                if ( isset( $args['code'] ) ) {
                    $wuc_code = wc_format_coupon_code( sanitize_text_field( $args['code'] ) );
                    if ( '' === $wuc_code ) throw new \Exception( 'code cannot be empty.' );
                    $wuc_dupe = wc_get_coupon_id_by_code( $wuc_code, $wuc_id );
                    if ( $wuc_dupe ) throw new \Exception( esc_html( "Another coupon already uses the code '{$wuc_code}'." ) );
                    $wuc_c->set_code( $wuc_code );
                }
                if ( isset( $args['discount_type'] ) ) {
                    $wuc_type = sanitize_key( $args['discount_type'] );
                    if ( ! array_key_exists( $wuc_type, wc_get_coupon_types() ) ) throw new \Exception( 'Invalid discount_type. Use one of: ' . esc_html( implode( ', ', array_keys( wc_get_coupon_types() ) ) ) . '.' );
                    $wuc_c->set_discount_type( $wuc_type );
                }
                if ( isset( $args['amount'] ) )          $wuc_c->set_amount( wc_format_decimal( $args['amount'] ) );
                if ( isset( $args['expiry_date'] ) )    $wuc_c->set_date_expires( strtotime( $args['expiry_date'] ) ?: null );
                if ( isset( $args['usage_limit'] ) )    $wuc_c->set_usage_limit( intval( $args['usage_limit'] ) );
                if ( isset( $args['individual_use'] ) ) $wuc_c->set_individual_use( (bool) $args['individual_use'] );
                if ( isset( $args['free_shipping'] ) )  $wuc_c->set_free_shipping( (bool) $args['free_shipping'] );
                $wuc_c->save();
                return [ 'id' => $wuc_c->get_id(), 'code' => $wuc_c->get_code(), 'message' => 'Coupon updated.' ];

            case 'wc_delete_coupon':
                if ( ! class_exists( 'WooCommerce' ) ) throw new \Exception( 'WooCommerce is not active.' );
                if ( ! current_user_can( 'manage_woocommerce' ) ) throw new \Exception( 'Permission denied.' );
                $wdc_id    = intval( $args['id'] );
                $wdc_c     = new \WC_Coupon( $wdc_id );
                if ( ! $wdc_c->get_id() ) throw new \Exception( "Coupon {$wdc_id} not found." );
                $wdc_force = ! empty( $args['force'] );
                if ( ! wp_delete_post( $wdc_id, $wdc_force ) ) throw new \Exception( "Failed to delete coupon {$wdc_id}." );
                return [ 'deleted' => true, 'id' => $wdc_id, 'force' => $wdc_force ];

            // ==================== ELEMENTOR ====================
            case 'elementor_list_templates':
                if ( ! post_type_exists( 'elementor_library' ) ) throw new \Exception( 'Elementor is not active.' );
                if ( ! current_user_can( 'edit_posts' ) ) throw new \Exception( 'Permission denied.' );
                $elt_args = [
                    'post_type'      => 'elementor_library',
                    'posts_per_page' => max( 1, min( intval( $args['per_page'] ?? 50 ), 100 ) ),
                    'post_status'    => 'publish',
                ];
                if ( ! empty( $args['type'] ) ) {
                    $elt_args['meta_query'] = [ [ 'key' => '_elementor_template_type', 'value' => sanitize_key( $args['type'] ) ] ]; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
                }
                $elt_posts = get_posts( $elt_args );
                $elt_list  = [];
                foreach ( $elt_posts as $elt_p ) {
                    $elt_list[] = [
                        'id'    => $elt_p->ID,
                        'title' => $elt_p->post_title,
                        'type'  => get_post_meta( $elt_p->ID, '_elementor_template_type', true ),
                        'date'  => $elt_p->post_date,
                    ];
                }
                return [ 'templates' => $elt_list, 'total' => count( $elt_list ) ];

            case 'elementor_clone_page':
                $ecp_id  = intval( $args['page_id'] );
                $ecp_src = get_post( $ecp_id );
                if ( ! $ecp_src ) throw new \Exception( "Page {$ecp_id} not found." );
                if ( $this->is_blocked_post_type( $ecp_src->post_type ) ) throw new \Exception( "Cloning posts of type '{$ecp_src->post_type}' is not allowed." );
                if ( ! current_user_can( 'edit_post', $ecp_id ) ) throw new \Exception( 'Permission denied.' );
                $ecp_new = wp_insert_post( wp_slash( [
                    'post_title'   => $ecp_src->post_title . ' (Clone)',
                    'post_content' => $ecp_src->post_content,
                    'post_status'  => 'draft',
                    'post_type'    => $ecp_src->post_type,
                    'post_author'  => get_current_user_id(),
                ] ) );
                if ( is_wp_error( $ecp_new ) ) throw new \Exception( $ecp_new->get_error_message() );
                foreach ( [ '_elementor_data', '_elementor_edit_mode', '_elementor_template_type', '_elementor_version', '_elementor_page_settings', '_wp_page_template' ] as $ecp_key ) {
                    $ecp_val = get_post_meta( $ecp_id, $ecp_key, true );
                    if ( $ecp_val === '' ) continue;
                    if ( '_elementor_data' === $ecp_key ) {
                        $ecp_decoded = json_decode( $ecp_val, true );
                        $ecp_val     = ( json_last_error() === JSON_ERROR_NONE ) ? wp_json_encode( $this->sanitize_elementor_data( $ecp_decoded ) ) : '';
                    } elseif ( '_elementor_page_settings' === $ecp_key ) {
                        $ecp_val = $this->sanitize_elementor_data( $ecp_val );
                    }
                    // Elementor data is JSON full of backslash escapes; meta is unslashed on save, so slash it (as Elementor does).
                    if ( $ecp_val !== '' ) update_post_meta( $ecp_new, $ecp_key, wp_slash( $ecp_val ) );
                }
                return [ 'original_id' => $ecp_id, 'clone_id' => $ecp_new, 'title' => $ecp_src->post_title . ' (Clone)', 'status' => 'draft' ];

            case 'elementor_get_page_outline':
                if ( ! current_user_can( 'edit_posts' ) ) throw new \Exception( 'Permission denied.' );
                $ego_id   = intval( $args['page_id'] );
                $this->get_readable_post( $ego_id );
                $ego_data = get_post_meta( $ego_id, '_elementor_data', true );
                if ( ! $ego_data ) throw new \Exception( "No Elementor data found for page {$ego_id}." );
                $ego_els = json_decode( $ego_data, true );
                if ( json_last_error() !== JSON_ERROR_NONE ) throw new \Exception( 'Failed to parse Elementor data.' );
                $ego_walk = null;
                $ego_walk = function ( array $elements ) use ( &$ego_walk ) {
                    $out = [];
                    foreach ( $elements as $el ) {
                        $item = [
                            'id'     => $el['id'] ?? '',
                            'type'   => $el['elType'] ?? 'unknown',
                            'widget' => $el['widgetType'] ?? null,
                        ];
                        if ( ! empty( $el['widgetType'] ) ) {
                            $s = $el['settings'] ?? [];
                            $ego_text = [];
                            foreach ( [ 'title', 'heading', 'text', 'editor', 'caption', 'description' ] as $ego_k ) {
                                if ( ! empty( $s[ $ego_k ] ) && is_string( $s[ $ego_k ] ) ) {
                                    $ego_text[ $ego_k ] = substr( wp_strip_all_tags( $s[ $ego_k ] ), 0, 120 );
                                }
                            }
                            if ( $ego_text ) $item['content'] = $ego_text;
                        }
                        if ( ! empty( $el['elements'] ) ) $item['children'] = $ego_walk( $el['elements'] );
                        $out[] = $item;
                    }
                    return $out;
                };
                return [ 'page_id' => $ego_id, 'title' => get_the_title( $ego_id ), 'outline' => $ego_walk( $ego_els ) ];

            case 'elementor_bulk_replace_text':
                if ( ! current_user_can( 'edit_posts' ) ) throw new \Exception( 'Permission denied.' );
                $ebr_search  = $args['search']  ?? '';
                $ebr_replace = wp_kses_post( $args['replace'] ?? '' );
                if ( $ebr_search === '' ) throw new \Exception( 'search cannot be empty.' );
                $ebr_ids = ! empty( $args['post_ids'] ) && is_array( $args['post_ids'] )
                    ? array_map( 'intval', $args['post_ids'] )
                    : get_posts( [ 'post_type' => 'any', 'post_status' => 'any', 'posts_per_page' => -1, 'meta_key' => '_elementor_data', 'fields' => 'ids' ] ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
                $ebr_updated = [];
                foreach ( $ebr_ids as $ebr_pid ) {
                    if ( ! current_user_can( 'edit_post', $ebr_pid ) ) continue;
                    $ebr_decoded = json_decode( (string) get_post_meta( $ebr_pid, '_elementor_data', true ), true );
                    if ( ! is_array( $ebr_decoded ) ) continue;
                    // Replace inside decoded string values: the stored JSON escapes "/" and non-ASCII characters, so a raw-text search would miss them.
                    $ebr_count   = 0;
                    $ebr_decoded = $this->replace_in_strings( $ebr_decoded, $ebr_search, $ebr_replace, $ebr_count );
                    if ( ! $ebr_count ) continue;
                    update_post_meta( $ebr_pid, '_elementor_data', wp_slash( wp_json_encode( $this->sanitize_elementor_data( $ebr_decoded ) ) ) );
                    $ebr_updated[] = [ 'post_id' => $ebr_pid, 'title' => get_the_title( $ebr_pid ) ];
                }
                return [ 'search' => $ebr_search, 'replace' => $ebr_replace, 'updated_count' => count( $ebr_updated ), 'updated_posts' => $ebr_updated ];

            case 'elementor_swap_image':
                if ( ! current_user_can( 'edit_posts' ) ) throw new \Exception( 'Permission denied.' );
                $esi_old = esc_url_raw( $args['old_url'] ?? '' );
                $esi_new = esc_url_raw( $args['new_url'] ?? '' );
                if ( ! $esi_old || ! $esi_new ) throw new \Exception( 'old_url and new_url are required.' );
                $esi_ids     = get_posts( [ 'post_type' => 'any', 'post_status' => 'any', 'posts_per_page' => -1, 'meta_key' => '_elementor_data', 'fields' => 'ids' ] ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
                $esi_updated = [];
                foreach ( $esi_ids as $esi_pid ) {
                    if ( ! current_user_can( 'edit_post', $esi_pid ) ) continue;
                    $esi_decoded = json_decode( (string) get_post_meta( $esi_pid, '_elementor_data', true ), true );
                    if ( ! is_array( $esi_decoded ) ) continue;
                    // Stored URLs are JSON-escaped ("https:\/\/..."), so match against the decoded values.
                    $esi_count   = 0;
                    $esi_decoded = $this->replace_in_strings( $esi_decoded, $esi_old, $esi_new, $esi_count );
                    if ( ! $esi_count ) continue;
                    update_post_meta( $esi_pid, '_elementor_data', wp_slash( wp_json_encode( $this->sanitize_elementor_data( $esi_decoded ) ) ) );
                    $esi_updated[] = [ 'post_id' => $esi_pid, 'title' => get_the_title( $esi_pid ) ];
                }
                return [ 'old_url' => $esi_old, 'new_url' => $esi_new, 'updated_count' => count( $esi_updated ), 'updated_posts' => $esi_updated ];

            case 'elementor_import_template':
                if ( ! post_type_exists( 'elementor_library' ) ) throw new \Exception( 'Elementor is not active.' );
                if ( ! current_user_can( 'edit_posts' ) ) throw new \Exception( 'Permission denied.' );
                $eit_type_obj = get_post_type_object( 'elementor_library' );
                if ( ! $eit_type_obj || ! current_user_can( $eit_type_obj->cap->publish_posts ) ) throw new \Exception( 'Permission denied: publishing Elementor templates requires permission to publish them.' );
                $eit_title   = sanitize_text_field( $args['title'] ?? 'Imported Template' );
                $eit_type    = sanitize_key( $args['type'] ?? 'page' );
                $eit_content = $args['content'] ?? '';
                if ( ! $eit_content ) throw new \Exception( 'content is required.' );
                $eit_decoded = json_decode( $eit_content, true );
                if ( json_last_error() !== JSON_ERROR_NONE ) throw new \Exception( 'content must be valid JSON.' );
                $eit_decoded = $this->sanitize_elementor_data( $eit_decoded );
                $eit_post = wp_insert_post( wp_slash( [
                    'post_title'  => $eit_title,
                    'post_status' => 'publish',
                    'post_type'   => 'elementor_library',
                    'post_author' => get_current_user_id(),
                ] ), true );
                if ( is_wp_error( $eit_post ) ) throw new \Exception( $eit_post->get_error_message() );
                update_post_meta( $eit_post, '_elementor_data', wp_slash( wp_json_encode( $eit_decoded ) ) );
                update_post_meta( $eit_post, '_elementor_edit_mode', 'builder' );
                update_post_meta( $eit_post, '_elementor_template_type', $eit_type );
                update_post_meta( $eit_post, '_elementor_version', defined( 'ELEMENTOR_VERSION' ) ? ELEMENTOR_VERSION : '3.0.0' );
                return [ 'template_id' => $eit_post, 'title' => $eit_title, 'type' => $eit_type, 'message' => 'Template imported.' ];

            // ==================== PLUGIN MANAGEMENT ====================
            case 'wp_activate_plugin':
                if ( ! current_user_can( 'activate_plugins' ) ) throw new \Exception( 'Permission denied.' );
                $ap_plugin = sanitize_text_field( $args['plugin'] ?? '' );
                if ( ! $ap_plugin ) throw new \Exception( 'plugin is required.' );
                if ( ! function_exists( 'activate_plugin' ) ) require_once ABSPATH . 'wp-admin/includes/plugin.php';
                if ( is_plugin_active( $ap_plugin ) ) return [ 'message' => 'Plugin is already active.', 'plugin' => $ap_plugin ];
                $ap_result = activate_plugin( $ap_plugin );
                if ( is_wp_error( $ap_result ) ) throw new \Exception( $ap_result->get_error_message() );
                return [ 'message' => 'Plugin activated.', 'plugin' => $ap_plugin ];

            case 'wp_deactivate_plugin':
                if ( ! current_user_can( 'deactivate_plugins' ) ) throw new \Exception( 'Permission denied.' );
                $dp_plugin = sanitize_text_field( $args['plugin'] ?? '' );
                if ( ! $dp_plugin ) throw new \Exception( 'plugin is required.' );
                if ( strpos( $dp_plugin, 'bcs-mcp-manager' ) !== false ) throw new \Exception( 'Cannot deactivate the ByteCoreStack - MCP Connector for AI Tools plugin via MCP.' );
                if ( ! function_exists( 'deactivate_plugins' ) ) require_once ABSPATH . 'wp-admin/includes/plugin.php';
                if ( ! is_plugin_active( $dp_plugin ) ) return [ 'message' => 'Plugin is already inactive.', 'plugin' => $dp_plugin ];
                deactivate_plugins( $dp_plugin );
                return [ 'message' => 'Plugin deactivated.', 'plugin' => $dp_plugin ];

            case 'wp_install_plugin':
                if ( ! current_user_can( 'install_plugins' ) ) throw new \Exception( 'Permission denied.' );
                $ip_slug = sanitize_key( $args['slug'] ?? '' );
                if ( ! $ip_slug ) throw new \Exception( 'slug is required (the WordPress.org plugin slug, e.g. "akismet").' );
                require_once ABSPATH . 'wp-admin/includes/plugin-install.php';
                require_once ABSPATH . 'wp-admin/includes/file.php';
                require_once ABSPATH . 'wp-admin/includes/misc.php';
                require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
                $ip_api = plugins_api( 'plugin_information', [ 'slug' => $ip_slug, 'fields' => [ 'sections' => false ] ] );
                if ( is_wp_error( $ip_api ) ) throw new \Exception( 'Plugin not found on WordPress.org: ' . esc_html( $ip_api->get_error_message() ) );
                $ip_upgrader = new \Plugin_Upgrader( new \Automatic_Upgrader_Skin() );
                $ip_result   = $ip_upgrader->install( $ip_api->download_link );
                if ( is_wp_error( $ip_result ) || ! $ip_result ) throw new \Exception( 'Failed to install plugin: ' . ( is_wp_error( $ip_result ) ? esc_html( $ip_result->get_error_message() ) : 'unknown error, check the WordPress filesystem method is set to direct.' ) );
                $ip_file = $ip_upgrader->plugin_info();
                if ( ! empty( $args['activate'] ) && $ip_file ) {
                    if ( ! current_user_can( 'activate_plugins' ) ) throw new \Exception( 'Plugin installed but activation requires the activate_plugins capability.' );
                    if ( ! function_exists( 'activate_plugin' ) ) require_once ABSPATH . 'wp-admin/includes/plugin.php';
                    activate_plugin( $ip_file );
                }
                return [ 'slug' => $ip_slug, 'plugin_file' => $ip_file, 'activated' => ! empty( $args['activate'] ), 'message' => 'Plugin installed.' ];

            case 'wp_update_plugin':
                if ( ! current_user_can( 'update_plugins' ) ) throw new \Exception( 'Permission denied.' );
                $up_plugin = sanitize_text_field( $args['plugin'] ?? '' );
                if ( ! $up_plugin ) throw new \Exception( 'plugin is required (the plugin file path, e.g. "akismet/akismet.php" — see wp_get_plugins).' );
                if ( ! function_exists( 'get_plugins' ) ) require_once ABSPATH . 'wp-admin/includes/plugin.php';
                $up_all = get_plugins();
                if ( ! isset( $up_all[ $up_plugin ] ) ) throw new \Exception( 'Plugin not found.' );
                require_once ABSPATH . 'wp-admin/includes/file.php';
                require_once ABSPATH . 'wp-admin/includes/misc.php';
                require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
                require_once ABSPATH . 'wp-admin/includes/update.php';
                wp_update_plugins();
                $up_upgrader = new \Plugin_Upgrader( new \Automatic_Upgrader_Skin() );
                $up_result   = $up_upgrader->upgrade( $up_plugin );
                if ( is_wp_error( $up_result ) ) throw new \Exception( esc_html( $up_result->get_error_message() ) );
                if ( ! $up_result ) throw new \Exception( 'Plugin is already up to date, or the update failed.' );
                return [ 'plugin' => $up_plugin, 'message' => 'Plugin updated.' ];

            case 'wp_install_theme':
                if ( ! current_user_can( 'install_themes' ) ) throw new \Exception( 'Permission denied.' );
                $it_slug = sanitize_key( $args['slug'] ?? '' );
                if ( ! $it_slug ) throw new \Exception( 'slug is required (the WordPress.org theme slug).' );
                require_once ABSPATH . 'wp-admin/includes/theme.php';
                require_once ABSPATH . 'wp-admin/includes/file.php';
                require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
                $it_api = themes_api( 'theme_information', [ 'slug' => $it_slug, 'fields' => [ 'sections' => false ] ] );
                if ( is_wp_error( $it_api ) ) throw new \Exception( 'Theme not found on WordPress.org: ' . esc_html( $it_api->get_error_message() ) );
                $it_upgrader = new \Theme_Upgrader( new \Automatic_Upgrader_Skin() );
                $it_result   = $it_upgrader->install( $it_api->download_link );
                if ( is_wp_error( $it_result ) || ! $it_result ) throw new \Exception( 'Failed to install theme: ' . ( is_wp_error( $it_result ) ? esc_html( $it_result->get_error_message() ) : 'unknown error, check the WordPress filesystem method is set to direct.' ) );
                if ( ! empty( $args['activate'] ) ) {
                    if ( ! current_user_can( 'switch_themes' ) ) throw new \Exception( 'Theme installed but activation requires the switch_themes capability.' );
                    switch_theme( $it_slug );
                }
                return [ 'slug' => $it_slug, 'activated' => ! empty( $args['activate'] ), 'message' => 'Theme installed.' ];

            case 'wp_update_theme':
                if ( ! current_user_can( 'update_themes' ) ) throw new \Exception( 'Permission denied.' );
                $ut_slug = sanitize_key( $args['slug'] ?? '' );
                if ( ! $ut_slug ) throw new \Exception( 'slug is required (the theme stylesheet slug — see wp_get_themes).' );
                if ( ! wp_get_theme( $ut_slug )->exists() ) throw new \Exception( 'Theme not found.' );
                require_once ABSPATH . 'wp-admin/includes/file.php';
                require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
                require_once ABSPATH . 'wp-admin/includes/update.php';
                wp_update_themes();
                $ut_upgrader = new \Theme_Upgrader( new \Automatic_Upgrader_Skin() );
                $ut_result   = $ut_upgrader->upgrade( $ut_slug );
                if ( is_wp_error( $ut_result ) ) throw new \Exception( esc_html( $ut_result->get_error_message() ) );
                if ( ! $ut_result ) throw new \Exception( 'Theme is already up to date, or the update failed.' );
                return [ 'slug' => $ut_slug, 'message' => 'Theme updated.' ];

            // ==================== USER ROLES ====================
            case 'wp_get_user_roles':
                if ( ! current_user_can( 'list_users' ) ) throw new \Exception( 'Permission denied.' );
                global $wp_roles;
                $gur_roles = [];
                foreach ( $wp_roles->roles as $gur_slug => $gur_role ) {
                    $gur_roles[] = [
                        'slug'         => $gur_slug,
                        'name'         => $gur_role['name'],
                        'capabilities' => array_keys( array_filter( $gur_role['capabilities'] ) ),
                    ];
                }
                return [ 'roles' => $gur_roles, 'total' => count( $gur_roles ) ];

            case 'wp_assign_user_role':
                if ( ! current_user_can( 'promote_users' ) ) throw new \Exception( 'Permission denied.' );
                $aur_uid  = intval( $args['user_id'] );
                if ( ! current_user_can( 'edit_user', $aur_uid ) ) throw new \Exception( 'Permission denied.' );
                $aur_role = sanitize_key( $args['role'] ?? '' );
                if ( ! $aur_role ) throw new \Exception( 'role is required.' );
                $aur_user = get_userdata( $aur_uid );
                if ( ! $aur_user ) throw new \Exception( "User {$aur_uid} not found." );
                global $wp_roles;
                if ( ! isset( $wp_roles->roles[ $aur_role ] ) ) throw new \Exception( "Role '{$aur_role}' does not exist." );
                // Same limits as wp-admin's user editor: no changing your own role, and only roles you are allowed to grant.
                if ( $aur_uid === get_current_user_id() ) throw new \Exception( 'You cannot change your own role.' );
                if ( ! function_exists( 'get_editable_roles' ) ) require_once ABSPATH . 'wp-admin/includes/user.php';
                if ( ! array_key_exists( $aur_role, get_editable_roles() ) ) throw new \Exception( 'You are not allowed to assign that role.' );
                $aur_user->set_role( $aur_role );
                return [ 'user_id' => $aur_uid, 'role' => $aur_role, 'message' => 'Role updated.' ];

            case 'wp_get_users_by_role':
                if ( ! current_user_can( 'list_users' ) ) throw new \Exception( 'Permission denied.' );
                $gubr_role = sanitize_key( $args['role'] ?? '' );
                if ( ! $gubr_role ) throw new \Exception( 'role is required.' );
                $gubr_users = get_users( [
                    'role'   => $gubr_role,
                    'number' => intval( $args['per_page'] ?? 20 ),
                    'fields' => [ 'ID', 'user_login', 'user_email', 'display_name', 'user_registered' ],
                ] );
                $gubr_list = [];
                foreach ( $gubr_users as $gubr_u ) {
                    $gubr_list[] = [
                        'id'         => $gubr_u->ID,
                        'login'      => $gubr_u->user_login,
                        'email'      => $gubr_u->user_email,
                        'name'       => $gubr_u->display_name,
                        'registered' => $gubr_u->user_registered,
                    ];
                }
                return [ 'role' => $gubr_role, 'users' => $gubr_list, 'total' => count( $gubr_list ) ];

            case 'wp_reset_user_password':
                if ( ! current_user_can( 'edit_users' ) ) throw new \Exception( 'Permission denied.' );
                $rup_uid  = intval( $args['user_id'] ?? 0 );
                $rup_user = get_userdata( $rup_uid );
                if ( ! $rup_user ) throw new \Exception( "User {$rup_uid} not found." );
                if ( ! current_user_can( 'edit_user', $rup_uid ) ) throw new \Exception( 'Permission denied.' );
                $rup_key  = get_password_reset_key( $rup_user );
                if ( is_wp_error( $rup_key ) ) throw new \Exception( $rup_key->get_error_message() );
                $rup_url  = network_site_url( 'wp-login.php?action=rp&key=' . $rup_key . '&login=' . rawurlencode( $rup_user->user_login ), 'login' );
                $rup_sent = wp_mail(
                    $rup_user->user_email,
                    sprintf( '[%s] Password Reset', get_bloginfo( 'name' ) ),
                    sprintf( "To reset your password for %s, visit:\n\n%s\n\nIf you did not request this, ignore this email.", get_bloginfo( 'name' ), $rup_url )
                );
                return [ 'user_id' => $rup_uid, 'email' => $rup_user->user_email, 'sent' => $rup_sent, 'message' => $rup_sent ? 'Reset email sent.' : 'Key generated but email delivery failed.' ];

            // ==================== MENU LOCATIONS ====================
            case 'wp_get_nav_menu_locations':
                if ( ! current_user_can( 'edit_theme_options' ) ) throw new \Exception( 'Permission denied.' );
                $gnml_reg      = get_registered_nav_menus();
                $gnml_assigned = get_nav_menu_locations();
                $gnml_result   = [];
                foreach ( $gnml_reg as $gnml_loc => $gnml_desc ) {
                    $gnml_mid  = $gnml_assigned[ $gnml_loc ] ?? 0;
                    $gnml_menu = $gnml_mid ? wp_get_nav_menu_object( $gnml_mid ) : null;
                    $gnml_result[] = [
                        'location'    => $gnml_loc,
                        'description' => $gnml_desc,
                        'menu_id'     => $gnml_mid ?: null,
                        'menu_name'   => $gnml_menu ? $gnml_menu->name : null,
                    ];
                }
                return [ 'locations' => $gnml_result, 'total' => count( $gnml_result ) ];

            case 'wp_assign_menu_to_location':
                if ( ! current_user_can( 'edit_theme_options' ) ) throw new \Exception( 'Permission denied.' );
                $aml_mid = intval( $args['menu_id'] );
                $aml_loc = sanitize_key( $args['location'] ?? '' );
                if ( ! $aml_loc ) throw new \Exception( 'location is required.' );
                $aml_reg = get_registered_nav_menus();
                if ( ! isset( $aml_reg[ $aml_loc ] ) ) throw new \Exception( "Location '{$aml_loc}' is not registered." );
                $aml_locs              = get_nav_menu_locations();
                $aml_locs[ $aml_loc ]  = $aml_mid;
                set_theme_mod( 'nav_menu_locations', $aml_locs );
                $aml_menu = $aml_mid ? wp_get_nav_menu_object( $aml_mid ) : null;
                return [ 'location' => $aml_loc, 'menu_id' => $aml_mid, 'menu_name' => $aml_menu ? $aml_menu->name : null, 'message' => 'Menu assigned.' ];

            // ==================== WIDGETS ====================
            case 'wp_get_registered_sidebars':
                if ( ! current_user_can( 'edit_theme_options' ) ) throw new \Exception( 'Permission denied.' );
                global $wp_registered_sidebars;
                $grs_result = [];
                foreach ( $wp_registered_sidebars as $grs_sidebar ) {
                    $grs_result[] = [
                        'id'          => $grs_sidebar['id'],
                        'name'        => $grs_sidebar['name'],
                        'description' => $grs_sidebar['description'],
                    ];
                }
                return [ 'sidebars' => $grs_result, 'total' => count( $grs_result ) ];

            case 'wp_get_sidebar_widgets':
                if ( ! current_user_can( 'edit_theme_options' ) ) throw new \Exception( 'Permission denied.' );
                $gsw_id  = sanitize_key( $args['sidebar_id'] ?? '' );
                if ( ! $gsw_id ) throw new \Exception( 'sidebar_id is required.' );
                $gsw_all = get_option( 'sidebars_widgets', [] );
                if ( ! isset( $gsw_all[ $gsw_id ] ) ) throw new \Exception( "Sidebar '{$gsw_id}' not found." );
                $gsw_list = [];
                foreach ( $gsw_all[ $gsw_id ] as $gsw_wid ) {
                    $gsw_parts = explode( '-', $gsw_wid );
                    $gsw_num   = array_pop( $gsw_parts );
                    $gsw_base  = implode( '-', $gsw_parts );
                    $gsw_opts  = get_option( 'widget_' . $gsw_base, [] );
                    $gsw_cfg   = $gsw_opts[ $gsw_num ] ?? [];
                    unset( $gsw_cfg['_multiwidget'] );
                    $gsw_list[] = [ 'widget_id' => $gsw_wid, 'type' => $gsw_base, 'title' => $gsw_cfg['title'] ?? '' ];
                }
                return [ 'sidebar_id' => $gsw_id, 'widgets' => $gsw_list, 'count' => count( $gsw_list ) ];

            case 'wp_add_widget':
                if ( ! current_user_can( 'edit_theme_options' ) ) throw new \Exception( 'Permission denied.' );
                global $wp_registered_sidebars;
                $aw_sidebar = sanitize_key( $args['sidebar_id'] ?? '' );
                if ( ! $aw_sidebar || ! isset( $wp_registered_sidebars[ $aw_sidebar ] ) ) throw new \Exception( 'sidebar_id is required and must be a registered sidebar.' );
                $aw_type = sanitize_key( $args['widget_type'] ?? '' );
                if ( ! $aw_type ) throw new \Exception( 'widget_type is required (e.g. "text", "custom_html", "search").' );
                // Only widgets that are actually registered; otherwise any "widget_*" option name could be written.
                global $wp_widget_factory;
                $aw_known = [];
                foreach ( (array) ( $wp_widget_factory->widgets ?? [] ) as $aw_w ) { if ( ! empty( $aw_w->id_base ) ) $aw_known[] = $aw_w->id_base; }
                if ( ! in_array( $aw_type, $aw_known, true ) ) throw new \Exception( 'Unknown widget_type. Registered types: ' . esc_html( implode( ', ', $aw_known ) ) . '.' );
                $aw_option_key = 'widget_' . $aw_type;
                $aw_opts       = get_option( $aw_option_key, [] );
                if ( ! is_array( $aw_opts ) ) $aw_opts = [];
                $aw_nums     = array_filter( array_keys( $aw_opts ), 'is_int' );
                $aw_next     = $aw_nums ? max( $aw_nums ) + 1 : 2;
                // Writing directly to the widget_{type} option bypasses the widget's own
                // WP_Widget::update(), which is what normally kses-filters saved content —
                // so untrusted string values are sanitized here before they can ever reach
                // an unauthenticated visitor's browser via the front-end widget render.
                $aw_settings = is_array( $args['settings'] ?? null ) ? $this->map_acf_value_recursive( $args['settings'], 'wp_kses_post' ) : [];
                if ( isset( $args['title'] ) ) $aw_settings['title'] = sanitize_text_field( $args['title'] );
                $aw_opts[ $aw_next ]  = $aw_settings;
                $aw_opts['_multiwidget'] = 1;
                update_option( $aw_option_key, $aw_opts );
                $aw_widget_id = $aw_type . '-' . $aw_next;
                $aw_sw        = get_option( 'sidebars_widgets', [] );
                if ( ! isset( $aw_sw[ $aw_sidebar ] ) || ! is_array( $aw_sw[ $aw_sidebar ] ) ) $aw_sw[ $aw_sidebar ] = [];
                $aw_sw[ $aw_sidebar ][] = $aw_widget_id;
                update_option( 'sidebars_widgets', $aw_sw );
                return [ 'widget_id' => $aw_widget_id, 'sidebar_id' => $aw_sidebar, 'message' => 'Widget added.' ];

            case 'wp_remove_widget':
                if ( ! current_user_can( 'edit_theme_options' ) ) throw new \Exception( 'Permission denied.' );
                $rw_widget_id = sanitize_text_field( $args['widget_id'] ?? '' );
                if ( ! $rw_widget_id ) throw new \Exception( 'widget_id is required (e.g. "text-2" — see wp_get_sidebar_widgets).' );
                $rw_sw            = get_option( 'sidebars_widgets', [] );
                $rw_found_sidebar = null;
                foreach ( $rw_sw as $rw_sid => $rw_list ) {
                    if ( ! is_array( $rw_list ) ) continue;
                    $rw_pos = array_search( $rw_widget_id, $rw_list, true );
                    if ( false !== $rw_pos ) {
                        unset( $rw_list[ $rw_pos ] );
                        $rw_sw[ $rw_sid ] = array_values( $rw_list );
                        $rw_found_sidebar = $rw_sid;
                        break;
                    }
                }
                if ( null === $rw_found_sidebar ) throw new \Exception( 'Widget not found in any sidebar.' );
                update_option( 'sidebars_widgets', $rw_sw );
                $rw_parts = explode( '-', $rw_widget_id );
                $rw_num   = array_pop( $rw_parts );
                $rw_base  = implode( '-', $rw_parts );
                $rw_opts  = get_option( 'widget_' . $rw_base, [] );
                if ( is_array( $rw_opts ) && isset( $rw_opts[ $rw_num ] ) ) {
                    unset( $rw_opts[ $rw_num ] );
                    update_option( 'widget_' . $rw_base, $rw_opts );
                }
                return [ 'widget_id' => $rw_widget_id, 'sidebar_id' => $rw_found_sidebar, 'message' => 'Widget removed.' ];

            // ==================== BULK POST + PASSWORD ====================
            case 'wp_bulk_trash_posts':
                if ( ! current_user_can( 'delete_posts' ) ) throw new \Exception( 'Permission denied.' );
                $btp_ids = array_map( 'intval', $args['post_ids'] ?? [] );
                if ( empty( $btp_ids ) ) throw new \Exception( 'post_ids must be a non-empty array.' );
                $btp_results = [];
                foreach ( $btp_ids as $btp_id ) {
                    if ( ! current_user_can( 'delete_post', $btp_id ) ) {
                        $btp_results[] = [ 'post_id' => $btp_id, 'trashed' => false, 'error' => 'Permission denied.' ];
                        continue;
                    }
                    $btp_results[] = [ 'post_id' => $btp_id, 'trashed' => (bool) wp_trash_post( $btp_id ) ];
                }
                return [ 'results' => $btp_results, 'trashed' => count( array_filter( $btp_results, fn( $r ) => $r['trashed'] ) ) ];

            case 'wp_set_post_password':
                $spp_id = intval( $args['post_id'] ?? 0 );
                if ( ! get_post( $spp_id ) ) throw new \Exception( "Post {$spp_id} not found." );
                if ( ! current_user_can( 'edit_post', $spp_id ) ) throw new \Exception( 'Permission denied.' );
                if ( $this->is_blocked_post_type( get_post_type( $spp_id ) ) ) throw new \Exception( 'Passwords cannot be set on this post type.' );
                $spp_pass = sanitize_text_field( $args['password'] ?? '' );
                if ( strlen( $spp_pass ) > 255 ) throw new \Exception( 'password can be at most 255 characters.' );
                $spp_r = wp_update_post( wp_slash( [ 'ID' => $spp_id, 'post_password' => $spp_pass ] ), true );
                if ( is_wp_error( $spp_r ) ) throw new \Exception( esc_html( $spp_r->get_error_message() ) );
                return [ 'post_id' => $spp_id, 'message' => $spp_pass !== '' ? 'Password set.' : 'Password cleared.' ];

            // ==================== MEDIA EXTENDED ====================
            case 'wp_get_image_sizes':
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                $gis_result = [];
                foreach ( wp_get_registered_image_subsizes() as $gis_name => $gis_data ) {
                    $gis_result[] = [
                        'name'   => $gis_name,
                        'width'  => $gis_data['width'],
                        'height' => $gis_data['height'],
                        'crop'   => $gis_data['crop'],
                    ];
                }
                return [ 'sizes' => $gis_result, 'total' => count( $gis_result ) ];

            case 'wp_regenerate_thumbnails':
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                if ( ! function_exists( 'wp_generate_attachment_metadata' ) ) {
                    require_once ABSPATH . 'wp-admin/includes/image.php';
                    require_once ABSPATH . 'wp-admin/includes/file.php';
                    require_once ABSPATH . 'wp-admin/includes/media.php';
                }
                $rgt_ids = ! empty( $args['attachment_id'] )
                    ? [ intval( $args['attachment_id'] ) ]
                    : get_posts( [ 'post_type' => 'attachment', 'post_mime_type' => 'image', 'posts_per_page' => min( intval( $args['per_page'] ?? 20 ), 100 ), 'fields' => 'ids', 'post_status' => 'any' ] );
                $rgt_results = [];
                foreach ( $rgt_ids as $rgt_id ) {
                    $rgt_file = get_attached_file( $rgt_id );
                    if ( ! $rgt_file || ! file_exists( $rgt_file ) ) {
                        $rgt_results[] = [ 'id' => $rgt_id, 'error' => 'File not found.' ];
                        continue;
                    }
                    $rgt_meta = wp_generate_attachment_metadata( $rgt_id, $rgt_file );
                    wp_update_attachment_metadata( $rgt_id, $rgt_meta );
                    $rgt_results[] = [ 'id' => $rgt_id, 'success' => true, 'sizes_generated' => count( $rgt_meta['sizes'] ?? [] ) ];
                }
                return [ 'processed' => count( $rgt_results ), 'results' => $rgt_results ];

            case 'wp_get_attachment_metadata':
                if ( ! current_user_can( 'upload_files' ) ) throw new \Exception( 'Permission denied.' );
                $gam_id   = intval( $args['attachment_id'] ?? 0 );
                $gam_post = get_post( $gam_id );
                if ( ! $gam_post || $gam_post->post_type !== 'attachment' ) throw new \Exception( "Attachment {$gam_id} not found." );
                if ( ! current_user_can( 'read_post', $gam_id ) ) throw new \Exception( 'Permission denied.' );
                $gam_meta = wp_get_attachment_metadata( $gam_id );
                $gam_sizes = [];
                foreach ( $gam_meta['sizes'] ?? [] as $gam_sname => $gam_s ) {
                    $gam_sizes[ $gam_sname ] = [ 'width' => $gam_s['width'], 'height' => $gam_s['height'], 'file' => $gam_s['file'] ];
                }
                return [
                    'id'         => $gam_id,
                    'title'      => $gam_post->post_title,
                    'alt'        => get_post_meta( $gam_id, '_wp_attachment_image_alt', true ),
                    'caption'    => $gam_post->post_excerpt,
                    'url'        => wp_get_attachment_url( $gam_id ),
                    'mime_type'  => $gam_post->post_mime_type,
                    'width'      => $gam_meta['width'] ?? null,
                    'height'     => $gam_meta['height'] ?? null,
                    'file'       => $gam_meta['file'] ?? null,
                    'sizes'      => $gam_sizes,
                    'image_meta' => $gam_meta['image_meta'] ?? null,
                ];

            // ==================== DEVELOPER UTILITIES ====================
            case 'wp_flush_rewrite_rules':
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                $frr_hard = isset( $args['hard'] ) ? (bool) $args['hard'] : true;
                flush_rewrite_rules( $frr_hard );
                return [ 'message' => 'Rewrite rules flushed.', 'hard' => $frr_hard ];

            case 'wp_get_server_info':
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                return [
                    'php_version'         => phpversion(),
                    'memory_limit'        => ini_get( 'memory_limit' ),
                    'max_execution_time'  => ini_get( 'max_execution_time' ),
                    'upload_max_filesize' => ini_get( 'upload_max_filesize' ),
                    'post_max_size'       => ini_get( 'post_max_size' ),
                    'wp_version'          => get_bloginfo( 'version' ),
                    'wp_debug'            => defined( 'WP_DEBUG' ) && WP_DEBUG,
                    'wp_memory_limit'     => defined( 'WP_MEMORY_LIMIT' ) ? WP_MEMORY_LIMIT : null,
                    'wp_max_memory_limit' => defined( 'WP_MAX_MEMORY_LIMIT' ) ? WP_MAX_MEMORY_LIMIT : null,
                    'multisite'           => is_multisite(),
                    'active_theme'        => get_template(),
                    'php_extensions'      => get_loaded_extensions(),
                ];

            case 'wp_get_database_size':
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                global $wpdb;
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                $gds_rows  = $wpdb->get_results( 'SHOW TABLE STATUS', ARRAY_A );
                $gds_total = 0;
                $gds_list  = [];
                foreach ( (array) $gds_rows as $gds_r ) {
                    $gds_bytes = (int) $gds_r['Data_length'] + (int) $gds_r['Index_length'];
                    $gds_total += $gds_bytes;
                    $gds_list[] = [ 'table' => $gds_r['Name'], 'size_kb' => round( $gds_bytes / 1024, 2 ), 'rows' => intval( $gds_r['Rows'] ) ];
                }
                usort( $gds_list, fn( $a, $b ) => $b['size_kb'] <=> $a['size_kb'] );
                return [ 'tables' => $gds_list, 'total_mb' => round( $gds_total / 1048576, 2 ) ];

            case 'wp_optimize_tables':
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                global $wpdb;
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                $ot_tables = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix ) . '%' ) );
                foreach ( $ot_tables as $ot_t ) {
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter
                    $wpdb->query( $wpdb->prepare( 'OPTIMIZE TABLE %i', $ot_t ) );
                }
                return [ 'message' => 'Tables optimized.', 'tables' => $ot_tables, 'count' => count( $ot_tables ) ];

            case 'wp_run_shortcode':
                // Any registered shortcode runs and its output goes to the AI client; some plugin shortcodes execute code or expose data.
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied: running shortcodes requires the manage_options capability.' );
                $rsc_code = $args['shortcode'] ?? '';
                if ( ! $rsc_code ) throw new \Exception( 'shortcode is required.' );
                return [ 'shortcode' => $rsc_code, 'output' => do_shortcode( $rsc_code ) ];

            case 'wp_search_replace_content':
                if ( ! current_user_can( 'edit_posts' ) ) throw new \Exception( 'Permission denied.' );
                $src_search  = $args['search']    ?? '';
                $src_replace = wp_kses_post( $args['replace'] ?? '' );
                $src_type    = sanitize_text_field( $args['post_type'] ?? '' );
                $src_dry     = ! empty( $args['dry_run'] );
                if ( $src_search === '' ) throw new \Exception( 'search cannot be empty.' );
                if ( $src_type !== '' && $this->is_blocked_post_type( $src_type ) ) throw new \Exception( "Searching posts of type '{$src_type}' is not allowed." );
                global $wpdb;
                $src_like = '%' . $wpdb->esc_like( $src_search ) . '%';
                if ( $src_type ) {
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
                    $src_ids = $wpdb->get_col( $wpdb->prepare(
                        "SELECT ID FROM {$wpdb->posts} WHERE post_content LIKE %s AND post_status NOT IN ('auto-draft','trash') AND post_type = %s AND post_type NOT IN ('custom_css','wp_global_styles','wp_template','wp_template_part')",
                        $src_like,
                        $src_type
                    ) );
                } else {
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
                    $src_ids = $wpdb->get_col( $wpdb->prepare(
                        "SELECT ID FROM {$wpdb->posts} WHERE post_content LIKE %s AND post_status NOT IN ('auto-draft','trash') AND post_type NOT IN ('custom_css','wp_global_styles','wp_template','wp_template_part')",
                        $src_like
                    ) );
                }
                $src_matches = [];
                foreach ( $src_ids as $src_id ) {
                    $src_post = get_post( intval( $src_id ) );
                    if ( ! $src_post || strpos( $src_post->post_content, $src_search ) === false ) continue;
                    if ( ! current_user_can( 'edit_post', $src_post->ID ) ) continue;
                    if ( ! $src_dry ) {
                        wp_update_post( wp_slash( [ 'ID' => $src_post->ID, 'post_content' => wp_kses_post( str_replace( $src_search, $src_replace, $src_post->post_content ) ) ] ) );
                    }
                    $src_matches[] = [ 'post_id' => $src_post->ID, 'title' => $src_post->post_title, 'occurrences' => substr_count( $src_post->post_content, $src_search ) ];
                }
                return [ 'search' => $src_search, 'replace' => $src_dry ? null : $src_replace, 'dry_run' => $src_dry, 'matches' => count( $src_matches ), 'updated' => $src_dry ? 0 : count( $src_matches ), 'posts' => $src_matches ];

            case 'wp_get_debug_log':
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                $gdl_path = WP_CONTENT_DIR . '/debug.log';
                if ( ! file_exists( $gdl_path ) ) throw new \Exception( 'debug.log not found. Enable WP_DEBUG_LOG in wp-config.php.' );
                $gdl_lines = min( intval( $args['lines'] ?? 50 ), 200 );
                $gdl_all   = $this->read_log_tail( $gdl_path );
                if ( $gdl_all === false ) throw new \Exception( 'Failed to read debug.log.' );
                $gdl_lines = max( 1, $gdl_lines );
                // Log lines can contain passwords, keys, or tokens that a plugin printed; mask them.
                return [ 'total_lines' => count( $gdl_all ), 'returned' => min( $gdl_lines, count( $gdl_all ) ), 'log' => array_map( [ $this, 'redact_text' ], array_slice( $gdl_all, -$gdl_lines ) ) ];

            case 'wp_get_post_statuses':
                if ( ! current_user_can( 'edit_posts' ) ) throw new \Exception( 'Permission denied.' );
                $gps_result = [];
                foreach ( get_post_stati( [], 'objects' ) as $gps_slug => $gps_s ) {
                    $gps_result[] = [
                        'slug'          => $gps_slug,
                        'label'         => $gps_s->label,
                        'public'        => $gps_s->public,
                        'protected'     => $gps_s->protected,
                        'private'       => $gps_s->private,
                        'show_in_admin' => $gps_s->show_in_admin_status_list,
                    ];
                }
                return [ 'statuses' => $gps_result, 'total' => count( $gps_result ) ];

            // ==================== WOOCOMMERCE: STORE SETUP + ANALYTICS ====================
            case 'wc_get_product_categories':
                if ( ! class_exists( 'WooCommerce' ) ) throw new \Exception( 'WooCommerce is not active.' );
                if ( ! current_user_can( 'manage_woocommerce' ) ) throw new \Exception( 'Permission denied.' );
                $wgpc_terms = get_terms( [ 'taxonomy' => 'product_cat', 'hide_empty' => false, 'orderby' => 'name' ] );
                if ( is_wp_error( $wgpc_terms ) ) throw new \Exception( $wgpc_terms->get_error_message() );
                $wgpc_list = [];
                foreach ( $wgpc_terms as $wgpc_t ) {
                    $wgpc_thumb_id = get_term_meta( $wgpc_t->term_id, 'thumbnail_id', true );
                    $wgpc_list[] = [
                        'id'            => $wgpc_t->term_id,
                        'name'          => $wgpc_t->name,
                        'slug'          => $wgpc_t->slug,
                        'parent'        => $wgpc_t->parent,
                        'count'         => $wgpc_t->count,
                        'description'   => $wgpc_t->description,
                        'thumbnail_url' => $wgpc_thumb_id ? wp_get_attachment_url( $wgpc_thumb_id ) : null,
                    ];
                }
                return [ 'categories' => $wgpc_list, 'total' => count( $wgpc_list ) ];

            case 'wc_get_store_stats':
                if ( ! class_exists( 'WooCommerce' ) ) throw new \Exception( 'WooCommerce is not active.' );
                if ( ! current_user_can( 'view_woocommerce_reports' ) ) throw new \Exception( 'Permission denied.' );
                $wgss_all = $this->wc_order_totals( '', 0, true );
                $wgss_30d = $this->wc_order_totals( gmdate( 'Y-m-d H:i:s', strtotime( '-30 days' ) ), 0, true );
                $wgss_prod_counts = wp_count_posts( 'product' );
                return [
                    'currency'     => get_woocommerce_currency(),
                    'all_time'     => [ 'orders' => $wgss_all['orders'], 'revenue' => $wgss_all['revenue'] ],
                    'last_30_days' => [ 'orders' => $wgss_30d['orders'], 'revenue' => $wgss_30d['revenue'] ],
                    'products'     => intval( $wgss_prod_counts->publish ?? 0 ),
                    'customers'    => (int) ( count_users()['avail_roles']['customer'] ?? 0 ),
                ];

            case 'wc_get_order_notes':
                if ( ! class_exists( 'WooCommerce' ) ) throw new \Exception( 'WooCommerce is not active.' );
                // Order notes can contain addresses and payment details, so they need Orders-screen access.
                if ( ! current_user_can( 'edit_shop_orders' ) ) throw new \Exception( 'Permission denied.' );
                $won_oid   = intval( $args['order_id'] ?? 0 );
                if ( ! $won_oid ) throw new \Exception( 'order_id is required.' );
                if ( ! wc_get_order( $won_oid ) ) throw new \Exception( "Order {$won_oid} not found." );
                $won_notes = wc_get_order_notes( [ 'order_id' => $won_oid ] );
                $won_list  = [];
                foreach ( $won_notes as $won_n ) {
                    $won_list[] = [
                        'id'            => $won_n->id,
                        'date'          => $won_n->date_created->date( 'c' ),
                        'content'       => $won_n->content,
                        'customer_note' => $won_n->customer_note,
                        'added_by'      => $won_n->added_by,
                    ];
                }
                return [ 'order_id' => $won_oid, 'notes' => $won_list, 'total' => count( $won_list ) ];

            case 'wc_add_order_note':
                if ( ! class_exists( 'WooCommerce' ) ) throw new \Exception( 'WooCommerce is not active.' );
                if ( ! current_user_can( 'edit_shop_orders' ) ) throw new \Exception( 'Permission denied.' );
                $aon_oid   = intval( $args['order_id'] ?? 0 );
                $aon_note  = sanitize_text_field( $args['note'] ?? '' );
                if ( ! $aon_oid ) throw new \Exception( 'order_id is required.' );
                if ( ! $aon_note ) throw new \Exception( 'note is required.' );
                $aon_order = wc_get_order( $aon_oid );
                if ( ! $aon_order ) throw new \Exception( "Order {$aon_oid} not found." );
                $aon_nid   = $aon_order->add_order_note( $aon_note, ! empty( $args['customer_note'] ) ? 1 : 0, true );
                return [ 'order_id' => $aon_oid, 'note_id' => $aon_nid, 'customer_note' => ! empty( $args['customer_note'] ), 'message' => 'Note added.' ];

            case 'wc_get_shipping_zones':
                if ( ! class_exists( 'WooCommerce' ) ) throw new \Exception( 'WooCommerce is not active.' );
                if ( ! current_user_can( 'manage_woocommerce' ) ) throw new \Exception( 'Permission denied.' );
                $wgsz_list = [];
                foreach ( \WC_Shipping_Zones::get_zones() as $wgsz_zd ) {
                    // get_zones() returns plain arrays keyed by zone_id; load the zone object from it.
                    $wgsz_zone = isset( $wgsz_zd['zone_object'] ) ? $wgsz_zd['zone_object'] : new \WC_Shipping_Zone( (int) $wgsz_zd['zone_id'] );
                    $wgsz_methods = [];
                    foreach ( $wgsz_zone->get_shipping_methods() as $wgsz_m ) {
                        $wgsz_methods[] = [ 'id' => $wgsz_m->id, 'instance_id' => (int) $wgsz_m->instance_id, 'title' => $wgsz_m->title, 'enabled' => $wgsz_m->is_enabled() ];
                    }
                    $wgsz_list[] = [
                        'id'      => $wgsz_zone->get_id(),
                        'name'    => $wgsz_zone->get_zone_name(),
                        'order'   => $wgsz_zone->get_zone_order(),
                        'methods' => $wgsz_methods,
                        // Zone locations are stdClass objects with code and type.
                        'regions' => array_values( array_map( fn( $r ) => [ 'type' => ( (object) $r )->type ?? '', 'code' => ( (object) $r )->code ?? '' ], $wgsz_zone->get_zone_locations() ) ),
                    ];
                }
                // Include "Rest of the World" zone (ID 0)
                $wgsz_row = new \WC_Shipping_Zone( 0 );
                $wgsz_row_methods = [];
                foreach ( $wgsz_row->get_shipping_methods() as $wgsz_m ) {
                    $wgsz_row_methods[] = [ 'id' => $wgsz_m->id, 'instance_id' => (int) $wgsz_m->instance_id, 'title' => $wgsz_m->title, 'enabled' => $wgsz_m->is_enabled() ];
                }
                $wgsz_list[] = [ 'id' => 0, 'name' => 'Rest of the World', 'methods' => $wgsz_row_methods, 'regions' => [] ];
                return [ 'zones' => $wgsz_list, 'total' => count( $wgsz_list ) ];

            case 'wc_get_payment_gateways':
                if ( ! class_exists( 'WooCommerce' ) ) throw new \Exception( 'WooCommerce is not active.' );
                if ( ! current_user_can( 'manage_woocommerce' ) ) throw new \Exception( 'Permission denied.' );
                $wgpg_list = [];
                foreach ( WC()->payment_gateways()->payment_gateways() as $wgpg_id => $wgpg_gw ) {
                    $wgpg_list[] = [
                        'id'          => $wgpg_id,
                        'title'       => $wgpg_gw->title,
                        'description' => $wgpg_gw->description,
                        'enabled'     => $wgpg_gw->enabled === 'yes',
                    ];
                }
                return [ 'gateways' => $wgpg_list, 'total' => count( $wgpg_list ) ];

            case 'wc_get_tax_rates':
                if ( ! class_exists( 'WooCommerce' ) ) throw new \Exception( 'WooCommerce is not active.' );
                if ( ! current_user_can( 'manage_woocommerce' ) ) throw new \Exception( 'Permission denied.' );
                global $wpdb;
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                $wgtr_rows = $wpdb->get_results(
                    "SELECT tax_rate_id, tax_rate_country, tax_rate_state, tax_rate, tax_rate_name, tax_rate_priority, tax_rate_compound, tax_rate_shipping, tax_rate_class
                     FROM {$wpdb->prefix}woocommerce_tax_rates
                     ORDER BY tax_rate_class, tax_rate_country, tax_rate_priority",
                    ARRAY_A
                );
                $wgtr_list = [];
                foreach ( $wgtr_rows as $wgtr_r ) {
                    $wgtr_list[] = [
                        'id'       => intval( $wgtr_r['tax_rate_id'] ),
                        'country'  => $wgtr_r['tax_rate_country'],
                        'state'    => $wgtr_r['tax_rate_state'],
                        'rate'     => $wgtr_r['tax_rate'] . '%',
                        'name'     => $wgtr_r['tax_rate_name'],
                        'class'    => $wgtr_r['tax_rate_class'] ?: 'standard',
                        'shipping' => (bool) $wgtr_r['tax_rate_shipping'],
                        'compound' => (bool) $wgtr_r['tax_rate_compound'],
                    ];
                }
                return [ 'rates' => $wgtr_list, 'total' => count( $wgtr_list ) ];

            case 'wc_create_order':
                if ( ! class_exists( 'WooCommerce' ) ) throw new \Exception( 'WooCommerce is not active.' );
                if ( ! current_user_can( 'edit_shop_orders' ) ) throw new \Exception( 'Permission denied.' );
                $co_items = $args['line_items'] ?? null;
                if ( ! is_array( $co_items ) || ! $co_items ) throw new \Exception( 'line_items must be a non-empty list.' );
                if ( count( $co_items ) > 100 ) throw new \Exception( 'An order can have at most 100 line items per call.' );
                $co_customer = intval( $args['customer_id'] ?? 0 );
                if ( $co_customer && ! get_userdata( $co_customer ) ) throw new \Exception( 'Customer not found.' );
                $co_status = sanitize_key( $args['status'] ?? 'pending' );
                if ( ! in_array( $co_status, [ 'pending', 'on-hold', 'processing', 'completed' ], true ) ) throw new \Exception( 'status must be pending, on-hold, processing, or completed.' );
                // Validate every input before the order exists, so a bad item never leaves a half-built order behind.
                $co_lines = [];
                foreach ( $co_items as $co_item ) {
                    if ( ! is_array( $co_item ) ) throw new \Exception( 'Each line item must be an object.' );
                    $co_pid  = intval( $co_item['product_id'] ?? 0 );
                    $co_vid  = intval( $co_item['variation_id'] ?? 0 );
                    $co_prod = wc_get_product( $co_vid ? $co_vid : $co_pid );
                    if ( ! $co_prod || 'trash' === $co_prod->get_status() ) throw new \Exception( 'Product ' . ( $co_vid ? $co_vid : $co_pid ) . ' not found.' );
                    if ( $co_vid && $co_prod->get_parent_id() !== $co_pid ) throw new \Exception( "Variation {$co_vid} does not belong to product {$co_pid}." );
                    if ( $co_prod->is_type( 'variable' ) ) throw new \Exception( "Product {$co_pid} is variable; pass a variation_id." );
                    $co_qty = isset( $co_item['quantity'] ) ? intval( $co_item['quantity'] ) : 1;
                    if ( $co_qty < 1 || $co_qty > 10000 ) throw new \Exception( 'quantity must be between 1 and 10000.' );
                    $co_lines[] = [ $co_prod, $co_qty ];
                }
                $co_billing  = $this->sanitize_wc_address( $args['billing'] ?? null );
                $co_shipaddr = $this->sanitize_wc_address( $args['shipping'] ?? null );
                $co_shiplines = [];
                foreach ( (array) ( $args['shipping_lines'] ?? [] ) as $co_sl ) {
                    if ( ! is_array( $co_sl ) || empty( $co_sl['method_title'] ) ) throw new \Exception( 'Each shipping line needs a method_title.' );
                    $co_shiplines[] = [ sanitize_text_field( $co_sl['method_title'] ), sanitize_key( $co_sl['method_id'] ?? '' ), wc_format_decimal( $co_sl['total'] ?? 0 ) ];
                }
                $co_gateway = null;
                if ( ! empty( $args['payment_method'] ) ) {
                    $co_gateways = WC()->payment_gateways()->payment_gateways();
                    $co_gid      = sanitize_text_field( $args['payment_method'] );
                    if ( ! isset( $co_gateways[ $co_gid ] ) ) throw new \Exception( 'Unknown payment method. Use an ID from wc_get_payment_gateways.' );
                    $co_gateway = $co_gateways[ $co_gid ];
                }
                if ( $co_customer && ( ! $co_billing || ! $co_shipaddr ) ) {
                    $co_cust = new \WC_Customer( $co_customer );
                    if ( ! $co_billing )  $co_billing  = array_filter( $co_cust->get_billing() );
                    if ( ! $co_shipaddr ) $co_shipaddr = array_filter( $co_cust->get_shipping() );
                }
                $co_order = wc_create_order( [ 'customer_id' => $co_customer, 'created_via' => 'mcp' ] );
                if ( is_wp_error( $co_order ) ) throw new \Exception( esc_html( $co_order->get_error_message() ) );
                $co_warnings = [];
                try {
                    foreach ( $co_lines as $co_line ) { $co_order->add_product( $co_line[0], $co_line[1] ); }
                    if ( $co_billing )  $co_order->set_address( $co_billing, 'billing' );
                    if ( $co_shipaddr ) $co_order->set_address( $co_shipaddr, 'shipping' );
                    foreach ( $co_shiplines as $co_sl ) {
                        $co_ship_item = new \WC_Order_Item_Shipping();
                        $co_ship_item->set_method_title( $co_sl[0] );
                        $co_ship_item->set_method_id( $co_sl[1] );
                        $co_ship_item->set_total( $co_sl[2] );
                        $co_order->add_item( $co_ship_item );
                    }
                    if ( $co_gateway ) $co_order->set_payment_method( $co_gateway );
                    if ( isset( $args['customer_note'] ) ) $co_order->set_customer_note( sanitize_textarea_field( $args['customer_note'] ) );
                    $co_order->calculate_totals();
                    foreach ( (array) ( $args['coupon_codes'] ?? [] ) as $co_code ) {
                        if ( ! is_string( $co_code ) ) continue;
                        $co_applied = $co_order->apply_coupon( wc_format_coupon_code( sanitize_text_field( $co_code ) ) );
                        if ( is_wp_error( $co_applied ) ) $co_warnings[] = $co_code . ': ' . $co_applied->get_error_message();
                    }
                    $co_order->save();
                    $co_order->add_order_note( __( 'Order created through the MCP connector by an AI client.', 'bcs-mcp-manager' ) );
                    // Status changes run WooCommerce's normal side effects (stock reduction and emails), as in wp-admin.
                    if ( 'pending' !== $co_status ) $co_order->update_status( $co_status );
                } catch ( \Throwable $co_e ) {
                    $co_order->delete( true );
                    throw new \Exception( esc_html( $co_e->getMessage() ) );
                }
                return [ 'order_id' => $co_order->get_id(), 'status' => $co_order->get_status(), 'total' => $co_order->get_total(), 'currency' => $co_order->get_currency(), 'warnings' => $co_warnings, 'edit_url' => $co_order->get_edit_order_url(), 'message' => 'Order created.' ];

            case 'wc_get_product_reviews':
                if ( ! class_exists( 'WooCommerce' ) ) throw new \Exception( 'WooCommerce is not active.' );
                if ( ! current_user_can( 'moderate_comments' ) ) throw new \Exception( 'Permission denied.' );
                $gr_map    = [ 'all' => 'all', 'approved' => 'approve', 'hold' => 'hold', 'spam' => 'spam', 'trash' => 'trash' ];
                $gr_status = $args['status'] ?? 'all';
                if ( ! is_string( $gr_status ) || ! isset( $gr_map[ $gr_status ] ) ) throw new \Exception( 'status must be all, approved, hold, spam, or trash.' );
                $gr_q = [ 'type' => 'review', 'post_type' => 'product', 'status' => $gr_map[ $gr_status ], 'number' => min( max( 1, intval( $args['per_page'] ?? 20 ) ), 100 ), 'orderby' => 'comment_date_gmt', 'order' => 'DESC' ];
                if ( ! empty( $args['product_id'] ) ) $gr_q['post_id'] = intval( $args['product_id'] );
                if ( ! empty( $args['rating'] ) ) {
                    $gr_rating = intval( $args['rating'] );
                    if ( $gr_rating < 1 || $gr_rating > 5 ) throw new \Exception( 'rating must be 1 to 5.' );
                    $gr_q['meta_query'] = [ [ 'key' => 'rating', 'value' => $gr_rating ] ]; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- bounded by number (max 100) and the review comment type.
                }
                return array_map( function ( $c ) {
                    return [ 'id' => (int) $c->comment_ID, 'product_id' => (int) $c->comment_post_ID, 'product_name' => get_the_title( $c->comment_post_ID ), 'author' => $c->comment_author, 'author_email' => $c->comment_author_email, 'rating' => (int) get_comment_meta( $c->comment_ID, 'rating', true ), 'verified' => function_exists( 'wc_review_is_from_verified_owner' ) && wc_review_is_from_verified_owner( $c->comment_ID ), 'status' => wp_get_comment_status( $c ), 'date' => $c->comment_date, 'content' => $c->comment_content ];
                }, get_comments( $gr_q ) );

            case 'wc_moderate_product_review':
                if ( ! class_exists( 'WooCommerce' ) ) throw new \Exception( 'WooCommerce is not active.' );
                $mr_review = $this->get_product_review( $args['review_id'] ?? 0 );
                if ( ! current_user_can( 'moderate_comments' ) || ! current_user_can( 'edit_comment', $mr_review->comment_ID ) ) throw new \Exception( 'Permission denied.' );
                $mr_targets = [ 'approve' => 'approved', 'hold' => 'unapproved', 'spam' => 'spam', 'trash' => 'trash' ];
                $mr_action  = $args['action'] ?? '';
                if ( ! is_string( $mr_action ) || ! isset( $mr_targets[ $mr_action ] ) ) throw new \Exception( 'action must be approve, hold, spam, or trash.' );
                if ( wp_get_comment_status( $mr_review ) === $mr_targets[ $mr_action ] ) return [ 'review_id' => (int) $mr_review->comment_ID, 'status' => $mr_targets[ $mr_action ], 'message' => 'The review already has this status.' ];
                if ( ! wp_set_comment_status( $mr_review->comment_ID, $mr_action ) ) throw new \Exception( 'Failed to update the review.' );
                return [ 'review_id' => (int) $mr_review->comment_ID, 'status' => wp_get_comment_status( $mr_review->comment_ID ), 'message' => 'Review updated.' ];

            case 'wc_reply_to_product_review':
                if ( ! class_exists( 'WooCommerce' ) ) throw new \Exception( 'WooCommerce is not active.' );
                $rr_review = $this->get_product_review( $args['review_id'] ?? 0 );
                if ( ! current_user_can( 'moderate_comments' ) || ! current_user_can( 'read_post', $rr_review->comment_post_ID ) ) throw new \Exception( 'Permission denied.' );
                $rr_content = sanitize_textarea_field( $args['content'] ?? '' );
                if ( '' === trim( $rr_content ) ) throw new \Exception( 'content is required.' );
                $rr_user = wp_get_current_user();
                $rr_id   = wp_insert_comment( wp_slash( [
                    'comment_post_ID'      => (int) $rr_review->comment_post_ID,
                    'comment_parent'       => (int) $rr_review->comment_ID,
                    'comment_content'      => $rr_content,
                    'comment_type'         => 'comment',
                    'comment_approved'     => 1,
                    'user_id'              => $rr_user->ID,
                    'comment_author'       => $rr_user->display_name,
                    'comment_author_email' => $rr_user->user_email,
                    'comment_author_url'   => $rr_user->user_url,
                    'comment_author_IP'    => $this->get_client_ip(),
                    'comment_agent'        => 'MCP',
                ] ) );
                if ( ! $rr_id ) throw new \Exception( 'Failed to post the reply.' );
                return [ 'reply_id' => (int) $rr_id, 'review_id' => (int) $rr_review->comment_ID, 'message' => 'Reply posted.' ];

            case 'wc_create_shipping_zone':
                if ( ! class_exists( 'WooCommerce' ) ) throw new \Exception( 'WooCommerce is not active.' );
                if ( ! current_user_can( 'manage_woocommerce' ) ) throw new \Exception( 'Permission denied.' );
                $csz_name = sanitize_text_field( $args['name'] ?? '' );
                if ( '' === $csz_name ) throw new \Exception( 'name is required.' );
                $csz_zone = new \WC_Shipping_Zone();
                $csz_zone->set_zone_name( $csz_name );
                if ( isset( $args['order'] ) ) $csz_zone->set_zone_order( intval( $args['order'] ) );
                if ( isset( $args['regions'] ) ) $this->set_shipping_zone_regions( $csz_zone, $args['regions'] );
                $csz_zone->save();
                return [ 'zone_id' => $csz_zone->get_id(), 'name' => $csz_zone->get_zone_name(), 'regions' => count( $csz_zone->get_zone_locations() ), 'message' => 'Shipping zone created.' ];

            case 'wc_update_shipping_zone':
                if ( ! class_exists( 'WooCommerce' ) ) throw new \Exception( 'WooCommerce is not active.' );
                if ( ! current_user_can( 'manage_woocommerce' ) ) throw new \Exception( 'Permission denied.' );
                $usz_zone = $this->get_shipping_zone( $args['zone_id'] ?? null );
                if ( 0 === $usz_zone->get_id() ) throw new \Exception( 'The "Rest of the World" zone cannot be renamed, reordered, or given regions. Manage its methods instead.' );
                if ( isset( $args['name'] ) ) {
                    $usz_name = sanitize_text_field( $args['name'] );
                    if ( '' === $usz_name ) throw new \Exception( 'name cannot be empty.' );
                    $usz_zone->set_zone_name( $usz_name );
                }
                if ( isset( $args['order'] ) ) $usz_zone->set_zone_order( intval( $args['order'] ) );
                if ( isset( $args['regions'] ) ) $this->set_shipping_zone_regions( $usz_zone, $args['regions'] );
                $usz_zone->save();
                return [ 'zone_id' => $usz_zone->get_id(), 'name' => $usz_zone->get_zone_name(), 'regions' => count( $usz_zone->get_zone_locations() ), 'message' => 'Shipping zone updated.' ];

            case 'wc_delete_shipping_zone':
                if ( ! class_exists( 'WooCommerce' ) ) throw new \Exception( 'WooCommerce is not active.' );
                if ( ! current_user_can( 'manage_woocommerce' ) ) throw new \Exception( 'Permission denied.' );
                $dsz_zone = $this->get_shipping_zone( $args['zone_id'] ?? null );
                if ( 0 === $dsz_zone->get_id() ) throw new \Exception( 'The "Rest of the World" zone cannot be deleted.' );
                $dsz_id = $dsz_zone->get_id();
                $dsz_zone->delete( true );
                return [ 'zone_id' => $dsz_id, 'message' => 'Shipping zone deleted.' ];

            case 'wc_add_shipping_method':
                if ( ! class_exists( 'WooCommerce' ) ) throw new \Exception( 'WooCommerce is not active.' );
                if ( ! current_user_can( 'manage_woocommerce' ) ) throw new \Exception( 'Permission denied.' );
                $asm_zone   = $this->get_shipping_zone( $args['zone_id'] ?? null );
                $asm_method = sanitize_key( $args['method_id'] ?? '' );
                $asm_known  = WC()->shipping()->get_shipping_method_class_names();
                if ( ! isset( $asm_known[ $asm_method ] ) ) throw new \Exception( 'Unknown shipping method. Available: ' . esc_html( implode( ', ', array_keys( $asm_known ) ) ) . '.' );
                $asm_instance = $asm_zone->add_shipping_method( $asm_method );
                if ( ! $asm_instance ) throw new \Exception( 'This shipping method cannot be added to shipping zones.' );
                try {
                    $asm_result = $this->apply_shipping_method_changes( $asm_zone, $asm_instance, $args['settings'] ?? null, isset( $args['enabled'] ) ? (bool) $args['enabled'] : null );
                } catch ( \Throwable $asm_e ) {
                    $asm_zone->delete_shipping_method( $asm_instance );
                    throw new \Exception( esc_html( $asm_e->getMessage() ) );
                }
                return array_merge( [ 'zone_id' => $asm_zone->get_id(), 'message' => 'Shipping method added.' ], $asm_result );

            case 'wc_update_shipping_method':
                if ( ! class_exists( 'WooCommerce' ) ) throw new \Exception( 'WooCommerce is not active.' );
                if ( ! current_user_can( 'manage_woocommerce' ) ) throw new \Exception( 'Permission denied.' );
                $usm_zone = $this->get_shipping_zone( $args['zone_id'] ?? null );
                if ( ! isset( $args['settings'] ) && ! isset( $args['enabled'] ) ) throw new \Exception( 'Pass settings, enabled, or both.' );
                $usm_result = $this->apply_shipping_method_changes( $usm_zone, intval( $args['instance_id'] ?? 0 ), $args['settings'] ?? null, isset( $args['enabled'] ) ? (bool) $args['enabled'] : null );
                return array_merge( [ 'zone_id' => $usm_zone->get_id(), 'message' => 'Shipping method updated.' ], $usm_result );

            case 'wc_delete_shipping_method':
                if ( ! class_exists( 'WooCommerce' ) ) throw new \Exception( 'WooCommerce is not active.' );
                if ( ! current_user_can( 'manage_woocommerce' ) ) throw new \Exception( 'Permission denied.' );
                $dsm_zone     = $this->get_shipping_zone( $args['zone_id'] ?? null );
                $dsm_instance = intval( $args['instance_id'] ?? 0 );
                $this->find_zone_shipping_method( $dsm_zone, $dsm_instance );
                if ( ! $dsm_zone->delete_shipping_method( $dsm_instance ) ) throw new \Exception( 'Failed to remove the shipping method.' );
                return [ 'zone_id' => $dsm_zone->get_id(), 'instance_id' => $dsm_instance, 'message' => 'Shipping method removed.' ];

            case 'wc_create_tax_rate':
                if ( ! class_exists( 'WooCommerce' ) ) throw new \Exception( 'WooCommerce is not active.' );
                if ( ! current_user_can( 'manage_woocommerce' ) ) throw new \Exception( 'Permission denied.' );
                $ctr_row = $this->prepare_wc_tax_rate( $args, true );
                $ctr_id  = \WC_Tax::_insert_tax_rate( $ctr_row );
                if ( ! $ctr_id ) throw new \Exception( 'Failed to create the tax rate.' );
                $this->set_wc_tax_rate_locations( $ctr_id, $args );
                return [ 'id' => (int) $ctr_id, 'message' => 'Tax rate created.' ];

            case 'wc_update_tax_rate':
                if ( ! class_exists( 'WooCommerce' ) ) throw new \Exception( 'WooCommerce is not active.' );
                if ( ! current_user_can( 'manage_woocommerce' ) ) throw new \Exception( 'Permission denied.' );
                $utr_id = intval( $args['id'] ?? 0 );
                if ( ! $utr_id || ! \WC_Tax::_get_tax_rate( $utr_id ) ) throw new \Exception( 'Tax rate not found.' );
                $utr_row = $this->prepare_wc_tax_rate( $args, false );
                if ( $utr_row ) \WC_Tax::_update_tax_rate( $utr_id, $utr_row );
                $this->set_wc_tax_rate_locations( $utr_id, $args );
                return [ 'id' => $utr_id, 'message' => 'Tax rate updated.' ];

            case 'wc_delete_tax_rate':
                if ( ! class_exists( 'WooCommerce' ) ) throw new \Exception( 'WooCommerce is not active.' );
                if ( ! current_user_can( 'manage_woocommerce' ) ) throw new \Exception( 'Permission denied.' );
                $dtr_id = intval( $args['id'] ?? 0 );
                if ( ! $dtr_id || ! \WC_Tax::_get_tax_rate( $dtr_id ) ) throw new \Exception( 'Tax rate not found.' );
                \WC_Tax::_delete_tax_rate( $dtr_id );
                return [ 'id' => $dtr_id, 'message' => 'Tax rate deleted.' ];

            // ==================== SEO EXTENDED (YOAST / RANK MATH / AIOSEO / SEOPRESS / SLIM SEO / THE SEO FRAMEWORK) ====================
            case 'seo_bulk_get_meta':
                if ( ! current_user_can( 'edit_posts' ) ) throw new \Exception( 'Permission denied.' );
                $sbgm_plugin = $this->detect_seo_plugin();
                if ( 'none' === $sbgm_plugin ) throw new \Exception( 'No supported SEO plugin detected.' );
                $sbgm_type  = $this->listable_post_type( $args['post_type'] ?? 'post' );
                $sbgm_pp    = min( intval( $args['per_page'] ?? 20 ), 100 );
                $sbgm_posts = get_posts( [ 'post_type' => $sbgm_type, 'posts_per_page' => $sbgm_pp, 'post_status' => 'any' ] );
                $sbgm_out   = [];
                foreach ( $sbgm_posts as $sbgm_p ) {
                    if ( ! $this->can_see_post( $sbgm_p ) ) continue;
                    $sbgm_meta = $this->get_seo_meta_for_post( $sbgm_p->ID, $sbgm_plugin );
                    $sbgm_out[] = [
                        'post_id'         => $sbgm_p->ID,
                        'title'           => $sbgm_p->post_title,
                        'seo_title'       => $sbgm_meta['title'],
                        'seo_description' => $sbgm_meta['description'],
                        'focus_keyword'   => $sbgm_meta['focus_keyword'],
                        'noindex'         => $sbgm_meta['noindex'],
                    ];
                }
                return [ 'plugin' => $sbgm_plugin, 'posts' => $sbgm_out, 'total' => count( $sbgm_out ) ];

            case 'seo_get_site_settings':
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                if ( defined( 'WPSEO_VERSION' ) ) {
                    $sgs_opts = get_option( 'wpseo_titles', [] );
                    return [
                        'plugin'               => 'Yoast SEO',
                        'separator'            => $sgs_opts['separator'] ?? '-',
                        'homepage_title'       => $sgs_opts['title-home-wpseo'] ?? '',
                        'homepage_description' => $sgs_opts['metadesc-home-wpseo'] ?? '',
                    ];
                }
                if ( class_exists( 'RankMath' ) ) {
                    $sgs_titles = get_option( 'rank-math-options-titles', [] );
                    return [
                        'plugin'               => 'Rank Math',
                        'separator'            => $sgs_titles['title_separator'] ?? '-',
                        'homepage_title'       => $sgs_titles['homepage_title'] ?? '',
                        'homepage_description' => $sgs_titles['homepage_description'] ?? '',
                    ];
                }
                if ( defined( 'AIOSEO_VERSION' ) || function_exists( 'aioseo' ) ) {
                    $sgs_aio = json_decode( (string) get_option( 'aioseo_options', '' ), true );
                    $sgs_global = $sgs_aio['searchAppearance']['global'] ?? [];
                    return [
                        'plugin'               => 'All in One SEO',
                        'separator'            => $sgs_global['separator'] ?? '-',
                        'homepage_title'       => $sgs_global['siteTitle'] ?? '',
                        'homepage_description' => $sgs_global['metaDescription'] ?? '',
                    ];
                }
                if ( defined( 'SEOPRESS_VERSION' ) || function_exists( 'seopress_init' ) ) {
                    $sgs_sp = get_option( 'seopress_titles_option', [] );
                    return [
                        'plugin'               => 'SEOPress',
                        'separator'            => $sgs_sp['seopress_titles_sep'] ?? '-',
                        'homepage_title'       => $sgs_sp['seopress_titles_home_site_title'] ?? '',
                        'homepage_description' => $sgs_sp['seopress_titles_home_site_desc'] ?? '',
                    ];
                }
                if ( defined( 'SLIM_SEO_VER' ) || defined( 'SLIM_SEO_VERSION' ) || class_exists( 'SlimSEO\\Plugin' ) ) {
                    $sgs_slim = get_option( 'slim_seo', [] );
                    return [
                        'plugin'               => 'Slim SEO',
                        'separator'            => $sgs_slim['separator'] ?? '-',
                        'homepage_title'       => $sgs_slim['home_title'] ?? '',
                        'homepage_description' => $sgs_slim['home_description'] ?? '',
                    ];
                }
                if ( function_exists( 'the_seo_framework' ) || defined( 'THE_SEO_FRAMEWORK_VERSION' ) ) {
                    $sgs_tsf = get_option( 'autodescription-site-settings', [] );
                    return [
                        'plugin'               => 'The SEO Framework',
                        'separator'            => $sgs_tsf['title_separator'] ?? '-',
                        'homepage_title'       => $sgs_tsf['homepage_title'] ?? '',
                        'homepage_description' => $sgs_tsf['homepage_description'] ?? '',
                    ];
                }
                throw new \Exception( 'No supported SEO plugin is active (Yoast SEO, Rank Math, AIOSEO, SEOPress, Slim SEO, or The SEO Framework).' );

            // ==================== CONTACT FORM 7 ====================
            case 'cf7_get_forms':
                if ( ! class_exists( 'WPCF7_ContactForm' ) ) throw new \Exception( 'Contact Form 7 is not active.' );
                if ( ! current_user_can( 'edit_posts' ) ) throw new \Exception( 'Permission denied.' );
                $cf7_forms = \WPCF7_ContactForm::find();
                return array_map( function ( $f ) {
                    return [ 'id' => $f->id(), 'title' => $f->title(), 'shortcode' => '[contact-form-7 id="' . $f->id() . '" title="' . $f->title() . '"]' ];
                }, $cf7_forms );

            case 'cf7_get_form':
                if ( ! class_exists( 'WPCF7_ContactForm' ) ) throw new \Exception( 'Contact Form 7 is not active.' );
                if ( ! current_user_can( 'edit_posts' ) ) throw new \Exception( 'Permission denied.' );
                $cf7_id   = intval( $args['form_id'] );
                $cf7_form = \WPCF7_ContactForm::get_instance( $cf7_id );
                if ( ! $cf7_form ) throw new \Exception( 'Form not found.' );
                // The form body and mail settings (recipients, headers) are only shown to users who may edit the form in Contact Form 7.
                if ( ! current_user_can( 'wpcf7_edit_contact_form', $cf7_form->id() ) ) throw new \Exception( 'Permission denied.' );
                return [
                    'id'    => $cf7_form->id(),
                    'title' => $cf7_form->title(),
                    'form'  => $cf7_form->prop( 'form' ),
                    'mail'  => $cf7_form->prop( 'mail' ),
                ];

            // ==================== WPFORMS ====================
            case 'wpforms_get_forms':
                if ( ! function_exists( 'wpforms' ) ) throw new \Exception( 'WPForms is not active.' );
                // WPForms only shows its forms list to users with its view capability (administrators by default).
                $wpf_can = function_exists( 'wpforms_current_user_can' ) ? wpforms_current_user_can( 'view_forms' ) : current_user_can( 'manage_options' );
                if ( ! $wpf_can ) throw new \Exception( 'Permission denied.' );
                $wpf_forms = get_posts( [ 'post_type' => 'wpforms', 'posts_per_page' => -1, 'post_status' => 'publish' ] );
                return array_map( function ( $f ) {
                    return [ 'id' => $f->ID, 'title' => $f->post_title, 'date_created' => $f->post_date ];
                }, $wpf_forms );

            case 'wpforms_get_entries':
                if ( ! function_exists( 'wpforms' ) ) throw new \Exception( 'WPForms is not active.' );
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                global $wpdb;
                $wpf_table = $wpdb->prefix . 'wpforms_entries';
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpf_table ) ) !== $wpf_table ) {
                    throw new \Exception( 'WPForms entry storage is not available (requires WPForms Pro or entries enabled).' );
                }
                $wpf_fid = intval( $args['form_id'] );
                $wpf_pp  = min( intval( $args['per_page'] ?? 20 ), 100 );
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                $wpf_rows = $wpdb->get_results( $wpdb->prepare( 'SELECT entry_id, fields, date, status FROM %i WHERE form_id = %d ORDER BY date DESC LIMIT %d', $wpf_table, $wpf_fid, $wpf_pp ), ARRAY_A );
                return array_map( function ( $r ) {
                    return [ 'entry_id' => intval( $r['entry_id'] ), 'date' => $r['date'], 'status' => $r['status'], 'fields' => json_decode( $r['fields'], true ) ];
                }, $wpf_rows ?: [] );

            // ==================== MEMBERPRESS ====================
            case 'memberpress_get_memberships':
                if ( ! class_exists( 'MeprProduct' ) ) throw new \Exception( 'MemberPress is not active.' );
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                $mp_products = get_posts( [ 'post_type' => 'memberpressproduct', 'posts_per_page' => -1, 'post_status' => 'publish' ] );
                return array_map( function ( $p ) {
                    $mp_prod = new \MeprProduct( $p->ID );
                    return [ 'id' => $p->ID, 'title' => $p->post_title, 'price' => $mp_prod->price, 'period_type' => $mp_prod->period_type ];
                }, $mp_products );

            case 'memberpress_get_members':
                if ( ! class_exists( 'MeprUser' ) ) throw new \Exception( 'MemberPress is not active.' );
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                global $wpdb;
                $mp_pp    = min( intval( $args['per_page'] ?? 20 ), 100 );
                $mp_table = $wpdb->prefix . 'mepr_transactions';
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                $mp_rows = $wpdb->get_results( $wpdb->prepare(
                    "SELECT DISTINCT u.ID, u.user_login, u.user_email
                     FROM %i u
                     INNER JOIN %i t ON t.user_id = u.ID
                     WHERE t.status IN ('complete','confirmed')
                     ORDER BY u.ID DESC LIMIT %d",
                    $wpdb->users,
                    $mp_table,
                    $mp_pp
                ), ARRAY_A );
                return array_map( function ( $r ) {
                    return [ 'user_id' => intval( $r['ID'] ), 'username' => $r['user_login'], 'email' => $r['user_email'] ];
                }, $mp_rows ?: [] );

            case 'memberpress_get_member':
                if ( ! class_exists( 'MeprUser' ) ) throw new \Exception( 'MemberPress is not active.' );
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                $mp_uid    = intval( $args['user_id'] );
                $mp_wpuser = get_userdata( $mp_uid );
                if ( ! $mp_wpuser ) throw new \Exception( 'User not found.' );
                $mp_mepr_user = new \MeprUser( $mp_uid );
                $mp_subs      = method_exists( $mp_mepr_user, 'active_product_subscriptions' ) ? $mp_mepr_user->active_product_subscriptions( 'ids' ) : [];
                global $wpdb;
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                $mp_txns = $wpdb->get_results( $wpdb->prepare( 'SELECT id, product_id, amount, status, created_at FROM %i WHERE user_id = %d ORDER BY created_at DESC LIMIT 20', $wpdb->prefix . 'mepr_transactions', $mp_uid ), ARRAY_A );
                return [
                    'user_id'               => $mp_uid,
                    'username'              => $mp_wpuser->user_login,
                    'email'                 => $mp_wpuser->user_email,
                    'active_membership_ids' => $mp_subs,
                    'transactions'          => $mp_txns ?: [],
                ];

            // ==================== LEARNDASH ====================
            case 'learndash_get_courses':
                if ( ! post_type_exists( 'sfwd-courses' ) ) throw new \Exception( 'LearnDash is not active.' );
                if ( ! current_user_can( 'edit_posts' ) ) throw new \Exception( 'Permission denied.' );
                $ld_pp      = min( intval( $args['per_page'] ?? 20 ), 100 );
                $ld_courses = get_posts( [ 'post_type' => 'sfwd-courses', 'posts_per_page' => $ld_pp, 'post_status' => 'publish' ] );
                return array_map( function ( $c ) {
                    return [ 'id' => $c->ID, 'title' => $c->post_title, 'permalink' => get_permalink( $c->ID ) ];
                }, $ld_courses );

            case 'learndash_get_course_progress':
                if ( ! function_exists( 'learndash_course_progress' ) ) throw new \Exception( 'LearnDash is not active.' );
                $ld_cid = intval( $args['course_id'] );
                $ld_uid = intval( $args['user_id'] );
                if ( get_current_user_id() !== $ld_uid && ! ( current_user_can( 'edit_users' ) && current_user_can( 'edit_user', $ld_uid ) ) ) throw new \Exception( 'Permission denied.' );
                if ( 'sfwd-courses' !== get_post_type( $ld_cid ) ) throw new \Exception( 'Course not found.' );
                if ( ! get_userdata( $ld_uid ) ) throw new \Exception( 'User not found.' );
                $ld_progress = learndash_course_progress( [ 'user_id' => $ld_uid, 'course_id' => $ld_cid, 'array' => true ] );
                return [ 'course_id' => $ld_cid, 'user_id' => $ld_uid, 'progress' => $ld_progress ];

            case 'learndash_enroll_user':
                if ( ! function_exists( 'ld_update_course_access' ) ) throw new \Exception( 'LearnDash is not active.' );
                if ( ! current_user_can( 'edit_users' ) ) throw new \Exception( 'Permission denied.' );
                $ld_ecid = intval( $args['course_id'] );
                $ld_euid = intval( $args['user_id'] );
                if ( 'sfwd-courses' !== get_post_type( $ld_ecid ) ) throw new \Exception( 'Course not found.' );
                if ( ! get_userdata( $ld_euid ) ) throw new \Exception( 'User not found.' );
                if ( ! current_user_can( 'edit_user', $ld_euid ) ) throw new \Exception( 'Permission denied for this user.' );
                $ld_remove = isset( $args['enroll'] ) && ! $args['enroll'];
                ld_update_course_access( $ld_euid, $ld_ecid, $ld_remove );
                return [ 'course_id' => $ld_ecid, 'user_id' => $ld_euid, 'enrolled' => ! $ld_remove, 'message' => $ld_remove ? 'User access removed.' : 'User enrolled.' ];

            // ==================== EASY DIGITAL DOWNLOADS ====================
            case 'edd_get_products':
                if ( ! class_exists( 'Easy_Digital_Downloads' ) ) throw new \Exception( 'Easy Digital Downloads is not active.' );
                if ( ! current_user_can( 'edit_products' ) && ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                $edd_pp        = min( intval( $args['per_page'] ?? 20 ), 100 );
                $edd_downloads = get_posts( [ 'post_type' => 'download', 'posts_per_page' => $edd_pp, 'post_status' => 'publish' ] );
                return array_map( function ( $d ) {
                    return [ 'id' => $d->ID, 'title' => $d->post_title, 'price' => function_exists( 'edd_get_download_price' ) ? edd_get_download_price( $d->ID ) : null ];
                }, $edd_downloads );

            case 'edd_get_orders':
                if ( ! function_exists( 'edd_get_orders' ) ) throw new \Exception( 'Easy Digital Downloads is not active.' );
                if ( ! current_user_can( 'manage_shop_orders' ) && ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                $edd_o_args = [ 'number' => min( intval( $args['per_page'] ?? 20 ), 100 ) ];
                if ( ! empty( $args['status'] ) ) { $edd_o_args['status'] = sanitize_text_field( $args['status'] ); }
                $edd_orders = edd_get_orders( $edd_o_args );
                return array_map( function ( $o ) {
                    return [ 'id' => $o->id, 'status' => $o->status, 'total' => $o->total, 'email' => $o->email, 'date_created' => $o->date_created ];
                }, $edd_orders );

            case 'edd_get_order':
                if ( ! function_exists( 'edd_get_order' ) ) throw new \Exception( 'Easy Digital Downloads is not active.' );
                if ( ! current_user_can( 'manage_shop_orders' ) && ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                $edd_oid   = intval( $args['order_id'] );
                $edd_order = edd_get_order( $edd_oid );
                if ( ! $edd_order ) throw new \Exception( 'Order not found.' );
                $edd_items = function_exists( 'edd_get_order_items' ) ? edd_get_order_items( [ 'order_id' => $edd_oid ] ) : [];
                return [
                    'id'           => $edd_order->id,
                    'status'       => $edd_order->status,
                    'total'        => $edd_order->total,
                    'email'        => $edd_order->email,
                    'date_created' => $edd_order->date_created,
                    'items'        => array_map( function ( $i ) {
                        return [ 'product_id' => $i->product_id, 'product_name' => $i->product_name, 'quantity' => $i->quantity, 'amount' => $i->amount ];
                    }, $edd_items ),
                ];

            case 'edd_get_customers':
                if ( ! function_exists( 'edd_get_customers' ) ) throw new \Exception( 'Easy Digital Downloads is not active.' );
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                $edd_customers = edd_get_customers( [ 'number' => min( intval( $args['per_page'] ?? 20 ), 100 ) ] );
                return array_map( function ( $c ) {
                    return [ 'id' => $c->id, 'name' => $c->name, 'email' => $c->email, 'purchase_count' => $c->purchase_count, 'purchase_value' => $c->purchase_value ];
                }, $edd_customers );

            case 'edd_get_store_stats':
                if ( ! class_exists( '\EDD\Stats' ) && ! function_exists( 'edd_get_total_earnings' ) ) throw new \Exception( 'Easy Digital Downloads is not active.' );
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                if ( class_exists( '\EDD\Stats' ) ) {
                    $edd_stats = new \EDD\Stats();
                    return [
                        'total_earnings' => $edd_stats->get_order_earnings(),
                        'total_sales'    => $edd_stats->get_order_count(),
                        'today_earnings' => $edd_stats->get_order_earnings( [ 'range' => 'today' ] ),
                        'today_sales'    => $edd_stats->get_order_count( [ 'range' => 'today' ] ),
                    ];
                }
                return [ 'total_earnings' => edd_get_total_earnings(), 'total_sales' => function_exists( 'edd_get_total_sales' ) ? edd_get_total_sales() : null ];

            case 'edd_refund_order':
                if ( ! function_exists( 'edd_refund_order' ) ) throw new \Exception( 'Easy Digital Downloads is not active, or is too old to support refunds (requires 3.0+).' );
                if ( ! current_user_can( 'manage_shop_orders' ) && ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                $ero_id = intval( $args['order_id'] ?? 0 );
                if ( ! edd_get_order( $ero_id ) ) throw new \Exception( 'Order not found.' );
                $ero_refund_id = edd_refund_order( $ero_id );
                if ( is_wp_error( $ero_refund_id ) ) throw new \Exception( esc_html( $ero_refund_id->get_error_message() ) );
                return [ 'order_id' => $ero_id, 'refund_id' => $ero_refund_id, 'message' => 'Order refunded.' ];

            // ==================== BRICKS BUILDER ====================
            case 'bricks_get_page_data':
                if ( ! defined( 'BRICKS_VERSION' ) ) throw new \Exception( 'Bricks is not active.' );
                if ( ! current_user_can( 'edit_posts' ) ) throw new \Exception( 'Permission denied.' );
                $bx_pid = intval( $args['post_id'] );
                if ( ! get_post( $bx_pid ) ) throw new \Exception( 'Post not found.' );
                if ( ! current_user_can( 'edit_post', $bx_pid ) ) throw new \Exception( 'Permission denied.' );
                $bx_content = get_post_meta( $bx_pid, '_bricks_page_content_2', true );
                return [ 'post_id' => $bx_pid, 'elements' => $bx_content ?: [] ];

            case 'bricks_clone_page':
                if ( ! defined( 'BRICKS_VERSION' ) ) throw new \Exception( 'Bricks is not active.' );
                if ( ! current_user_can( 'publish_posts' ) ) throw new \Exception( 'Permission denied.' );
                $bxc_pid = intval( $args['post_id'] );
                $bxc_src = get_post( $bxc_pid );
                if ( ! $bxc_src ) throw new \Exception( 'Post not found.' );
                $this->assert_can_clone( $bxc_src );
                $bxc_new_id = wp_insert_post( wp_slash( [
                    'post_title'   => sanitize_text_field( $args['new_title'] ?? $bxc_src->post_title . ' (Copy)' ),
                    'post_type'    => $bxc_src->post_type,
                    'post_status'  => 'draft',
                    'post_content' => $bxc_src->post_content,
                    'post_author'  => get_current_user_id(),
                ] ), true );
                if ( is_wp_error( $bxc_new_id ) ) throw new \Exception( esc_html( $bxc_new_id->get_error_message() ) );
                foreach ( [ '_bricks_page_content_2', '_bricks_page_header_content', '_bricks_page_footer_content', '_bricks_page_settings' ] as $bxc_key ) {
                    $bxc_val = get_post_meta( $bxc_pid, $bxc_key, true );
                    if ( '' !== $bxc_val ) { update_post_meta( $bxc_new_id, $bxc_key, wp_slash( $bxc_val ) ); }
                }
                return [ 'new_post_id' => $bxc_new_id, 'message' => 'Page cloned with Bricks content.' ];

            // ==================== DIVI ====================
            case 'divi_get_page_data':
                if ( ! defined( 'ET_BUILDER_VERSION' ) ) throw new \Exception( 'Divi Builder is not active.' );
                if ( ! current_user_can( 'edit_posts' ) ) throw new \Exception( 'Permission denied.' );
                $dv_pid  = intval( $args['post_id'] );
                $dv_post = get_post( $dv_pid );
                if ( ! $dv_post ) throw new \Exception( 'Post not found.' );
                if ( ! current_user_can( 'edit_post', $dv_pid ) ) throw new \Exception( 'Permission denied.' );
                return [
                    'post_id'   => $dv_pid,
                    'uses_divi' => 'on' === get_post_meta( $dv_pid, '_et_pb_use_builder', true ),
                    'content'   => $dv_post->post_content,
                ];

            case 'divi_clone_page':
                if ( ! defined( 'ET_BUILDER_VERSION' ) ) throw new \Exception( 'Divi Builder is not active.' );
                if ( ! current_user_can( 'publish_posts' ) ) throw new \Exception( 'Permission denied.' );
                $dvc_pid = intval( $args['post_id'] );
                $dvc_src = get_post( $dvc_pid );
                if ( ! $dvc_src ) throw new \Exception( 'Post not found.' );
                $this->assert_can_clone( $dvc_src );
                $dvc_new_id = wp_insert_post( wp_slash( [
                    'post_title'   => sanitize_text_field( $args['new_title'] ?? $dvc_src->post_title . ' (Copy)' ),
                    'post_type'    => $dvc_src->post_type,
                    'post_status'  => 'draft',
                    'post_content' => $dvc_src->post_content,
                    'post_author'  => get_current_user_id(),
                ] ), true );
                if ( is_wp_error( $dvc_new_id ) ) throw new \Exception( esc_html( $dvc_new_id->get_error_message() ) );
                foreach ( [ '_et_pb_use_builder', '_et_pb_page_layout', '_et_pb_built_for_post_type' ] as $dvc_key ) {
                    $dvc_val = get_post_meta( $dvc_pid, $dvc_key, true );
                    if ( '' !== $dvc_val ) { update_post_meta( $dvc_new_id, $dvc_key, wp_slash( $dvc_val ) ); }
                }
                return [ 'new_post_id' => $dvc_new_id, 'message' => 'Page cloned with Divi content.' ];

            // ==================== REDIRECTION ====================
            case 'redirection_get_redirects':
                if ( ! defined( 'REDIRECTION_VERSION' ) ) throw new \Exception( 'Redirection plugin is not active.' );
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                global $wpdb;
                $rd_pp    = min( intval( $args['per_page'] ?? 20 ), 100 );
                $rd_table = $this->redirection_table();
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                $rd_rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, url, action_data, action_code, status, last_count FROM %i ORDER BY id DESC LIMIT %d', $rd_table, $rd_pp ), ARRAY_A );
                return array_map( function ( $r ) {
                    return [ 'id' => intval( $r['id'] ), 'source' => $r['url'], 'target' => $r['action_data'], 'status_code' => intval( $r['action_code'] ), 'enabled' => 'enabled' === $r['status'], 'hits' => intval( $r['last_count'] ) ];
                }, $rd_rows ?: [] );

            case 'redirection_create_redirect':
                if ( ! defined( 'REDIRECTION_VERSION' ) ) throw new \Exception( 'Redirection plugin is not active.' );
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                global $wpdb;
                $rdc_source = sanitize_text_field( $args['source_url'] );
                $rdc_target = sanitize_text_field( $args['target_url'] );
                $rdc_code   = in_array( intval( $args['status_code'] ?? 301 ), [ 301, 302 ], true ) ? intval( $args['status_code'] ?? 301 ) : 301;
                $rd_table   = $this->redirection_table();
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                $wpdb->insert( $rd_table, [
                    'url'         => $rdc_source,
                    'match_url'   => $rdc_source,
                    'match_type'  => 'url',
                    'action_type' => 'url',
                    'action_code' => $rdc_code,
                    'action_data' => $rdc_target,
                    'group_id'    => 1,
                    'status'      => 'enabled',
                    'position'    => 0,
                    'created'     => current_time( 'mysql' ),
                ], [ '%s', '%s', '%s', '%s', '%d', '%s', '%d', '%s', '%d', '%s' ] );
                if ( ! $wpdb->insert_id ) throw new \Exception( 'Failed to create redirect.' );
                $rdc_id = (int) $wpdb->insert_id;
                Change_Recorder::row_created( 'redirection_items', [ 'id' => $rdc_id ] );
                return [ 'id' => $rdc_id, 'message' => 'Redirect created.' ];

            case 'redirection_delete_redirect':
                if ( ! defined( 'REDIRECTION_VERSION' ) ) throw new \Exception( 'Redirection plugin is not active.' );
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                global $wpdb;
                $rdd_id   = intval( $args['id'] );
                $rd_table = $this->redirection_table();
                Change_Recorder::row_before( 'redirection_items', [ 'id' => $rdd_id ] );
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                $rdd_deleted = $wpdb->delete( $rd_table, [ 'id' => $rdd_id ], [ '%d' ] );
                if ( ! $rdd_deleted ) throw new \Exception( 'Redirect not found.' );
                return [ 'id' => $rdd_id, 'message' => 'Redirect deleted.' ];

            case 'redirection_update_redirect':
                if ( ! defined( 'REDIRECTION_VERSION' ) ) throw new \Exception( 'Redirection plugin is not active.' );
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                global $wpdb;
                $rdu_id       = intval( $args['id'] ?? 0 );
                $rd_table     = $this->redirection_table();
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                $rdu_existing = $wpdb->get_row( $wpdb->prepare( 'SELECT id FROM %i WHERE id = %d', $rd_table, $rdu_id ), ARRAY_A );
                if ( ! $rdu_existing ) throw new \Exception( 'Redirect not found.' );
                Change_Recorder::row_before( 'redirection_items', [ 'id' => $rdu_id ] );
                $rdu_data   = [];
                $rdu_format = [];
                if ( isset( $args['source_url'] ) ) {
                    $rdu_source           = sanitize_text_field( $args['source_url'] );
                    $rdu_data['url']       = $rdu_source;
                    $rdu_format[]          = '%s';
                    $rdu_data['match_url'] = $rdu_source;
                    $rdu_format[]          = '%s';
                }
                if ( isset( $args['target_url'] ) ) { $rdu_data['action_data'] = sanitize_text_field( $args['target_url'] ); $rdu_format[] = '%s'; }
                if ( isset( $args['status_code'] ) ) {
                    $rdu_code = intval( $args['status_code'] );
                    if ( ! in_array( $rdu_code, [ 301, 302 ], true ) ) throw new \Exception( 'status_code must be 301 or 302.' );
                    $rdu_data['action_code'] = $rdu_code;
                    $rdu_format[]            = '%d';
                }
                if ( isset( $args['enabled'] ) ) { $rdu_data['status'] = $args['enabled'] ? 'enabled' : 'disabled'; $rdu_format[] = '%s'; }
                if ( empty( $rdu_data ) ) throw new \Exception( 'No fields to update.' );
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                $wpdb->update( $rd_table, $rdu_data, [ 'id' => $rdu_id ], $rdu_format, [ '%d' ] );
                return [ 'id' => $rdu_id, 'message' => 'Redirect updated.' ];

            // ==================== CACHE STATUS ====================
            case 'wp_get_cache_status':
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                $cs_page_cache = [];
                if ( function_exists( 'rocket_clean_domain' ) ) { $cs_page_cache[] = 'WP Rocket'; }
                if ( function_exists( 'w3tc_flush_all' ) ) { $cs_page_cache[] = 'W3 Total Cache'; }
                if ( function_exists( 'wp_cache_clear_cache' ) ) { $cs_page_cache[] = 'WP Super Cache'; }
                if ( class_exists( 'LiteSpeed\Purge' ) ) { $cs_page_cache[] = 'LiteSpeed Cache'; } // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
                if ( defined( 'AUTOPTIMIZE_PLUGIN_VERSION' ) ) { $cs_page_cache[] = 'Autoptimize'; }
                return [
                    'page_cache_plugins'      => $cs_page_cache,
                    'has_page_cache'          => ! empty( $cs_page_cache ),
                    'persistent_object_cache' => wp_using_ext_object_cache(),
                ];

            // ==================== USERS EXPORT ====================
            case 'wp_export_users_csv':
                // Bulk export of every account's email and roles is administrator-only (WooCommerce gives shop managers list_users).
                if ( ! current_user_can( 'list_users' ) || ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                $ueu_args = [ 'fields' => [ 'ID', 'user_login', 'user_email', 'user_registered' ] ];
                if ( ! empty( $args['role'] ) ) { $ueu_args['role'] = sanitize_text_field( $args['role'] ); }
                $ueu_users = get_users( $ueu_args );
                $ueu_csv_field = function ( $value ) {
                    $value = (string) $value;
                    // Neutralize spreadsheet formula injection (=, +, -, @, tab, CR) and escape embedded quotes.
                    if ( preg_match( '/^[=+\-@\t\r]/', $value ) ) { $value = "'" . $value; }
                    return str_replace( '"', '""', $value );
                };
                $ueu_lines = [ 'ID,Username,Email,Registered,Roles' ];
                foreach ( $ueu_users as $ueu_u ) {
                    $ueu_full  = get_userdata( $ueu_u->ID );
                    $ueu_roles = $ueu_full ? implode( '|', $ueu_full->roles ) : '';
                    $ueu_lines[] = sprintf(
                        '%d,"%s","%s",%s,"%s"',
                        $ueu_u->ID,
                        $ueu_csv_field( $ueu_u->user_login ),
                        $ueu_csv_field( $ueu_u->user_email ),
                        $ueu_u->user_registered,
                        $ueu_csv_field( $ueu_roles )
                    );
                }
                return [ 'csv' => implode( "\n", $ueu_lines ), 'total' => count( $ueu_users ) ];

            // ==================== SITE HEALTH (FULL DIAGNOSTICS) ====================
            case 'wp_get_site_health_tests':
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                if ( ! class_exists( 'WP_Site_Health' ) ) {
                    require_once ABSPATH . 'wp-admin/includes/class-wp-site-health.php';
                }
                $shx_health  = \WP_Site_Health::get_instance();
                $shx_tests   = \WP_Site_Health::get_tests();
                $shx_results = [ 'good' => 0, 'recommended' => 0, 'critical' => 0 ];
                $shx_details = [];
                // Skip "direct" tests that make their own outbound/loopback HTTP requests
                // (rest_availability, http_requests, and — defensively, in case a WP version
                // or plugin moves them out of the "async" group — loopback_requests,
                // background_updates, dotorg_communication, https_status,
                // authorization_header) — running these synchronously inside an in-flight
                // REST request can hang until the connector times out.
                $shx_skip = [ 'rest_availability', 'http_requests', 'loopback_requests', 'background_updates', 'dotorg_communication', 'https_status', 'authorization_header' ];
                // Belt-and-braces: even a test we didn't anticipate that makes an HTTP
                // call should fail fast rather than hang the whole request.
                $shx_clamp_timeout = static function () { return 3; };
                add_filter( 'http_request_timeout', $shx_clamp_timeout, 999 );
                try {
                foreach ( ( $shx_tests['direct'] ?? [] ) as $shx_key => $shx_test ) {
                    if ( in_array( $shx_key, $shx_skip, true ) ) continue;
                    $shx_label  = is_array( $shx_test ) ? ( $shx_test['label'] ?? '' ) : '';
                    $shx_cb     = $shx_test['test'] ?? null;
                    if ( in_array( $shx_cb, $shx_skip, true ) ) continue;
                    $shx_result = null;
                    try {
                        if ( is_string( $shx_cb ) && method_exists( $shx_health, 'get_test_' . $shx_cb ) ) {
                            $shx_result = call_user_func( [ $shx_health, 'get_test_' . $shx_cb ] );
                        } elseif ( is_callable( $shx_cb ) ) {
                            $shx_result = call_user_func( $shx_cb );
                        }
                    } catch ( \Throwable $shx_e ) {
                        continue; // Skip a single misbehaving test rather than failing the whole diagnostic.
                    }
                    if ( ! is_array( $shx_result ) ) continue;
                    $shx_status = $shx_result['status'] ?? 'recommended';
                    if ( isset( $shx_results[ $shx_status ] ) ) { $shx_results[ $shx_status ]++; }
                    $shx_details[] = [ 'label' => $shx_result['label'] ?? $shx_label, 'status' => $shx_status ];
                }
                } finally {
                    remove_filter( 'http_request_timeout', $shx_clamp_timeout, 999 );
                }
                return [ 'summary' => $shx_results, 'tests' => $shx_details ];

            // ==================== BACKUP & MIGRATION (UPDRAFTPLUS) ====================
            case 'backup_list_backups':
                if ( ! class_exists( 'UpdraftPlus' ) ) throw new \Exception( 'UpdraftPlus is not active.' );
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                $ud_history = get_option( 'updraft_backup_history', [] );
                $ud_pp      = min( intval( $args['per_page'] ?? 20 ), 100 );
                $ud_list    = [];
                foreach ( (array) $ud_history as $ud_ts => $ud_set ) {
                    $ud_list[] = [
                        'timestamp' => intval( $ud_ts ),
                        'date'      => gmdate( 'Y-m-d H:i:s', intval( $ud_ts ) ),
                        'includes'  => array_values( array_intersect( [ 'db', 'plugins', 'themes', 'uploads', 'others' ], array_keys( (array) $ud_set ) ) ),
                        'service'   => is_array( $ud_set ) ? ( $ud_set['service'] ?? '' ) : '',
                    ];
                }
                usort( $ud_list, fn( $a, $b ) => $b['timestamp'] <=> $a['timestamp'] );
                return array_slice( $ud_list, 0, $ud_pp );

            case 'backup_run_backup':
                if ( ! class_exists( 'UpdraftPlus' ) ) throw new \Exception( 'UpdraftPlus is not active.' );
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                $ud_allowed = [ 'db', 'plugins', 'themes', 'uploads', 'others' ];
                $ud_types   = ! empty( $args['include'] ) && is_array( $args['include'] )
                    ? array_values( array_intersect( array_map( 'sanitize_key', array_filter( $args['include'], 'is_string' ) ), $ud_allowed ) )
                    : [ 'db', 'plugins', 'themes', 'uploads' ];
                if ( ! $ud_types ) throw new \Exception( 'include must list one or more of: ' . implode( ', ', $ud_allowed ) . '.' );
                $ud_files   = array_values( array_diff( $ud_types, [ 'db' ] ) );
                $ud_options = $ud_files ? [ 'restrict_files_to_override' => $ud_files ] : [];
                // UpdraftPlus's own hooks: files only, database only, or both.
                $ud_hook    = $ud_files ? ( in_array( 'db', $ud_types, true ) ? 'updraft_backupnow_backup_all' : 'updraft_backupnow_backup' ) : 'updraft_backupnow_backup_database';
                // Queue it on WP-Cron, as UpdraftPlus's scheduled backups run, instead of running a full backup inside this request.
                if ( ! wp_next_scheduled( $ud_hook, [ $ud_options ] ) ) {
                    wp_schedule_single_event( time(), $ud_hook, [ $ud_options ] );
                }
                return [ 'message' => 'Backup queued. It starts on the next WP-Cron run; check progress with backup_get_status.', 'include' => $ud_types ];

            case 'backup_get_status':
                if ( ! class_exists( 'UpdraftPlus' ) ) throw new \Exception( 'UpdraftPlus is not active.' );
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                $ud_history = get_option( 'updraft_backup_history', [] );
                $ud_last_ts = ! empty( $ud_history ) ? max( array_keys( (array) $ud_history ) ) : 0;
                return [
                    'running'     => (bool) get_site_transient( 'updraft_semaphore_1' ),
                    'last_backup' => $ud_last_ts ? gmdate( 'Y-m-d H:i:s', intval( $ud_last_ts ) ) : null,
                ];

            // ==================== EMAIL / CRM (FLUENTCRM) ====================
            case 'fluentcrm_get_contacts':
                if ( ! function_exists( 'FluentCrmApi' ) ) throw new \Exception( 'FluentCRM is not active.' );
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                $fc_pp       = min( intval( $args['per_page'] ?? 20 ), 100 );
                $fc_contacts = \FluentCrm\App\Models\Subscriber::orderBy( 'id', 'desc' )->limit( $fc_pp )->get();
                return array_map( function ( $c ) {
                    return [ 'id' => $c->id, 'email' => $c->email, 'first_name' => $c->first_name, 'last_name' => $c->last_name, 'status' => $c->status ];
                }, $fc_contacts->all() );

            case 'fluentcrm_add_contact':
                if ( ! function_exists( 'FluentCrmApi' ) ) throw new \Exception( 'FluentCRM is not active.' );
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                if ( empty( $args['email'] ) || ! is_email( $args['email'] ) ) throw new \Exception( 'A valid email is required.' );
                $fc_contact = FluentCrmApi( 'contacts' )->createOrUpdate( [
                    'email'      => sanitize_email( $args['email'] ),
                    'first_name' => sanitize_text_field( $args['first_name'] ?? '' ),
                    'last_name'  => sanitize_text_field( $args['last_name'] ?? '' ),
                    'status'     => sanitize_text_field( $args['status'] ?? 'subscribed' ),
                ] );
                return [ 'id' => $fc_contact->id, 'message' => 'Contact created or updated.' ];

            case 'fluentcrm_get_campaigns':
                if ( ! function_exists( 'FluentCrmApi' ) ) throw new \Exception( 'FluentCRM is not active.' );
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                $fc_pp2        = min( intval( $args['per_page'] ?? 20 ), 100 );
                $fc_campaigns  = \FluentCrm\App\Models\Campaign::orderBy( 'id', 'desc' )->limit( $fc_pp2 )->get();
                return array_map( function ( $c ) {
                    return [ 'id' => $c->id, 'title' => $c->title, 'status' => $c->status, 'email_subject' => $c->email_subject ];
                }, $fc_campaigns->all() );

            // ==================== NINJA FORMS ====================
            case 'ninjaforms_get_forms':
                if ( ! function_exists( 'Ninja_Forms' ) ) throw new \Exception( 'Ninja Forms is not active.' );
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                $nf_forms = Ninja_Forms()->form()->get_forms();
                return array_map( function ( $f ) {
                    return [ 'id' => $f->get_id(), 'title' => $f->get_setting( 'title' ) ];
                }, $nf_forms );

            case 'ninjaforms_get_entries':
                if ( ! function_exists( 'Ninja_Forms' ) ) throw new \Exception( 'Ninja Forms is not active.' );
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                $nf_fid  = intval( $args['form_id'] );
                $nf_pp   = min( intval( $args['per_page'] ?? 20 ), 100 );
                $nf_subs = Ninja_Forms()->form( $nf_fid )->get_subs( [ 'limit' => $nf_pp, 'order' => 'DESC' ] );
                return array_map( function ( $s ) {
                    return [ 'id' => $s->get_id(), 'date' => $s->get_sub_date(), 'fields' => $s->get_field_values() ];
                }, $nf_subs );

            // ==================== WOOCOMMERCE: SUBSCRIPTIONS + BOOKINGS ====================
            case 'wc_get_subscriptions':
                if ( ! function_exists( 'wcs_get_subscriptions' ) ) throw new \Exception( 'WooCommerce Subscriptions is not active.' );
                if ( ! current_user_can( 'edit_shop_orders' ) ) throw new \Exception( 'Permission denied.' );
                $wcs_pp   = min( intval( $args['per_page'] ?? 20 ), 100 );
                $wcs_subs = wcs_get_subscriptions( [
                    'subscriptions_per_page' => $wcs_pp,
                    'subscription_status'    => sanitize_text_field( $args['status'] ?? 'any' ),
                ] );
                return array_map( function ( $s ) {
                    return [
                        'id'               => $s->get_id(),
                        'status'           => $s->get_status(),
                        'total'            => $s->get_total(),
                        'billing_period'   => $s->get_billing_period(),
                        'billing_interval' => $s->get_billing_interval(),
                        'next_payment'     => $s->get_date( 'next_payment' ),
                    ];
                }, $wcs_subs );

            case 'wc_cancel_subscription':
                if ( ! function_exists( 'wcs_get_subscription' ) ) throw new \Exception( 'WooCommerce Subscriptions is not active.' );
                if ( ! current_user_can( 'edit_shop_orders' ) ) throw new \Exception( 'Permission denied.' );
                $wcs_sub = wcs_get_subscription( intval( $args['id'] ) );
                if ( ! $wcs_sub ) throw new \Exception( 'Subscription not found.' );
                $wcs_sub->update_status( 'cancelled' );
                return [ 'id' => $wcs_sub->get_id(), 'message' => 'Subscription cancelled.' ];

            case 'wc_get_bookings':
                if ( ! post_type_exists( 'wc_booking' ) ) throw new \Exception( 'WooCommerce Bookings is not active.' );
                if ( ! current_user_can( 'edit_shop_orders' ) ) throw new \Exception( 'Permission denied.' );
                $wcb_pp       = min( intval( $args['per_page'] ?? 20 ), 100 );
                $wcb_bookings = get_posts( [ 'post_type' => 'wc_booking', 'posts_per_page' => $wcb_pp, 'post_status' => 'any' ] );
                return array_map( function ( $b ) {
                    return [
                        'id'         => $b->ID,
                        'status'     => $b->post_status,
                        'product_id' => intval( get_post_meta( $b->ID, '_booking_product_id', true ) ),
                        'start'      => get_post_meta( $b->ID, '_booking_start', true ),
                        'end'        => get_post_meta( $b->ID, '_booking_end', true ),
                    ];
                }, $wcb_bookings );

            // ==================== BUDDYPRESS ====================
            case 'bp_get_members':
                if ( ! class_exists( 'BuddyPress' ) ) throw new \Exception( 'BuddyPress is not active.' );
                if ( ! current_user_can( 'list_users' ) ) throw new \Exception( 'Permission denied.' );
                $bpm_pp    = min( intval( $args['per_page'] ?? 20 ), 100 );
                $bpm_query = new \BP_User_Query( [ 'per_page' => $bpm_pp, 'type' => 'active', 'populate_extras' => true ] );
                return array_map( function ( $u ) {
                    return [
                        'id'           => (int) $u->ID,
                        'username'     => $u->user_login,
                        'display_name' => function_exists( 'bp_core_get_user_displayname' ) ? bp_core_get_user_displayname( $u->ID ) : $u->display_name,
                        'last_active'  => function_exists( 'bp_get_user_last_activity' ) ? bp_get_user_last_activity( $u->ID ) : null,
                    ];
                }, array_values( $bpm_query->results ) );

            case 'bp_get_member_profile':
                if ( ! class_exists( 'BuddyPress' ) ) throw new \Exception( 'BuddyPress is not active.' );
                if ( ! function_exists( 'bp_is_active' ) || ! bp_is_active( 'xprofile' ) ) throw new \Exception( 'BuddyPress Extended Profiles component is not active.' );
                if ( ! current_user_can( 'list_users' ) ) throw new \Exception( 'Permission denied.' );
                $bpp_uid = intval( $args['user_id'] );
                if ( ! get_userdata( $bpp_uid ) ) throw new \Exception( 'User not found.' );
                $bpp_groups = \BP_XProfile_Group::get( [ 'user_id' => $bpp_uid, 'fetch_fields' => true, 'fetch_field_data' => true ] );
                $bpp_fields = [];
                foreach ( $bpp_groups as $bpp_g ) {
                    foreach ( $bpp_g->fields as $bpp_f ) {
                        $bpp_fields[] = [ 'field' => $bpp_f->name, 'value' => $bpp_f->data->value ?? '' ];
                    }
                }
                return [ 'user_id' => $bpp_uid, 'fields' => $bpp_fields ];

            case 'bp_get_activity':
                if ( ! function_exists( 'bp_activity_get' ) ) throw new \Exception( 'The BuddyPress Activity component is not active.' );
                if ( ! current_user_can( 'read' ) ) throw new \Exception( 'Permission denied.' );
                $bpa_pp   = min( intval( $args['per_page'] ?? 20 ), 100 );
                $bpa_args = [ 'per_page' => $bpa_pp ];
                if ( ! empty( $args['user_id'] ) ) { $bpa_args['user_id'] = intval( $args['user_id'] ); }
                $bpa_res = bp_activity_get( $bpa_args );
                return array_map( function ( $a ) {
                    return [ 'id' => (int) $a->id, 'user_id' => (int) $a->user_id, 'type' => $a->type, 'content' => wp_strip_all_tags( $a->content ), 'date' => $a->date_recorded ];
                }, $bpa_res['activities'] ?? [] );

            case 'bp_post_activity':
                if ( ! function_exists( 'bp_activity_add' ) ) throw new \Exception( 'The BuddyPress Activity component is not active.' );
                if ( ! current_user_can( 'publish_posts' ) ) throw new \Exception( 'Permission denied.' );
                $bppa_uid = ! empty( $args['user_id'] ) ? intval( $args['user_id'] ) : get_current_user_id();
                if ( $bppa_uid !== get_current_user_id() && ! current_user_can( 'edit_users' ) ) throw new \Exception( 'Permission denied to post as another user.' );
                $bppa_id = bp_activity_add( [
                    'content'  => wp_kses_post( $args['content'] ),
                    'user_id'  => $bppa_uid,
                    'component' => 'activity',
                    'type'     => 'activity_update',
                ] );
                if ( ! $bppa_id ) throw new \Exception( 'Failed to post activity.' );
                return [ 'id' => (int) $bppa_id, 'message' => 'Activity posted.' ];

            case 'bp_get_groups':
                if ( ! class_exists( 'BuddyPress' ) || ! function_exists( 'groups_get_groups' ) ) throw new \Exception( 'BuddyPress Groups component is not active.' );
                if ( ! current_user_can( 'read' ) ) throw new \Exception( 'Permission denied.' );
                $bpg_pp  = min( intval( $args['per_page'] ?? 20 ), 100 );
                $bpg_res = groups_get_groups( [ 'per_page' => $bpg_pp ] );
                return array_map( function ( $g ) {
                    return [ 'id' => (int) $g->id, 'name' => $g->name, 'description' => wp_strip_all_tags( $g->description ), 'status' => $g->status, 'member_count' => (int) $g->total_member_count ];
                }, $bpg_res['groups'] ?? [] );

            case 'bp_create_group':
                if ( ! class_exists( 'BuddyPress' ) || ! function_exists( 'groups_create_group' ) ) throw new \Exception( 'BuddyPress Groups component is not active.' );
                if ( ! current_user_can( 'publish_posts' ) ) throw new \Exception( 'Permission denied.' );
                $bpcg_id = groups_create_group( [
                    'name'        => sanitize_text_field( $args['name'] ),
                    'description' => sanitize_textarea_field( $args['description'] ?? '' ),
                    'status'      => in_array( $args['status'] ?? 'public', [ 'public', 'private', 'hidden' ], true ) ? $args['status'] : 'public',
                    'creator_id'  => get_current_user_id(),
                ] );
                if ( ! $bpcg_id ) throw new \Exception( 'Failed to create group.' );
                return [ 'id' => (int) $bpcg_id, 'message' => 'Group created.' ];

            case 'bp_get_group_members':
                if ( ! class_exists( 'BuddyPress' ) || ! function_exists( 'groups_get_group_members' ) ) throw new \Exception( 'BuddyPress Groups component is not active.' );
                if ( ! current_user_can( 'read' ) ) throw new \Exception( 'Permission denied.' );
                $bpgm_pp   = min( intval( $args['per_page'] ?? 20 ), 100 );
                $bpgm_res  = groups_get_group_members( [ 'group_id' => intval( $args['group_id'] ), 'per_page' => $bpgm_pp ] );
                return array_map( function ( $m ) {
                    return [ 'id' => (int) $m->ID, 'username' => $m->user_login, 'display_name' => function_exists( 'bp_core_get_user_displayname' ) ? bp_core_get_user_displayname( $m->ID ) : $m->display_name ];
                }, $bpgm_res['members'] ?? [] );

            case 'bp_get_friends':
                if ( ! class_exists( 'BuddyPress' ) || ! function_exists( 'friends_get_friend_user_ids' ) ) throw new \Exception( 'BuddyPress Friends component is not active.' );
                if ( ! current_user_can( 'list_users' ) ) throw new \Exception( 'Permission denied.' );
                $bpf_uid = intval( $args['user_id'] );
                if ( ! get_userdata( $bpf_uid ) ) throw new \Exception( 'User not found.' );
                $bpf_ids = friends_get_friend_user_ids( $bpf_uid );
                return array_map( function ( $fid ) {
                    $fu = get_userdata( $fid );
                    return [ 'id' => (int) $fid, 'username' => $fu ? $fu->user_login : null, 'display_name' => function_exists( 'bp_core_get_user_displayname' ) ? bp_core_get_user_displayname( $fid ) : ( $fu ? $fu->display_name : null ) ];
                }, $bpf_ids ?: [] );

            // ==================== THE EVENTS CALENDAR ====================
            case 'tec_get_events':
                if ( ! class_exists( 'Tribe__Events__Main' ) ) throw new \Exception( 'The Events Calendar is not active.' );
                if ( ! current_user_can( 'edit_posts' ) ) throw new \Exception( 'Permission denied.' );
                $tge_pp   = min( intval( $args['per_page'] ?? 20 ), 100 );
                $tge_q    = [ 'post_type' => 'tribe_events', 'posts_per_page' => $tge_pp, 'meta_key' => '_EventStartDate', 'orderby' => 'meta_value', 'order' => 'ASC' ]; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
                if ( ! isset( $args['upcoming_only'] ) || ! empty( $args['upcoming_only'] ) ) {
                    $tge_q['meta_query'] = [ [ 'key' => '_EventStartDate', 'value' => current_time( 'Y-m-d H:i:s' ), 'compare' => '>=', 'type' => 'DATETIME' ] ]; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
                }
                $tge_events = get_posts( $tge_q );
                return array_map( function ( $e ) {
                    return [
                        'id'         => $e->ID,
                        'title'      => $e->post_title,
                        'start_date' => get_post_meta( $e->ID, '_EventStartDate', true ),
                        'end_date'   => get_post_meta( $e->ID, '_EventEndDate', true ),
                        'venue_id'   => intval( get_post_meta( $e->ID, '_EventVenueID', true ) ),
                    ];
                }, $tge_events );

            case 'tec_get_event':
                if ( ! class_exists( 'Tribe__Events__Main' ) ) throw new \Exception( 'The Events Calendar is not active.' );
                $tgo_post = get_post( intval( $args['id'] ) );
                if ( ! $tgo_post || 'tribe_events' !== $tgo_post->post_type ) throw new \Exception( 'Event not found.' );
                if ( ! $this->can_read_post_content( $tgo_post ) ) throw new \Exception( 'Permission denied.' );
                $tgo_venue_id = intval( get_post_meta( $tgo_post->ID, '_EventVenueID', true ) );
                $tgo_org_id   = intval( get_post_meta( $tgo_post->ID, '_EventOrganizerID', true ) );
                return [
                    'id'            => $tgo_post->ID,
                    'title'         => $tgo_post->post_title,
                    'content'       => $tgo_post->post_content,
                    'start_date'    => get_post_meta( $tgo_post->ID, '_EventStartDate', true ),
                    'end_date'      => get_post_meta( $tgo_post->ID, '_EventEndDate', true ),
                    'all_day'       => (bool) get_post_meta( $tgo_post->ID, '_EventAllDay', true ),
                    'cost'          => (string) get_post_meta( $tgo_post->ID, '_EventCost', true ),
                    'venue_id'      => $tgo_venue_id,
                    'venue_name'    => $tgo_venue_id ? get_the_title( $tgo_venue_id ) : null,
                    'organizer_id'  => $tgo_org_id,
                    'organizer_name' => $tgo_org_id ? get_the_title( $tgo_org_id ) : null,
                    'url'           => get_permalink( $tgo_post ),
                ];

            case 'tec_create_event':
                if ( ! class_exists( 'Tribe__Events__Main' ) ) throw new \Exception( 'The Events Calendar is not active.' );
                $tce_type = get_post_type_object( 'tribe_events' );
                if ( ! $tce_type || ! current_user_can( $tce_type->cap->publish_posts ) ) throw new \Exception( 'Permission denied.' );
                $tce_start = $this->tec_datetime( $args['start_date'] ?? '' );
                $tce_end   = $this->tec_datetime( $args['end_date'] ?? '' );
                if ( $tce_end < $tce_start ) throw new \Exception( 'end_date must not be before start_date.' );
                $tce_id = wp_insert_post( wp_slash( [
                    'post_type'    => 'tribe_events',
                    'post_title'   => sanitize_text_field( $args['title'] ),
                    'post_content' => wp_kses_post( $args['content'] ?? '' ),
                    'post_status'  => 'publish',
                ] ), true );
                if ( is_wp_error( $tce_id ) ) throw new \Exception( esc_html( $tce_id->get_error_message() ) );
                update_post_meta( $tce_id, '_EventStartDate', $tce_start );
                update_post_meta( $tce_id, '_EventEndDate', $tce_end );
                if ( ! empty( $args['venue_id'] ) ) { update_post_meta( $tce_id, '_EventVenueID', intval( $args['venue_id'] ) ); }
                if ( ! empty( $args['organizer_id'] ) ) { update_post_meta( $tce_id, '_EventOrganizerID', intval( $args['organizer_id'] ) ); }
                return [ 'id' => $tce_id, 'url' => get_permalink( $tce_id ), 'message' => 'Event created.' ];

            case 'tec_update_event':
                if ( ! class_exists( 'Tribe__Events__Main' ) ) throw new \Exception( 'The Events Calendar is not active.' );
                $tue_id   = intval( $args['id'] );
                $tue_post = get_post( $tue_id );
                if ( ! $tue_post || 'tribe_events' !== $tue_post->post_type ) throw new \Exception( 'Event not found.' );
                if ( ! current_user_can( 'edit_post', $tue_id ) ) throw new \Exception( 'Permission denied.' );
                $tue_data = [ 'ID' => $tue_id ];
                if ( isset( $args['title'] ) )   $tue_data['post_title']   = sanitize_text_field( $args['title'] );
                if ( isset( $args['content'] ) ) $tue_data['post_content'] = wp_kses_post( $args['content'] );
                $tue_start = isset( $args['start_date'] ) ? $this->tec_datetime( $args['start_date'] ) : (string) get_post_meta( $tue_id, '_EventStartDate', true );
                $tue_end   = isset( $args['end_date'] ) ? $this->tec_datetime( $args['end_date'] ) : (string) get_post_meta( $tue_id, '_EventEndDate', true );
                if ( $tue_start && $tue_end && $tue_end < $tue_start ) throw new \Exception( 'end_date must not be before start_date.' );
                if ( count( $tue_data ) > 1 ) {
                    $tue_r = wp_update_post( wp_slash( $tue_data ), true );
                    if ( is_wp_error( $tue_r ) ) throw new \Exception( esc_html( $tue_r->get_error_message() ) );
                }
                if ( isset( $args['start_date'] ) ) { update_post_meta( $tue_id, '_EventStartDate', $tue_start ); }
                if ( isset( $args['end_date'] ) )   { update_post_meta( $tue_id, '_EventEndDate', $tue_end ); }
                return [ 'id' => $tue_id, 'message' => 'Event updated.' ];

            case 'tec_delete_event':
                if ( ! class_exists( 'Tribe__Events__Main' ) ) throw new \Exception( 'The Events Calendar is not active.' );
                $tde_id   = intval( $args['id'] );
                $tde_post = get_post( $tde_id );
                if ( ! $tde_post || 'tribe_events' !== $tde_post->post_type ) throw new \Exception( 'Event not found.' );
                if ( ! current_user_can( 'delete_post', $tde_id ) ) throw new \Exception( 'Permission denied.' );
                $tde_result = wp_delete_post( $tde_id, ! empty( $args['force'] ) );
                if ( ! $tde_result ) throw new \Exception( 'Failed to delete event.' );
                return [ 'id' => $tde_id, 'message' => ! empty( $args['force'] ) ? 'Event permanently deleted.' : 'Event moved to trash.' ];

            case 'tec_get_venues':
                if ( ! class_exists( 'Tribe__Events__Main' ) ) throw new \Exception( 'The Events Calendar is not active.' );
                if ( ! current_user_can( 'edit_posts' ) ) throw new \Exception( 'Permission denied.' );
                $tgv_pp     = min( intval( $args['per_page'] ?? 20 ), 100 );
                $tgv_venues = get_posts( [ 'post_type' => 'tribe_venue', 'posts_per_page' => $tgv_pp ] );
                return array_map( function ( $v ) {
                    return [
                        'id'      => $v->ID,
                        'name'    => $v->post_title,
                        'address' => get_post_meta( $v->ID, '_VenueAddress', true ),
                        'city'    => get_post_meta( $v->ID, '_VenueCity', true ),
                        'country' => get_post_meta( $v->ID, '_VenueCountry', true ),
                    ];
                }, $tgv_venues );

            case 'tec_create_venue':
                if ( ! class_exists( 'Tribe__Events__Main' ) ) throw new \Exception( 'The Events Calendar is not active.' );
                $tcv_type = get_post_type_object( 'tribe_venue' );
                if ( ! $tcv_type || ! current_user_can( $tcv_type->cap->publish_posts ) ) throw new \Exception( 'Permission denied.' );
                $tcv_id = wp_insert_post( wp_slash( [ 'post_type' => 'tribe_venue', 'post_title' => sanitize_text_field( $args['name'] ), 'post_status' => 'publish' ] ), true );
                if ( is_wp_error( $tcv_id ) ) throw new \Exception( esc_html( $tcv_id->get_error_message() ) );
                if ( ! empty( $args['address'] ) ) { update_post_meta( $tcv_id, '_VenueAddress', wp_slash( sanitize_text_field( $args['address'] ) ) ); }
                if ( ! empty( $args['city'] ) )    { update_post_meta( $tcv_id, '_VenueCity', wp_slash( sanitize_text_field( $args['city'] ) ) ); }
                if ( ! empty( $args['country'] ) ) { update_post_meta( $tcv_id, '_VenueCountry', wp_slash( sanitize_text_field( $args['country'] ) ) ); }
                return [ 'id' => $tcv_id, 'message' => 'Venue created.' ];

            case 'tec_get_organizers':
                if ( ! class_exists( 'Tribe__Events__Main' ) ) throw new \Exception( 'The Events Calendar is not active.' );
                if ( ! current_user_can( 'edit_posts' ) ) throw new \Exception( 'Permission denied.' );
                $tgo_pp         = min( intval( $args['per_page'] ?? 20 ), 100 );
                $tgo_organizers = get_posts( [ 'post_type' => 'tribe_organizer', 'posts_per_page' => $tgo_pp ] );
                return array_map( function ( $o ) {
                    return [ 'id' => $o->ID, 'name' => $o->post_title, 'email' => get_post_meta( $o->ID, '_OrganizerEmail', true ), 'phone' => get_post_meta( $o->ID, '_OrganizerPhone', true ) ];
                }, $tgo_organizers );

            case 'tec_get_categories':
                if ( ! class_exists( 'Tribe__Events__Main' ) ) throw new \Exception( 'The Events Calendar is not active.' );
                if ( ! current_user_can( 'edit_posts' ) ) throw new \Exception( 'Permission denied.' );
                $tgc_terms = get_terms( [ 'taxonomy' => 'tribe_events_cat', 'hide_empty' => false ] );
                if ( is_wp_error( $tgc_terms ) ) throw new \Exception( esc_html( $tgc_terms->get_error_message() ) );
                return array_map( function ( $t ) { return [ 'id' => $t->term_id, 'name' => $t->name, 'slug' => $t->slug, 'count' => $t->count ]; }, $tgc_terms );

            // ==================== WPML / POLYLANG ====================
            case 'wpml_get_languages':
                if ( ! defined( 'ICL_SITEPRESS_VERSION' ) && ! function_exists( 'pll_languages_list' ) ) throw new \Exception( 'WPML or Polylang is not active.' );
                if ( ! current_user_can( 'edit_posts' ) ) throw new \Exception( 'Permission denied.' );
                if ( function_exists( 'pll_languages_list' ) ) {
                    $wml_default = function_exists( 'pll_default_language' ) ? pll_default_language() : '';
                    return array_map( function ( $c ) use ( $wml_default ) { return [ 'code' => $c, 'default' => $c === $wml_default ]; }, pll_languages_list( [ 'fields' => 'slug' ] ) );
                }
                // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- third-party WPML hook, not ours to prefix.
                $wml_langs   = apply_filters( 'wpml_active_languages', null, [ 'skip_missing' => 0 ] );
                // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- third-party WPML hook, not ours to prefix.
                $wml_default = apply_filters( 'wpml_default_language', null );
                return array_map( function ( $l ) use ( $wml_default ) {
                    return [ 'code' => $l['language_code'], 'name' => $l['native_name'], 'default' => $l['language_code'] === $wml_default ];
                }, array_values( (array) $wml_langs ) );

            case 'wpml_get_translations':
                if ( ! defined( 'ICL_SITEPRESS_VERSION' ) && ! function_exists( 'pll_get_post_translations' ) ) throw new \Exception( 'WPML or Polylang is not active.' );
                if ( ! current_user_can( 'edit_posts' ) ) throw new \Exception( 'Permission denied.' );
                $wgt_pid = intval( $args['post_id'] );
                if ( ! get_post( $wgt_pid ) ) throw new \Exception( 'Post not found.' );
                if ( ! $this->can_see_post( get_post( $wgt_pid ) ) ) throw new \Exception( 'Permission denied.' );
                if ( function_exists( 'pll_get_post_translations' ) ) {
                    $wgt_out = [];
                    foreach ( pll_get_post_translations( $wgt_pid ) as $wgt_lang => $wgt_id ) {
                        $wgt_p = get_post( $wgt_id );
                        if ( $wgt_p && $this->can_see_post( $wgt_p ) ) { $wgt_out[] = [ 'language' => $wgt_lang, 'post_id' => $wgt_id, 'title' => $wgt_p->post_title, 'status' => $wgt_p->post_status ]; }
                    }
                    return $wgt_out;
                }
                // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- third-party WPML hook, not ours to prefix.
                $wgt_trid  = apply_filters( 'wpml_element_trid', null, $wgt_pid, 'post_' . get_post_type( $wgt_pid ) );
                // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- third-party WPML hook, not ours to prefix.
                $wgt_trans = apply_filters( 'wpml_get_element_translations', null, $wgt_trid, 'post_' . get_post_type( $wgt_pid ) );
                $wgt_out   = [];
                foreach ( (array) $wgt_trans as $wgt_lang => $wgt_t ) {
                    $wgt_p = get_post( $wgt_t->element_id );
                    if ( $wgt_p && $this->can_see_post( $wgt_p ) ) { $wgt_out[] = [ 'language' => $wgt_lang, 'post_id' => $wgt_t->element_id, 'title' => $wgt_p->post_title, 'status' => $wgt_p->post_status ]; }
                }
                return $wgt_out;

            case 'wpml_translate_post':
                if ( ! defined( 'ICL_SITEPRESS_VERSION' ) && ! function_exists( 'pll_save_post_translations' ) ) throw new \Exception( 'WPML or Polylang is not active.' );
                $wtp_pid = intval( $args['post_id'] );
                $wtp_src = get_post( $wtp_pid );
                if ( ! $wtp_src ) throw new \Exception( 'Post not found.' );
                if ( ! current_user_can( 'edit_post', $wtp_pid ) || ! current_user_can( 'publish_posts' ) ) throw new \Exception( 'Permission denied.' );
                $wtp_lang = sanitize_text_field( $args['target_language'] ?? '' );
                if ( ! $wtp_lang ) throw new \Exception( 'target_language is required.' );
                $wtp_new_id = wp_insert_post( wp_slash( [
                    'post_title'   => sanitize_text_field( $args['title'] ),
                    'post_content' => isset( $args['content'] ) ? wp_kses_post( $args['content'] ) : $wtp_src->post_content,
                    'post_type'    => $wtp_src->post_type,
                    'post_status'  => 'draft',
                ] ), true );
                if ( is_wp_error( $wtp_new_id ) ) throw new \Exception( esc_html( $wtp_new_id->get_error_message() ) );
                if ( function_exists( 'pll_set_post_language' ) ) {
                    pll_set_post_language( $wtp_new_id, $wtp_lang );
                    $wtp_existing              = pll_get_post_translations( $wtp_pid );
                    $wtp_existing[ $wtp_lang ] = $wtp_new_id;
                    pll_save_post_translations( $wtp_existing );
                } else {
                    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- third-party WPML hook, not ours to prefix.
                    $wtp_src_lang = apply_filters( 'wpml_post_language_details', null, $wtp_pid );
                    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- third-party WPML hook, not ours to prefix.
                    do_action( 'wpml_set_element_language_details', [
                        'element_id'           => $wtp_new_id,
                        'element_type'         => 'post_' . $wtp_src->post_type,
                        'trid'                 => is_array( $wtp_src_lang ) ? ( $wtp_src_lang['trid'] ?? null ) : null,
                        'language_code'        => $wtp_lang,
                        'source_language_code' => is_array( $wtp_src_lang ) ? ( $wtp_src_lang['language_code'] ?? null ) : null,
                    ] );
                }
                return [ 'new_post_id' => $wtp_new_id, 'source_post_id' => $wtp_pid, 'language' => $wtp_lang, 'message' => 'Translation created as draft.' ];

            case 'wpml_get_post_language':
                if ( ! defined( 'ICL_SITEPRESS_VERSION' ) && ! function_exists( 'pll_get_post_language' ) ) throw new \Exception( 'WPML or Polylang is not active.' );
                if ( ! current_user_can( 'edit_posts' ) ) throw new \Exception( 'Permission denied.' );
                $wgpl_pid = intval( $args['post_id'] ?? 0 );
                if ( ! get_post( $wgpl_pid ) ) throw new \Exception( 'Post not found.' );
                if ( ! $this->can_see_post( get_post( $wgpl_pid ) ) ) throw new \Exception( 'Permission denied.' );
                if ( function_exists( 'pll_get_post_language' ) ) {
                    return [ 'post_id' => $wgpl_pid, 'language' => pll_get_post_language( $wgpl_pid, 'slug' ) ?: null ];
                }
                // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- third-party WPML hook, not ours to prefix.
                $wgpl_details = apply_filters( 'wpml_post_language_details', null, $wgpl_pid );
                return [ 'post_id' => $wgpl_pid, 'language' => is_array( $wgpl_details ) ? ( $wgpl_details['language_code'] ?? null ) : null ];

            case 'wpml_set_post_language':
                if ( ! defined( 'ICL_SITEPRESS_VERSION' ) && ! function_exists( 'pll_set_post_language' ) ) throw new \Exception( 'WPML or Polylang is not active.' );
                $wspl_pid = intval( $args['post_id'] ?? 0 );
                if ( ! get_post( $wspl_pid ) ) throw new \Exception( 'Post not found.' );
                if ( ! current_user_can( 'edit_post', $wspl_pid ) ) throw new \Exception( 'Permission denied.' );
                $wspl_lang = sanitize_text_field( $args['language'] ?? '' );
                if ( ! $wspl_lang ) throw new \Exception( 'language is required.' );
                if ( function_exists( 'pll_set_post_language' ) ) {
                    pll_set_post_language( $wspl_pid, $wspl_lang );
                } else {
                    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- third-party WPML hook, not ours to prefix.
                    $wspl_existing = apply_filters( 'wpml_element_language_details', null, [ 'element_id' => $wspl_pid, 'element_type' => 'post_' . get_post_type( $wspl_pid ) ] );
                    Change_Recorder::row_before( 'icl_translations', [ 'element_id' => $wspl_pid, 'element_type' => 'post_' . get_post_type( $wspl_pid ) ] );
                    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- third-party WPML hook, not ours to prefix.
                    do_action( 'wpml_set_element_language_details', [
                        'element_id'    => $wspl_pid,
                        'element_type'  => 'post_' . get_post_type( $wspl_pid ),
                        'trid'          => is_object( $wspl_existing ) ? ( $wspl_existing->trid ?? null ) : null,
                        'language_code' => $wspl_lang,
                    ] );
                }
                return [ 'post_id' => $wspl_pid, 'language' => $wspl_lang, 'message' => 'Post language updated.' ];

            case 'wpml_get_term_translations':
                if ( ! defined( 'ICL_SITEPRESS_VERSION' ) && ! function_exists( 'pll_get_term_translations' ) ) throw new \Exception( 'WPML or Polylang is not active.' );
                if ( ! current_user_can( 'edit_posts' ) ) throw new \Exception( 'Permission denied.' );
                $wgtt_tid = intval( $args['term_id'] ?? 0 );
                $wgtt_tax = sanitize_text_field( $args['taxonomy'] ?? '' );
                if ( ! $wgtt_tid || ! $wgtt_tax ) throw new \Exception( 'term_id and taxonomy are required.' );
                if ( ! get_term( $wgtt_tid, $wgtt_tax ) ) throw new \Exception( 'Term not found.' );
                if ( function_exists( 'pll_get_term_translations' ) ) {
                    $wgtt_out = [];
                    foreach ( pll_get_term_translations( $wgtt_tid ) as $wgtt_lang => $wgtt_id ) {
                        $wgtt_t = get_term( $wgtt_id, $wgtt_tax );
                        if ( $wgtt_t && ! is_wp_error( $wgtt_t ) ) { $wgtt_out[] = [ 'language' => $wgtt_lang, 'term_id' => $wgtt_id, 'name' => $wgtt_t->name ]; }
                    }
                    return $wgtt_out;
                }
                // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- third-party WPML hook, not ours to prefix.
                $wgtt_trid  = apply_filters( 'wpml_element_trid', null, $wgtt_tid, 'tax_' . $wgtt_tax );
                // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- third-party WPML hook, not ours to prefix.
                $wgtt_trans = apply_filters( 'wpml_get_element_translations', null, $wgtt_trid, 'tax_' . $wgtt_tax );
                $wgtt_out   = [];
                foreach ( (array) $wgtt_trans as $wgtt_lang => $wgtt_t ) {
                    $wgtt_term = get_term( $wgtt_t->element_id, $wgtt_tax );
                    if ( $wgtt_term && ! is_wp_error( $wgtt_term ) ) { $wgtt_out[] = [ 'language' => $wgtt_lang, 'term_id' => $wgtt_t->element_id, 'name' => $wgtt_term->name ]; }
                }
                return $wgtt_out;

            case 'polylang_translate_string':
                if ( ! function_exists( 'pll_translate_string' ) ) throw new \Exception( 'Polylang is not active.' );
                if ( ! current_user_can( 'edit_posts' ) ) throw new \Exception( 'Permission denied.' );
                $pts_string = (string) ( $args['string'] ?? '' );
                if ( '' === $pts_string ) throw new \Exception( 'string is required.' );
                $pts_lang  = sanitize_text_field( $args['language'] ?? '' );
                if ( $pts_lang && function_exists( 'pll_languages_list' ) && ! in_array( $pts_lang, (array) pll_languages_list(), true ) ) throw new \Exception( 'Unknown language code. Use one from wpml_get_languages.' );
                // pll_translate_string() needs a language; without one, translate into the current language with pll__().
                $pts_result = $pts_lang ? pll_translate_string( $pts_string, $pts_lang ) : ( function_exists( 'pll__' ) ? pll__( $pts_string ) : $pts_string );
                return [ 'original' => $pts_string, 'language' => $pts_lang ?: null, 'translated' => $pts_result ];

            case 'polylang_get_translatable_post_types':
                if ( ! function_exists( 'pll_get_post_types' ) ) throw new \Exception( 'Polylang is not active.' );
                if ( ! current_user_can( 'edit_posts' ) ) throw new \Exception( 'Permission denied.' );
                return [
                    'post_types' => array_values( pll_get_post_types( true ) ),
                    'taxonomies' => function_exists( 'pll_get_taxonomies' ) ? array_values( pll_get_taxonomies( true ) ) : [],
                ];

            // ==================== TRANSLATEPRESS ====================
            case 'translatepress_get_languages':
                if ( ! defined( 'TRP_PLUGIN_VERSION' ) ) throw new \Exception( 'TranslatePress is not active.' );
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                $trp_settings = get_option( 'trp_settings', [] );
                return [
                    'default_language'      => $trp_settings['default-language'] ?? null,
                    'translation_languages' => $trp_settings['translation-languages'] ?? [],
                ];

            case 'translatepress_search_translations':
                if ( ! defined( 'TRP_PLUGIN_VERSION' ) ) throw new \Exception( 'TranslatePress is not active.' );
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                $trp_lang = sanitize_text_field( $args['language'] ?? '' );
                if ( empty( $trp_lang ) ) throw new \Exception( 'A language code is required.' );
                $trp_default_lang = get_option( 'trp_settings', [] )['default-language'] ?? 'en_US';
                global $wpdb;
                $trp_table  = $wpdb->prefix . 'trp_dictionary_' . strtolower( $trp_default_lang ) . '_' . strtolower( $trp_lang );
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange
                $trp_exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $trp_table ) );
                if ( ! $trp_exists ) throw new \Exception( "No translations found for language '{$trp_lang}' — it may not be configured in TranslatePress yet." );
                $trp_pp = min( intval( $args['per_page'] ?? 20 ), 100 );
                if ( ! empty( $args['search'] ) ) {
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
                    $trp_rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, original, translated, status FROM %i WHERE original LIKE %s LIMIT %d', $trp_table, '%' . $wpdb->esc_like( sanitize_text_field( $args['search'] ) ) . '%', $trp_pp ), ARRAY_A );
                } else {
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
                    $trp_rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, original, translated, status FROM %i LIMIT %d', $trp_table, $trp_pp ), ARRAY_A );
                }
                return $trp_rows ?: [];

            // ==================== BBPRESS ====================
            case 'bbp_get_forums':
                if ( ! function_exists( 'bbp_get_forum_post_type' ) ) throw new \Exception( 'bbPress is not active.' );
                if ( ! current_user_can( 'read' ) ) throw new \Exception( 'Permission denied.' );
                $bgf_pp     = min( intval( $args['per_page'] ?? 20 ), 100 );
                $bgf_forums = get_posts( [ 'post_type' => bbp_get_forum_post_type(), 'posts_per_page' => $bgf_pp, 'post_status' => 'publish' ] );
                return array_map( function ( $f ) {
                    return [ 'id' => $f->ID, 'title' => $f->post_title, 'topic_count' => (int) get_post_meta( $f->ID, '_bbp_topic_count', true ), 'reply_count' => (int) get_post_meta( $f->ID, '_bbp_reply_count', true ) ];
                }, $bgf_forums );

            case 'bbp_get_topics':
                if ( ! function_exists( 'bbp_get_topic_post_type' ) ) throw new \Exception( 'bbPress is not active.' );
                if ( ! current_user_can( 'read' ) ) throw new \Exception( 'Permission denied.' );
                $bgt_pp    = min( intval( $args['per_page'] ?? 20 ), 100 );
                $bgt_query = [ 'post_type' => bbp_get_topic_post_type(), 'posts_per_page' => $bgt_pp, 'post_status' => 'publish' ];
                if ( ! empty( $args['forum_id'] ) ) { $bgt_query['post_parent'] = intval( $args['forum_id'] ); }
                $bgt_topics = $this->bbp_visible( get_posts( $bgt_query ), 'bbp_get_topic_forum_id' );
                return array_map( function ( $t ) {
                    return [ 'id' => $t->ID, 'forum_id' => $t->post_parent, 'title' => $t->post_title, 'reply_count' => (int) get_post_meta( $t->ID, '_bbp_reply_count', true ), 'author' => (int) $t->post_author, 'date' => $t->post_date ];
                }, $bgt_topics );

            case 'bbp_get_replies':
                if ( ! function_exists( 'bbp_get_reply_post_type' ) ) throw new \Exception( 'bbPress is not active.' );
                if ( ! current_user_can( 'read' ) ) throw new \Exception( 'Permission denied.' );
                $bgr_tid = intval( $args['topic_id'] ?? 0 );
                if ( ! $bgr_tid ) throw new \Exception( 'topic_id is required.' );
                $bgr_pp      = min( intval( $args['per_page'] ?? 20 ), 100 );
                // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- bbPress stores topic linkage only in postmeta, no alternative lookup exists.
                $bgr_replies = $this->bbp_visible( get_posts( [ 'post_type' => bbp_get_reply_post_type(), 'posts_per_page' => $bgr_pp, 'post_status' => 'publish', 'meta_key' => '_bbp_topic_id', 'meta_value' => $bgr_tid ] ), 'bbp_get_reply_forum_id' );
                return array_map( function ( $r ) {
                    return [ 'id' => $r->ID, 'content' => wp_strip_all_tags( $r->post_content ), 'author' => (int) $r->post_author, 'date' => $r->post_date ];
                }, $bgr_replies );

            case 'bbp_create_topic':
                if ( ! function_exists( 'bbp_insert_topic' ) ) throw new \Exception( 'bbPress is not active.' );
                if ( ! current_user_can( 'publish_posts' ) ) throw new \Exception( 'Permission denied.' );
                $bct_fid = intval( $args['forum_id'] );
                if ( ! get_post( $bct_fid ) ) throw new \Exception( 'Forum not found.' );
                $bct_id = bbp_insert_topic(
                    [ 'post_title' => sanitize_text_field( $args['title'] ), 'post_content' => wp_kses_post( $args['content'] ), 'post_parent' => $bct_fid, 'post_status' => bbp_get_public_status_id() ],
                    [ 'forum_id' => $bct_fid ]
                );
                if ( ! $bct_id ) throw new \Exception( 'Failed to create topic.' );
                return [ 'id' => $bct_id, 'forum_id' => $bct_fid, 'message' => 'Topic created.' ];

            case 'bbp_create_reply':
                if ( ! function_exists( 'bbp_insert_reply' ) ) throw new \Exception( 'bbPress is not active.' );
                if ( ! current_user_can( 'publish_posts' ) ) throw new \Exception( 'Permission denied.' );
                $bcr_tid   = intval( $args['topic_id'] ?? 0 );
                $bcr_topic = get_post( $bcr_tid );
                if ( ! $bcr_topic ) throw new \Exception( 'Topic not found.' );
                $bcr_fid = bbp_get_topic_forum_id( $bcr_tid );
                $bcr_id  = bbp_insert_reply(
                    [ 'post_title' => '', 'post_content' => wp_kses_post( $args['content'] ?? '' ), 'post_parent' => $bcr_tid, 'post_status' => bbp_get_public_status_id() ],
                    [ 'forum_id' => $bcr_fid, 'topic_id' => $bcr_tid ]
                );
                if ( ! $bcr_id ) throw new \Exception( 'Failed to create reply.' );
                return [ 'id' => $bcr_id, 'topic_id' => $bcr_tid, 'message' => 'Reply created.' ];

            case 'bbp_moderate_reply':
                if ( ! function_exists( 'bbp_get_reply_post_type' ) ) throw new \Exception( 'bbPress is not active.' );
                $bmr_id    = intval( $args['reply_id'] ?? 0 );
                $bmr_reply = get_post( $bmr_id );
                if ( ! $bmr_reply || bbp_get_reply_post_type() !== $bmr_reply->post_type ) throw new \Exception( 'Reply not found.' );
                if ( ! current_user_can( 'edit_post', $bmr_id ) ) throw new \Exception( 'Permission denied.' );
                $bmr_action = sanitize_key( $args['action'] ?? '' );
                switch ( $bmr_action ) {
                    case 'spam':
                        if ( ! current_user_can( 'moderate_comments' ) && ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                        function_exists( 'bbp_spam_reply' ) ? bbp_spam_reply( $bmr_id ) : wp_trash_post( $bmr_id );
                        break;
                    case 'unspam':
                        if ( ! current_user_can( 'moderate_comments' ) && ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                        function_exists( 'bbp_unspam_reply' ) ? bbp_unspam_reply( $bmr_id ) : wp_untrash_post( $bmr_id );
                        break;
                    case 'trash':
                        if ( ! current_user_can( 'delete_post', $bmr_id ) ) throw new \Exception( 'Permission denied.' );
                        wp_trash_post( $bmr_id );
                        break;
                    case 'untrash':
                        if ( ! current_user_can( 'delete_post', $bmr_id ) ) throw new \Exception( 'Permission denied.' );
                        wp_untrash_post( $bmr_id );
                        break;
                    case 'delete':
                        if ( ! current_user_can( 'delete_post', $bmr_id ) ) throw new \Exception( 'Permission denied.' );
                        wp_delete_post( $bmr_id, true );
                        break;
                    default:
                        throw new \Exception( 'action must be one of: spam, unspam, trash, untrash, delete.' );
                }
                return [ 'reply_id' => $bmr_id, 'action' => $bmr_action, 'message' => 'Reply moderated.' ];

            // ==================== RESTRICT CONTENT PRO ====================
            case 'rcp_get_members':
                if ( ! function_exists( 'rcp_get_customers' ) ) throw new \Exception( 'Restrict Content Pro (v3+) is not active.' );
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                $rgm_pp        = min( intval( $args['per_page'] ?? 20 ), 100 );
                $rgm_customers = rcp_get_customers( [ 'number' => $rgm_pp ] );
                return array_map( function ( $c ) {
                    $rgm_user = get_userdata( $c->get_user_id() );
                    $rgm_ms   = $c->get_memberships();
                    $rgm_ms0  = ! empty( $rgm_ms ) ? $rgm_ms[0] : null;
                    return [ 'user_id' => $c->get_user_id(), 'email' => $rgm_user ? $rgm_user->user_email : '', 'status' => $rgm_ms0 ? $rgm_ms0->get_status() : 'none' ];
                }, $rgm_customers );

            case 'rcp_get_membership_levels':
                if ( ! function_exists( 'rcp_get_membership_levels' ) ) throw new \Exception( 'Restrict Content Pro is not active.' );
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                $rml_levels = rcp_get_membership_levels( [ 'number' => 100 ] );
                return array_map( function ( $l ) {
                    return [ 'id' => $l->get_id(), 'name' => $l->get_name(), 'price' => $l->get_price(), 'duration' => $l->get_duration(), 'duration_unit' => $l->get_duration_unit(), 'status' => $l->get_status() ];
                }, $rml_levels );

            case 'rcp_get_member_subscription':
                if ( ! function_exists( 'rcp_get_customer_by_user_id' ) ) throw new \Exception( 'Restrict Content Pro (v3+) is not active.' );
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                $rms_uid  = intval( $args['user_id'] ?? 0 );
                $rms_cust = $rms_uid ? rcp_get_customer_by_user_id( $rms_uid ) : null;
                if ( ! $rms_cust ) throw new \Exception( 'No Restrict Content Pro customer record for this user.' );
                return array_map( function ( $m ) {
                    return [ 'id' => $m->get_id(), 'level' => $m->get_membership_level_name(), 'status' => $m->get_status(), 'expiration_date' => $m->get_expiration_date(), 'created' => $m->get_created_date() ];
                }, $rms_cust->get_memberships() );

            // ==================== AFFILIATEWP ====================
            case 'affwp_get_affiliates':
                if ( ! function_exists( 'affwp_get_affiliates' ) ) throw new \Exception( 'AffiliateWP is not active.' );
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                $aga_args = [ 'number' => min( intval( $args['per_page'] ?? 20 ), 100 ) ];
                if ( ! empty( $args['status'] ) ) { $aga_args['status'] = sanitize_text_field( $args['status'] ); }
                return array_map( function ( $a ) {
                    $au = get_userdata( $a->user_id );
                    return [
                        'id'        => $a->affiliate_id,
                        'user_id'   => $a->user_id,
                        'email'     => $au ? $au->user_email : '',
                        'status'    => $a->status,
                        'earnings'  => function_exists( 'affwp_get_affiliate_earnings' ) ? affwp_get_affiliate_earnings( $a->affiliate_id ) : null,
                        'referrals' => function_exists( 'affwp_get_affiliate_referral_count' ) ? affwp_get_affiliate_referral_count( $a->affiliate_id ) : null,
                    ];
                }, affwp_get_affiliates( $aga_args ) );

            case 'affwp_get_referrals':
                if ( ! function_exists( 'affwp_get_referrals' ) ) throw new \Exception( 'AffiliateWP is not active.' );
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                $agr_args = [ 'number' => min( intval( $args['per_page'] ?? 20 ), 100 ) ];
                if ( ! empty( $args['affiliate_id'] ) ) { $agr_args['affiliate_id'] = intval( $args['affiliate_id'] ); }
                if ( ! empty( $args['status'] ) ) { $agr_args['status'] = sanitize_text_field( $args['status'] ); }
                return array_map( function ( $r ) {
                    return [ 'id' => $r->referral_id, 'affiliate_id' => $r->affiliate_id, 'amount' => $r->amount, 'status' => $r->status, 'reference' => $r->reference, 'date' => $r->date ];
                }, affwp_get_referrals( $agr_args ) );

            case 'affwp_get_creatives':
                if ( ! function_exists( 'affwp_get_creatives' ) ) throw new \Exception( 'AffiliateWP is not active.' );
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                $agc_items = affwp_get_creatives( [ 'number' => min( intval( $args['per_page'] ?? 20 ), 100 ) ] );
                return array_map( function ( $c ) {
                    return [ 'id' => $c->creative_id, 'name' => $c->name, 'status' => $c->status, 'image' => $c->image, 'url' => $c->url, 'text' => $c->text ];
                }, $agc_items );

            case 'affwp_set_affiliate_status':
                if ( ! function_exists( 'affwp_set_affiliate_status' ) ) throw new \Exception( 'AffiliateWP is not active.' );
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                $asa_id     = intval( $args['affiliate_id'] ?? 0 );
                $asa_status = sanitize_text_field( $args['status'] ?? '' );
                if ( ! in_array( $asa_status, [ 'active', 'pending', 'rejected', 'inactive' ], true ) ) throw new \Exception( 'status must be one of: active, pending, rejected, inactive.' );
                if ( ! function_exists( 'affwp_get_affiliate' ) || ! affwp_get_affiliate( $asa_id ) ) throw new \Exception( 'Affiliate not found.' );
                $asa_result = affwp_set_affiliate_status( $asa_id, $asa_status );
                if ( ! $asa_result ) throw new \Exception( 'Failed to update affiliate status.' );
                return [ 'affiliate_id' => $asa_id, 'status' => $asa_status, 'message' => 'Affiliate status updated.' ];

            // ==================== MAILCHIMP FOR WP (MC4WP) ====================
            case 'mc4wp_get_lists':
                if ( ! function_exists( 'mc4wp' ) ) throw new \Exception( 'Mailchimp for WP is not active.' );
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                try {
                    $mgl_lists = mc4wp( 'api' )->get_lists();
                } catch ( \Exception $mgl_e ) {
                    throw new \Exception( 'Mailchimp API error: ' . esc_html( $mgl_e->getMessage() ) );
                }
                return array_map( function ( $l ) {
                    return [ 'id' => $l->id, 'name' => $l->name, 'subscriber_count' => $l->subscriber_count ?? null ];
                }, $mgl_lists );

            case 'mc4wp_get_subscribers':
                if ( ! function_exists( 'mc4wp' ) ) throw new \Exception( 'Mailchimp for WP is not active.' );
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                $mgs_list_id = sanitize_text_field( $args['list_id'] ?? '' );
                if ( ! $mgs_list_id ) throw new \Exception( 'list_id is required.' );
                try {
                    $mgs_members = mc4wp( 'api' )->get_list_members( $mgs_list_id, [ 'count' => min( intval( $args['per_page'] ?? 20 ), 100 ) ] );
                } catch ( \Exception $mgs_e ) {
                    throw new \Exception( 'Mailchimp API error: ' . esc_html( $mgs_e->getMessage() ) );
                }
                return array_map( function ( $m ) {
                    return [ 'email' => $m->email_address, 'status' => $m->status, 'merge_fields' => $m->merge_fields ?? [] ];
                }, is_array( $mgs_members ) ? $mgs_members : ( $mgs_members->members ?? [] ) );

            case 'mc4wp_add_subscriber':
                if ( ! function_exists( 'mc4wp' ) ) throw new \Exception( 'Mailchimp for WP is not active.' );
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                $mas_list_id = sanitize_text_field( $args['list_id'] ?? '' );
                $mas_email   = sanitize_email( $args['email'] ?? '' );
                if ( ! $mas_list_id || ! is_email( $mas_email ) ) throw new \Exception( 'A valid list_id and email are required.' );
                $mas_fields = [];
                foreach ( (array) ( $args['merge_fields'] ?? [] ) as $mas_k => $mas_v ) {
                    if ( is_string( $mas_k ) && is_scalar( $mas_v ) ) $mas_fields[ strtoupper( sanitize_key( $mas_k ) ) ] = sanitize_text_field( (string) $mas_v );
                }
                // Double opt-in by default: Mailchimp emails the person to confirm, so nobody is subscribed without consent.
                $mas_status = ! empty( $args['skip_confirmation'] ) ? 'subscribed' : 'pending';
                try {
                    mc4wp( 'api' )->add_list_member( $mas_list_id, [ 'email_address' => $mas_email, 'status' => $mas_status, 'merge_fields' => (object) $mas_fields ] );
                } catch ( \Exception $mas_e ) {
                    throw new \Exception( 'Mailchimp API error: ' . esc_html( $mas_e->getMessage() ) );
                }
                return [ 'email' => $mas_email, 'list_id' => $mas_list_id, 'status' => $mas_status, 'message' => 'pending' === $mas_status ? 'Confirmation email sent; the person is subscribed once they confirm.' : 'Subscriber added.' ];

            // ==================== WOOCOMMERCE: REPORTS ====================
            case 'wc_get_sales_report':
                if ( ! class_exists( 'WooCommerce' ) ) throw new \Exception( 'WooCommerce is not active.' );
                if ( ! current_user_can( 'view_woocommerce_reports' ) ) throw new \Exception( 'Permission denied.' );
                $wsr_period = in_array( $args['period'] ?? 'month', [ 'today', 'week', 'month', 'year' ], true ) ? ( $args['period'] ?? 'month' ) : 'month';
                $wsr_since  = [ 'today' => '-1 day', 'week' => '-7 days', 'month' => '-30 days', 'year' => '-365 days' ][ $wsr_period ];
                $wsr_row = $this->wc_order_totals( gmdate( 'Y-m-d H:i:s', strtotime( $wsr_since ) ) );
                return [
                    'period'   => $wsr_period,
                    'currency' => get_woocommerce_currency(),
                    'orders'   => $wsr_row['orders'],
                    'revenue'  => $wsr_row['revenue'],
                ];

            case 'wc_get_top_sellers':
                if ( ! class_exists( 'WooCommerce' ) ) throw new \Exception( 'WooCommerce is not active.' );
                if ( ! current_user_can( 'view_woocommerce_reports' ) ) throw new \Exception( 'Permission denied.' );
                $wts_period = in_array( $args['period'] ?? 'month', [ 'week', 'month', 'year' ], true ) ? ( $args['period'] ?? 'month' ) : 'month';
                $wts_since  = [ 'week' => '-7 days', 'month' => '-30 days', 'year' => '-365 days' ][ $wts_period ];
                $wts_limit  = max( 1, min( intval( $args['limit'] ?? 10 ), 50 ) );
                $wts_rows   = $this->wc_item_sales( gmdate( 'Y-m-d H:i:s', strtotime( $wts_since ) ), 0, $wts_limit );
                return array_map( function ( $r ) {
                    return [ 'product_id' => intval( $r['product_id'] ), 'name' => $r['name'], 'quantity_sold' => intval( $r['qty'] ) ];
                }, $wts_rows );

            case 'wc_get_low_stock_products':
                if ( ! class_exists( 'WooCommerce' ) ) throw new \Exception( 'WooCommerce is not active.' );
                if ( ! current_user_can( 'view_woocommerce_reports' ) ) throw new \Exception( 'Permission denied.' );
                $wls_threshold = isset( $args['threshold'] ) ? intval( $args['threshold'] ) : null;
                $wls_ids       = wc_get_products( [ 'limit' => -1, 'status' => 'publish', 'manage_stock' => true, 'return' => 'ids' ] );
                $wls_out       = [];
                foreach ( $wls_ids as $wls_id ) {
                    $wls_p = wc_get_product( $wls_id );
                    if ( ! $wls_p ) continue;
                    $wls_qty = $wls_p->get_stock_quantity();
                    if ( null === $wls_qty ) continue;
                    $wls_limit = $wls_threshold ?? ( $wls_p->get_low_stock_amount() ?: 5 );
                    if ( $wls_qty <= $wls_limit ) {
                        $wls_out[] = [ 'id' => $wls_id, 'name' => $wls_p->get_name(), 'stock_quantity' => $wls_qty, 'threshold' => $wls_limit ];
                    }
                }
                return $wls_out;

            case 'wc_refund_order_items':
                if ( ! class_exists( 'WooCommerce' ) ) throw new \Exception( 'WooCommerce is not active.' );
                if ( ! current_user_can( 'edit_shop_orders' ) ) throw new \Exception( 'Permission denied.' );
                $wri_oid = intval( $args['order_id'] ?? 0 );
                if ( ! $wri_oid ) throw new \Exception( 'order_id is required.' );
                $wri_order = wc_get_order( $wri_oid );
                if ( ! $wri_order ) throw new \Exception( "Order {$wri_oid} not found." );
                $wri_items_in = is_array( $args['items'] ?? null ) ? $args['items'] : [];
                if ( empty( $wri_items_in ) ) throw new \Exception( 'items is required.' );
                $wri_line_items = [];
                $wri_total      = 0;
                $wri_order_items = $wri_order->get_items( [ 'line_item', 'shipping', 'fee' ] );
                foreach ( $wri_items_in as $wri_item ) {
                    if ( ! is_array( $wri_item ) ) continue;
                    $wri_iid = intval( $wri_item['item_id'] ?? 0 );
                    $wri_amt = floatval( $wri_item['refund_total'] ?? 0 );
                    if ( ! $wri_iid || $wri_amt <= 0 ) continue;
                    // Each item must belong to this order, and an item cannot be refunded for more than it cost.
                    if ( ! isset( $wri_order_items[ $wri_iid ] ) ) throw new \Exception( esc_html( "Item {$wri_iid} is not part of order {$wri_oid}." ) );
                    if ( $wri_amt > (float) $wri_order_items[ $wri_iid ]->get_total() + 0.001 ) throw new \Exception( esc_html( "refund_total for item {$wri_iid} is more than the item total." ) );
                    if ( intval( $wri_item['refund_qty'] ?? 0 ) > $wri_order_items[ $wri_iid ]->get_quantity() ) throw new \Exception( esc_html( "refund_qty for item {$wri_iid} is more than was ordered." ) );
                    $wri_line_items[ $wri_iid ] = [ 'total' => $wri_amt, 'qty' => intval( $wri_item['refund_qty'] ?? 0 ) ];
                    $wri_total += $wri_amt;
                }
                if ( empty( $wri_line_items ) ) throw new \Exception( 'No valid line items to refund.' );
                $wri_refund = wc_create_refund( [
                    'amount'     => $wri_total,
                    'reason'     => sanitize_text_field( $args['reason'] ?? '' ),
                    'order_id'   => $wri_oid,
                    'line_items' => $wri_line_items,
                ] );
                if ( is_wp_error( $wri_refund ) ) throw new \Exception( esc_html( $wri_refund->get_error_message() ) );
                return [ 'order_id' => $wri_oid, 'refund_id' => $wri_refund->get_id(), 'amount' => $wri_total, 'message' => 'Items refunded.' ];

            // ==================== ACF OPTIONS PAGES ====================
            case 'wp_get_acf_options_page':
                if ( ! function_exists( 'get_fields' ) ) throw new \Exception( 'Advanced Custom Fields is not active.' );
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                $gop_page   = ! empty( $args['page'] ) ? sanitize_text_field( $args['page'] ) : 'options';
                $gop_fields = get_fields( $gop_page );
                return [ 'page' => $gop_page, 'fields' => $gop_fields ? $this->redact_sensitive_keys( $gop_fields ) : [] ];

            case 'wp_update_acf_options_page':
                if ( ! function_exists( 'update_field' ) ) throw new \Exception( 'Advanced Custom Fields is not active.' );
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                $uop_page = ! empty( $args['page'] ) ? sanitize_text_field( $args['page'] ) : 'options';
                $uop_name = sanitize_text_field( $args['field_name'] ?? '' );
                if ( ! $uop_name ) throw new \Exception( 'field_name is required.' );
                $uop_obj    = function_exists( 'get_field_object' ) ? get_field_object( $uop_name, $uop_page, false, false ) : false;
                // Only real ACF fields; an unknown name would otherwise be written as a raw option.
                if ( ! is_array( $uop_obj ) || empty( $uop_obj['key'] ) || empty( $uop_obj['name'] ) || 0 === strpos( (string) $uop_obj['name'], '_' ) ) throw new \Exception( 'ACF field not found on this options page.' );
                $uop_type   = $uop_obj['type'] ?? '';
                $uop_value  = $this->sanitize_acf_value( $args['value'], $uop_type );
                $uop_result = update_field( $uop_name, $uop_value, $uop_page );
                if ( false === $uop_result ) throw new \Exception( 'ACF field not found or value unchanged.' );
                return [ 'page' => $uop_page, 'field_name' => $uop_name, 'message' => 'Options page field updated.' ];

            case 'wp_get_acf_options_pages':
                if ( ! function_exists( 'acf_get_options_pages' ) ) throw new \Exception( 'Advanced Custom Fields Pro (options pages) is not active.' );
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                return array_map( function ( $p ) {
                    return [ 'menu_slug' => $p['menu_slug'] ?? '', 'page_title' => $p['page_title'] ?? '', 'parent_slug' => $p['parent_slug'] ?? '' ];
                }, array_values( acf_get_options_pages() ?: [] ) );

            case 'wp_get_acf_field_group':
                if ( ! function_exists( 'acf_get_field_group' ) || ! function_exists( 'acf_get_fields' ) ) throw new \Exception( 'Advanced Custom Fields is not active.' );
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                $ggfg_key = sanitize_text_field( $args['field_group'] ?? '' );
                if ( ! $ggfg_key ) throw new \Exception( 'field_group is required.' );
                $ggfg_group = acf_get_field_group( $ggfg_key );
                if ( ! $ggfg_group ) throw new \Exception( 'Field group not found.' );
                $ggfg_group['fields'] = acf_get_fields( $ggfg_group );
                return $ggfg_group;

            case 'wp_create_acf_field_group':
                if ( ! function_exists( 'acf_update_field_group' ) ) throw new \Exception( 'Advanced Custom Fields is not active.' );
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                $cfg_title = sanitize_text_field( $args['title'] ?? '' );
                if ( ! $cfg_title ) throw new \Exception( 'title is required.' );
                $cfg_fields_in = is_array( $args['fields'] ?? null ) ? $args['fields'] : [];
                if ( empty( $cfg_fields_in ) ) throw new \Exception( 'At least one field is required.' );
                $cfg_fields = array_map( function ( $f ) {
                    if ( ! is_array( $f ) || empty( $f['name'] ) || empty( $f['type'] ) ) throw new \Exception( 'Each field needs at least a name and a type.' );
                    if ( empty( $f['key'] ) ) { $f['key'] = 'field_' . uniqid(); }
                    return $f;
                }, $cfg_fields_in );
                $cfg_location = is_array( $args['location'] ?? null ) ? $args['location'] : [ [ [ 'param' => 'post_type', 'operator' => '==', 'value' => 'post' ] ] ];
                $cfg_group = acf_update_field_group( [
                    'key'      => 'group_' . uniqid(),
                    'title'    => $cfg_title,
                    'fields'   => $cfg_fields,
                    'location' => $cfg_location,
                    'active'   => true,
                ] );
                if ( ! $cfg_group ) throw new \Exception( 'Failed to create field group.' );
                return [ 'key' => $cfg_group['key'], 'ID' => $cfg_group['ID'] ?? null, 'message' => 'Field group created.' ];

            case 'wp_update_acf_field_group':
                if ( ! function_exists( 'acf_update_field_group' ) || ! function_exists( 'acf_get_field_group' ) ) throw new \Exception( 'Advanced Custom Fields is not active.' );
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                $ufg_key = sanitize_text_field( $args['field_group'] ?? '' );
                if ( ! $ufg_key ) throw new \Exception( 'field_group is required.' );
                $ufg_existing = acf_get_field_group( $ufg_key );
                if ( ! $ufg_existing ) throw new \Exception( 'Field group not found.' );
                if ( isset( $args['title'] ) ) { $ufg_existing['title'] = sanitize_text_field( $args['title'] ); }
                if ( isset( $args['location'] ) && is_array( $args['location'] ) ) { $ufg_existing['location'] = $args['location']; }
                if ( isset( $args['fields'] ) && is_array( $args['fields'] ) ) {
                    $ufg_existing['fields'] = array_map( function ( $f ) {
                        if ( ! is_array( $f ) || empty( $f['name'] ) || empty( $f['type'] ) ) throw new \Exception( 'Each field needs at least a name and a type.' );
                        if ( empty( $f['key'] ) ) { $f['key'] = 'field_' . uniqid(); }
                        return $f;
                    }, $args['fields'] );
                } elseif ( function_exists( 'acf_get_fields' ) ) {
                    $ufg_existing['fields'] = acf_get_fields( $ufg_existing );
                }
                $ufg_result = acf_update_field_group( $ufg_existing );
                if ( ! $ufg_result ) throw new \Exception( 'Failed to update field group.' );
                return [ 'key' => $ufg_result['key'], 'message' => 'Field group updated.' ];

            case 'wp_delete_acf_field_group':
                if ( ! function_exists( 'acf_delete_field_group' ) || ! function_exists( 'acf_get_field_group' ) ) throw new \Exception( 'Advanced Custom Fields is not active.' );
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                $dfg_key = sanitize_text_field( $args['field_group'] ?? '' );
                if ( ! $dfg_key ) throw new \Exception( 'field_group is required.' );
                $dfg_existing = acf_get_field_group( $dfg_key );
                if ( ! $dfg_existing ) throw new \Exception( 'Field group not found.' );
                if ( ! acf_delete_field_group( $dfg_existing['ID'] ) ) throw new \Exception( 'Failed to delete field group.' );
                return [ 'field_group' => $dfg_key, 'message' => 'Field group deleted.' ];

            case 'wp_duplicate_acf_field_group':
                if ( ! function_exists( 'acf_duplicate_field_group' ) || ! function_exists( 'acf_get_field_group' ) ) throw new \Exception( 'Advanced Custom Fields is not active.' );
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                $dupfg_key = sanitize_text_field( $args['field_group'] ?? '' );
                if ( ! $dupfg_key ) throw new \Exception( 'field_group is required.' );
                $dupfg_existing = acf_get_field_group( $dupfg_key );
                if ( ! $dupfg_existing ) throw new \Exception( 'Field group not found.' );
                $dupfg_new_id = acf_duplicate_field_group( $dupfg_existing['ID'] );
                if ( ! $dupfg_new_id ) throw new \Exception( 'Failed to duplicate field group.' );
                if ( ! empty( $args['new_title'] ) ) {
                    wp_update_post( [ 'ID' => $dupfg_new_id, 'post_title' => sanitize_text_field( $args['new_title'] ) ] );
                }
                return [ 'new_id' => $dupfg_new_id, 'message' => 'Field group duplicated.' ];

            case 'wp_acf_repeater_add_row':
                if ( ! function_exists( 'add_row' ) ) throw new \Exception( 'Advanced Custom Fields is not active.' );
                $arr_pid = intval( $args['post_id'] ?? 0 );
                if ( ! $arr_pid || ! get_post( $arr_pid ) ) throw new \Exception( 'Post not found.' );
                if ( ! current_user_can( 'edit_post', $arr_pid ) ) throw new \Exception( 'Permission denied.' );
                $arr_name = sanitize_text_field( $args['field_name'] ?? '' );
                if ( ! $arr_name ) throw new \Exception( 'field_name is required.' );
                // Sub-field values get the same HTML filtering as other structured ACF values.
                $arr_row   = is_array( $args['row'] ?? null ) ? $this->sanitize_acf_value( $args['row'], 'repeater' ) : [];
                $arr_index = add_row( $arr_name, $arr_row, $arr_pid );
                if ( ! $arr_index ) throw new \Exception( 'Failed to add row. Check that field_name is a repeater or flexible content field.' );
                return [ 'post_id' => $arr_pid, 'field_name' => $arr_name, 'row_index' => $arr_index, 'message' => 'Row added.' ];

            case 'wp_acf_repeater_delete_row':
                if ( ! function_exists( 'delete_row' ) ) throw new \Exception( 'Advanced Custom Fields is not active.' );
                $drr_pid = intval( $args['post_id'] ?? 0 );
                if ( ! $drr_pid || ! get_post( $drr_pid ) ) throw new \Exception( 'Post not found.' );
                if ( ! current_user_can( 'edit_post', $drr_pid ) ) throw new \Exception( 'Permission denied.' );
                $drr_name  = sanitize_text_field( $args['field_name'] ?? '' );
                $drr_index = intval( $args['row_index'] ?? 0 );
                if ( ! $drr_name || ! $drr_index ) throw new \Exception( 'field_name and row_index are required.' );
                if ( ! delete_row( $drr_name, $drr_index, $drr_pid ) ) throw new \Exception( 'Failed to delete row.' );
                return [ 'post_id' => $drr_pid, 'field_name' => $drr_name, 'row_index' => $drr_index, 'message' => 'Row deleted.' ];

            case 'wp_get_acf_json_sync_status':
                if ( ! function_exists( 'acf_get_local_json_files' ) ) throw new \Exception( 'Advanced Custom Fields is not active.' );
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                $jss_out = [];
                foreach ( acf_get_local_json_files() as $jss_key => $jss_path ) {
                    if ( ! file_exists( $jss_path ) ) continue;
                    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
                    $jss_json          = json_decode( (string) file_get_contents( $jss_path ), true );
                    $jss_json_modified = intval( $jss_json['modified'] ?? 0 );
                    $jss_db_group      = function_exists( 'acf_get_field_group' ) ? acf_get_field_group( $jss_key ) : false;
                    if ( ! $jss_db_group ) {
                        $jss_out[] = [ 'key' => $jss_key, 'title' => $jss_json['title'] ?? $jss_key, 'status' => 'json_only' ];
                        continue;
                    }
                    $jss_db_modified = ! empty( $jss_db_group['ID'] ) ? (int) get_post_modified_time( 'U', true, $jss_db_group['ID'] ) : 0;
                    $jss_out[]       = [
                        'key'    => $jss_key,
                        'title'  => $jss_db_group['title'] ?? $jss_key,
                        'status' => $jss_json_modified > $jss_db_modified ? 'json_newer' : 'in_sync',
                    ];
                }
                return $jss_out;

            // ==================== ELEMENTOR: GLOBAL WIDGETS ====================
            case 'elementor_get_global_widgets':
                if ( ! post_type_exists( 'elementor_library' ) ) throw new \Exception( 'Elementor is not active.' );
                if ( ! current_user_can( 'edit_posts' ) ) throw new \Exception( 'Permission denied.' );
                $egw_posts = get_posts( [
                    'post_type'   => 'elementor_library',
                    'numberposts' => 100,
                    // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Elementor stores the template type only in postmeta, no alternative lookup exists.
                    'meta_query'  => [ [ 'key' => '_elementor_template_type', 'value' => [ 'section', 'container', 'widget' ], 'compare' => 'IN' ] ],
                ] );
                return array_map( function ( $p ) {
                    return [ 'id' => $p->ID, 'title' => $p->post_title, 'type' => get_post_meta( $p->ID, '_elementor_template_type', true ) ];
                }, $egw_posts );

            // ==================== GRAVITY FORMS: ENTRY WRITE ====================
            case 'gf_create_entry':
                if ( ! class_exists( 'GFAPI' ) ) throw new \Exception( 'Gravity Forms is not active.' );
                if ( ! current_user_can( 'manage_options' ) && ! current_user_can( 'gform_full_access' ) ) throw new \Exception( 'Permission denied.' );
                $gce_fid  = intval( $args['form_id'] );
                $gce_form = \GFAPI::get_form( $gce_fid );
                if ( ! $gce_form ) throw new \Exception( 'Form not found.' );
                $gce_entry = [ 'form_id' => $gce_fid ];
                foreach ( ( is_array( $args['field_values'] ?? null ) ? $args['field_values'] : [] ) as $gce_k => $gce_v ) {
                    $gce_entry[ (string) $gce_k ] = is_scalar( $gce_v ) ? sanitize_text_field( (string) $gce_v ) : $gce_v;
                }
                $gce_id = \GFAPI::add_entry( $gce_entry );
                if ( is_wp_error( $gce_id ) ) throw new \Exception( esc_html( $gce_id->get_error_message() ) );
                return [ 'entry_id' => $gce_id, 'form_id' => $gce_fid, 'message' => 'Entry created.' ];

            case 'gf_update_entry':
                if ( ! class_exists( 'GFAPI' ) ) throw new \Exception( 'Gravity Forms is not active.' );
                if ( ! current_user_can( 'manage_options' ) && ! current_user_can( 'gform_full_access' ) ) throw new \Exception( 'Permission denied.' );
                $gue_eid   = intval( $args['entry_id'] );
                $gue_entry = \GFAPI::get_entry( $gue_eid );
                if ( is_wp_error( $gue_entry ) ) throw new \Exception( 'Entry not found.' );
                foreach ( ( is_array( $args['field_values'] ?? null ) ? $args['field_values'] : [] ) as $gue_k => $gue_v ) {
                    $gue_entry[ (string) $gue_k ] = is_scalar( $gue_v ) ? sanitize_text_field( (string) $gue_v ) : $gue_v;
                }
                $gue_result = \GFAPI::update_entry( $gue_entry );
                if ( is_wp_error( $gue_result ) ) throw new \Exception( esc_html( $gue_result->get_error_message() ) );
                return [ 'entry_id' => $gue_eid, 'message' => 'Entry updated.' ];

            case 'gf_delete_entry':
                if ( ! class_exists( 'GFAPI' ) ) throw new \Exception( 'Gravity Forms is not active.' );
                if ( ! current_user_can( 'manage_options' ) && ! current_user_can( 'gform_full_access' ) ) throw new \Exception( 'Permission denied.' );
                $gde_id    = intval( $args['entry_id'] ?? 0 );
                $gde_entry = \GFAPI::get_entry( $gde_id );
                if ( is_wp_error( $gde_entry ) ) throw new \Exception( 'Entry not found.' );
                $gde_result = \GFAPI::delete_entry( $gde_id );
                if ( is_wp_error( $gde_result ) ) throw new \Exception( esc_html( $gde_result->get_error_message() ) );
                return [ 'entry_id' => $gde_id, 'message' => 'Entry deleted.' ];

            // ==================== SITE OPS & DIAGNOSTICS ====================
            case 'wp_get_error_log':
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                $gel_path = WP_CONTENT_DIR . '/debug.log';
                if ( ! file_exists( $gel_path ) || ! is_readable( $gel_path ) ) throw new \Exception( 'debug.log not found. Enable WP_DEBUG_LOG in wp-config.php to generate one.' );
                $gel_lines  = min( intval( $args['lines'] ?? 50 ), 500 );
                $gel_filter = sanitize_text_field( $args['filter'] ?? '' );
                $gel_all    = $this->read_log_tail( $gel_path );
                if ( false === $gel_all ) throw new \Exception( 'Unable to read debug.log.' );
                if ( $gel_filter ) {
                    $gel_all = array_values( array_filter( $gel_all, function ( $l ) use ( $gel_filter ) { return false !== stripos( $l, $gel_filter ); } ) );
                }
                // Log lines can contain passwords, keys, or tokens that a plugin printed; mask them.
                return [ 'lines' => array_map( [ $this, 'redact_text' ], array_slice( $gel_all, -max( 1, $gel_lines ) ) ), 'total_matched' => count( $gel_all ), 'file_size_bytes' => filesize( $gel_path ) ];

            case 'wp_get_plugin_updates_available':
                if ( ! current_user_can( 'update_plugins' ) ) throw new \Exception( 'Permission denied.' );
                if ( ! function_exists( 'get_plugin_updates' ) ) require_once ABSPATH . 'wp-admin/includes/update.php';
                return array_map( function ( $u ) {
                    return [ 'plugin' => $u->Name, 'current_version' => $u->Version, 'new_version' => $u->update->new_version ?? null ];
                }, array_values( get_plugin_updates() ) );

            case 'wp_get_core_update_status':
                if ( ! current_user_can( 'update_core' ) ) throw new \Exception( 'Permission denied.' );
                if ( ! function_exists( 'get_core_updates' ) ) require_once ABSPATH . 'wp-admin/includes/update.php';
                $gcu_updates = get_core_updates();
                $gcu_latest  = is_array( $gcu_updates ) && ! empty( $gcu_updates ) ? $gcu_updates[0] : null;
                return [
                    'current_version'  => get_bloginfo( 'version' ),
                    'update_available' => (bool) ( $gcu_latest && isset( $gcu_latest->response ) && 'latest' !== $gcu_latest->response ),
                    'latest_version'   => $gcu_latest->current ?? null,
                ];

            case 'wp_update_core':
                if ( ! current_user_can( 'update_core' ) ) throw new \Exception( 'Permission denied.' );
                if ( ! function_exists( 'get_core_updates' ) ) require_once ABSPATH . 'wp-admin/includes/update.php';
                $uc_updates = get_core_updates();
                $uc_latest  = is_array( $uc_updates ) && ! empty( $uc_updates ) ? $uc_updates[0] : null;
                if ( ! $uc_latest || ! isset( $uc_latest->response ) || 'latest' === $uc_latest->response ) {
                    return [ 'message' => 'WordPress core is already up to date.', 'current_version' => get_bloginfo( 'version' ) ];
                }
                require_once ABSPATH . 'wp-admin/includes/file.php';
                require_once ABSPATH . 'wp-admin/includes/misc.php';
                require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
                $uc_upgrader = new \Core_Upgrader( new \Automatic_Upgrader_Skin() );
                $uc_result   = $uc_upgrader->upgrade( $uc_latest );
                if ( is_wp_error( $uc_result ) ) throw new \Exception( esc_html( $uc_result->get_error_message() ) );
                if ( ! $uc_result ) throw new \Exception( 'Core update failed, check the WordPress filesystem method is set to direct.' );
                return [ 'message' => 'WordPress core updated.', 'new_version' => $uc_latest->current ];

            case 'wp_get_php_info':
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                global $wpdb;
                return [
                    'php_version'         => PHP_VERSION,
                    'memory_limit'        => ini_get( 'memory_limit' ),
                    'max_execution_time'  => ini_get( 'max_execution_time' ),
                    'upload_max_filesize' => ini_get( 'upload_max_filesize' ),
                    'post_max_size'       => ini_get( 'post_max_size' ),
                    'mysql_version'       => $wpdb->db_version(),
                    'loaded_extensions'   => get_loaded_extensions(),
                ];

            case 'wp_get_ssl_status':
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                $gss_is_ssl = 'https' === wp_parse_url( home_url(), PHP_URL_SCHEME );
                $gss_out    = [ 'https_enabled' => $gss_is_ssl, 'site_url' => home_url() ];
                if ( $gss_is_ssl ) {
                    $gss_host = wp_parse_url( home_url(), PHP_URL_HOST );
                    if ( $gss_host && function_exists( 'stream_socket_client' ) ) {
                        $gss_ctx  = stream_context_create( [ 'ssl' => [ 'capture_peer_cert' => true, 'verify_peer' => false, 'verify_peer_name' => false ] ] );
                        $gss_conn = @stream_socket_client( "ssl://{$gss_host}:443", $gss_errno, $gss_errstr, 5, STREAM_CLIENT_CONNECT, $gss_ctx );
                        if ( $gss_conn ) {
                            $gss_params = stream_context_get_params( $gss_conn );
                            $gss_cert   = ! empty( $gss_params['options']['ssl']['peer_certificate'] ) ? openssl_x509_parse( $gss_params['options']['ssl']['peer_certificate'] ) : false;
                            if ( $gss_cert ) {
                                $gss_out['expires_at']     = gmdate( 'Y-m-d H:i:s', $gss_cert['validTo_time_t'] );
                                $gss_out['days_remaining'] = (int) ceil( ( $gss_cert['validTo_time_t'] - time() ) / DAY_IN_SECONDS );
                            }
                            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- closing a raw TLS socket handle, not a filesystem file; WP_Filesystem has no equivalent.
                            fclose( $gss_conn );
                        }
                    }
                }
                return $gss_out;

            // ==================== CONTENT / AI-WORKFLOW AUDITS ====================
            case 'wp_get_media_missing_alt_text':
                if ( ! current_user_can( 'upload_files' ) ) throw new \Exception( 'Permission denied.' );
                $mma_pp    = min( intval( $args['per_page'] ?? 20 ), 100 );
                $mma_items = get_posts( [ 'post_type' => 'attachment', 'post_mime_type' => 'image', 'post_status' => 'inherit', 'posts_per_page' => $mma_pp * 3, 'fields' => 'ids' ] );
                $mma_out   = [];
                foreach ( $mma_items as $mma_id ) {
                    if ( '' === trim( (string) get_post_meta( $mma_id, '_wp_attachment_image_alt', true ) ) ) {
                        $mma_out[] = [ 'id' => $mma_id, 'title' => get_the_title( $mma_id ), 'url' => wp_get_attachment_url( $mma_id ) ];
                        if ( count( $mma_out ) >= $mma_pp ) break;
                    }
                }
                return [ 'items' => $mma_out, 'total' => count( $mma_out ) ];

            case 'wp_find_broken_links':
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                $fbl_post_id = intval( $args['post_id'] ?? 0 );
                if ( $fbl_post_id ) {
                    $fbl_p0 = get_post( $fbl_post_id );
                    if ( ! $fbl_p0 ) throw new \Exception( 'Post not found.' );
                    $fbl_posts = [ $fbl_p0 ];
                } else {
                    $fbl_posts = get_posts( [ 'post_type' => 'any', 'post_status' => 'publish', 'posts_per_page' => min( intval( $args['post_limit'] ?? 5 ), 10 ), 'orderby' => 'date', 'order' => 'DESC' ] );
                }
                $fbl_results = [];
                $fbl_checked = 0;
                foreach ( $fbl_posts as $fbl_p ) {
                    preg_match_all( '/<a\s[^>]*href=["\']([^"\']+)["\']/i', $fbl_p->post_content, $fbl_matches );
                    foreach ( array_unique( $fbl_matches[1] ?? [] ) as $fbl_url ) {
                        if ( $fbl_checked >= 25 ) break 2;
                        if ( 0 === strpos( $fbl_url, '#' ) || 0 === strpos( $fbl_url, 'mailto:' ) || 0 === strpos( $fbl_url, 'tel:' ) ) continue;
                        if ( 0 === strpos( $fbl_url, '/' ) && 0 !== strpos( $fbl_url, '//' ) ) $fbl_url = home_url( $fbl_url );
                        if ( ! in_array( wp_parse_url( $fbl_url, PHP_URL_SCHEME ), [ 'http', 'https' ], true ) ) continue;
                        $fbl_checked++;
                        // wp_safe_remote_head() refuses private/loopback addresses, so post content cannot be used to probe internal hosts.
                        $fbl_resp = wp_safe_remote_head( $fbl_url, [ 'timeout' => 5, 'redirection' => 3 ] );
                        if ( is_wp_error( $fbl_resp ) ) {
                            $fbl_results[] = [ 'post_id' => $fbl_p->ID, 'url' => $fbl_url, 'status' => 'error', 'detail' => $fbl_resp->get_error_message() ];
                        } elseif ( wp_remote_retrieve_response_code( $fbl_resp ) >= 400 ) {
                            $fbl_results[] = [ 'post_id' => $fbl_p->ID, 'url' => $fbl_url, 'status' => wp_remote_retrieve_response_code( $fbl_resp ) ];
                        }
                    }
                }
                return [ 'broken_links' => $fbl_results, 'links_checked' => $fbl_checked, 'posts_scanned' => count( $fbl_posts ) ];

            case 'wp_get_orphaned_media':
                if ( ! current_user_can( 'upload_files' ) ) throw new \Exception( 'Permission denied.' );
                $om_pp    = min( intval( $args['per_page'] ?? 50 ), 200 );
                $om_items = get_posts( [ 'post_type' => 'attachment', 'post_status' => 'inherit', 'post_parent' => 0, 'posts_per_page' => $om_pp, 'fields' => 'ids' ] );
                global $wpdb;
                $om_out = [];
                foreach ( $om_items as $om_id ) {
                    $om_guid = wp_get_attachment_url( $om_id );
                    if ( ! $om_guid ) continue;
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                    $om_referenced = (int) $wpdb->get_var( $wpdb->prepare(
                        "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status != 'trash' AND (post_content LIKE %s OR post_content LIKE %s)",
                        '%' . $wpdb->esc_like( (string) $om_id ) . '%',
                        '%' . $wpdb->esc_like( wp_basename( $om_guid ) ) . '%'
                    ) );
                    if ( 0 === $om_referenced ) {
                        $om_out[] = [ 'id' => $om_id, 'title' => get_the_title( $om_id ), 'url' => $om_guid, 'uploaded' => get_the_date( 'c', $om_id ) ];
                    }
                }
                return [ 'orphaned' => $om_out, 'total' => count( $om_out ), 'scanned' => count( $om_items ) ];

            case 'wp_get_content_gaps':
                if ( ! current_user_can( 'edit_posts' ) ) throw new \Exception( 'Permission denied.' );
                $cg_type = $this->listable_post_type( ! empty( $args['post_type'] ) ? $args['post_type'] : 'post' );
                if ( 'any' === $cg_type ) throw new \Exception( 'Choose one post type.' );
                $cg_posts      = get_posts( [ 'post_type' => $cg_type, 'post_status' => 'publish', 'posts_per_page' => min( intval( $args['per_page'] ?? 20 ), 100 ), 'orderby' => 'date', 'order' => 'DESC' ] );
                $cg_seo_plugin = $this->detect_seo_plugin();
                $cg_out        = [];
                foreach ( $cg_posts as $cg_p ) {
                    if ( ! $this->can_see_post( $cg_p ) ) continue;
                    $cg_gaps = [];
                    if ( ! has_post_thumbnail( $cg_p->ID ) ) { $cg_gaps[] = 'missing_featured_image'; }
                    if ( '' === trim( $cg_p->post_excerpt ) ) { $cg_gaps[] = 'missing_excerpt'; }
                    if ( is_object_in_taxonomy( $cg_type, 'category' ) && ! wp_get_post_categories( $cg_p->ID ) ) { $cg_gaps[] = 'missing_categories'; }
                    if ( $cg_seo_plugin ) {
                        $cg_seo = $this->get_seo_meta_for_post( $cg_p->ID, $cg_seo_plugin );
                        if ( empty( $cg_seo['title'] ) ) { $cg_gaps[] = 'missing_seo_title'; }
                        if ( empty( $cg_seo['description'] ) ) { $cg_gaps[] = 'missing_seo_description'; }
                    }
                    if ( ! empty( $cg_gaps ) ) { $cg_out[] = [ 'id' => $cg_p->ID, 'title' => $cg_p->post_title, 'gaps' => $cg_gaps ]; }
                }
                return [ 'posts_with_gaps' => $cg_out, 'total_scanned' => count( $cg_posts ), 'total_with_gaps' => count( $cg_out ) ];

            // ==================== WOOCOMMERCE MEMBERSHIPS ====================
            case 'wcm_get_membership_plans':
                if ( ! function_exists( 'wc_memberships_get_membership_plans' ) ) throw new \Exception( 'WooCommerce Memberships is not active.' );
                if ( ! current_user_can( 'manage_woocommerce' ) ) throw new \Exception( 'Permission denied.' );
                return array_map( function ( $p ) {
                    return [ 'id' => $p->get_id(), 'name' => $p->get_name(), 'access_length_type' => method_exists( $p, 'get_access_length_type' ) ? $p->get_access_length_type() : null ];
                }, wc_memberships_get_membership_plans() );

            case 'wcm_get_user_memberships':
                if ( ! function_exists( 'wc_memberships_get_user_memberships' ) ) throw new \Exception( 'WooCommerce Memberships is not active.' );
                if ( ! current_user_can( 'manage_woocommerce' ) ) throw new \Exception( 'Permission denied.' );
                $wgum_uid = intval( $args['user_id'] ?? 0 );
                if ( ! $wgum_uid ) throw new \Exception( 'user_id is required.' );
                return array_map( function ( $m ) {
                    return [ 'id' => $m->get_id(), 'plan' => $m->get_plan()->get_name(), 'status' => $m->get_status(), 'start_date' => $m->get_start_date(), 'end_date' => $m->get_end_date() ];
                }, wc_memberships_get_user_memberships( $wgum_uid ) );

            case 'wcm_grant_membership':
                if ( ! function_exists( 'wc_memberships_create_user_membership' ) ) throw new \Exception( 'WooCommerce Memberships is not active.' );
                if ( ! current_user_can( 'manage_woocommerce' ) ) throw new \Exception( 'Permission denied.' );
                $wgm_uid = intval( $args['user_id'] ?? 0 );
                $wgm_pid = intval( $args['plan_id'] ?? 0 );
                if ( ! $wgm_uid || ! $wgm_pid ) throw new \Exception( 'user_id and plan_id are required.' );
                if ( ! get_userdata( $wgm_uid ) ) throw new \Exception( 'User not found.' );
                if ( ! function_exists( 'wc_memberships_get_membership_plan' ) || ! wc_memberships_get_membership_plan( $wgm_pid ) ) throw new \Exception( 'Membership plan not found.' );
                $wgm_membership = wc_memberships_create_user_membership( [ 'user_id' => $wgm_uid, 'plan_id' => $wgm_pid ] );
                if ( is_wp_error( $wgm_membership ) ) throw new \Exception( esc_html( $wgm_membership->get_error_message() ) );
                if ( ! empty( $args['expiration'] ) ) { $wgm_membership->set_end_date( sanitize_text_field( $args['expiration'] ) ); }
                return [ 'membership_id' => $wgm_membership->get_id(), 'user_id' => $wgm_uid, 'plan_id' => $wgm_pid, 'message' => 'Membership granted.' ];

            // ==================== GIVEWP ====================
            case 'givewp_get_forms':
                if ( ! class_exists( 'Give' ) ) throw new \Exception( 'GiveWP is not active.' );
                if ( ! current_user_can( 'edit_posts' ) ) throw new \Exception( 'Permission denied.' );
                $ggf_forms = get_posts( [ 'post_type' => 'give_forms', 'posts_per_page' => min( intval( $args['per_page'] ?? 20 ), 100 ), 'post_status' => 'publish' ] );
                return array_map( function ( $f ) {
                    return [ 'id' => $f->ID, 'title' => $f->post_title, 'goal' => get_post_meta( $f->ID, '_give_set_goal', true ) ];
                }, $ggf_forms );

            case 'givewp_get_donations':
                if ( ! class_exists( 'Give' ) ) throw new \Exception( 'GiveWP is not active.' );
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                $ggd_posts = get_posts( [ 'post_type' => 'give_payment', 'posts_per_page' => min( intval( $args['per_page'] ?? 20 ), 100 ), 'post_status' => sanitize_text_field( $args['status'] ?? 'publish' ) ] );
                return array_map( function ( $d ) {
                    return [ 'id' => $d->ID, 'amount' => get_post_meta( $d->ID, '_give_payment_total', true ), 'email' => get_post_meta( $d->ID, '_give_payment_donor_email', true ), 'date' => $d->post_date, 'status' => $d->post_status ];
                }, $ggd_posts );

            case 'givewp_get_donors':
                if ( ! class_exists( 'Give_Donors_DB' ) ) throw new \Exception( 'GiveWP is not active.' );
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                $ggdo_db     = new \Give_Donors_DB();
                $ggdo_donors = $ggdo_db->get_donors( [ 'number' => min( intval( $args['per_page'] ?? 20 ), 100 ) ] );
                return array_map( function ( $d ) {
                    return [ 'id' => $d->id, 'name' => $d->name, 'email' => $d->email, 'purchase_count' => $d->purchase_count, 'purchase_value' => $d->purchase_value ];
                }, $ggdo_donors ?: [] );

            case 'givewp_get_stats':
                if ( ! class_exists( 'Give' ) ) throw new \Exception( 'GiveWP is not active.' );
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                $ggst_counts = wp_count_posts( 'give_payment' );
                return [
                    'total_income'    => function_exists( 'give_get_total_earnings' ) ? give_get_total_earnings() : null,
                    'total_donations' => function_exists( 'give_get_total_donations' ) ? give_get_total_donations() : intval( $ggst_counts->publish ?? 0 ),
                ];

            case 'givewp_create_donation':
                if ( ! class_exists( 'Give_Payment' ) ) throw new \Exception( 'GiveWP is not active.' );
                if ( ! current_user_can( 'edit_give_payments' ) && ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                $gcd_fid  = intval( $args['form_id'] ?? 0 );
                $gcd_form = $gcd_fid ? get_post( $gcd_fid ) : null;
                if ( ! $gcd_form || 'give_forms' !== $gcd_form->post_type ) throw new \Exception( 'Donation form not found.' );
                $gcd_amount = isset( $args['amount'] ) ? floatval( $args['amount'] ) : 0;
                if ( $gcd_amount <= 0 ) throw new \Exception( 'amount must be greater than 0.' );
                $gcd_email = sanitize_email( $args['email'] ?? '' );
                if ( ! is_email( $gcd_email ) ) throw new \Exception( 'A valid email is required.' );
                $gcd_payment             = new \Give_Payment();
                $gcd_payment->total      = $gcd_amount;
                $gcd_payment->status     = 'publish';
                $gcd_payment->email      = $gcd_email;
                $gcd_payment->first_name = sanitize_text_field( $args['first_name'] ?? '' );
                $gcd_payment->last_name  = sanitize_text_field( $args['last_name'] ?? '' );
                $gcd_payment->form_id    = $gcd_fid;
                $gcd_payment->form_title = $gcd_form->post_title;
                $gcd_payment->currency   = function_exists( 'give_get_currency' ) ? give_get_currency( $gcd_fid ) : 'USD';
                $gcd_payment->gateway    = 'manual';
                $gcd_payment->save();
                if ( ! $gcd_payment->ID ) throw new \Exception( 'Failed to create donation.' );
                return [ 'id' => $gcd_payment->ID, 'form_id' => $gcd_fid, 'amount' => $gcd_amount, 'message' => 'Donation recorded.' ];

            case 'givewp_refund_donation':
                if ( ! class_exists( 'Give_Payment' ) ) throw new \Exception( 'GiveWP is not active.' );
                if ( ! current_user_can( 'edit_give_payments' ) && ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                $grd_id      = intval( $args['donation_id'] ?? 0 );
                $grd_payment = new \Give_Payment( $grd_id );
                if ( ! $grd_payment->ID ) throw new \Exception( 'Donation not found.' );
                $grd_payment->status = 'refunded';
                $grd_payment->save();
                return [ 'id' => $grd_id, 'status' => 'refunded', 'message' => 'Donation marked as refunded. No money is returned through the payment gateway; refund it there if needed.' ];

            // ==================== WP SIMPLE PAY ====================
            case 'wpsp_get_forms':
                if ( ! post_type_exists( 'simple-pay' ) ) throw new \Exception( 'WP Simple Pay is not active.' );
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                $wsf_forms = get_posts( [ 'post_type' => 'simple-pay', 'posts_per_page' => min( intval( $args['per_page'] ?? 20 ), 100 ), 'post_status' => 'publish' ] );
                return array_map( function ( $f ) {
                    return [ 'id' => $f->ID, 'title' => $f->post_title ];
                }, $wsf_forms );

            // ==================== WOOCOMMERCE: DEEPER ANALYTICS ====================
            case 'wc_get_customer_lifetime_value':
                if ( ! class_exists( 'WooCommerce' ) ) throw new \Exception( 'WooCommerce is not active.' );
                if ( ! current_user_can( 'view_woocommerce_reports' ) ) throw new \Exception( 'Permission denied.' );
                $cltv_cid = intval( $args['customer_id'] ?? 0 );
                if ( ! $cltv_cid ) throw new \Exception( 'customer_id is required.' );
                $cltv_row = $this->wc_order_totals( '', $cltv_cid );
                return [
                    'customer_id'    => $cltv_cid,
                    'orders'         => $cltv_row['orders'],
                    'lifetime_value' => $cltv_row['revenue'],
                    'first_order'    => $cltv_row['first_order'] ? $cltv_row['first_order'] . ' UTC' : null,
                    'last_order'     => $cltv_row['last_order'] ? $cltv_row['last_order'] . ' UTC' : null,
                ];

            case 'wc_get_product_performance':
                if ( ! class_exists( 'WooCommerce' ) ) throw new \Exception( 'WooCommerce is not active.' );
                if ( ! current_user_can( 'view_woocommerce_reports' ) ) throw new \Exception( 'Permission denied.' );
                $wpp_pid = intval( $args['product_id'] ?? 0 );
                if ( ! $wpp_pid ) throw new \Exception( 'product_id is required.' );
                $wpp_period = in_array( $args['period'] ?? 'month', [ 'week', 'month', 'year' ], true ) ? ( $args['period'] ?? 'month' ) : 'month';
                $wpp_since  = [ 'week' => '-7 days', 'month' => '-30 days', 'year' => '-365 days' ][ $wpp_period ];
                $wpp_rows = $this->wc_item_sales( gmdate( 'Y-m-d H:i:s', strtotime( $wpp_since ) ), $wpp_pid, 1 );
                $wpp_row  = $wpp_rows[0] ?? [];
                return [
                    'product_id'    => $wpp_pid,
                    'period'        => $wpp_period,
                    'quantity_sold' => intval( $wpp_row['qty'] ?? 0 ),
                    'revenue'       => round( floatval( $wpp_row['revenue'] ?? 0 ), 2 ),
                ];

            // ==================== GOOGLE SITE KIT ====================
            case 'sitekit_get_analytics_report':
                if ( ! defined( 'GOOGLESITEKIT_VERSION' ) ) throw new \Exception( 'Google Site Kit is not active.' );
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                $sga_request = new \WP_REST_Request( 'GET', '/google-site-kit/v1/modules/analytics-4/data/report' );
                $sga_request->set_param( 'startDate', sanitize_text_field( $args['start_date'] ?? gmdate( 'Y-m-d', strtotime( '-28 days' ) ) ) );
                $sga_request->set_param( 'endDate', sanitize_text_field( $args['end_date'] ?? gmdate( 'Y-m-d' ) ) );
                $sga_request->set_param( 'metrics', [ [ 'name' => sanitize_text_field( $args['metric'] ?? 'totalUsers' ) ] ] );
                $sga_response = rest_do_request( $sga_request );
                if ( $sga_response->is_error() ) throw new \Exception( 'Site Kit Analytics error: ' . esc_html( $sga_response->as_error()->get_error_message() ) );
                return $sga_response->get_data();

            case 'sitekit_get_search_console_queries':
                if ( ! defined( 'GOOGLESITEKIT_VERSION' ) ) throw new \Exception( 'Google Site Kit is not active.' );
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                $sgs_request = new \WP_REST_Request( 'GET', '/google-site-kit/v1/modules/search-console/data/searchanalytics' );
                $sgs_request->set_param( 'startDate', sanitize_text_field( $args['start_date'] ?? gmdate( 'Y-m-d', strtotime( '-28 days' ) ) ) );
                $sgs_request->set_param( 'endDate', sanitize_text_field( $args['end_date'] ?? gmdate( 'Y-m-d' ) ) );
                $sgs_request->set_param( 'dimensions', 'query' );
                $sgs_request->set_param( 'limit', min( intval( $args['limit'] ?? 20 ), 100 ) );
                $sgs_response = rest_do_request( $sgs_request );
                if ( $sgs_response->is_error() ) throw new \Exception( 'Site Kit Search Console error: ' . esc_html( $sgs_response->as_error()->get_error_message() ) );
                return $sgs_response->get_data();

            case 'sitekit_get_top_pages':
                if ( ! defined( 'GOOGLESITEKIT_VERSION' ) ) throw new \Exception( 'Google Site Kit is not active.' );
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                $stp_request = new \WP_REST_Request( 'GET', '/google-site-kit/v1/modules/analytics-4/data/report' );
                $stp_request->set_param( 'startDate', sanitize_text_field( $args['start_date'] ?? gmdate( 'Y-m-d', strtotime( '-28 days' ) ) ) );
                $stp_request->set_param( 'endDate', sanitize_text_field( $args['end_date'] ?? gmdate( 'Y-m-d' ) ) );
                $stp_request->set_param( 'metrics', [ [ 'name' => 'screenPageViews' ] ] );
                $stp_request->set_param( 'dimensions', [ [ 'name' => 'pagePath' ] ] );
                $stp_request->set_param( 'limit', min( intval( $args['limit'] ?? 10 ), 100 ) );
                $stp_response = rest_do_request( $stp_request );
                if ( $stp_response->is_error() ) throw new \Exception( 'Site Kit Analytics error: ' . esc_html( $stp_response->as_error()->get_error_message() ) );
                return $stp_response->get_data();

            case 'sitekit_get_adsense_report':
                if ( ! defined( 'GOOGLESITEKIT_VERSION' ) ) throw new \Exception( 'Google Site Kit is not active.' );
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                $sar_request = new \WP_REST_Request( 'GET', '/google-site-kit/v1/modules/adsense/data/earnings' );
                $sar_request->set_param( 'startDate', sanitize_text_field( $args['start_date'] ?? gmdate( 'Y-m-d', strtotime( '-28 days' ) ) ) );
                $sar_request->set_param( 'endDate', sanitize_text_field( $args['end_date'] ?? gmdate( 'Y-m-d' ) ) );
                $sar_response = rest_do_request( $sar_request );
                if ( $sar_response->is_error() ) throw new \Exception( 'Site Kit AdSense error: ' . esc_html( $sar_response->as_error()->get_error_message() ) );
                return $sar_response->get_data();

            // ==================== WP STATISTICS ====================
            case 'wpstatistics_get_summary':
                if ( ! class_exists( 'WP_Statistics' ) ) throw new \Exception( 'WP Statistics is not active.' );
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                global $wpdb;
                $wss_table = $wpdb->prefix . 'statistics_visit';
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                $wss_today = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT SUM(visit) FROM %i WHERE last_counter = %s', $wss_table, gmdate( 'Y-m-d' ) ) );
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                $wss_week = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT SUM(visit) FROM %i WHERE last_counter >= %s', $wss_table, gmdate( 'Y-m-d', strtotime( '-7 days' ) ) ) );
                return [ 'visits_today' => $wss_today, 'visits_last_7_days' => $wss_week ];

            case 'wpstatistics_get_top_pages':
                if ( ! class_exists( 'WP_Statistics' ) ) throw new \Exception( 'WP Statistics is not active.' );
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                global $wpdb;
                $wtp_table = $wpdb->prefix . 'statistics_pages';
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                $wtp_rows = $wpdb->get_results( $wpdb->prepare(
                    'SELECT uri, SUM(count) as views FROM %i WHERE date >= %s GROUP BY uri ORDER BY views DESC LIMIT %d',
                    $wtp_table,
                    gmdate( 'Y-m-d', strtotime( '-' . min( intval( $args['days'] ?? 7 ), 90 ) . ' days' ) ),
                    min( intval( $args['limit'] ?? 10 ), 50 )
                ), ARRAY_A );
                return array_map( function ( $r ) {
                    return [ 'uri' => $r['uri'], 'views' => intval( $r['views'] ) ];
                }, $wtp_rows ?: [] );

            case 'wpstatistics_get_online_users':
                if ( ! class_exists( 'WP_Statistics' ) ) throw new \Exception( 'WP Statistics is not active.' );
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                return [ 'online_users' => function_exists( 'wp_statistics_useronline' ) ? intval( wp_statistics_useronline() ) : null ];

            case 'wpstatistics_get_referrers':
                if ( ! class_exists( 'WP_Statistics' ) ) throw new \Exception( 'WP Statistics is not active.' );
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                global $wpdb;
                $wgr_table = $wpdb->prefix . 'statistics_visitor';
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                $wgr_rows = $wpdb->get_results( $wpdb->prepare(
                    "SELECT referred FROM %i WHERE last_counter >= %s AND referred != '' LIMIT 2000",
                    $wgr_table,
                    gmdate( 'Y-m-d', strtotime( '-' . min( intval( $args['days'] ?? 7 ), 90 ) . ' days' ) )
                ), ARRAY_A );
                $wgr_hosts = [];
                foreach ( $wgr_rows ?: [] as $wgr_r ) {
                    $wgr_host = wp_parse_url( $wgr_r['referred'], PHP_URL_HOST );
                    if ( ! $wgr_host ) continue;
                    $wgr_hosts[ $wgr_host ] = ( $wgr_hosts[ $wgr_host ] ?? 0 ) + 1;
                }
                arsort( $wgr_hosts );
                $wgr_out = [];
                foreach ( array_slice( $wgr_hosts, 0, min( intval( $args['limit'] ?? 10 ), 50 ), true ) as $wgr_host => $wgr_count ) {
                    $wgr_out[] = [ 'host' => $wgr_host, 'visits' => $wgr_count ];
                }
                return $wgr_out;

            case 'wpstatistics_get_visitor_breakdown':
                if ( ! class_exists( 'WP_Statistics' ) ) throw new \Exception( 'WP Statistics is not active.' );
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                global $wpdb;
                $wvb_table = $wpdb->prefix . 'statistics_visitor';
                $wvb_since = gmdate( 'Y-m-d', strtotime( '-' . min( intval( $args['days'] ?? 7 ), 90 ) . ' days' ) );
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                $wvb_browsers = $wpdb->get_results( $wpdb->prepare( 'SELECT agent, COUNT(*) as cnt FROM %i WHERE last_counter >= %s GROUP BY agent ORDER BY cnt DESC LIMIT 10', $wvb_table, $wvb_since ), ARRAY_A );
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                $wvb_platforms = $wpdb->get_results( $wpdb->prepare( 'SELECT platform, COUNT(*) as cnt FROM %i WHERE last_counter >= %s GROUP BY platform ORDER BY cnt DESC LIMIT 10', $wvb_table, $wvb_since ), ARRAY_A );
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                $wvb_countries = $wpdb->get_results( $wpdb->prepare( 'SELECT location, COUNT(*) as cnt FROM %i WHERE last_counter >= %s GROUP BY location ORDER BY cnt DESC LIMIT 10', $wvb_table, $wvb_since ), ARRAY_A );
                $wvb_map = function ( $rows, $key ) {
                    return array_map( function ( $r ) use ( $key ) { return [ $key => $r[ $key ], 'count' => intval( $r['cnt'] ) ]; }, $rows ?: [] );
                };
                return [
                    'browsers'  => $wvb_map( $wvb_browsers, 'agent' ),
                    'platforms' => $wvb_map( $wvb_platforms, 'platform' ),
                    'countries' => $wvb_map( $wvb_countries, 'location' ),
                ];

            // ==================== MONSTERINSIGHTS ====================
            case 'monsterinsights_get_status':
                if ( ! defined( 'MONSTERINSIGHTS_VERSION' ) ) throw new \Exception( 'MonsterInsights is not active.' );
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                $mi_settings = get_option( 'monsterinsights_settings', [] );
                return [
                    'connected'         => ! empty( $mi_settings['ga_profile'] ) || ! empty( $mi_settings['analytics_profile'] ),
                    'analytics_profile' => $mi_settings['analytics_profile'] ?? $mi_settings['ga_profile'] ?? null,
                ];

            case 'monsterinsights_get_settings':
                if ( ! defined( 'MONSTERINSIGHTS_VERSION' ) ) throw new \Exception( 'MonsterInsights is not active.' );
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                return $this->redact_sensitive_keys( get_option( 'monsterinsights_settings', [] ) );

            // ==================== BROKEN LINK CHECKER ====================
            case 'blc_get_broken_links':
                if ( ! class_exists( 'Blc_Plugin' ) ) throw new \Exception( 'Broken Link Checker is not active.' );
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                global $wpdb;
                $blc_table = $wpdb->prefix . 'blc_links';
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                $blc_rows = $wpdb->get_results( $wpdb->prepare( 'SELECT link_id, url, link_text, http_code FROM %i WHERE broken = 1 ORDER BY link_id DESC LIMIT %d', $blc_table, min( intval( $args['per_page'] ?? 20 ), 100 ) ), ARRAY_A );
                return array_map( function ( $r ) {
                    return [ 'id' => intval( $r['link_id'] ), 'url' => $r['url'], 'text' => $r['link_text'], 'http_code' => intval( $r['http_code'] ) ];
                }, $blc_rows ?: [] );

            // ==================== BACKUP: DUPLICATOR / ALL-IN-ONE WP MIGRATION ====================
            case 'duplicator_list_packages':
                if ( ! defined( 'DUPLICATOR_VERSION' ) && ! defined( 'DUPLICATOR_PRO_VERSION' ) ) throw new \Exception( 'Duplicator is not active.' );
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                $ddl_dir = defined( 'DUPLICATOR_SSDIR_PATH' ) ? DUPLICATOR_SSDIR_PATH : ( defined( 'DUPLICATOR_PRO_SSDIR_PATH' ) ? DUPLICATOR_PRO_SSDIR_PATH : '' );
                if ( ! $ddl_dir || ! is_dir( $ddl_dir ) ) return [ 'packages' => [] ];
                $ddl_files = glob( trailingslashit( $ddl_dir ) . '*_archive.zip' ) ?: [];
                return [ 'packages' => array_map( function ( $f ) {
                    return [ 'file' => wp_basename( $f ), 'size_bytes' => filesize( $f ), 'created' => gmdate( 'Y-m-d H:i:s', filemtime( $f ) ) ];
                }, $ddl_files ) ];

            case 'ai1wm_list_backups':
                if ( ! defined( 'AI1WM_PLUGIN_NAME' ) ) throw new \Exception( 'All-in-One WP Migration is not active.' );
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                $awb_dir = function_exists( 'ai1wm_backups_path' ) ? ai1wm_backups_path() : ( defined( 'AI1WM_BACKUPS_PATH' ) ? AI1WM_BACKUPS_PATH : '' );
                if ( ! $awb_dir || ! is_dir( $awb_dir ) ) return [ 'backups' => [] ];
                $awb_files = glob( trailingslashit( $awb_dir ) . '*.wpress' ) ?: [];
                return [ 'backups' => array_map( function ( $f ) {
                    return [ 'file' => wp_basename( $f ), 'size_bytes' => filesize( $f ), 'created' => gmdate( 'Y-m-d H:i:s', filemtime( $f ) ) ];
                }, $awb_files ) ];

            // ==================== WP MAIL SMTP ====================
            case 'wpmailsmtp_get_status':
                if ( ! defined( 'WPMS_PLUGIN_VER' ) ) throw new \Exception( 'WP Mail SMTP is not active.' );
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                $wms_opts = get_option( 'wp_mail_smtp', [] );
                return [
                    'mailer'     => $wms_opts['mail']['mailer'] ?? 'mail',
                    'from_email' => $wms_opts['mail']['from_email'] ?? null,
                    'from_name'  => $wms_opts['mail']['from_name'] ?? null,
                ];

            // ==================== WP ALL IMPORT ====================
            case 'wpai_get_imports':
                if ( ! class_exists( 'PMXI_Plugin' ) ) throw new \Exception( 'WP All Import is not active.' );
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                global $wpdb;
                $wai_table = $wpdb->prefix . 'pmxi_imports';
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                $wai_rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, name, count, created FROM %i ORDER BY id DESC LIMIT %d', $wai_table, min( intval( $args['per_page'] ?? 20 ), 100 ) ), ARRAY_A );
                return array_map( function ( $r ) {
                    return [ 'id' => intval( $r['id'] ), 'name' => $r['name'], 'imported_count' => intval( $r['count'] ), 'created' => $r['created'] ];
                }, $wai_rows ?: [] );

            case 'wpaex_get_exports':
                if ( ! class_exists( 'PMXE_Plugin' ) ) throw new \Exception( 'WP All Export is not active.' );
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                global $wpdb;
                $wex_table = $wpdb->prefix . 'pmxe_exports';
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                $wex_rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, friendly_name, registered_on FROM %i ORDER BY id DESC LIMIT %d', $wex_table, min( intval( $args['per_page'] ?? 20 ), 100 ) ), ARRAY_A );
                return array_map( function ( $r ) {
                    return [ 'id' => intval( $r['id'] ), 'name' => $r['friendly_name'], 'created' => $r['registered_on'] ];
                }, $wex_rows ?: [] );

            // ==================== CUSTOM POST TYPE UI ====================
            case 'cptui_get_post_types':
                if ( ! function_exists( 'cptui_get_post_type_settings' ) ) throw new \Exception( 'Custom Post Type UI is not active.' );
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                return cptui_get_post_type_settings();

            case 'cptui_get_taxonomies':
                if ( ! function_exists( 'cptui_get_taxonomy_settings' ) ) throw new \Exception( 'Custom Post Type UI is not active.' );
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                return cptui_get_taxonomy_settings();

            case 'cptui_create_post_type':
                if ( ! function_exists( 'cptui_get_post_type_settings' ) ) throw new \Exception( 'Custom Post Type UI is not active.' );
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                $cpt_name = sanitize_key( $args['name'] ?? '' );
                if ( ! $cpt_name ) throw new \Exception( 'name is required.' );
                $cpt_label    = sanitize_text_field( $args['label'] ?? '' );
                $cpt_singular = sanitize_text_field( $args['singular_label'] ?? '' );
                if ( ! $cpt_label || ! $cpt_singular ) throw new \Exception( 'label and singular_label are required.' );
                // Same limits as WordPress: 20 characters, and no clash with an existing or reserved post type.
                if ( strlen( $cpt_name ) > 20 ) throw new \Exception( 'name can be at most 20 characters.' );
                if ( post_type_exists( $cpt_name ) || in_array( $cpt_name, [ 'post', 'page', 'attachment', 'revision', 'nav_menu_item', 'action', 'author', 'order', 'theme', 'themes', 'fields', 'custom_css', 'customize_changeset', 'oembed_cache', 'user_request', 'wp_block', 'wp_template', 'wp_template_part', 'wp_global_styles', 'wp_navigation', 'wp_font_family', 'wp_font_face' ], true ) ) throw new \Exception( "The post type slug '{$cpt_name}' is reserved or already registered." );
                $cpt_types = get_option( 'cptui_post_types', [] );
                if ( isset( $cpt_types[ $cpt_name ] ) ) throw new \Exception( "A post type with slug '{$cpt_name}' already exists." );
                $cpt_public             = ! isset( $args['public'] ) || ! empty( $args['public'] );
                $cpt_types[ $cpt_name ] = [
                    'name'                  => $cpt_name,
                    'label'                 => $cpt_label,
                    'singular_label'        => $cpt_singular,
                    'description'           => sanitize_text_field( $args['description'] ?? '' ),
                    'public'                => $cpt_public ? 'true' : 'false',
                    'show_ui'               => 'true',
                    'show_in_menu'          => 'true',
                    'show_in_nav_menus'     => 'true',
                    'show_in_admin_bar'     => 'true',
                    'show_in_rest'          => ( ! isset( $args['show_in_rest'] ) || ! empty( $args['show_in_rest'] ) ) ? 'true' : 'false',
                    'rest_base'             => '',
                    'rest_controller_class' => '',
                    'has_archive'           => ! empty( $args['has_archive'] ) ? 'true' : 'false',
                    'hierarchical'          => 'false',
                    'exclude_from_search'   => $cpt_public ? 'false' : 'true',
                    'capability_type'       => 'post',
                    'menu_position'         => '',
                    'menu_icon'             => sanitize_text_field( $args['menu_icon'] ?? '' ),
                    'query_var'             => 'true',
                    'query_var_slug'        => '',
                    'can_export'            => 'true',
                    'delete_with_user'      => 'false',
                    'supports'              => is_array( $args['supports'] ?? null ) ? array_map( 'sanitize_key', $args['supports'] ) : [ 'title', 'editor' ],
                    'taxonomies'            => is_array( $args['taxonomies'] ?? null ) ? array_map( 'sanitize_key', $args['taxonomies'] ) : [],
                    'rewrite'               => 'true',
                    'rewrite_slug'          => '',
                    'rewrite_withfront'     => 'true',
                    'menu_name'             => '',
                ];
                update_option( 'cptui_post_types', $cpt_types );
                flush_rewrite_rules();
                return [ 'name' => $cpt_name, 'message' => 'Post type created.' ];

            case 'cptui_delete_post_type':
                if ( ! function_exists( 'cptui_get_post_type_settings' ) ) throw new \Exception( 'Custom Post Type UI is not active.' );
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                $dcpt_name = sanitize_key( $args['name'] ?? '' );
                if ( ! $dcpt_name ) throw new \Exception( 'name is required.' );
                $dcpt_types = get_option( 'cptui_post_types', [] );
                if ( ! isset( $dcpt_types[ $dcpt_name ] ) ) throw new \Exception( 'Post type not found.' );
                unset( $dcpt_types[ $dcpt_name ] );
                update_option( 'cptui_post_types', $dcpt_types );
                flush_rewrite_rules();
                return [ 'name' => $dcpt_name, 'message' => 'Post type deleted.' ];

            case 'cptui_create_taxonomy':
                if ( ! function_exists( 'cptui_get_taxonomy_settings' ) ) throw new \Exception( 'Custom Post Type UI is not active.' );
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                $ctax_name = sanitize_key( $args['name'] ?? '' );
                if ( ! $ctax_name ) throw new \Exception( 'name is required.' );
                $ctax_label    = sanitize_text_field( $args['label'] ?? '' );
                $ctax_singular = sanitize_text_field( $args['singular_label'] ?? '' );
                if ( ! $ctax_label || ! $ctax_singular ) throw new \Exception( 'label and singular_label are required.' );
                $ctax_post_types = is_array( $args['post_types'] ?? null ) ? array_map( 'sanitize_key', $args['post_types'] ) : [];
                if ( empty( $ctax_post_types ) ) throw new \Exception( 'post_types is required (which post types this taxonomy attaches to).' );
                if ( strlen( $ctax_name ) > 32 ) throw new \Exception( 'name can be at most 32 characters.' );
                if ( taxonomy_exists( $ctax_name ) || in_array( $ctax_name, [ 'category', 'post_tag', 'nav_menu', 'link_category', 'post_format', 'wp_theme', 'wp_template_part_area', 'wp_pattern_category', 'author', 'name', 'page', 'post', 'type', 'term', 'taxonomy', 'year', 'day', 'month', 'order', 'orderby', 's', 'search', 'tag', 'cat', 'p', 'm', 'w', 'attachment' ], true ) ) throw new \Exception( "The taxonomy slug '{$ctax_name}' is reserved or already registered." );
                $ctax_post_types = array_values( array_filter( $ctax_post_types, 'post_type_exists' ) );
                if ( empty( $ctax_post_types ) ) throw new \Exception( 'post_types must list registered post types.' );
                $ctax_all = get_option( 'cptui_taxonomies', [] );
                if ( isset( $ctax_all[ $ctax_name ] ) ) throw new \Exception( "A taxonomy with slug '{$ctax_name}' already exists." );
                $ctax_all[ $ctax_name ] = [
                    'name'                  => $ctax_name,
                    'label'                 => $ctax_label,
                    'singular_label'        => $ctax_singular,
                    'description'           => sanitize_text_field( $args['description'] ?? '' ),
                    'public'                => ( ! isset( $args['public'] ) || ! empty( $args['public'] ) ) ? 'true' : 'false',
                    'hierarchical'          => ! empty( $args['hierarchical'] ) ? 'true' : 'false',
                    'show_ui'               => 'true',
                    'show_in_menu'          => 'true',
                    'show_in_nav_menus'     => 'true',
                    'show_tagcloud'         => 'true',
                    'show_in_quick_edit'    => 'true',
                    'show_admin_column'     => 'true',
                    'show_in_rest'          => ( ! isset( $args['show_in_rest'] ) || ! empty( $args['show_in_rest'] ) ) ? 'true' : 'false',
                    'rest_base'             => '',
                    'rest_controller_class' => '',
                    'query_var'             => 'true',
                    'query_var_slug'        => '',
                    'rewrite'               => 'true',
                    'rewrite_slug'          => '',
                    'rewrite_withfront'     => 'true',
                    'rewrite_hierarchical'  => 'false',
                    'sort'                  => 'false',
                    'object_types'          => $ctax_post_types,
                ];
                update_option( 'cptui_taxonomies', $ctax_all );
                flush_rewrite_rules();
                return [ 'name' => $ctax_name, 'message' => 'Taxonomy created.' ];

            case 'cptui_delete_taxonomy':
                if ( ! function_exists( 'cptui_get_taxonomy_settings' ) ) throw new \Exception( 'Custom Post Type UI is not active.' );
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                $dtax_name = sanitize_key( $args['name'] ?? '' );
                if ( ! $dtax_name ) throw new \Exception( 'name is required.' );
                $dtax_all = get_option( 'cptui_taxonomies', [] );
                if ( ! isset( $dtax_all[ $dtax_name ] ) ) throw new \Exception( 'Taxonomy not found.' );
                unset( $dtax_all[ $dtax_name ] );
                update_option( 'cptui_taxonomies', $dtax_all );
                flush_rewrite_rules();
                return [ 'name' => $dtax_name, 'message' => 'Taxonomy deleted.' ];

            // ==================== CODE SNIPPETS ====================
            case 'code_snippets_get_snippets':
                if ( ! defined( 'CODE_SNIPPETS_FILE' ) ) throw new \Exception( 'Code Snippets is not active.' );
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                global $wpdb;
                $csn_table = $wpdb->prefix . 'snippets';
                $csn_pp    = min( intval( $args['per_page'] ?? 20 ), 100 );
                if ( ! empty( $args['active_only'] ) ) {
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- third-party Code Snippets table, no core caching API for it; result set is small and per-request.
                    $csn_rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, name, code, active, scope FROM %i WHERE active = 1 ORDER BY id DESC LIMIT %d', $csn_table, $csn_pp ), ARRAY_A );
                } else {
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- third-party Code Snippets table, no core caching API for it; result set is small and per-request.
                    $csn_rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, name, code, active, scope FROM %i ORDER BY id DESC LIMIT %d', $csn_table, $csn_pp ), ARRAY_A );
                }
                return array_map( function ( $r ) {
                    return [
                        'id'           => intval( $r['id'] ),
                        'name'         => $r['name'],
                        'active'       => (bool) $r['active'],
                        'scope'        => $r['scope'] ?? null,
                        // Snippets often hard-code API keys; mask credential-like values in the preview.
                        'code_preview' => $this->redact_text( mb_substr( (string) $r['code'], 0, 300 ) ),
                    ];
                }, $csn_rows ?: [] );

            case 'code_snippets_set_active':
                if ( ! defined( 'CODE_SNIPPETS_FILE' ) ) throw new \Exception( 'Code Snippets is not active.' );
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                global $wpdb;
                $css_id = intval( $args['id'] ?? 0 );
                if ( ! $css_id ) throw new \Exception( 'id is required.' );
                $css_active = ! empty( $args['active'] );
                $css_table  = $wpdb->prefix . 'snippets';
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- third-party Code Snippets table, no core caching API for it.
                $css_existing = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE id = %d', $css_table, $css_id ) );
                if ( ! $css_existing ) throw new \Exception( 'Snippet not found.' );
                Change_Recorder::row_before( 'snippets', [ 'id' => $css_id ] );
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- third-party Code Snippets table, no core caching API for it.
                $wpdb->update( $css_table, [ 'active' => $css_active ? 1 : 0 ], [ 'id' => $css_id ], [ '%d' ], [ '%d' ] );
                return [ 'id' => $css_id, 'active' => $css_active, 'message' => $css_active ? 'Snippet activated.' : 'Snippet deactivated.' ];

            // ==================== FORMIDABLE FORMS ====================
            case 'frm_get_forms':
                if ( ! class_exists( 'FrmForm' ) ) throw new \Exception( 'Formidable Forms is not active.' );
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                return array_map( function ( $f ) {
                    return [ 'id' => $f->id, 'name' => $f->name, 'status' => $f->status ];
                }, \FrmForm::getAll() ?: [] );

            case 'frm_get_entries':
                if ( ! class_exists( 'FrmEntry' ) ) throw new \Exception( 'Formidable Forms is not active.' );
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                $fge_fid = intval( $args['form_id'] ?? 0 );
                if ( ! $fge_fid ) throw new \Exception( 'form_id is required.' );
                $fge_entries = \FrmEntry::getAll( [ 'it.form_id' => $fge_fid ], '', min( intval( $args['per_page'] ?? 20 ), 100 ) );
                return array_map( function ( $e ) {
                    return [ 'id' => $e->id, 'created' => $e->created_at, 'user_id' => $e->user_id ];
                }, $fge_entries ?: [] );

            // ==================== ULTIMATE MEMBER ====================
            case 'um_get_forms':
                if ( ! function_exists( 'UM' ) ) throw new \Exception( 'Ultimate Member is not active.' );
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                return array_map( function ( $f ) {
                    return [ 'id' => $f->ID, 'title' => $f->post_title ];
                }, get_posts( [ 'post_type' => 'um_form', 'posts_per_page' => 100 ] ) );

            case 'um_get_form_fields':
                if ( ! function_exists( 'UM' ) ) throw new \Exception( 'Ultimate Member is not active.' );
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                $ugff_fid = intval( $args['form_id'] ?? 0 );
                if ( ! $ugff_fid || ! get_post( $ugff_fid ) ) throw new \Exception( 'Form not found.' );
                $ugff_fields = get_post_meta( $ugff_fid, '_um_custom_fields', true );
                return [ 'form_id' => $ugff_fid, 'fields' => is_array( $ugff_fields ) ? array_values( $ugff_fields ) : [] ];

            // ==================== USER REGISTRATION ====================
            case 'urm_get_forms':
                if ( ! function_exists( 'UR' ) ) throw new \Exception( 'User Registration is not active.' );
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                return array_map( function ( $f ) {
                    return [ 'id' => $f->ID, 'title' => $f->post_title ];
                }, get_posts( [ 'post_type' => 'user_registration', 'posts_per_page' => 100 ] ) );

            // ==================== WORDFENCE ====================
            case 'wordfence_get_scan_results':
                if ( ! class_exists( 'wfConfig' ) ) throw new \Exception( 'Wordfence is not active.' );
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                global $wpdb;
                $wgs_table = $wpdb->prefix . 'wfIssues';
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                $wgs_rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, type, severity, status, shortMsg, ctime FROM %i WHERE status = 'new' ORDER BY ctime DESC LIMIT %d", $wgs_table, min( intval( $args['per_page'] ?? 20 ), 100 ) ), ARRAY_A );
                return array_map( function ( $r ) {
                    return [ 'id' => intval( $r['id'] ), 'type' => $r['type'], 'severity' => intval( $r['severity'] ), 'message' => $r['shortMsg'], 'detected' => gmdate( 'Y-m-d H:i:s', intval( $r['ctime'] ) ) ];
                }, $wgs_rows ?: [] );

            case 'wordfence_get_firewall_status':
                if ( ! class_exists( 'wfConfig' ) ) throw new \Exception( 'Wordfence is not active.' );
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                return [
                    'waf_status'          => \wfConfig::get( 'wafStatus', 'unknown' ),
                    'last_scan_completed' => \wfConfig::get( 'lastScanCompleted', null ),
                ];

            // ==================== TWO-FACTOR AUTHENTICATION ====================
            case 'wp_get_2fa_status':
                if ( ! class_exists( 'Two_Factor_Core' ) ) throw new \Exception( 'The Two Factor plugin is not active.' );
                if ( ! current_user_can( 'list_users' ) ) throw new \Exception( 'Permission denied.' );
                $t2f_uid   = intval( $args['user_id'] ?? 0 );
                $t2f_users = $t2f_uid ? [ get_userdata( $t2f_uid ) ] : get_users( [ 'number' => 200 ] );
                $t2f_out   = [];
                foreach ( $t2f_users as $t2f_u ) {
                    if ( ! $t2f_u ) continue;
                    $t2f_out[] = [ 'user_id' => $t2f_u->ID, 'email' => $t2f_u->user_email, 'enabled' => \Two_Factor_Core::is_user_using_two_factor( $t2f_u->ID ) ];
                }
                return $t2f_out;

            case 'wp_reset_2fa':
                if ( ! class_exists( 'Two_Factor_Core' ) ) throw new \Exception( 'The Two Factor plugin is not active.' );
                if ( ! current_user_can( 'edit_users' ) ) throw new \Exception( 'Permission denied.' );
                $r2f_uid  = intval( $args['user_id'] ?? 0 );
                $r2f_user = $r2f_uid ? get_userdata( $r2f_uid ) : null;
                if ( ! $r2f_user ) throw new \Exception( 'User not found.' );
                if ( ! current_user_can( 'edit_user', $r2f_uid ) ) throw new \Exception( 'Permission denied.' );
                foreach ( [ '_two_factor_enabled_providers', '_two_factor_provider', '_two_factor_totp_key', '_two_factor_backup_codes' ] as $r2f_key ) {
                    delete_user_meta( $r2f_uid, $r2f_key );
                }
                return [ 'user_id' => $r2f_uid, 'message' => 'Two-factor authentication reset; this user can now log in with just their password and set 2FA up again.' ];

            // ==================== COOKIE CONSENT ====================
            case 'cookieyes_get_status':
                if ( ! class_exists( 'Cookie_Law_Info' ) ) throw new \Exception( 'CookieYes is not active.' );
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                $cky_settings = get_option( 'cli_settings', [] );
                return [ 'banner_enabled' => ! empty( $cky_settings['status'] ) && 'active' === $cky_settings['status'], 'settings' => $this->redact_sensitive_keys( $cky_settings ) ];

            case 'complianz_get_status':
                if ( ! defined( 'cmplz_plugin_version' ) ) throw new \Exception( 'Complianz is not active.' );
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                return [ 'region' => get_option( 'cmplz_region', null ), 'options' => $this->redact_sensitive_keys( get_option( 'cmplz_options', [] ) ) ];

            // ==================== AKISMET ====================
            case 'akismet_get_stats':
                if ( ! class_exists( 'Akismet' ) ) throw new \Exception( 'Akismet is not active.' );
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                $akm_key = get_option( 'wordpress_api_key' );
                if ( ! $akm_key ) throw new \Exception( 'Akismet is not configured with an API key.' );
                $akm_stats = \Akismet::get_stats( $akm_key );
                return $akm_stats ?: [];

            // ==================== JETPACK ====================
            case 'jetpack_get_status':
                if ( ! class_exists( 'Jetpack' ) ) throw new \Exception( 'Jetpack is not active.' );
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                return [
                    'connected'      => method_exists( 'Jetpack', 'is_connection_ready' ) ? \Jetpack::is_connection_ready() : ( method_exists( 'Jetpack', 'is_active' ) ? \Jetpack::is_active() : null ),
                    'active_modules' => method_exists( 'Jetpack', 'get_active_modules' ) ? \Jetpack::get_active_modules() : [],
                ];

            // ==================== SUCURI SECURITY ====================
            case 'sucuri_get_scan_status':
                if ( ! defined( 'SUCURISCAN' ) ) throw new \Exception( 'Sucuri Security is not active.' );
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                $suc_last = get_option( 'sucuriscan_site_check', null );
                return [
                    'last_scan'      => $suc_last ? gmdate( 'Y-m-d H:i:s', intval( $suc_last ) ) : null,
                    'scan_frequency' => get_option( 'sucuriscan_scan_frequency', null ),
                ];

            case 'sucuri_get_firewall_status':
                if ( ! defined( 'SUCURISCAN' ) ) throw new \Exception( 'Sucuri Security is not active.' );
                if ( ! current_user_can( 'manage_options' ) ) throw new \Exception( 'Permission denied.' );
                $suc_key = get_option( 'sucuriscan_api_key', '' );
                return [ 'firewall_connected' => ! empty( $suc_key ) ];

            default:
                $callback = apply_filters( 'bcs_mcp_tool_callback_' . sanitize_key( $name ), null );
                if ( is_callable( $callback ) ) {
                    return call_user_func( $callback, $args );
                }
                throw new \Exception( 'Unknown tool: ' . esc_html( $name ) );
        }
        // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
    }

    /* ── Helper methods ────────────────────────────────────────────────── */

    private function build_safe_menu_item_args( $item_id, $overrides ) {
        $post = get_post( $item_id );
        if ( ! $post || $post->post_type !== 'nav_menu_item' ) { return new \WP_Error( 'item_not_found', "Menu item {$item_id} not found." ); }
        $existing = wp_setup_nav_menu_item( $post );
        if ( ! $existing || is_wp_error( $existing ) ) { return new \WP_Error( 'item_setup_failed', "Could not read menu item {$item_id}." ); }
        $classes = $existing->classes ?? '';
        if ( is_array( $classes ) ) $classes = implode( ' ', $classes );
        $base = [
            'menu-item-db-id'     => (int) $item_id,
            'menu-item-object-id' => (int) ( $existing->object_id ?? 0 ),
            'menu-item-object'    => (string) ( $existing->object ?? '' ),
            'menu-item-parent-id' => (int) ( $existing->menu_item_parent ?? 0 ),
            'menu-item-position'  => (int) ( $existing->menu_order ?? 0 ),
            'menu-item-type'      => (string) ( $existing->type ?? 'custom' ),
            'menu-item-title'     => (string) ( $existing->title ?? '' ),
            'menu-item-url'       => (string) ( $existing->url ?? '' ),
            'menu-item-target'    => (string) ( $existing->target ?? '' ),
            'menu-item-classes'   => (string) $classes,
            'menu-item-status'    => 'publish',
        ];
        return array_merge( $base, $overrides );
    }

    private function detect_seo_plugin() {
        if ( defined( 'WPSEO_VERSION' ) || class_exists( 'WPSEO_Options' ) ) return 'yoast';
        if ( defined( 'RANK_MATH_VERSION' ) || class_exists( 'RankMath' ) ) return 'rankmath';
        if ( defined( 'AIOSEO_VERSION' ) || function_exists( 'aioseo' ) ) return 'aioseo';
        if ( defined( 'SEOPRESS_VERSION' ) || function_exists( 'seopress_init' ) ) return 'seopress';
        if ( defined( 'SLIM_SEO_VER' ) || defined( 'SLIM_SEO_VERSION' ) || class_exists( 'SlimSEO\\Plugin' ) ) return 'slimseo';
        if ( function_exists( 'the_seo_framework' ) || defined( 'THE_SEO_FRAMEWORK_VERSION' ) ) return 'seoframework';
        return 'none';
    }

    /**
     * All-in-One SEO stores post-level SEO data in its own {$wpdb->prefix}aioseo_posts
     * table (not postmeta) since v4, so it needs a direct query instead of get_post_meta().
     */
    private function get_aioseo_post_row( $post_id ) {
        global $wpdb;
        $table = $wpdb->prefix . 'aioseo_posts';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        return $wpdb->get_row( $wpdb->prepare( 'SELECT title, description, keyphrases, robots_noindex FROM %i WHERE post_id = %d', $table, $post_id ), ARRAY_A );
    }

    private function upsert_aioseo_post_row( $post_id, $fields ) {
        global $wpdb;
        $table = $wpdb->prefix . 'aioseo_posts';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        $exists = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE post_id = %d', $table, $post_id ) );
        if ( $exists ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
            $wpdb->update( $table, $fields, [ 'post_id' => $post_id ] );
        } else {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
            $wpdb->insert( $table, array_merge( [ 'post_id' => $post_id ], $fields ) );
        }
    }

    private function aioseo_focus_keyphrase( $keyphrases_json ) {
        $decoded = json_decode( (string) $keyphrases_json, true );
        return $decoded['focus']['keyphrase'] ?? '';
    }

    /**
     * Shared by wp_get_seo_meta and seo_bulk_get_meta so both tools read
     * each supported SEO plugin's storage the same way instead of drifting.
     */
    private function get_seo_meta_for_post( $post_id, $plugin ) {
        switch ( $plugin ) {
            case 'yoast':
                return [
                    'title'         => (string) get_post_meta( $post_id, '_yoast_wpseo_title', true ),
                    'description'   => (string) get_post_meta( $post_id, '_yoast_wpseo_metadesc', true ),
                    'focus_keyword' => (string) get_post_meta( $post_id, '_yoast_wpseo_focuskw', true ),
                    'noindex'       => '1' === get_post_meta( $post_id, '_yoast_wpseo_meta-robots-noindex', true ),
                ];
            case 'rankmath':
                return [
                    'title'         => (string) get_post_meta( $post_id, 'rank_math_title', true ),
                    'description'   => (string) get_post_meta( $post_id, 'rank_math_description', true ),
                    'focus_keyword' => (string) get_post_meta( $post_id, 'rank_math_focus_keyword', true ),
                    'noindex'       => 'noindex' === get_post_meta( $post_id, 'rank_math_robots', true ),
                ];
            case 'aioseo':
                $gsmp_row = $this->get_aioseo_post_row( $post_id );
                return [
                    'title'         => (string) ( $gsmp_row['title'] ?? '' ),
                    'description'   => (string) ( $gsmp_row['description'] ?? '' ),
                    'focus_keyword' => $this->aioseo_focus_keyphrase( $gsmp_row['keyphrases'] ?? '' ),
                    'noindex'       => ! empty( $gsmp_row['robots_noindex'] ),
                ];
            case 'seopress':
                return [
                    'title'         => (string) get_post_meta( $post_id, '_seopress_titles_title', true ),
                    'description'   => (string) get_post_meta( $post_id, '_seopress_titles_desc', true ),
                    'focus_keyword' => (string) get_post_meta( $post_id, '_seopress_analysis_target_kw', true ),
                    'noindex'       => 'yes' === get_post_meta( $post_id, '_seopress_robots_noindex', true ),
                ];
            case 'slimseo':
                $gsmp_ss = get_post_meta( $post_id, 'slim_seo', true );
                $gsmp_ss = is_array( $gsmp_ss ) ? $gsmp_ss : [];
                return [
                    'title'         => (string) ( $gsmp_ss['title'] ?? '' ),
                    'description'   => (string) ( $gsmp_ss['description'] ?? '' ),
                    'focus_keyword' => '',
                    'noindex'       => ! empty( $gsmp_ss['robots']['noindex'] ),
                ];
            case 'seoframework':
                return [
                    'title'         => (string) get_post_meta( $post_id, '_genesis_title', true ),
                    'description'   => (string) get_post_meta( $post_id, '_genesis_description', true ),
                    'focus_keyword' => '',
                    'noindex'       => '1' === (string) get_post_meta( $post_id, '_genesis_noindex', true ),
                ];
            default:
                return [ 'title' => '', 'description' => '', 'focus_keyword' => '', 'noindex' => false ];
        }
    }

    private function apply_featured_media( $post_id, $media_id ) {
        if ( $media_id <= 0 ) { delete_post_thumbnail( $post_id ); return; }
        $attachment = get_post( $media_id );
        if ( ! $attachment || $attachment->post_type !== 'attachment' ) throw new \Exception( 'Media attachment not found.' );
        $result = set_post_thumbnail( $post_id, $media_id );
        if ( ! $result ) throw new \Exception( 'Failed to set featured image.' );
    }

    private function sideload_image_from_url( $url, $filename, $title, $caption, $alt_text ) {
        $parts  = wp_parse_url( $url );
        $scheme = strtolower( $parts['scheme'] ?? '' );
        $host   = strtolower( $parts['host'] ?? '' );
        if ( empty( $host ) ) throw new \Exception( 'URL must include host.' );
        $is_local = in_array( $host, [ 'localhost', '127.0.0.1', '::1' ], true );
        if ( $scheme !== 'https' && ! ( $scheme === 'http' && $is_local ) ) throw new \Exception( 'Only https:// URLs are allowed.' );
        if ( ! $is_local ) {
            $ips = @gethostbynamel( $host );
            if ( empty( $ips ) ) throw new \Exception( 'Could not resolve host.' );
            foreach ( $ips as $ip ) {
                if ( ! filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) throw new \Exception( 'URL resolves to blocked address range.' );
            }
        }
        $response = wp_safe_remote_get( $url, [ 'timeout' => 10, 'redirection' => 3, 'limit_response_size' => 20 * 1024 * 1024 ] );
        if ( is_wp_error( $response ) ) throw new \Exception( esc_html( $response->get_error_message() ) );
        $code = wp_remote_retrieve_response_code( $response );
        if ( $code < 200 || $code >= 300 ) throw new \Exception( 'Download failed with HTTP ' . intval( $code ) );
        $body = wp_remote_retrieve_body( $response );
        if ( empty( $body ) ) throw new \Exception( 'Downloaded file is empty.' );
        if ( empty( $filename ) ) {
            $path     = isset( $parts['path'] ) ? basename( $parts['path'] ) : '';
            $filename = sanitize_file_name( $path ?: 'download' );
        }
        if ( empty( pathinfo( $filename, PATHINFO_EXTENSION ) ) ) {
            $ct      = strtolower( trim( explode( ';', wp_remote_retrieve_header( $response, 'content-type' ) )[0] ) );
            $ext_map = [ 'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp', 'image/avif' => 'avif' ];
            if ( isset( $ext_map[ $ct ] ) ) $filename .= '.' . $ext_map[ $ct ];
            else throw new \Exception( 'Could not determine image type.' );
        }
        return $this->sideload_image_from_bytes( $body, $filename, $title, $caption, $alt_text );
    }

    private function sideload_image_from_bytes( $bytes, $filename, $title, $caption, $alt_text ) {
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/image.php';
        require_once ABSPATH . 'wp-admin/includes/media.php';
        if ( empty( $bytes ) )    throw new \Exception( 'No file contents provided.' );
        if ( empty( $filename ) ) throw new \Exception( 'Filename required.' );
        if ( strlen( $bytes ) > 20 * 1024 * 1024 ) throw new \Exception( 'File exceeds 20 MB limit.' );
        $ext = strtolower( pathinfo( $filename, PATHINFO_EXTENSION ) );
        if ( in_array( $ext, [ 'svg', 'svgz', 'html', 'htm', 'xml', 'js', 'php', 'phtml', 'phar', 'exe' ], true ) ) throw new \Exception( 'File type not allowed.' );
        $tmp = wp_tempnam( $filename );
        if ( ! $tmp ) throw new \Exception( 'Could not create temp file.' );
        if ( file_put_contents( $tmp, $bytes ) === false ) { wp_delete_file( $tmp ); throw new \Exception( 'Could not write temp file.' ); }
        $check = wp_check_filetype_and_ext( $tmp, $filename );
        if ( empty( $check['type'] ) ) { wp_delete_file( $tmp ); throw new \Exception( 'File type not permitted.' ); }
        if ( strpos( $check['type'], 'image/' ) !== 0 ) { wp_delete_file( $tmp ); throw new \Exception( 'Only image uploads supported.' ); }
        $file_array   = [ 'name' => $check['proper_filename'] ?: $filename, 'tmp_name' => $tmp ];
        $title         = sanitize_text_field( (string) $title );
        $attachment_id = media_handle_sideload( $file_array, 0, '' !== $title ? wp_slash( $title ) : null );
        if ( is_wp_error( $attachment_id ) ) { wp_delete_file( $tmp ); throw new \Exception( esc_html( $attachment_id->get_error_message() ) ); }
        $caption  = sanitize_text_field( (string) $caption );
        $alt_text = sanitize_text_field( (string) $alt_text );
        if ( '' !== $caption ) wp_update_post( wp_slash( [ 'ID' => $attachment_id, 'post_excerpt' => $caption ] ) );
        if ( '' !== $alt_text ) update_post_meta( $attachment_id, '_wp_attachment_image_alt', wp_slash( $alt_text ) );
        return (int) $attachment_id;
    }

    private function find_plugin_options( $slug ) {
        global $wpdb;
        $slug     = sanitize_key( $slug );
        // Short prefixes such as 'wp' would match unrelated core options.
        if ( strlen( $slug ) < 3 ) throw new \Exception( 'plugin_slug must be at least 3 characters.' );
        $variants = array_unique( [ $slug, str_replace( '-', '_', $slug ) ] );
        $clauses  = []; $values = [];
        foreach ( $variants as $variant ) {
            $clauses[] = '(option_name = %s OR option_name LIKE %s)';
            $values[]  = $variant;
            $values[]  = $wpdb->esc_like( $variant ) . '_%';
        }
        $where = implode( ' OR ', $clauses );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,PluginCheck.Security.DirectDB.UnescapedDBParameter
        $rows = $wpdb->get_results( $wpdb->prepare( "SELECT option_name, option_value FROM {$wpdb->options} WHERE {$where} ORDER BY option_name ASC", $values ) );
        if ( empty( $rows ) ) return [];
        $result = [];
        // Redact whole options whose name marks a secret (salts, keys, tokens, passwords), not only keys inside them.
        foreach ( $rows as $row ) { $result[ $row->option_name ] = $this->is_sensitive_key( $row->option_name ) ? '[REDACTED]' : $this->redact_sensitive_keys( maybe_unserialize( $row->option_value ) ); }
        return $result;
    }

    /**
     * Resolve a {name, option} pair from a wc_create_variation / wc_update_variation
     * call into the (key, value) WooCommerce actually expects for
     * WC_Product_Variation::set_attributes(), and make sure the parent variable
     * product has that attribute + term registered with is_variation = true.
     *
     * WooCommerce only recognizes a variation's stored `attribute_{key}` postmeta
     * if `{key}` exactly matches an attribute the PARENT product has registered
     * for variations (see wc_get_product_variation_attributes()) — otherwise the
     * value is silently dropped and reads back as "". Passing a key that already
     * includes the "attribute_" prefix into set_attributes() double-prefixes the
     * saved meta key for the same reason, so the key returned here must be the
     * bare taxonomy slug (e.g. "pa_size") or sanitized custom attribute name
     * (e.g. "size") — WooCommerce adds the "attribute_" prefix itself on save.
     *
     * @return array{0:string,1:string} [ $key, $value ]
     */
    private function resolve_variation_attribute_value( \WC_Product $parent, $name, $option ) {
        $name     = sanitize_text_field( (string) $name );
        $option   = sanitize_text_field( (string) $option );
        $taxonomy = 'pa_' . sanitize_title( $name );
        $is_tax   = taxonomy_exists( $taxonomy );

        $term_id = 0;
        if ( $is_tax ) {
            $term = $option !== '' ? ( get_term_by( 'name', $option, $taxonomy ) ?: get_term_by( 'slug', $option, $taxonomy ) ) : false;
            if ( ! $term && $option !== '' ) {
                $inserted = wp_insert_term( $option, $taxonomy );
                if ( ! is_wp_error( $inserted ) ) {
                    $term = get_term( $inserted['term_id'], $taxonomy );
                }
            }
            $value   = $term ? $term->slug : '';
            $term_id = $term ? (int) $term->term_id : 0;
            $key     = $taxonomy;
        } else {
            $value = $option;
            $key   = sanitize_title( $name );
        }

        $this->ensure_parent_has_variation_attribute( $parent, $is_tax, $taxonomy, $name, $term_id, $option );

        return [ $key, $value ];
    }

    /**
     * Make sure $parent's `_product_attributes` includes this attribute, marked
     * is_variation => true, and (for taxonomy attributes) that the term is in its
     * options list — otherwise WooCommerce discards the variation's stored value.
     */
    private function ensure_parent_has_variation_attribute( \WC_Product $parent, $is_tax, $taxonomy, $name, $term_id, $option ) {
        $attrs     = $parent->get_attributes();
        $found_key = null;
        foreach ( $attrs as $k => $attr ) {
            if ( $is_tax && $attr->is_taxonomy() && $attr->get_name() === $taxonomy ) { $found_key = $k; break; }
            if ( ! $is_tax && ! $attr->is_taxonomy() && sanitize_title( $attr->get_name() ) === sanitize_title( $name ) ) { $found_key = $k; break; }
        }

        $dirty = false;
        if ( null === $found_key ) {
            $new_attr = new \WC_Product_Attribute();
            if ( $is_tax ) {
                $wc_attr = wc_get_attribute( wc_attribute_taxonomy_id_by_name( $taxonomy ) );
                $new_attr->set_id( $wc_attr ? $wc_attr->id : 0 );
                $new_attr->set_name( $taxonomy );
                $new_attr->set_options( $term_id ? [ $term_id ] : [] );
            } else {
                $new_attr->set_id( 0 );
                $new_attr->set_name( $name );
                $new_attr->set_options( $option !== '' ? [ $option ] : [] );
            }
            $new_attr->set_visible( true );
            $new_attr->set_variation( true );
            $attrs[] = $new_attr;
            $dirty   = true;
        } else {
            $attr = $attrs[ $found_key ];
            if ( ! $attr->get_variation() ) {
                $attr->set_variation( true );
                $dirty = true;
            }
            $opts = $attr->get_options();
            if ( $is_tax ) {
                if ( $term_id && ! in_array( $term_id, array_map( 'intval', $opts ), true ) ) {
                    $opts[] = $term_id;
                    $attr->set_options( $opts );
                    $dirty = true;
                }
            } elseif ( $option !== '' && ! in_array( $option, $opts, true ) ) {
                $opts[] = $option;
                $attr->set_options( $opts );
                $dirty = true;
            }
            $attrs[ $found_key ] = $attr;
        }

        if ( $dirty ) {
            $parent->set_attributes( $attrs );
            $parent->save();
        }
    }

    private function redact_sensitive_keys( $value, $scan_text = false ) {
        if ( is_object( $value ) ) $value = get_object_vars( $value );
        if ( is_string( $value ) && $scan_text ) return $this->redact_text( $value );
        if ( ! is_array( $value ) ) return $value;
        $out = [];
        foreach ( $value as $k => $v ) {
            $out[ $k ] = $this->is_sensitive_key( $k ) ? '[REDACTED]' : $this->redact_sensitive_keys( $v, $scan_text );
        }
        return $out;
    }

    private function is_sensitive_key( $key ) {
        if ( ! is_string( $key ) || $key === '' ) return false;
        $needles = [ 'password', 'passwd', 'pass', 'secret', 'salt', 'token', 'nonce', 'apikey', 'api_key', 'accesskey', 'access_key', 'private_key', 'public_key', 'client_secret', 'auth_key', 'bearer', 'license_key', 'consumer_secret', 'consumer_key', 'credentials' ];
        $key_lc  = strtolower( $key );
        foreach ( $needles as $needle ) { if ( strpos( $key_lc, $needle ) !== false ) return true; }
        return false;
    }

    private function is_allowed_user_meta_key( $key ) {
        // Only ordinary profile fields are writable. Never accept role, capability,
        // session, or plugin-defined keys, including keys with a custom table prefix.
        return in_array( $key, self::ALLOWED_USER_META_KEYS, true );
    }

    /**
     * Mirrors the REST posts controller: only known statuses are accepted, and
     * moving a post into publish/future/private needs the post type's
     * publish_posts capability (Contributors can edit their drafts but not publish).
     */
    private function assert_can_set_post_status( $post_type, $status, $current_status = '' ) {
        $allowed = [ 'draft', 'pending', 'publish', 'future', 'private' ];
        if ( ! in_array( $status, $allowed, true ) ) throw new \Exception( 'Invalid status. Use one of: ' . esc_html( implode( ', ', $allowed ) ) . '.' );
        if ( $status === $current_status || ! in_array( $status, [ 'publish', 'future', 'private' ], true ) ) return;
        $type_obj = get_post_type_object( $post_type );
        if ( ! $type_obj || ! current_user_can( $type_obj->cap->publish_posts ) ) {
            throw new \Exception( 'Permission denied: you cannot publish, schedule, or privately publish this type of content.' );
        }
    }

    /** Returns a validated, non-empty meta key string or throws. */
    private function require_meta_key( $key ) {
        if ( ! is_string( $key ) ) throw new \Exception( 'key must be a string.' );
        $key = sanitize_text_field( $key );
        if ( '' === $key ) throw new \Exception( 'key is required.' );
        return $key;
    }

    /**
     * Gates generic meta writes/deletes. Core file-path and trash bookkeeping keys
     * are never writable (a changed _wp_attached_file can point a later media
     * delete at an arbitrary file). Other protected (underscore) keys follow core's
     * edit_{type}_meta / delete_{type}_meta checks, with an exception for
     * administrators so they can still manage plugin-owned meta.
     */
    private function assert_meta_write_allowed( $type, $object_id, $key, $action ) {
        $never = [ '_wp_attached_file', '_wp_attachment_metadata', '_wp_attachment_backup_sizes', '_wp_trash_meta_status', '_wp_trash_meta_time', '_wp_trash_meta_comments_status', '_edit_lock', '_edit_last' ];
        if ( in_array( strtolower( $key ), $never, true ) ) {
            throw new \Exception( 'That meta key cannot be changed via this tool.' );
        }
        if ( ! is_protected_meta( $key, $type ) ) return;
        if ( current_user_can( "{$action}_{$type}_meta", $object_id, $key ) || current_user_can( 'manage_options' ) ) return;
        throw new \Exception( 'Permission denied for this protected meta key.' );
    }

    /** Meta values must be scalars or a flat list of scalars; nested arrays and objects are rejected. */
    private function sanitize_meta_input_value( $value ) {
        if ( is_bool( $value ) || is_int( $value ) || is_float( $value ) ) return $value;
        if ( is_string( $value ) ) return sanitize_textarea_field( $value );
        if ( is_array( $value ) ) {
            $out = [];
            foreach ( $value as $k => $v ) {
                if ( ! is_scalar( $v ) ) throw new \Exception( 'Meta values may not contain nested arrays or objects.' );
                $out[ sanitize_key( (string) $k ) ] = is_string( $v ) ? sanitize_textarea_field( $v ) : $v;
            }
            return $out;
        }
        throw new \Exception( 'value must be a string, number, boolean, or flat array.' );
    }

    /**
     * Topics and replies in private or hidden bbPress forums are themselves "publish",
     * so filter them through bbPress's own forum visibility check for the current user.
     */
    private function bbp_visible( array $posts, $forum_id_fn ) {
        if ( ! function_exists( 'bbp_user_can_view_forum' ) || ! function_exists( $forum_id_fn ) ) return [];
        return array_values( array_filter( $posts, function ( $p ) use ( $forum_id_fn ) {
            $forum_id = (int) call_user_func( $forum_id_fn, $p->ID );
            return $forum_id && bbp_user_can_view_forum( [ 'forum_id' => $forum_id ] );
        } ) );
    }

    /** Redirection creates its table in its setup wizard, not on activation; report that instead of a database error. */
    private function redirection_table() {
        global $wpdb;
        $table = $wpdb->prefix . 'redirection_items';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        if ( $table !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) {
            throw new \Exception( 'Redirection has not finished its setup yet. Open Tools > Redirection in wp-admin once to complete it.' );
        }
        return $table;
    }

    /** Replaces $search in every string value of a decoded structure (keys are left alone); $count gets the number of replacements. */
    private function replace_in_strings( $data, $search, $replace, &$count ) {
        if ( is_array( $data ) ) {
            foreach ( $data as $key => $value ) {
                $data[ $key ] = $this->replace_in_strings( $value, $search, $replace, $count );
            }
            return $data;
        }
        if ( is_string( $data ) && '' !== $search && false !== strpos( $data, $search ) ) {
            $data = str_replace( $search, $replace, $data, $replaced );
            $count += $replaced;
        }
        return $data;
    }

    /**
     * Whether the current user may see a post (title, status, metadata) through MCP.
     * Published items of public post types need read access; anything else needs edit
     * access, as in wp-admin. Non-public post types are included in "anything else":
     * plugins store private records that way (for example contact form messages or
     * payments saved as published posts), and core's read_post grants those to everyone.
     */
    private function can_see_post( $post ) {
        if ( ! $post instanceof \WP_Post || $this->is_blocked_post_type( $post->post_type ) || 'revision' === $post->post_type ) return false;
        if ( 'attachment' === $post->post_type ) return current_user_can( 'read_post', $post->ID );
        $type = get_post_type_object( $post->post_type );
        $public = $type && ( $type->public || $type->publicly_queryable );
        return ( 'publish' === $post->post_status && $public ) ? current_user_can( 'read_post', $post->ID ) : current_user_can( 'edit_post', $post->ID );
    }

    /** Like can_see_post(), and password-protected content additionally needs edit access (the password is not known here). */
    private function can_read_post_content( $post ) {
        if ( ! $this->can_see_post( $post ) ) return false;
        return '' === (string) $post->post_password || current_user_can( 'edit_post', $post->ID );
    }

    /** A product type registered with WooCommerce (simple, variable, grouped, external, or one added by an extension). */
    private function wc_valid_product_type( $type ) {
        $type = sanitize_key( (string) $type );
        if ( ! array_key_exists( $type, wc_get_product_types() ) ) throw new \Exception( 'Unknown product type. Use one of: ' . esc_html( implode( ', ', array_keys( wc_get_product_types() ) ) ) . '.' );
        return $type;
    }

    /** Lines from the last 2 MB of a log file, so a very large debug.log cannot exhaust memory. False when unreadable. */
    private function read_log_tail( $path ) {
        $size = (int) filesize( $path );
        $from = max( 0, $size - 2 * MB_IN_BYTES );
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading part of a local log file; WP_Filesystem cannot read from an offset.
        $data = file_get_contents( $path, false, null, $from );
        if ( false === $data ) return false;
        $lines = preg_split( '/\r\n|\n|\r/', $data );
        if ( $from > 0 ) array_shift( $lines ); // The first line is probably cut off.
        if ( $lines && '' === end( $lines ) ) array_pop( $lines );
        return $lines;
    }

    /** Parses an event date into the "Y-m-d H:i:s" form The Events Calendar stores, or throws. */
    private function tec_datetime( $value ) {
        $value = sanitize_text_field( (string) $value );
        $ts    = '' !== $value ? strtotime( $value ) : false;
        if ( false === $ts ) throw new \Exception( 'Dates must look like 2026-05-01 18:00.' );
        return gmdate( 'Y-m-d H:i:s', $ts );
    }

    /** True when WooCommerce stores orders in its own tables (HPOS) instead of the posts table. */
    private function wc_hpos_enabled() {
        return class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' ) && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
    }

    /**
     * Order count, revenue, and first/last order dates (GMT) for paid orders, from whichever
     * order storage the store uses. Counts completed and processing orders, plus on-hold when asked.
     */
    private function wc_order_totals( $since_gmt = '', $customer_id = 0, $include_on_hold = false ) {
        global $wpdb;
        $since = $since_gmt ? $since_gmt : '1970-01-01 00:00:00';
        $third = $include_on_hold ? 'wc-on-hold' : 'wc-processing';
        $cid   = (int) $customer_id;
        if ( $this->wc_hpos_enabled() ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- aggregate report over WooCommerce's order table; no API returns these totals.
            $row = $wpdb->get_row( $wpdb->prepare(
                "SELECT COUNT(*) AS orders, SUM(o.total_amount) AS revenue, MIN(o.date_created_gmt) AS first_order, MAX(o.date_created_gmt) AS last_order
                 FROM {$wpdb->prefix}wc_orders o
                 WHERE o.type = 'shop_order' AND o.status IN ('wc-completed','wc-processing',%s)
                   AND o.date_created_gmt >= %s AND ( %d = 0 OR o.customer_id = %d )",
                $third, $since, $cid, $cid
            ), ARRAY_A );
        } else {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- aggregate report over orders stored as posts; no API returns these totals.
            $row = $wpdb->get_row( $wpdb->prepare(
                "SELECT COUNT(*) AS orders, SUM(pt.meta_value) AS revenue, MIN(p.post_date_gmt) AS first_order, MAX(p.post_date_gmt) AS last_order
                 FROM {$wpdb->posts} p
                 LEFT JOIN {$wpdb->postmeta} pt ON pt.post_id = p.ID AND pt.meta_key = '_order_total'
                 LEFT JOIN {$wpdb->postmeta} pc ON pc.post_id = p.ID AND pc.meta_key = '_customer_user'
                 WHERE p.post_type = 'shop_order' AND p.post_status IN ('wc-completed','wc-processing',%s)
                   AND p.post_date_gmt >= %s AND ( %d = 0 OR pc.meta_value = %d )",
                $third, $since, $cid, $cid
            ), ARRAY_A );
        }
        return [
            'orders'      => intval( $row['orders'] ?? 0 ),
            'revenue'     => round( floatval( $row['revenue'] ?? 0 ), 2 ),
            'first_order' => $row['first_order'] ?? null,
            'last_order'  => $row['last_order'] ?? null,
        ];
    }

    /** Units sold and line revenue per product for paid orders since a GMT date, optionally for one product. */
    private function wc_item_sales( $since_gmt, $product_id = 0, $limit = 10 ) {
        global $wpdb;
        $pid = (int) $product_id;
        if ( $this->wc_hpos_enabled() ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- aggregate report over WooCommerce order item tables; no API returns these totals.
            $rows = $wpdb->get_results( $wpdb->prepare(
                "SELECT MAX(oi.order_item_name) AS name, oim.meta_value AS product_id, SUM(oimq.meta_value) AS qty, SUM(oimt.meta_value) AS revenue
                 FROM {$wpdb->prefix}woocommerce_order_items oi
                 JOIN {$wpdb->prefix}woocommerce_order_itemmeta oim ON oi.order_item_id = oim.order_item_id AND oim.meta_key = '_product_id'
                 JOIN {$wpdb->prefix}woocommerce_order_itemmeta oimq ON oi.order_item_id = oimq.order_item_id AND oimq.meta_key = '_qty'
                 JOIN {$wpdb->prefix}woocommerce_order_itemmeta oimt ON oi.order_item_id = oimt.order_item_id AND oimt.meta_key = '_line_total'
                 JOIN {$wpdb->prefix}wc_orders o ON oi.order_id = o.id
                 WHERE oi.order_item_type = 'line_item' AND o.type = 'shop_order' AND o.status IN ('wc-completed','wc-processing')
                   AND o.date_created_gmt >= %s AND ( %d = 0 OR oim.meta_value = %d )
                 GROUP BY oim.meta_value ORDER BY qty DESC LIMIT %d",
                $since_gmt, $pid, $pid, (int) $limit
            ), ARRAY_A );
        } else {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- aggregate report over WooCommerce order item tables; no API returns these totals.
            $rows = $wpdb->get_results( $wpdb->prepare(
                "SELECT MAX(oi.order_item_name) AS name, oim.meta_value AS product_id, SUM(oimq.meta_value) AS qty, SUM(oimt.meta_value) AS revenue
                 FROM {$wpdb->prefix}woocommerce_order_items oi
                 JOIN {$wpdb->prefix}woocommerce_order_itemmeta oim ON oi.order_item_id = oim.order_item_id AND oim.meta_key = '_product_id'
                 JOIN {$wpdb->prefix}woocommerce_order_itemmeta oimq ON oi.order_item_id = oimq.order_item_id AND oimq.meta_key = '_qty'
                 JOIN {$wpdb->prefix}woocommerce_order_itemmeta oimt ON oi.order_item_id = oimt.order_item_id AND oimt.meta_key = '_line_total'
                 JOIN {$wpdb->posts} p ON oi.order_id = p.ID
                 WHERE oi.order_item_type = 'line_item' AND p.post_type = 'shop_order' AND p.post_status IN ('wc-completed','wc-processing')
                   AND p.post_date_gmt >= %s AND ( %d = 0 OR oim.meta_value = %d )
                 GROUP BY oim.meta_value ORDER BY qty DESC LIMIT %d",
                $since_gmt, $pid, $pid, (int) $limit
            ), ARRAY_A );
        }
        return $rows ?: [];
    }

    /** Loads a post for a read tool and enforces can_read_post_content(), or throws. */
    private function get_readable_post( $post_id ) {
        $post = get_post( intval( $post_id ) );
        if ( ! $post ) throw new \Exception( 'Post not found.' );
        if ( ! $this->can_read_post_content( $post ) ) throw new \Exception( 'Permission denied.' );
        return $post;
    }

    /** Post types a listing tool may query: "any", or a registered type; non-public ones are then filtered per item by can_see_post(). */
    private function listable_post_type( $type ) {
        $type = sanitize_key( (string) $type );
        if ( 'any' !== $type && ! post_type_exists( $type ) ) throw new \Exception( 'Unknown post type.' );
        if ( $this->is_blocked_post_type( $type ) ) throw new \Exception( 'This post type cannot be listed through MCP.' );
        return $type;
    }

    /**
     * Masks credential-like values in free text such as log lines and code previews
     * (key=value, key: value, "key" => 'value', Authorization/Bearer headers, and URL credentials).
     */
    private function redact_text( $text ) {
        $text = (string) $text;
        $keys = 'password|passwd|pwd|pass|secret|token|api[_-]?key|apikey|access[_-]?key|private[_-]?key|client[_-]?secret|auth[_-]?key|salt|license[_-]?key|consumer[_-]?(?:key|secret)|nonce';
        $text = preg_replace( '/(["\']?(?:[a-z0-9_-]*(?:' . $keys . ')[a-z0-9_-]*)["\']?\s*(?:=>|=|:)\s*)(["\']?)[^\s"\',;)]+\2/i', '$1$2[REDACTED]$2', $text );
        $text = preg_replace( '/(Authorization:\s*|Bearer\s+|Basic\s+)[A-Za-z0-9._~+\/=-]{8,}/i', '$1[REDACTED]', $text );
        $text = preg_replace( '#(\w+://)[^/\s:@]+:[^/\s@]+@#', '$1[REDACTED]@', $text );
        return $text;
    }

    /** Cloning copies a post's content, so the caller must be able to edit the source and create posts of its type. */
    private function assert_can_clone( \WP_Post $source ) {
        if ( $this->is_blocked_post_type( $source->post_type ) ) throw new \Exception( esc_html( "Cloning posts of type {$source->post_type} is not allowed." ) );
        if ( ! current_user_can( 'edit_post', $source->ID ) ) throw new \Exception( 'Permission denied.' );
        $type = get_post_type_object( $source->post_type );
        if ( ! $type || ! current_user_can( $type->cap->create_posts ) ) throw new \Exception( 'Permission denied for this post type.' );
    }

    /** For the comment moderation tools: the comment must exist and be editable by the caller, as in wp-admin. */
    private function get_moderatable_comment_id( array $args ) {
        if ( ! current_user_can( 'moderate_comments' ) ) throw new \Exception( 'Permission denied.' );
        $comment = get_comment( intval( $args['comment_id'] ?? 0 ) );
        if ( ! $comment ) throw new \Exception( 'Comment not found.' );
        if ( ! current_user_can( 'edit_comment', $comment->comment_ID ) ) throw new \Exception( 'Permission denied.' );
        return (int) $comment->comment_ID;
    }

    /* ── Posts (shared by single and bulk tools) ───────────────────────── */

    /** Creates a post from wp_create_post-style arguments; returns the new ID or throws. */
    private function create_post_from_args( array $args ) {
        if ( ! current_user_can( 'publish_posts' ) ) throw new \Exception( 'Permission denied.' );
        $type = sanitize_key( $args['post_type'] ?? 'post' );
        if ( $this->is_blocked_post_type( $type ) ) throw new \Exception( esc_html( "Creating posts of type {$type} is not allowed." ) );
        $type_obj = get_post_type_object( $type );
        if ( ! $type_obj || 'attachment' === $type ) throw new \Exception( 'Unknown post type.' );
        if ( ! current_user_can( $type_obj->cap->create_posts ) ) throw new \Exception( 'Permission denied for this post type.' );
        $status = sanitize_key( $args['status'] ?? 'draft' );
        $this->assert_can_set_post_status( $type, $status );
        $data = [ 'post_title' => sanitize_text_field( $args['title'] ?? '' ), 'post_status' => $status, 'post_type' => $type ];
        if ( isset( $args['content'] ) ) $data['post_content'] = wp_kses_post( $args['content'] );
        if ( isset( $args['excerpt'] ) ) $data['post_excerpt'] = sanitize_text_field( $args['excerpt'] );
        if ( isset( $args['author'] ) ) {
            $author = intval( $args['author'] );
            if ( $author !== get_current_user_id() && ! current_user_can( $type_obj->cap->edit_others_posts ) ) throw new \Exception( 'Permission denied to create posts as another user.' );
            if ( ! get_userdata( $author ) ) throw new \Exception( 'Author not found.' );
            $data['post_author'] = $author;
        }
        if ( isset( $args['date'] ) ) $data['post_date'] = sanitize_text_field( $args['date'] );
        // wp_insert_post() unslashes its input, so slash it to keep backslashes (for example in block attributes) intact.
        $id = wp_insert_post( wp_slash( $data ), true );
        if ( is_wp_error( $id ) ) throw new \Exception( esc_html( $id->get_error_message() ) );
        return (int) $id;
    }

    /** Updates a post from wp_update_post-style arguments; returns its ID or throws. */
    private function update_post_from_args( array $args ) {
        $id   = intval( $args['id'] ?? 0 );
        $post = get_post( $id );
        if ( ! $post ) throw new \Exception( 'Post not found.' );
        if ( $this->is_blocked_post_type( $post->post_type ) ) throw new \Exception( esc_html( "Editing posts of type {$post->post_type} is not allowed." ) );
        if ( ! current_user_can( 'edit_post', $id ) ) throw new \Exception( 'Permission denied.' );
        $data = [ 'ID' => $id ];
        if ( isset( $args['title'] ) )   $data['post_title']   = sanitize_text_field( $args['title'] );
        if ( isset( $args['content'] ) ) $data['post_content'] = wp_kses_post( $args['content'] );
        if ( isset( $args['status'] ) ) {
            $data['post_status'] = sanitize_key( $args['status'] );
            $this->assert_can_set_post_status( $post->post_type, $data['post_status'], $post->post_status );
        }
        if ( isset( $args['excerpt'] ) ) $data['post_excerpt'] = sanitize_text_field( $args['excerpt'] );
        $result = wp_update_post( wp_slash( $data ), true );
        if ( is_wp_error( $result ) ) throw new \Exception( esc_html( $result->get_error_message() ) );
        return $id;
    }

    /** Parses a YYYY-MM-DD date in the site time zone, or returns $fallback when empty. */
    private function parse_calendar_date( $value, \DateTimeImmutable $fallback ) {
        if ( null === $value || '' === $value ) return $fallback;
        $date = is_string( $value ) ? \DateTimeImmutable::createFromFormat( '!Y-m-d', $value, wp_timezone() ) : false;
        if ( ! $date || $date->format( 'Y-m-d' ) !== $value ) throw new \Exception( 'Dates must use the format YYYY-MM-DD.' );
        return $date;
    }

    /* ── Block editing ─────────────────────────────────────────────────── */

    /** Loads the post a block tool works on and checks the caller may read ('read') or edit ('edit') it. */
    private function get_block_post( array $args, $need ) {
        $post = get_post( intval( $args['post_id'] ?? 0 ) );
        if ( ! $post || 'revision' === $post->post_type ) throw new \Exception( 'Post not found.' );
        if ( $this->is_blocked_post_type( $post->post_type ) ) throw new \Exception( 'Site Editor templates and styles cannot be edited through MCP.' );
        if ( ! post_type_supports( $post->post_type, 'editor' ) ) throw new \Exception( 'This content type does not use the block editor.' );
        $allowed = 'edit' === $need ? current_user_can( 'edit_post', $post->ID ) : $this->can_read_post_content( $post );
        if ( ! current_user_can( 'edit_posts' ) || ! $allowed ) throw new \Exception( 'Permission denied.' );
        return $post;
    }

    /** True for real blocks and non-blank classic content; whitespace between top-level blocks is not addressable. */
    private static function is_addressable_block( $block ) {
        return ! empty( $block['blockName'] ) || '' !== trim( (string) ( $block['innerHTML'] ?? '' ) );
    }

    /** Parses post content into a pseudo-container whose innerBlocks are the top-level blocks. */
    private function block_root( $content ) {
        return [ 'blockName' => null, 'is_root' => true, 'innerBlocks' => array_values( array_filter( parse_blocks( (string) $content ), [ self::class, 'is_addressable_block' ] ) ) ];
    }

    /** Converts "2.0.1" to [2, 0, 1]. An empty path (the top level) is only accepted when $allow_empty is true. */
    private function parse_block_path( $path, $allow_empty = false ) {
        if ( is_int( $path ) ) $path = (string) $path;
        $path = is_string( $path ) ? trim( $path ) : '';
        if ( '' === $path ) {
            if ( $allow_empty ) return [];
            throw new \Exception( 'path is required.' );
        }
        if ( ! preg_match( '/^\d{1,5}(\.\d{1,5}){0,20}$/', $path ) ) throw new \Exception( 'Invalid block path. Use a path from wp_get_post_blocks, for example "2" or "2.0.1".' );
        return array_map( 'intval', explode( '.', $path ) );
    }

    private function block_at( array $node, array $path ) {
        foreach ( $path as $depth => $index ) {
            if ( ! isset( $node['innerBlocks'][ $index ] ) ) throw new \Exception( esc_html( 'No block at path ' . implode( '.', array_slice( $path, 0, $depth + 1 ) ) . '.' ) );
            $node = $node['innerBlocks'][ $index ];
        }
        return $node;
    }

    /** Returns $node with the container at $path replaced by $fn( container ). */
    private function block_tree_update( array $node, array $path, callable $fn ) {
        if ( ! $path ) return $fn( $node );
        $index = array_shift( $path );
        if ( ! isset( $node['innerBlocks'][ $index ] ) ) throw new \Exception( 'No block at that path.' );
        $node['innerBlocks'][ $index ] = $this->block_tree_update( $node['innerBlocks'][ $index ], $path, $fn );
        return $node;
    }

    /** Positions of the inner-block placeholders (null entries) in a block's innerContent. */
    private function block_slots( array $node ) {
        $slots = array_keys( $node['innerContent'] ?? [], null, true );
        if ( count( $slots ) !== count( $node['innerBlocks'] ) ) throw new \Exception( 'This block has an unexpected structure and cannot be edited block by block. Use wp_update_block on it instead.' );
        return $slots;
    }

    private function block_children_insert( array $node, $index, array $block ) {
        $count = count( $node['innerBlocks'] );
        if ( $index < 0 || $index > $count ) throw new \Exception( esc_html( "index must be between 0 and {$count}." ) );
        $type = \WP_Block_Type_Registry::get_instance()->get_registered( $block['blockName'] ?? '' );
        if ( $type && ! empty( $type->parent ) && ! in_array( $node['blockName'] ?? '', (array) $type->parent, true ) ) {
            throw new \Exception( esc_html( "{$block['blockName']} can only be placed inside: " . implode( ', ', (array) $type->parent ) . '.' ) );
        }
        if ( empty( $node['is_root'] ) ) {
            $slots = $this->block_slots( $node );
            if ( ! $slots ) throw new \Exception( 'This block has no inner blocks yet, so the position inside it is unknown. Replace the whole block with wp_update_block instead.' );
            if ( $index < count( $slots ) ) {
                array_splice( $node['innerContent'], $slots[ $index ], 0, [ null, "\n\n" ] );
            } else {
                array_splice( $node['innerContent'], end( $slots ) + 1, 0, [ "\n\n", null ] );
            }
        }
        array_splice( $node['innerBlocks'], $index, 0, [ $block ] );
        return $node;
    }

    private function block_children_remove( array $node, $index ) {
        if ( ! isset( $node['innerBlocks'][ $index ] ) ) throw new \Exception( 'No block at that path.' );
        if ( empty( $node['is_root'] ) ) {
            $slots    = $this->block_slots( $node );
            $pos      = $slots[ $index ];
            $is_space = function ( $i ) use ( $node ) {
                return isset( $node['innerContent'][ $i ] ) && is_string( $node['innerContent'][ $i ] ) && '' === trim( $node['innerContent'][ $i ] );
            };
            // Drop the placeholder together with one neighbouring whitespace separator.
            if ( $is_space( $pos + 1 ) ) {
                array_splice( $node['innerContent'], $pos, 2 );
            } elseif ( $pos > 0 && $is_space( $pos - 1 ) ) {
                array_splice( $node['innerContent'], $pos - 1, 2 );
            } else {
                array_splice( $node['innerContent'], $pos, 1 );
            }
        }
        array_splice( $node['innerBlocks'], $index, 1 );
        return $node;
    }

    /** Compact tree for wp_get_post_blocks: path, name, attributes, and a short text preview. */
    private function block_outline( array $blocks, array $prefix ) {
        $out = [];
        foreach ( $blocks as $i => $block ) {
            $path = array_merge( $prefix, [ $i ] );
            $item = [ 'path' => implode( '.', $path ), 'name' => $block['blockName'] ?? 'core/freeform', 'attrs' => (object) ( $block['attrs'] ?? [] ), 'text' => wp_html_excerpt( trim( (string) $block['innerHTML'] ), 160, '…' ) ];
            if ( ! empty( $block['innerBlocks'] ) ) $item['inner'] = $this->block_outline( $block['innerBlocks'], $path );
            $out[] = $item;
        }
        return $out;
    }

    /** Sanitizes and parses block markup supplied by the AI client. Returns [ blocks, warnings ]. */
    private function parse_new_blocks( $markup ) {
        if ( ! is_string( $markup ) || '' === trim( $markup ) ) throw new \Exception( 'block markup is required.' );
        $blocks = array_values( array_filter( parse_blocks( $this->sanitize_block_markup( $markup ) ), [ self::class, 'is_addressable_block' ] ) );
        if ( ! $blocks ) throw new \Exception( 'No blocks were found in the markup.' );
        if ( count( $blocks ) > 50 ) throw new \Exception( 'At most 50 blocks can be inserted per call.' );
        $registry = \WP_Block_Type_Registry::get_instance();
        $warnings = [];
        $check    = function ( array $list ) use ( &$check, &$warnings, $registry ) {
            foreach ( $list as $block ) {
                if ( empty( $block['blockName'] ) ) throw new \Exception( 'Wrap content in block markup, for example <!-- wp:paragraph --><p>Text</p><!-- /wp:paragraph -->.' );
                if ( ! $registry->is_registered( $block['blockName'] ) ) $warnings[] = "{$block['blockName']} is not registered on this site, so the editor may show it as unsupported.";
                $check( $block['innerBlocks'] );
            }
        };
        $check( $blocks );
        return [ 'blocks' => $blocks, 'warnings' => array_values( array_unique( $warnings ) ) ];
    }

    /**
     * Applies the filter WordPress uses on content from users without
     * unfiltered_html to every caller, administrators included, so AI-supplied
     * markup can never add scripts. wp_kses_post() strips unsafe HTML, and its
     * pre_kses hook (wp_pre_kses_block_attributes) also filters every block attribute.
     */
    private function sanitize_block_markup( $markup ) {
        if ( ! is_string( $markup ) ) throw new \Exception( 'Block markup must be a string.' );
        return wp_kses_post( $markup );
    }

    private function save_block_root( \WP_Post $post, array $root ) {
        $content = implode( "\n\n", array_map( 'serialize_block', $root['innerBlocks'] ) );
        // Serialized block attributes contain backslash escapes; wp_update_post() unslashes, so slash first.
        $result = wp_update_post( wp_slash( [ 'ID' => $post->ID, 'post_content' => $content ] ), true );
        if ( is_wp_error( $result ) ) throw new \Exception( esc_html( $result->get_error_message() ) );
    }

    /* ── Site Editor ───────────────────────────────────────────────────── */

    /** Checks Site Editor access (edit_theme_options and a block theme) and returns the validated template type. */
    private function template_type_arg( array $args ) {
        if ( ! current_user_can( 'edit_theme_options' ) ) throw new \Exception( 'Permission denied.' );
        if ( ! function_exists( 'wp_is_block_theme' ) || ! wp_is_block_theme() ) throw new \Exception( 'The active theme is not a block theme, so it has no Site Editor templates.' );
        $type = $args['template_type'] ?? 'wp_template';
        if ( ! in_array( $type, [ 'wp_template', 'wp_template_part' ], true ) ) throw new \Exception( 'template_type must be wp_template or wp_template_part.' );
        return $type;
    }

    private function template_id_arg( array $args ) {
        $id = is_string( $args['id'] ?? null ) ? trim( $args['id'] ) : '';
        if ( ! preg_match( '#^[A-Za-z0-9._-]+//[A-Za-z0-9_%-]+$#', $id ) ) throw new \Exception( 'id must look like "theme-slug//template-slug", as returned by wp_get_templates.' );
        return $id;
    }

    /** The active theme's saved (user) Global Styles, without creating the record. */
    private function get_user_global_styles() {
        $data   = \WP_Theme_JSON_Resolver::get_user_data_from_wp_global_styles( wp_get_theme() );
        $config = ! empty( $data['post_content'] ) ? json_decode( $data['post_content'], true ) : [];
        if ( ! is_array( $config ) ) $config = [];
        return [
            'id'       => ! empty( $data['ID'] ) ? (int) $data['ID'] : null,
            'styles'   => isset( $config['styles'] ) && is_array( $config['styles'] ) ? $config['styles'] : [],
            'settings' => isset( $config['settings'] ) && is_array( $config['settings'] ) ? $config['settings'] : [],
        ];
    }

    /* ── WooCommerce ───────────────────────────────────────────────────── */

    private function sanitize_wc_address( $address ) {
        if ( null === $address ) return [];
        if ( ! is_array( $address ) ) throw new \Exception( 'Addresses must be objects.' );
        $out = [];
        foreach ( [ 'first_name', 'last_name', 'company', 'address_1', 'address_2', 'city', 'state', 'postcode', 'country', 'email', 'phone' ] as $key ) {
            if ( ! isset( $address[ $key ] ) || ! is_scalar( $address[ $key ] ) ) continue;
            $out[ $key ] = 'email' === $key ? sanitize_email( (string) $address[ $key ] ) : sanitize_text_field( (string) $address[ $key ] );
        }
        if ( ! empty( $address['email'] ) && ! is_email( $out['email'] ?? '' ) ) throw new \Exception( 'Invalid email address.' );
        if ( ! empty( $out['country'] ) ) {
            $out['country'] = strtoupper( $out['country'] );
            if ( ! array_key_exists( $out['country'], WC()->countries->get_countries() ) ) throw new \Exception( 'Unknown country code in address.' );
        }
        return $out;
    }

    private function get_product_review( $review_id ) {
        $review = get_comment( intval( $review_id ) );
        if ( ! $review || 'review' !== $review->comment_type || 'product' !== get_post_type( $review->comment_post_ID ) ) throw new \Exception( 'Product review not found.' );
        return $review;
    }

    private function get_shipping_zone( $zone_id ) {
        if ( ! is_numeric( $zone_id ) ) throw new \Exception( 'zone_id is required.' );
        $zone_id = (int) $zone_id;
        $zone    = \WC_Shipping_Zones::get_zone( $zone_id );
        if ( ! $zone || (int) $zone->get_id() !== $zone_id ) throw new \Exception( 'Shipping zone not found.' );
        return $zone;
    }

    /** Validates regions against WooCommerce's country, state, and continent lists, then replaces the zone's locations. */
    private function set_shipping_zone_regions( \WC_Shipping_Zone $zone, $regions ) {
        if ( ! is_array( $regions ) ) throw new \Exception( 'regions must be a list.' );
        if ( count( $regions ) > 500 ) throw new \Exception( 'A zone can have at most 500 regions per call.' );
        $countries  = WC()->countries->get_countries();
        $continents = WC()->countries->get_continents();
        $locations  = [];
        foreach ( $regions as $region ) {
            if ( ! is_array( $region ) ) throw new \Exception( 'Each region must be an object with type and code.' );
            $type = $region['type'] ?? '';
            $code = trim( sanitize_text_field( (string) ( $region['code'] ?? '' ) ) );
            if ( 'postcode' !== $type ) $code = strtoupper( $code );
            if ( 'country' === $type ) {
                if ( ! isset( $countries[ $code ] ) ) throw new \Exception( esc_html( "Unknown country code {$code}." ) );
            } elseif ( 'state' === $type ) {
                $parts  = explode( ':', $code, 2 );
                $states = WC()->countries->get_states( $parts[0] );
                if ( 2 !== count( $parts ) || ! is_array( $states ) || ! isset( $states[ $parts[1] ] ) ) throw new \Exception( esc_html( "Unknown state code {$code}. Use the form US:CA." ) );
            } elseif ( 'continent' === $type ) {
                if ( ! isset( $continents[ $code ] ) ) throw new \Exception( esc_html( "Unknown continent code {$code}." ) );
            } elseif ( 'postcode' === $type ) {
                if ( '' === $code ) throw new \Exception( 'Postcodes cannot be empty.' );
            } else {
                throw new \Exception( 'Region type must be country, state, continent, or postcode.' );
            }
            $locations[] = [ 'code' => $code, 'type' => $type ];
        }
        $zone->set_locations( $locations );
    }

    private function find_zone_shipping_method( \WC_Shipping_Zone $zone, $instance_id ) {
        foreach ( $zone->get_shipping_methods( false, 'admin' ) as $method ) {
            if ( (int) $method->instance_id === (int) $instance_id ) return $method;
        }
        throw new \Exception( 'Shipping method not found in this zone. Use an instance_id from wc_get_shipping_zones.' );
    }

    /**
     * Saves shipping method settings through the method's own WooCommerce field
     * validation (the same path as its settings screen) and toggles it the way
     * WooCommerce's REST API does.
     */
    private function apply_shipping_method_changes( \WC_Shipping_Zone $zone, $instance_id, $settings, $enabled ) {
        $method = $this->find_zone_shipping_method( $zone, $instance_id );
        if ( null !== $settings ) {
            if ( ! is_array( $settings ) ) throw new \Exception( 'settings must be an object.' );
            $method->init_instance_settings();
            $fields    = $method->get_instance_form_fields();
            $post_data = [];
            foreach ( $settings as $key => $value ) {
                if ( ! is_string( $key ) || ! isset( $fields[ $key ] ) ) throw new \Exception( esc_html( 'Unknown setting "' . $key . '". Available: ' . implode( ', ', array_keys( $fields ) ) . '.' ) );
                if ( ! is_scalar( $value ) ) throw new \Exception( 'Setting values must be strings, numbers, or booleans.' );
                $options = $fields[ $key ]['options'] ?? [];
                if ( 'select' === ( $fields[ $key ]['type'] ?? '' ) && $options && ! array_key_exists( (string) $value, $options ) ) throw new \Exception( esc_html( 'Invalid value for "' . $key . '". Allowed: ' . implode( ', ', array_keys( $options ) ) . '.' ) );
                $post_data[ $method->get_field_key( $key ) ] = is_bool( $value ) ? ( $value ? 'yes' : 'no' ) : (string) $value;
            }
            foreach ( $settings as $key => $value ) {
                if ( 'checkbox' === ( $fields[ $key ]['type'] ?? '' ) ) {
                    // WooCommerce's checkbox validator treats any submitted value as checked.
                    $method->instance_settings[ $key ] = filter_var( $value, FILTER_VALIDATE_BOOLEAN ) ? 'yes' : 'no';
                } else {
                    $method->instance_settings[ $key ] = $method->get_field_value( $key, $fields[ $key ], $post_data );
                }
            }
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's own filter, applied exactly as its settings screen does.
            update_option( $method->get_instance_option_key(), apply_filters( 'woocommerce_shipping_' . $method->id . '_instance_settings_values', $method->instance_settings, $method ), 'yes' );
        }
        if ( null !== $enabled ) {
            global $wpdb;
            // WooCommerce keeps the enabled flag only in this table and has no setter; this mirrors its REST API.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
            $toggled = $wpdb->update( $wpdb->prefix . 'woocommerce_shipping_zone_methods', [ 'is_enabled' => $enabled ? 1 : 0 ], [ 'instance_id' => (int) $instance_id ], [ '%d' ], [ '%d' ] );
            if ( $toggled ) {
                // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's own action, fired as its REST API does.
                do_action( 'woocommerce_shipping_zone_method_status_toggled', (int) $instance_id, $method->id, $zone->get_id(), $enabled );
            }
        }
        \WC_Cache_Helper::get_transient_version( 'shipping', true );
        $fresh = $this->find_zone_shipping_method( $this->get_shipping_zone( $zone->get_id() ), $instance_id );
        return [ 'instance_id' => (int) $instance_id, 'method_id' => $fresh->id, 'enabled' => $fresh->is_enabled(), 'settings' => $this->redact_sensitive_keys( $fresh->instance_settings ) ];
    }

    /** Builds the tax rate row from the arguments that were passed (all fields when creating). */
    private function prepare_wc_tax_rate( array $args, $creating ) {
        $row = [];
        if ( $creating || isset( $args['country'] ) ) {
            $country = strtoupper( sanitize_text_field( (string) ( $args['country'] ?? '' ) ) );
            if ( '' !== $country && ! array_key_exists( $country, WC()->countries->get_countries() ) ) throw new \Exception( 'Unknown country code.' );
            $row['tax_rate_country'] = $country;
        }
        if ( $creating || isset( $args['state'] ) ) $row['tax_rate_state'] = strtoupper( sanitize_text_field( (string) ( $args['state'] ?? '' ) ) );
        if ( $creating || isset( $args['rate'] ) ) {
            $rate = $args['rate'] ?? null;
            if ( ! is_numeric( $rate ) || $rate < 0 || $rate > 100 ) throw new \Exception( 'rate must be a number from 0 to 100.' );
            $row['tax_rate'] = wc_format_decimal( $rate, 4 );
        }
        if ( $creating || isset( $args['name'] ) ) {
            $name = sanitize_text_field( (string) ( $args['name'] ?? '' ) );
            if ( '' === $name ) throw new \Exception( 'name is required.' );
            $row['tax_rate_name'] = $name;
        }
        if ( $creating || isset( $args['priority'] ) ) $row['tax_rate_priority'] = max( 1, intval( $args['priority'] ?? 1 ) );
        if ( $creating || isset( $args['compound'] ) ) $row['tax_rate_compound'] = ! empty( $args['compound'] ) ? 1 : 0;
        if ( $creating || isset( $args['shipping'] ) ) $row['tax_rate_shipping'] = ( ! isset( $args['shipping'] ) || ! empty( $args['shipping'] ) ) ? 1 : 0;
        if ( $creating || isset( $args['tax_class'] ) ) {
            $class = sanitize_title( (string) ( $args['tax_class'] ?? '' ) );
            if ( 'standard' === $class ) $class = '';
            if ( '' !== $class && ! in_array( $class, \WC_Tax::get_tax_class_slugs(), true ) ) throw new \Exception( esc_html( 'Unknown tax class. Available: standard, ' . implode( ', ', \WC_Tax::get_tax_class_slugs() ) . '.' ) );
            $row['tax_rate_class'] = $class;
        }
        return $row;
    }

    private function set_wc_tax_rate_locations( $rate_id, array $args ) {
        foreach ( [ 'postcodes', 'cities' ] as $key ) {
            if ( ! isset( $args[ $key ] ) ) continue;
            if ( ! is_array( $args[ $key ] ) ) throw new \Exception( esc_html( "{$key} must be a list." ) );
            $values = array_filter( array_map( function ( $v ) {
                return is_scalar( $v ) ? trim( sanitize_text_field( (string) $v ) ) : '';
            }, $args[ $key ] ), 'strlen' );
            if ( 'postcodes' === $key ) {
                \WC_Tax::_update_tax_rate_postcodes( (int) $rate_id, implode( ';', $values ) );
            } else {
                \WC_Tax::_update_tax_rate_cities( (int) $rate_id, implode( ';', $values ) );
            }
        }
    }

    private function is_blocked_post_type( string $type ): bool {
        // These post types store site-wide CSS/HTML and must not be writable via MCP.
        return in_array( $type, [ 'custom_css', 'wp_global_styles', 'wp_template', 'wp_template_part' ], true );
    }

    private function is_denylisted_option( $name ) {
        $name_lc = strtolower( $name );
        $exact   = [ 'siteurl', 'home', 'db_version', 'wp_user_roles', 'cron', 'rewrite_rules', 'wplang', 'template', 'stylesheet', 'active_plugins', 'bcs_mcp_settings' ];
        if ( in_array( $name_lc, $exact, true ) ) return true;
        if ( strpos( $name_lc, 'bcs_mcp_' ) === 0 ) return true;
        $patterns = [ 'secret', 'salt', 'auth_key', 'license_key', 'api_key', 'auth_token', 'private_key' ];
        foreach ( $patterns as $p ) { if ( strpos( $name_lc, $p ) !== false ) return true; }
        return false;
    }

    private function json_response( $data, $status ) {
        $response = new \WP_REST_Response( $data, $status );
        $response->header( 'Cache-Control', 'no-store, no-cache, must-revalidate' );
        $response->header( 'Content-Type', 'application/json' );
        return $response;
    }

    /* ── Public tool runner (for admin tool tester) ────────────────────── */

    public function run_tool( $name, $args ) {
        return $this->execute_tool( $name, $args );
    }

    /* ── IP Allowlist ──────────────────────────────────────────────────── */

    private function check_ip_allowlist() {
        $settings  = get_option( 'bcs_mcp_settings', [] );
        $allowlist = trim( $settings['ip_allowlist'] ?? '' );
        if ( empty( $allowlist ) ) { return true; }
        $client_ip = $this->get_client_ip();
        $ips       = array_filter( array_map( 'trim', explode( ',', $allowlist ) ) );
        foreach ( $ips as $entry ) {
            if ( $entry === $client_ip ) { return true; }
            if ( strpos( $entry, '/' ) !== false && $this->ip_in_cidr( $client_ip, $entry ) ) { return true; }
        }
        return false;
    }

    private function ip_in_cidr( $ip, $cidr ) {
        list( $subnet, $mask ) = explode( '/', $cidr, 2 );
        $mask = intval( $mask );
        if ( $mask < 0 || $mask > 32 ) { return false; }
        if ( 0 === $mask ) { return (bool) filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ); }
        if ( ! filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) || ! filter_var( $subnet, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) { return false; }
        return ( ip2long( $ip ) >> ( 32 - $mask ) ) === ( ip2long( $subnet ) >> ( 32 - $mask ) );
    }

    /* ── MCP Resources ─────────────────────────────────────────────────── */

    private function get_resources() {
        if ( ! is_user_logged_in() && ! did_action( 'rest_api_init' ) ) { return []; }
        if ( ! current_user_can( 'read' ) ) { return []; }
        $posts = get_posts( [
            'numberposts' => 20,
            'post_status' => 'publish',
            'post_type'   => [ 'post', 'page' ],
            'orderby'     => 'date',
            'order'       => 'DESC',
        ] );
        return array_map( function( $p ) {
            return [
                'uri'         => 'wordpress://posts/' . $p->ID,
                'name'        => $p->post_title,
                // Password-protected posts get no preview of their content.
                'description' => $this->can_read_post_content( $p ) ? wp_trim_words( $p->post_excerpt ?: wp_strip_all_tags( $p->post_content ), 20 ) : '',
                'mimeType'    => 'text/plain',
            ];
        }, $posts );
    }

    private function handle_resource_read( $params ) {
        $uri = $params['uri'] ?? '';
        if ( preg_match( '/^wordpress:\/\/posts\/(\d+)$/', $uri, $m ) ) {
            $post = get_post( intval( $m[1] ) );
            if ( ! $post ) { throw new \Exception( 'Resource not found.' ); }
            if ( ! $this->can_read_post_content( $post ) ) { throw new \Exception( 'Permission denied.' ); }
            return [
                'contents' => [ [
                    'uri'      => $uri,
                    'mimeType' => 'text/plain',
                    'text'     => $post->post_title . "\n\n" . wp_strip_all_tags( $post->post_content ),
                ] ],
            ];
        }
        throw new \Exception( 'Unknown resource URI: ' . esc_html( $uri ) );
    }

    /* ── MCP Prompts ───────────────────────────────────────────────────── */

    private function get_prompts() {
        return [
            [ 'name' => 'write_post',         'description' => 'Write a new WordPress post on a given topic.',            'arguments' => [ [ 'name' => 'topic',   'description' => 'The topic to write about.',    'required' => true  ] ] ],
            [ 'name' => 'seo_audit',           'description' => 'Audit a post for SEO improvements.',                      'arguments' => [ [ 'name' => 'post_id', 'description' => 'The post ID to audit.',         'required' => true  ] ] ],
            [ 'name' => 'moderate_comments',   'description' => 'Review and moderate all pending comments.',               'arguments' => [] ],
            [ 'name' => 'summarise_site',      'description' => 'Produce a full summary of the WordPress site\'s state.',  'arguments' => [] ],
        ];
    }

    private function handle_prompt_get( $params ) {
        $name = $params['name'] ?? '';
        $args = $params['arguments'] ?? [];
        switch ( $name ) {
            case 'write_post':
                $topic = sanitize_text_field( $args['topic'] ?? 'a topic of your choice' );
                return [ 'description' => 'Write a WordPress post', 'messages' => [ [ 'role' => 'user', 'content' => [ 'type' => 'text', 'text' => "Write a comprehensive, SEO-friendly WordPress blog post about: {$topic}. Include a compelling title, introduction, main body with subheadings, and conclusion. Format the content with proper HTML for WordPress." ] ] ] ];
            case 'seo_audit':
                $pid = intval( $args['post_id'] ?? 0 );
                return [ 'description' => 'SEO audit', 'messages' => [ [ 'role' => 'user', 'content' => [ 'type' => 'text', 'text' => "Use wp_get_seo_meta and wp_get_post to audit post ID {$pid} for SEO quality. Check: title length (50–60 chars), meta description (120–160 chars), focus keyword density, content length (>300 words), heading structure. Provide specific, actionable improvement suggestions." ] ] ] ];
            case 'moderate_comments':
                return [ 'description' => 'Moderate pending comments', 'messages' => [ [ 'role' => 'user', 'content' => [ 'type' => 'text', 'text' => "Use wp_get_pending_comments to list all pending comments. For each, decide whether to approve (wp_approve_comment), trash (wp_trash_comment), or mark as spam (wp_spam_comment). Flag comments with suspicious links, generic text, or irrelevant content as spam. Approve genuine, on-topic comments." ] ] ] ];
            case 'summarise_site':
                return [ 'description' => 'Site state summary', 'messages' => [ [ 'role' => 'user', 'content' => [ 'type' => 'text', 'text' => "Use wp_get_site_info, wp_count_posts, wp_get_plugins, wp_get_active_theme, and wp_get_site_health to produce a comprehensive summary of this WordPress site. Include: site name, URL, WP version, PHP version, active theme, plugin count, total post counts by type, and any health warnings." ] ] ] ];
            default:
                throw new \Exception( 'Prompt not found: ' . esc_html( $name ) );
        }
    }

    /**
     * Recursively ensure JSON Schema objects encode as {} not [] when empty.
     * PHP converts empty arrays to JSON arrays; MCP clients require objects.
     */
    private function normalize_json_schema( $schema ) {
        if ( ! is_array( $schema ) ) {
            return $schema;
        }
        if ( array_key_exists( 'properties', $schema ) ) {
            if ( [] === $schema['properties'] ) {
                $schema['properties'] = new \stdClass();
            } elseif ( is_array( $schema['properties'] ) ) {
                foreach ( $schema['properties'] as &$prop ) {
                    $prop = ( [] === $prop ) ? new \stdClass() : $this->normalize_json_schema( $prop );
                }
                unset( $prop );
            }
        }
        return $schema;
    }
}
