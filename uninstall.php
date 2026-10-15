<?php
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) { exit; }
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound

global $wpdb;

// Drop tables (includes legacy pre-2.0.0 and old "bcp" prefix tables in case
// someone uninstalls before the auto-migration has had a chance to run).
$tables = [
    $wpdb->prefix . 'bcs_mcp_logs',
    $wpdb->prefix . 'bcs_mcp_undo',
    $wpdb->prefix . 'bcs_mcp_oauth',
    $wpdb->prefix . 'bcs_mcp_oauth_tokens',
    $wpdb->prefix . 'bcs_mcp_oauth_clients',
    $wpdb->prefix . 'bcs_mcp_oauth_auth_codes',
    $wpdb->prefix . 'bcp_mcp_logs',
    $wpdb->prefix . 'bcp_mcp_oauth_tokens',
    $wpdb->prefix . 'bcp_mcp_oauth_clients',
    $wpdb->prefix . 'bcp_mcp_oauth_auth_codes',
];
foreach ( $tables as $table ) {
    $t = esc_sql( $table );
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
    $wpdb->query( "DROP TABLE IF EXISTS `{$t}`" );
}

// Delete options.
delete_option( 'bcs_mcp_settings' );
delete_option( 'bcs_mcp_db_version' );
delete_option( 'bcs_mcp_rewrite_version' );
delete_option( 'bcs_mcp_platforms_defaulted_off' );
delete_option( 'bcs_mcp_last_test' );
delete_option( 'bcs_mcp_review_notice' );

// Delete per-user notice dismissals.
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
$wpdb->query(
    $wpdb->prepare( "DELETE FROM {$wpdb->usermeta} WHERE meta_key LIKE %s", $wpdb->esc_like( 'bcs_mcp_' ) . '%' )
);

// Delete transients.
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
$wpdb->query(
    "DELETE FROM {$wpdb->options} WHERE option_name LIKE '_transient_bcs_mcp_%' OR option_name LIKE '_transient_timeout_bcs_mcp_%'"
);
