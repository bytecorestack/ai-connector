<?php
namespace BCS_MCP\OAuth;

if ( ! defined( 'ABSPATH' ) ) { exit; }

class Token_Store {

    const ACCESS_TOKEN_TTL  = 3600;
    const REFRESH_TOKEN_TTL = 2592000;
    const AUTH_CODE_TTL     = 600;
    /**
     * After a refresh token is rotated, it stays usable for this many seconds.
     * AI clients often refresh from several workers at once or retry after a
     * network error; without a short reuse window the losing request presents
     * an already-rotated token, is rejected, and the client reports the
     * connection as expired. Revocation (disconnect / reset) still applies at once.
     */
    const REFRESH_REUSE_GRACE = 120;

    public static function table() {
        global $wpdb;
        return $wpdb->prefix . 'bcs_mcp_oauth';
    }

    public static function create_tables() {
        global $wpdb;
        $table           = self::table();
        $charset_collate = $wpdb->get_charset_collate();
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        dbDelta( "CREATE TABLE IF NOT EXISTS $table (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            record_type varchar(20) NOT NULL,
            client_id varchar(255) NOT NULL DEFAULT '',
            client_secret_hash varchar(64) DEFAULT NULL,
            client_name varchar(255) DEFAULT '',
            redirect_uris text DEFAULT NULL,
            grant_types varchar(255) DEFAULT 'authorization_code',
            token_endpoint_auth_method varchar(50) DEFAULT 'none',
            token_hash varchar(64) DEFAULT NULL,
            token_type varchar(20) DEFAULT NULL,
            user_id bigint(20) DEFAULT 0,
            scope varchar(255) DEFAULT '',
            revoked tinyint(1) DEFAULT 0,
            expires_at datetime DEFAULT NULL,
            code_hash varchar(64) DEFAULT NULL,
            redirect_uri text DEFAULT NULL,
            code_challenge varchar(255) DEFAULT NULL,
            code_challenge_method varchar(10) DEFAULT 'S256',
            used tinyint(1) DEFAULT 0,
            created_at datetime DEFAULT CURRENT_TIMESTAMP NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY token_hash (token_hash),
            UNIQUE KEY code_hash (code_hash),
            KEY record_type (record_type),
            KEY client_id (client_id),
            KEY user_id (user_id),
            KEY expires_at (expires_at)
        ) $charset_collate;" );
    }

    public static function drop_tables() {
        global $wpdb;
        $t = esc_sql( self::table() );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $wpdb->query( "DROP TABLE IF EXISTS `{$t}`" );
    }

    /* ── Auth Codes ────────────────────────────────────────────────────── */

    public static function store_auth_code( $code, array $data ) {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->insert(
            self::table(),
            [
                'record_type'           => 'auth_code',
                'client_id'             => isset( $data['client_id'] ) ? (string) $data['client_id'] : '',
                'user_id'               => isset( $data['user_id'] ) ? (int) $data['user_id'] : 0,
                'code_hash'             => hash( 'sha256', $code ),
                'redirect_uri'          => isset( $data['redirect_uri'] ) ? (string) $data['redirect_uri'] : '',
                'code_challenge'        => isset( $data['code_challenge'] ) ? (string) $data['code_challenge'] : '',
                'code_challenge_method' => isset( $data['code_challenge_method'] ) ? (string) $data['code_challenge_method'] : 'S256',
                'scope'                 => isset( $data['scope'] ) ? (string) $data['scope'] : '',
                'expires_at'            => gmdate( 'Y-m-d H:i:s', time() + self::AUTH_CODE_TTL ),
            ],
            [ '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s' ]
        );
    }

    public static function consume_auth_code( $code ) {
        global $wpdb;
        $table = self::table();
        $hash  = hash( 'sha256', $code );
        $now   = gmdate( 'Y-m-d H:i:s' );

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        $claimed = $wpdb->query(
            $wpdb->prepare(
                "UPDATE %i SET used = 1 WHERE record_type = 'auth_code' AND code_hash = %s AND used = 0 AND expires_at > %s",
                $table, $hash, $now
            )
        );
        if ( ! $claimed ) { return false; }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        $row = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT user_id, client_id, redirect_uri, code_challenge, code_challenge_method, scope FROM %i WHERE record_type = 'auth_code' AND code_hash = %s LIMIT 1",
                $table, $hash
            ),
            ARRAY_A
        );
        return $row ?: false;
    }

    /* ── Tokens ────────────────────────────────────────────────────────── */

    public static function create_token_pair( $client_id, $user_id, $scope = '' ) {
        $access_token  = bin2hex( random_bytes( 32 ) );
        $refresh_token = bin2hex( random_bytes( 32 ) );
        self::store_token( $access_token,  'access',  $client_id, $user_id, $scope, self::ACCESS_TOKEN_TTL );
        self::store_token( $refresh_token, 'refresh', $client_id, $user_id, $scope, self::REFRESH_TOKEN_TTL );
        return [
            'access_token'  => $access_token,
            'token_type'    => 'Bearer',
            'expires_in'    => self::ACCESS_TOKEN_TTL,
            'refresh_token' => $refresh_token,
            'scope'         => $scope,
        ];
    }

    private static function store_token( $raw_token, $type, $client_id, $user_id, $scope, $ttl ) {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->insert(
            self::table(),
            [
                'record_type' => 'token',
                'token_hash'  => hash( 'sha256', $raw_token ),
                'token_type'  => $type,
                'client_id'   => $client_id,
                'user_id'     => $user_id,
                'scope'       => $scope,
                'expires_at'  => gmdate( 'Y-m-d H:i:s', time() + $ttl ),
            ],
            [ '%s', '%s', '%s', '%s', '%d', '%s', '%s' ]
        );
    }

    public static function validate_token( $raw_token ) {
        global $wpdb;
        $table = self::table();
        $hash  = hash( 'sha256', $raw_token );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        $row = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT * FROM %i WHERE record_type = 'token' AND token_hash = %s AND token_type = 'access' AND revoked = 0 AND expires_at > %s LIMIT 1",
                $table, $hash, gmdate( 'Y-m-d H:i:s' )
            ),
            ARRAY_A
        );
        return $row ?: false;
    }

    /**
     * Diagnoses *why* a bearer token failed validate_token(), for the
     * Activity Log — "invalid or expired" collapses several very different
     * causes (token never existed, was revoked, or genuinely expired) into
     * one generic reason, which makes a real problem look identical to a
     * client just sending garbage. Not used for the auth decision itself
     * (validate_token() alone remains the source of truth there) — only to
     * make the rejection log entry actionable.
     */
    public static function diagnose_invalid_token( $raw_token ) {
        global $wpdb;
        $table = self::table();
        $hash  = hash( 'sha256', $raw_token );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        $row = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT revoked, expires_at FROM %i WHERE record_type = 'token' AND token_hash = %s AND token_type = 'access' LIMIT 1",
                $table, $hash
            ),
            ARRAY_A
        );
        if ( ! $row ) { return 'no matching access token found — never issued, or issued by a different site/environment'; }
        if ( ! empty( $row['revoked'] ) ) { return 'token was explicitly revoked (e.g. via Reset OAuth State or Disconnect)'; }
        if ( strtotime( $row['expires_at'] ) <= time() ) { return 'token expired at ' . $row['expires_at'] . ' UTC'; }
        return 'unknown';
    }

    public static function consume_refresh_token( $raw_refresh_token ) {
        global $wpdb;
        $table = self::table();
        $hash  = hash( 'sha256', $raw_refresh_token );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        $row = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT * FROM %i WHERE record_type = 'token' AND token_hash = %s AND token_type = 'refresh' AND revoked = 0 AND expires_at > %s LIMIT 1",
                $table, $hash, gmdate( 'Y-m-d H:i:s' )
            ),
            ARRAY_A
        );
        if ( ! $row ) { return false; }
        if ( 0 === (int) $row['used'] ) {
            // First use: rotate. Keep the old token valid only for the short reuse window.
            $grace_end = gmdate( 'Y-m-d H:i:s', time() + self::REFRESH_REUSE_GRACE );
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
            $wpdb->query( $wpdb->prepare( 'UPDATE %i SET used = 1, expires_at = LEAST(expires_at, %s) WHERE id = %d AND used = 0', $table, $grace_end, (int) $row['id'] ) );
        }
        return $row;
    }

    /** Why a refresh token was refused, for the Activity log (not used for the decision itself). */
    public static function diagnose_refresh_token( $raw_refresh_token ) {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        $row = $wpdb->get_row( $wpdb->prepare( "SELECT revoked, used, expires_at FROM %i WHERE record_type = 'token' AND token_hash = %s AND token_type = 'refresh' LIMIT 1", self::table(), hash( 'sha256', $raw_refresh_token ) ), ARRAY_A );
        if ( ! $row ) { return 'refresh token not found — never issued by this site, or removed by Reset OAuth State, a backup restore, or the daily cleanup of expired tokens'; }
        if ( ! empty( $row['revoked'] ) ) { return 'refresh token was revoked (client disconnected or OAuth state reset)'; }
        if ( ! empty( $row['used'] ) ) { return 'refresh token was already rotated and reused after the ' . self::REFRESH_REUSE_GRACE . '-second reuse window (the client kept an old token)'; }
        return 'refresh token expired at ' . $row['expires_at'] . ' UTC (no successful refresh for 30 days)';
    }

    /* ── Clients ───────────────────────────────────────────────────────── */

    public static function register_client( array $data ) {
        global $wpdb;
        $client_id          = 'bcsmcp_' . bin2hex( random_bytes( 16 ) );
        $client_secret      = null;
        $client_secret_hash = null;
        $auth_method        = isset( $data['token_endpoint_auth_method'] ) ? sanitize_text_field( $data['token_endpoint_auth_method'] ) : 'none';

        if ( 'client_secret_post' === $auth_method ) {
            $client_secret      = bin2hex( random_bytes( 32 ) );
            $client_secret_hash = hash( 'sha256', $client_secret );
        }

        if ( ! in_array( $auth_method, [ 'none', 'client_secret_post' ], true ) ) { $auth_method = 'none'; }
        // Bounded so a registration cannot store arbitrarily large data.
        $redirect_uris = isset( $data['redirect_uris'] ) && is_array( $data['redirect_uris'] )
            ? array_slice( array_values( array_filter( array_map( 'sanitize_url', array_filter( $data['redirect_uris'], 'is_string' ) ), fn( $u ) => strlen( $u ) <= 2000 ) ), 0, 10 ) : [];
        $client_name   = isset( $data['client_name'] ) && is_string( $data['client_name'] ) ? mb_substr( sanitize_text_field( $data['client_name'] ), 0, 100 ) : 'MCP Client';
        if ( '' === $client_name ) { $client_name = 'MCP Client'; }
        $grant_types   = isset( $data['grant_types'] ) && is_array( $data['grant_types'] )
            ? sanitize_text_field( implode( ' ', $data['grant_types'] ) ) : 'authorization_code';

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        $inserted = $wpdb->insert(
            self::table(),
            [
                'record_type'                => 'client',
                'client_id'                  => $client_id,
                'client_secret_hash'         => $client_secret_hash,
                'client_name'                => $client_name,
                'redirect_uris'              => wp_json_encode( $redirect_uris ),
                'grant_types'                => $grant_types,
                'token_endpoint_auth_method' => $auth_method,
            ],
            [ '%s', '%s', '%s', '%s', '%s', '%s', '%s' ]
        );

        if ( false === $inserted ) {
            return new \WP_Error( 'bcs_mcp_register_failed', 'Failed to persist client registration.' );
        }

        $result = [
            'client_id'                  => $client_id,
            'client_name'                => $client_name,
            'redirect_uris'              => $redirect_uris,
            'grant_types'                => explode( ' ', $grant_types ),
            'token_endpoint_auth_method' => $auth_method,
            'response_types'             => [ 'code' ],
            'client_id_issued_at'        => time(),
        ];
        if ( $client_secret ) { $result['client_secret'] = $client_secret; }
        return $result;
    }

    public static function get_client( $client_id ) {
        global $wpdb;
        $table = self::table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        $row = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT * FROM %i WHERE record_type = 'client' AND client_id = %s LIMIT 1",
                $table, $client_id
            ),
            ARRAY_A
        );
        if ( $row ) {
            $row['redirect_uris'] = json_decode( $row['redirect_uris'], true ) ?: [];
            return $row;
        }
        // Legacy static client: it accepts any HTTPS redirect URI, so it is only honoured as a confidential client with a secret.
        $settings = get_option( 'bcs_mcp_settings', [] );
        if ( ! empty( $settings['oauth_client_id'] ) && ! empty( $settings['oauth_client_secret'] ) && is_string( $client_id ) && hash_equals( (string) $settings['oauth_client_id'], $client_id ) ) {
            return [
                'client_id'                  => $settings['oauth_client_id'],
                'client_secret_hash'         => ! empty( $settings['oauth_client_secret'] ) ? hash( 'sha256', $settings['oauth_client_secret'] ) : null,
                'client_name'                => get_bloginfo( 'name' ) . ' (static)',
                'redirect_uris'              => [],
                'grant_types'                => 'authorization_code',
                'token_endpoint_auth_method' => ! empty( $settings['oauth_client_secret'] ) ? 'client_secret_post' : 'none',
                'is_static'                  => true,
            ];
        }
        return false;
    }

    public static function validate_redirect_uri( $redirect_uri, $client ) {
        $parsed = wp_parse_url( $redirect_uri );
        if ( ! $parsed || empty( $parsed['scheme'] ) || empty( $parsed['host'] ) ) { return false; }
        $is_localhost = in_array( $parsed['host'], [ 'localhost', '127.0.0.1', '::1' ], true );
        if ( ! $is_localhost && 'https' !== $parsed['scheme'] ) { return false; }
        if ( ! empty( $client['is_static'] ) ) { return true; }
        $registered = $client['redirect_uris'] ?? [];
        // Fail closed: a dynamically registered client with no redirect_uris on
        // file must never be treated as "anything goes" — that would let an
        // attacker register a client with an empty list and then supply an
        // arbitrary attacker-controlled redirect_uri at /authorize time.
        if ( empty( $registered ) ) { return false; }
        return in_array( $redirect_uri, $registered, true );
    }

    /* ── Migration ────────────────────────────────────────────────────── */

    /**
     * Runs once (gated by BCS_MCP_DB_VERSION bump) to consolidate the three
     * pre-2.0.0 OAuth tables into the single bcs_mcp_oauth table, and to
     * drop stale tables left over from the early "bcp" plugin-prefix era.
     */
    public static function maybe_migrate() {
        global $wpdb;
        $new = self::table();

        // Migrate bcs-prefix tables (pre-2.0.0 installs).
        self::migrate_old_table(
            $wpdb->prefix . 'bcs_mcp_oauth_clients',
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            "INSERT IGNORE INTO `{$new}`
                (record_type,client_id,client_secret_hash,client_name,redirect_uris,grant_types,token_endpoint_auth_method,created_at)
             SELECT 'client',client_id,client_secret_hash,client_name,redirect_uris,grant_types,token_endpoint_auth_method,created_at
             FROM `{$wpdb->prefix}bcs_mcp_oauth_clients`"
        );

        self::migrate_old_table(
            $wpdb->prefix . 'bcs_mcp_oauth_tokens',
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            "INSERT IGNORE INTO `{$new}`
                (record_type,token_hash,token_type,client_id,user_id,scope,revoked,expires_at,created_at)
             SELECT 'token',token_hash,token_type,client_id,user_id,scope,revoked,expires_at,created_at
             FROM `{$wpdb->prefix}bcs_mcp_oauth_tokens`"
        );

        self::migrate_old_table(
            $wpdb->prefix . 'bcs_mcp_oauth_auth_codes',
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            "INSERT IGNORE INTO `{$new}`
                (record_type,code_hash,user_id,client_id,redirect_uri,code_challenge,code_challenge_method,scope,used,expires_at,created_at)
             SELECT 'auth_code',code_hash,user_id,client_id,redirect_uri,code_challenge,code_challenge_method,scope,used,expires_at,created_at
             FROM `{$wpdb->prefix}bcs_mcp_oauth_auth_codes`"
        );

        // Drop stale tables from the early "bcp" plugin-prefix era.
        $legacy = [
            $wpdb->prefix . 'bcp_mcp_logs',
            $wpdb->prefix . 'bcp_mcp_oauth_tokens',
            $wpdb->prefix . 'bcp_mcp_oauth_clients',
            $wpdb->prefix . 'bcp_mcp_oauth_auth_codes',
        ];
        foreach ( $legacy as $t ) {
            $safe = esc_sql( $t );
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            $wpdb->query( "DROP TABLE IF EXISTS `{$safe}`" );
        }
    }

    /**
     * Checks whether $old_table exists, runs $insert_sql to copy its rows
     * into the merged table, and drops it only if the copy succeeded.
     * Leaves the table intact on failure so no data is lost.
     */
    private static function migrate_old_table( $old_table, $insert_sql ) {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        $exists = $wpdb->get_var(
            $wpdb->prepare(
                'SHOW TABLES LIKE %s',
                $wpdb->esc_like( $old_table )
            )
        );
        if ( $exists !== $old_table ) {
            return;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter
        $result = $wpdb->query( $insert_sql );
        if ( false !== $result ) {
            $safe = esc_sql( $old_table );
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            $wpdb->query( "DROP TABLE IF EXISTS `{$safe}`" );
        }
    }

    /* ── Active Client Sessions ───────────────────────────────────────────── */

    /**
     * Lists distinct clients that currently hold a valid (non-revoked,
     * non-expired) refresh token — i.e. clients that are actually able to
     * mint new access tokens right now, not just ones that connected once.
     */
    public static function get_active_clients() {
        global $wpdb;
        $table = self::table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT client_id, MIN(created_at) AS connected_at, MAX(expires_at) AS expires_at
                 FROM %i
                 WHERE record_type = 'token' AND token_type = 'refresh' AND revoked = 0 AND expires_at > %s
                 GROUP BY client_id
                 ORDER BY connected_at DESC",
                $table, gmdate( 'Y-m-d H:i:s' )
            ),
            ARRAY_A
        );
        if ( ! $rows ) { return []; }
        foreach ( $rows as &$row ) {
            $client = self::get_client( $row['client_id'] );
            $row['client_name'] = $client['client_name'] ?? __( 'Unknown client', 'bcs-mcp-manager' );
        }
        return $rows;
    }

    /**
     * Revokes every non-revoked access/refresh token for a given client,
     * so it can no longer authenticate or refresh — used to manually mark
     * a client "disconnected" on our side when the AI client itself never
     * calls back to tell us it was removed.
     */
    public static function revoke_client( $client_id ) {
        global $wpdb;
        $table = self::table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        return (int) $wpdb->query(
            $wpdb->prepare(
                "UPDATE %i SET revoked = 1 WHERE record_type = 'token' AND client_id = %s AND revoked = 0",
                $table, $client_id
            )
        );
    }

    /* ── Maintenance ───────────────────────────────────────────────────── */

    public static function reset_all_oauth_state() {
        global $wpdb;
        $table = self::table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        $tokens = (int) $wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE record_type = 'token'", $table ) );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        $clients = (int) $wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE record_type = 'client'", $table ) );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        $auth_codes = (int) $wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE record_type = 'auth_code'", $table ) );

        $settings = get_option( 'bcs_mcp_settings', [] );
        if ( is_array( $settings ) && ( ! empty( $settings['oauth_client_id'] ) || ! empty( $settings['oauth_client_secret'] ) ) ) {
            $settings['oauth_client_id']     = '';
            $settings['oauth_client_secret'] = '';
            update_option( 'bcs_mcp_settings', $settings );
        }
        return [ 'clients' => $clients, 'tokens' => $tokens, 'auth_codes' => $auth_codes ];
    }

    public static function cleanup_expired() {
        global $wpdb;
        $table = self::table();
        $now   = gmdate( 'Y-m-d H:i:s' );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->query( $wpdb->prepare(
            "DELETE FROM %i WHERE record_type = 'token' AND (revoked = 1 OR expires_at < %s)",
            $table, $now
        ) );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->query( $wpdb->prepare(
            "DELETE FROM %i WHERE record_type = 'auth_code' AND (used = 1 OR expires_at < %s)",
            $table, $now
        ) );
        // Registration is open by design (OAuth Dynamic Client Registration), so remove clients that never
        // completed a connection within 7 days. Clients holding tokens are kept.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->query( $wpdb->prepare(
            "DELETE c FROM %i c LEFT JOIN %i t ON t.record_type IN ('token','auth_code') AND t.client_id = c.client_id WHERE c.record_type = 'client' AND c.created_at < %s AND t.id IS NULL",
            $table, $table, gmdate( 'Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS )
        ) );
    }
}
