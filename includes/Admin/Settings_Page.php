<?php
namespace BCS_MCP\Admin;

if ( ! defined( 'ABSPATH' ) ) { exit; }

class Settings_Page {

    public function __construct() {
        add_action( 'admin_menu',            [ $this, 'add_menus' ] );
        add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_assets' ] );
        add_action( 'admin_init',            [ $this, 'register_settings' ] );

        add_action( 'wp_ajax_bcs_mcp_save_settings',         [ $this, 'ajax_save_settings' ] );
        add_action( 'wp_ajax_bcs_mcp_reset_oauth',           [ $this, 'ajax_reset_oauth' ] );
        add_action( 'wp_ajax_bcs_mcp_export_logs',           [ $this, 'ajax_export_logs' ] );
        add_action( 'wp_ajax_bcs_mcp_export_filtered_logs',  [ $this, 'ajax_export_filtered_logs' ] );
        add_action( 'wp_ajax_bcs_mcp_clear_logs',            [ $this, 'ajax_clear_logs' ] );
        add_action( 'wp_ajax_bcs_mcp_filter_logs',           [ $this, 'ajax_filter_logs' ] );
        add_action( 'wp_ajax_bcs_mcp_bulk_delete_logs',      [ $this, 'ajax_bulk_delete_logs' ] );
    }

    public function add_menus() {
        add_menu_page(
            __( 'AI Connector', 'bcs-mcp-manager' ),
            __( 'AI Connector', 'bcs-mcp-manager' ),
            'manage_options',
            'bcs-mcp-manager',
            [ $this, 'render_dashboard_page' ],
            // phpcs:ignore WordPress.PHP.DiscouragedFunctions.Discouraged -- base64 required; WordPress core uses data:image/svg+xml;base64 for inline menu icons.
            'data:image/svg+xml;base64,' . base64_encode( '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="white" fill-rule="evenodd"><rect x="5" y="5" width="10" height="10" rx="2"/><rect x="7" y="7" width="6" height="6" rx=".75"/><rect x="7.5" y="2" width="1.5" height="4" rx=".75"/><rect x="11" y="2" width="1.5" height="4" rx=".75"/><rect x="7.5" y="14" width="1.5" height="4" rx=".75"/><rect x="11" y="14" width="1.5" height="4" rx=".75"/><rect x="2" y="7.5" width="4" height="1.5" rx=".75"/><rect x="2" y="11" width="4" height="1.5" rx=".75"/><rect x="14" y="7.5" width="4" height="1.5" rx=".75"/><rect x="14" y="11" width="4" height="1.5" rx=".75"/><circle cx="10" cy="10" r="1.5"/></svg>' ),
            79
        );

        add_submenu_page(
            'bcs-mcp-manager',
            __( 'Dashboard', 'bcs-mcp-manager' ),
            __( 'Dashboard', 'bcs-mcp-manager' ),
            'manage_options',
            'bcs-mcp-manager',
            [ $this, 'render_dashboard_page' ]
        );

        add_submenu_page(
            'bcs-mcp-manager',
            __( 'Settings', 'bcs-mcp-manager' ),
            __( 'Settings', 'bcs-mcp-manager' ),
            'manage_options',
            'bcs-mcp-settings',
            [ $this, 'render_settings_page' ]
        );

        add_submenu_page(
            'bcs-mcp-manager',
            __( 'Activity Log', 'bcs-mcp-manager' ),
            __( 'Activity Log', 'bcs-mcp-manager' ),
            'manage_options',
            'bcs-mcp-logs',
            [ $this, 'render_logs_page' ]
        );
    }

    public function enqueue_assets( $hook ) {
        if ( strpos( $hook, 'bcs-mcp' ) === false && strpos( $hook, 'bcs_mcp' ) === false ) { return; }

        // set_url_scheme() aligns the asset URL with the current request scheme (http vs https).
        // This prevents mixed-content blocks on live HTTPS sites where siteurl is stored as http://.
        $base     = set_url_scheme( BCS_MCP_PLUGIN_URL );
        $css_file = BCS_MCP_PLUGIN_DIR . 'assets/css/admin.css';
        $js_file  = BCS_MCP_PLUGIN_DIR . 'assets/js/admin.js';
        // filemtime() as version: forces cache-bust on every file change without touching the version constant.
        $css_ver  = file_exists( $css_file ) ? filemtime( $css_file ) : BCS_MCP_VERSION;
        $js_ver   = file_exists( $js_file )  ? filemtime( $js_file )  : BCS_MCP_VERSION;

        wp_enqueue_style( 'bcs-mcp-admin', $base . 'assets/css/admin.css', [], $css_ver );
        wp_enqueue_script( 'bcs-mcp-admin', $base . 'assets/js/admin.js', [ 'jquery' ], $js_ver, true );

        wp_localize_script( 'bcs-mcp-admin', 'BcsMcp', [
            'ajaxUrl' => set_url_scheme( admin_url( 'admin-ajax.php' ) ),
            'nonce'   => wp_create_nonce( 'bcs_mcp_admin' ),
            'mcpUrl'  => set_url_scheme( rest_url( 'bcs-mcp/v1/mcp' ) ),
            'siteUrl' => set_url_scheme( home_url() ),
            'strings' => [
                'saved'        => __( 'Settings saved.', 'bcs-mcp-manager' ),
                'error'        => __( 'An error occurred.', 'bcs-mcp-manager' ),
                'confirmReset' => __( 'Reset all OAuth state? This will invalidate all tokens.', 'bcs-mcp-manager' ),
                'confirmClear' => __( 'Clear all activity logs? This cannot be undone.', 'bcs-mcp-manager' ),
            ],
        ] );
    }

    public function register_settings() {
        register_setting( 'bcs_mcp_settings_group', 'bcs_mcp_settings', [
            'sanitize_callback' => [ $this, 'sanitize_settings' ],
        ] );
    }

    public function sanitize_settings( $input ) {
        $existing = get_option( 'bcs_mcp_settings', [] );
        $output   = $existing;

        $output['enabled'] = ! empty( $input['enabled'] );

        if ( isset( $input['oauth_client_id'] ) ) {
            $output['oauth_client_id'] = sanitize_text_field( $input['oauth_client_id'] );
        }
        if ( isset( $input['oauth_client_secret'] ) && '' !== $input['oauth_client_secret'] ) {
            $output['oauth_client_secret'] = sanitize_text_field( $input['oauth_client_secret'] );
        }

        return $output;
    }

    /* ── Page Renderers ────────────────────────────────────────────────── */

    public function render_dashboard_page() {
        if ( ! current_user_can( 'manage_options' ) ) { wp_die( esc_html__( 'Access denied.', 'bcs-mcp-manager' ) ); }
        include BCS_MCP_PLUGIN_DIR . 'templates/admin/dashboard.php';
    }

    public function render_settings_page() {
        if ( ! current_user_can( 'manage_options' ) ) { wp_die( esc_html__( 'Access denied.', 'bcs-mcp-manager' ) ); }
        include BCS_MCP_PLUGIN_DIR . 'templates/admin/settings.php';
    }

    public function render_logs_page() {
        if ( ! current_user_can( 'manage_options' ) ) { wp_die( esc_html__( 'Access denied.', 'bcs-mcp-manager' ) ); }
        include BCS_MCP_PLUGIN_DIR . 'templates/admin/logs.php';
    }

    /* ── AJAX Handlers ─────────────────────────────────────────────────── */

    public function ajax_save_settings() {
        check_ajax_referer( 'bcs_mcp_admin', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) { wp_send_json_error( [ 'message' => 'Access denied.' ], 403 ); }
        $input    = isset( $_POST['settings'] ) ? wp_unslash( $_POST['settings'] ) : []; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
        $existing = get_option( 'bcs_mcp_settings', [] );
        $merged   = is_array( $input ) ? array_merge( $existing, $input ) : $existing;
        $clean    = $this->sanitize_settings( $merged );
        update_option( 'bcs_mcp_settings', $clean );
        wp_send_json_success( [ 'message' => __( 'Settings saved.', 'bcs-mcp-manager' ) ] );
    }

    public function ajax_reset_oauth() {
        check_ajax_referer( 'bcs_mcp_admin', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) { wp_send_json_error( [ 'message' => 'Access denied.' ], 403 ); }
        $result = \BCS_MCP\OAuth\Token_Store::reset_all_oauth_state();
        wp_send_json_success( array_merge( $result, [ 'message' => __( 'OAuth state reset.', 'bcs-mcp-manager' ) ] ) );
    }

    public function ajax_export_logs() {
        check_ajax_referer( 'bcs_mcp_admin', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) { wp_die( esc_html__( 'Access denied.', 'bcs-mcp-manager' ) ); }

        global $wpdb;
        $table = $wpdb->prefix . 'bcs_mcp_logs';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        $logs = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY timestamp DESC LIMIT 10000', $table ), ARRAY_A );

        header( 'Content-Type: text/csv; charset=utf-8' );
        header( 'Content-Disposition: attachment; filename="bcs-mcp-logs-' . gmdate( 'Y-m-d' ) . '.csv"' );
        header( 'Cache-Control: no-store' );

        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
        $output = fopen( 'php://output', 'w' );
        fputcsv( $output, [ 'ID', 'Timestamp', 'Client', 'Action', 'Request', 'Response', 'Status' ] );
        foreach ( $logs as $row ) {
            fputcsv( $output, [ $row['id'], $row['timestamp'], $row['mcp_server'], $row['action'], $row['request_data'], $row['response_data'], $row['status'] ] );
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
        fclose( $output );
        exit;
    }

    public function ajax_filter_logs() {
        check_ajax_referer( 'bcs_mcp_admin', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) { wp_send_json_error( [ 'message' => 'Access denied.' ], 403 ); }

        global $wpdb;
        $table        = $wpdb->prefix . 'bcs_mcp_logs';
        $per_page     = 20;
        $current_page = max( 1, absint( wp_unslash( $_POST['paged'] ?? '1' ) ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
        $offset       = ( $current_page - 1 ) * $per_page;

        $action_filter = sanitize_text_field( wp_unslash( $_POST['action_filter'] ?? '' ) );
        $client_filter = sanitize_text_field( wp_unslash( $_POST['client_filter'] ?? '' ) );
        $status_filter = sanitize_text_field( wp_unslash( $_POST['status_filter'] ?? '' ) );
        $date_from     = sanitize_text_field( wp_unslash( $_POST['date_from'] ?? '' ) );
        $date_to       = sanitize_text_field( wp_unslash( $_POST['date_to'] ?? '' ) );

        $allowed_orderby = [ 'timestamp', 'action', 'mcp_server', 'status' ];
        $orderby = in_array( $_POST['orderby'] ?? '', $allowed_orderby, true ) ? sanitize_key( $_POST['orderby'] ) : 'timestamp'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
        $order   = ( strtoupper( sanitize_text_field( wp_unslash( $_POST['order'] ?? '' ) ) ) === 'ASC' ) ? 'ASC' : 'DESC';

        $where = []; $values = [];
        if ( $action_filter ) { $where[] = 'action LIKE %s';      $values[] = '%' . $wpdb->esc_like( $action_filter ) . '%'; }
        if ( $client_filter ) { $where[] = 'mcp_server = %s';     $values[] = $client_filter; }
        if ( $status_filter ) { $where[] = 'status = %s';         $values[] = $status_filter; }
        if ( $date_from )     { $where[] = 'DATE(timestamp) >= %s'; $values[] = $date_from; }
        if ( $date_to )       { $where[] = 'DATE(timestamp) <= %s'; $values[] = $date_to; }

        $where_sql = $where ? 'WHERE ' . implode( ' AND ', $where ) : '';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter
        $count_sql = "SELECT COUNT(*) FROM `{$table}` {$where_sql}";
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter
        $data_sql  = "SELECT * FROM `{$table}` {$where_sql} ORDER BY `{$orderby}` {$order} LIMIT %d OFFSET %d";

        if ( $values ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter
            $total = (int) $wpdb->get_var( $wpdb->prepare( $count_sql, $values ) );
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter
            $logs  = $wpdb->get_results( $wpdb->prepare( $data_sql, array_merge( $values, [ $per_page, $offset ] ) ), ARRAY_A );
        } else {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter
            $total = (int) $wpdb->get_var( $count_sql );
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter
            $logs  = $wpdb->get_results( $wpdb->prepare( $data_sql, $per_page, $offset ), ARRAY_A );
        }

        // Fetch distinct clients for filter dropdown
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter
        $clients = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT mcp_server FROM %i WHERE mcp_server != '' AND mcp_server != 'AI Connector' ORDER BY mcp_server", $table ) );

        wp_send_json_success( [
            'logs'         => $logs ?: [],
            'total'        => $total,
            'total_pages'  => max( 1, (int) ceil( $total / $per_page ) ),
            'current_page' => $current_page,
            'orderby'      => $orderby,
            'order'        => $order,
            'clients'      => $clients ?: [],
        ] );
    }

    public function ajax_bulk_delete_logs() {
        check_ajax_referer( 'bcs_mcp_admin', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) { wp_send_json_error( [ 'message' => 'Access denied.' ], 403 ); }

        $ids = isset( $_POST['ids'] ) ? array_filter( array_map( 'intval', (array) wp_unslash( $_POST['ids'] ) ) ) : [];
        if ( empty( $ids ) ) { wp_send_json_error( [ 'message' => 'No IDs provided.' ] ); }

        global $wpdb;
        $table        = $wpdb->prefix . 'bcs_mcp_logs';
        $placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter
        $deleted = (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id IN (' . $placeholders . ')', array_merge( [ $table ], $ids ) ) );

        /* translators: %d: Number of log entries deleted. */
        $msg = sprintf( _n( '%d log deleted.', '%d logs deleted.', $deleted, 'bcs-mcp-manager' ), $deleted );
        wp_send_json_success( [
            'deleted' => $deleted,
            'message' => $msg,
        ] );
    }

    public function ajax_export_filtered_logs() {
        check_ajax_referer( 'bcs_mcp_admin', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) { wp_die( esc_html__( 'Access denied.', 'bcs-mcp-manager' ) ); }

        global $wpdb;
        $table = $wpdb->prefix . 'bcs_mcp_logs';

        $action_filter = sanitize_text_field( wp_unslash( $_GET['action_filter'] ?? '' ) );
        $client_filter = sanitize_text_field( wp_unslash( $_GET['client_filter'] ?? '' ) );
        $status_filter = sanitize_text_field( wp_unslash( $_GET['status_filter'] ?? '' ) );
        $date_from     = sanitize_text_field( wp_unslash( $_GET['date_from'] ?? '' ) );
        $date_to       = sanitize_text_field( wp_unslash( $_GET['date_to'] ?? '' ) );

        $where = []; $values = [];
        if ( $action_filter ) { $where[] = 'action LIKE %s';        $values[] = '%' . $wpdb->esc_like( $action_filter ) . '%'; }
        if ( $client_filter ) { $where[] = 'mcp_server = %s';       $values[] = $client_filter; }
        if ( $status_filter ) { $where[] = 'status = %s';           $values[] = $status_filter; }
        if ( $date_from )     { $where[] = 'DATE(timestamp) >= %s'; $values[] = $date_from; }
        if ( $date_to )       { $where[] = 'DATE(timestamp) <= %s'; $values[] = $date_to; }

        $where_sql = $where ? 'WHERE ' . implode( ' AND ', $where ) : '';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter
        $sql  = "SELECT * FROM `{$table}` {$where_sql} ORDER BY timestamp DESC LIMIT 10000";
        if ( $values ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter
            $logs = $wpdb->get_results( $wpdb->prepare( $sql, $values ), ARRAY_A );
        } else {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter
            $logs = $wpdb->get_results( $sql, ARRAY_A );
        }

        header( 'Content-Type: text/csv; charset=utf-8' );
        header( 'Content-Disposition: attachment; filename="bcs-mcp-logs-' . gmdate( 'Y-m-d' ) . '.csv"' );
        header( 'Cache-Control: no-store' );

        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
        $out = fopen( 'php://output', 'w' );
        fputcsv( $out, [ 'ID', 'Timestamp', 'Client', 'Action', 'Request', 'Response', 'Status' ] );
        foreach ( $logs as $row ) {
            fputcsv( $out, [ $row['id'], $row['timestamp'], $row['mcp_server'], $row['action'], $row['request_data'], $row['response_data'], $row['status'] ] );
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
        fclose( $out );
        exit;
    }

    public function ajax_clear_logs() {
        check_ajax_referer( 'bcs_mcp_admin', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) { wp_send_json_error( [ 'message' => 'Access denied.' ], 403 ); }
        global $wpdb;
        $table = $wpdb->prefix . 'bcs_mcp_logs';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter
        $deleted = $wpdb->query( $wpdb->prepare( 'TRUNCATE TABLE %i', $table ) );
        wp_send_json_success( [ 'message' => __( 'Logs cleared.', 'bcs-mcp-manager' ), 'deleted' => $deleted ] );
    }

}
