<?php
namespace BCS_MCP\MCP;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/** Durable, single-use undo records for WordPress trash operations. */
class Undo_Store {
    const TTL = 7 * DAY_IN_SECONDS; // Undo window. Expired records are deleted permanently by the daily cleanup.

    public static function post_fields( $post ) {
        return [
            'post_title'    => $post->post_title,
            'post_content'  => $post->post_content,
            'post_excerpt'  => $post->post_excerpt,
            'post_status'   => $post->post_status,
            'post_date'     => $post->post_date,
            'post_password' => $post->post_password,
            'post_parent'   => (int) $post->post_parent,
            'menu_order'    => (int) $post->menu_order,
        ];
    }

    public static function post_fingerprint( $post ) {
        return hash( 'sha256', wp_json_encode( self::post_fields( $post ) ) );
    }

    public static function create_table() {
        global $wpdb;
        $table = $wpdb->prefix . 'bcs_mcp_undo';
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta( "CREATE TABLE $table (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            token_hash char(64) NOT NULL,
            user_id bigint(20) unsigned NOT NULL,
            client_id varchar(255) NOT NULL,
            log_id bigint(20) unsigned NOT NULL DEFAULT 0,
            action varchar(100) NOT NULL,
            payload longtext NOT NULL,
            created_at datetime NOT NULL,
            expires_at datetime NOT NULL,
            used_at datetime DEFAULT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY token_hash (token_hash),
            KEY expires_at (expires_at),
            KEY log_id (log_id)
        ) {$wpdb->get_charset_collate()};" );
    }

    public static function cleanup_expired() {
        global $wpdb;
        $table = $wpdb->prefix . 'bcs_mcp_undo';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE expires_at < %s', $table, gmdate( 'Y-m-d H:i:s' ) ) );
    }

    public static function issue( $action, $items, $client_id, $log_id = 0 ) {
        global $wpdb;
        if ( empty( $items ) || ! get_current_user_id() ) { return null; }
        $payload = wp_json_encode( array_values( $items ) );
        if ( false === $payload ) { return null; }
        $token = bin2hex( random_bytes( 32 ) );
        $now = time();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        $saved = $wpdb->insert( $wpdb->prefix . 'bcs_mcp_undo', [
            'token_hash' => hash( 'sha256', $token ),
            'user_id'    => get_current_user_id(),
            'client_id'  => (string) $client_id,
            'log_id'     => (int) $log_id,
            'action'     => sanitize_key( $action ),
            'payload'    => $payload,
            'created_at' => gmdate( 'Y-m-d H:i:s', $now ),
            'expires_at' => gmdate( 'Y-m-d H:i:s', $now + self::TTL ),
        ] );
        if ( ! $saved ) { return null; }
        return [ 'undo_token' => $token, 'undo_expires_at' => gmdate( 'c', $now + self::TTL ) ];
    }

    public static function restore( $token, $client_id ) {
        global $wpdb;
        if ( ! is_string( $token ) || ! preg_match( '/^[a-f0-9]{64}$/', $token ) ) {
            throw new \Exception( 'Invalid undo token.' );
        }
        $table = $wpdb->prefix . 'bcs_mcp_undo';
        $hash = hash( 'sha256', $token );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        $record = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE token_hash = %s', $table, $hash ), ARRAY_A );
        if ( ! $record || ! empty( $record['used_at'] ) || $record['expires_at'] <= gmdate( 'Y-m-d H:i:s' ) ) {
            throw new \Exception( 'Undo token is invalid, expired, or already used.' );
        }
        if ( (int) $record['user_id'] !== get_current_user_id() || ! hash_equals( (string) $record['client_id'], (string) $client_id ) ) {
            throw new \Exception( 'Undo token belongs to another connection.' );
        }
        return self::apply( $record );
    }

    /**
     * Undo from wp-admin (Activity page). Requires manage_options instead of the
     * token + same-client match; every per-item permission and conflict check in
     * apply() still runs as the current admin, and the record stays single-use,
     * so the AI client's token stops working once an admin has undone it.
     */
    public static function restore_by_log( $log_id ) {
        global $wpdb;
        if ( ! current_user_can( 'manage_options' ) ) { throw new \Exception( 'Permission denied.' ); }
        $table = $wpdb->prefix . 'bcs_mcp_undo';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        $record = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE log_id = %d AND log_id > 0 ORDER BY id DESC LIMIT 1', $table, (int) $log_id ), ARRAY_A );
        if ( ! $record || ! empty( $record['used_at'] ) || $record['expires_at'] <= gmdate( 'Y-m-d H:i:s' ) ) {
            throw new \Exception( 'This change can no longer be undone (already undone or older than 7 days).' );
        }
        return self::apply( $record );
    }

    /**
     * Undo state for a set of Activity entries: log_id => [ 'state' => available|used, 'expires_at' => UTC ].
     * Entries without a live record (never undoable, or expired and cleaned up) are omitted.
     */
    public static function states_for_logs( array $log_ids ) {
        global $wpdb;
        $ids = array_values( array_filter( array_map( 'intval', $log_ids ) ) );
        if ( ! $ids ) { return []; }
        $table        = $wpdb->prefix . 'bcs_mcp_undo';
        $placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared
        $rows = $wpdb->get_results( $wpdb->prepare( 'SELECT log_id, expires_at, used_at FROM %i WHERE log_id IN (' . $placeholders . ')', array_merge( [ $table ], $ids ) ), ARRAY_A );
        $now  = gmdate( 'Y-m-d H:i:s' );
        $out  = [];
        foreach ( (array) $rows as $row ) {
            if ( ! empty( $row['used_at'] ) ) {
                $out[ (int) $row['log_id'] ] = [ 'state' => 'used', 'expires_at' => $row['expires_at'], 'expires_local' => wp_date( 'Y-m-d H:i:s', strtotime( $row['expires_at'] . ' UTC' ) ) ];
            } elseif ( $row['expires_at'] > $now ) {
                $out[ (int) $row['log_id'] ] = [ 'state' => 'available', 'expires_at' => $row['expires_at'], 'expires_local' => wp_date( 'Y-m-d H:i:s', strtotime( $row['expires_at'] . ' UTC' ) ) ];
            }
        }
        return $out;
    }

    /** Shared restore: validates every item, claims the record, then restores. */
    private static function apply( array $record ) {
        global $wpdb;
        $table = $wpdb->prefix . 'bcs_mcp_undo';
        $items = json_decode( $record['payload'], true );
        if ( ! is_array( $items ) || ! $items ) { throw new \Exception( 'Undo record is invalid.' ); }
        foreach ( $items as $item ) {
            $id = (int) ( $item['id'] ?? 0 );
            if ( 'post' === ( $item['kind'] ?? '' ) ) {
                $post = get_post( $id );
                if ( ! $post || 'trash' !== $post->post_status || ! current_user_can( 'delete_post', $id ) || ! current_user_can( 'edit_post', $id ) ) {
                    throw new \Exception( 'A post is no longer in Trash or permission was lost; nothing was restored.' );
                }
                $previous_status = get_post_meta( $id, '_wp_trash_meta_status', true );
                if ( in_array( $previous_status, [ 'publish', 'future', 'private' ], true ) ) {
                    $type = get_post_type_object( $post->post_type );
                    if ( ! $type || ! current_user_can( $type->cap->publish_posts ) ) {
                        throw new \Exception( 'Permission to restore the previous published status was lost; nothing was restored.' );
                    }
                }
            } elseif ( 'post_update' === ( $item['kind'] ?? '' ) ) {
                $post = get_post( $id );
                if ( ! $post || ! current_user_can( 'edit_post', $id ) || ! hash_equals( (string) ( $item['after_hash'] ?? '' ), self::post_fingerprint( $post ) ) ) {
                    throw new \Exception( 'A post changed since this undo token was issued or permission was lost; nothing was restored.' );
                }
                if ( ! is_array( $item['before'] ?? null ) ) { throw new \Exception( 'Undo record is invalid.' ); }
                if ( in_array( $item['before']['post_status'] ?? '', [ 'publish', 'future', 'private' ], true ) ) {
                    $type = get_post_type_object( $post->post_type );
                    if ( ! $type || ! current_user_can( $type->cap->publish_posts ) ) {
                        throw new \Exception( 'Permission to restore the previous published status was lost; nothing was restored.' );
                    }
                }
            } elseif ( 'comment' === ( $item['kind'] ?? '' ) ) {
                $comment = get_comment( $id );
                if ( ! $comment || 'trash' !== $comment->comment_approved || ! current_user_can( 'edit_comment', $id ) ) {
                    throw new \Exception( 'A comment is no longer in Trash or permission was lost; nothing was restored.' );
                }
            } elseif ( 'changeset' === ( $item['kind'] ?? '' ) ) {
                // Recorded changes: conflict and permission checks for every change (throws on failure).
                Change_Recorder::validate( (array) ( $item['changes'] ?? [] ) );
            } else {
                throw new \Exception( 'Undo record contains an unsupported item.' );
            }
        }
        // Claim the token before changing anything to prevent concurrent reuse.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        $claimed = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET used_at = %s WHERE id = %d AND used_at IS NULL AND expires_at > %s', $table, gmdate( 'Y-m-d H:i:s' ), (int) $record['id'], gmdate( 'Y-m-d H:i:s' ) ) );
        if ( 1 !== $claimed ) { throw new \Exception( 'Undo token is already being used.' ); }

        $restored = [];
        $failed = [];
        foreach ( $items as $item ) {
            $id = (int) $item['id'];
            if ( 'changeset' === $item['kind'] ) {
                $r        = Change_Recorder::revert( (array) $item['changes'] );
                $restored = array_merge( $restored, $r['restored'] );
                $failed   = array_merge( $failed, $r['failed'] );
                continue;
            }
            if ( 'post' === $item['kind'] ) {
                $restore_status = static function ( $new_status, $post_id, $previous_status ) use ( $id ) {
                    return (int) $post_id === $id && $previous_status ? $previous_status : $new_status;
                };
                add_filter( 'wp_untrash_post_status', $restore_status, PHP_INT_MAX, 3 );
                try {
                    $result = wp_untrash_post( $id );
                } finally {
                    remove_filter( 'wp_untrash_post_status', $restore_status, PHP_INT_MAX );
                }
            } elseif ( 'post_update' === $item['kind'] ) {
                $result = wp_update_post( array_merge( [ 'ID' => $id ], $item['before'] ), true );
                $result = ! is_wp_error( $result ) && $result > 0;
            } else {
                $result = wp_untrash_comment( $id );
            }
            if ( $result ) { $restored[] = [ 'kind' => $item['kind'], 'id' => $id ]; }
            else { $failed[] = [ 'kind' => $item['kind'], 'id' => $id ]; }
        }
        if ( ! $restored ) {
            // No change occurred, so allow the caller to retry after a temporary hook failure.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
            $wpdb->update( $table, [ 'used_at' => null ], [ 'id' => (int) $record['id'] ] );
        }
        return [ 'restored' => $restored, 'failed' => $failed, 'undo_token_used' => (bool) $restored ];
    }
}
