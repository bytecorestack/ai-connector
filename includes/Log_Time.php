<?php
namespace BCS_MCP;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Activity log times are stored in the site's time zone (Settings > General),
 * written by PHP rather than by the database clock, so "today", date filters,
 * charts and the times shown all agree with the site, wherever MySQL runs.
 */
class Log_Time {

    /** Current site-local time for a new log row. */
    public static function now() {
        return current_time( 'mysql' );
    }

    /** Site-local 'Y-m-d H:i:s' to a real Unix timestamp. */
    public static function to_unix( $local ) {
        if ( empty( $local ) ) { return 0; }
        $unix = strtotime( get_gmt_from_date( $local ) . ' UTC' );
        return $unix ? $unix : 0;
    }

    /** "5 mins" style age of a log time. */
    public static function ago( $local ) {
        return human_time_diff( min( time(), self::to_unix( $local ) ), time() );
    }

    /** Format a log time in the site's time zone and locale. */
    public static function format( $local, $format ) {
        return wp_date( $format, self::to_unix( $local ) );
    }

    /** Adds the real Unix time to each log row, for the JavaScript "ago" labels. */
    public static function decorate( $rows ) {
        foreach ( (array) $rows as $i => $row ) {
            if ( is_array( $row ) && isset( $row['timestamp'] ) ) { $rows[ $i ]['unix'] = self::to_unix( $row['timestamp'] ); }
        }
        return $rows;
    }

    /**
     * One-time conversion of rows written by the database clock (before 1.2.5)
     * into site-local time. Uses the current offsets of both clocks.
     */
    public static function migrate_existing_rows( $table = null ) {
        global $wpdb;
        $table = $table ? $table : $wpdb->prefix . 'bcs_mcp_logs';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) { return; }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        $db_offset   = (int) $wpdb->get_var( 'SELECT TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(), NOW())' );
        $site_offset = (int) wp_timezone()->getOffset( new \DateTime( 'now', new \DateTimeZone( 'UTC' ) ) );
        $shift       = (int) ( round( ( $site_offset - $db_offset ) / 900 ) * 900 ); // Time zones are whole quarter hours.
        if ( 0 === $shift ) { return; }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->query( $wpdb->prepare( 'UPDATE %i SET timestamp = DATE_ADD(timestamp, INTERVAL %d SECOND)', $table, $shift ) );
    }
}
