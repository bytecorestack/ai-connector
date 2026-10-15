<?php
namespace BCS_MCP\Admin;

if ( ! defined( 'ABSPATH' ) ) { exit; }

class Settings_Page {

    /** @var bool Whether the current admin request is one of this plugin's pages. */
    private $is_plugin_page = false;

    public function __construct() {
        add_action( 'admin_menu',            [ $this, 'add_menus' ] );
        add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_assets' ] );
        add_action( 'admin_head',            [ $this, 'print_theme_bootstrap' ] );
        add_action( 'admin_init',            [ $this, 'register_settings' ] );

        add_action( 'wp_ajax_bcs_mcp_save_settings',         [ $this, 'ajax_save_settings' ] );
        add_action( 'wp_ajax_bcs_mcp_reset_oauth',           [ $this, 'ajax_reset_oauth' ] );
        add_action( 'wp_ajax_bcs_mcp_export_logs',           [ $this, 'ajax_export_logs' ] );
        add_action( 'wp_ajax_bcs_mcp_export_filtered_logs',  [ $this, 'ajax_export_filtered_logs' ] );
        add_action( 'wp_ajax_bcs_mcp_clear_logs',            [ $this, 'ajax_clear_logs' ] );
        add_action( 'wp_ajax_bcs_mcp_filter_logs',           [ $this, 'ajax_filter_logs' ] );
        add_action( 'wp_ajax_bcs_mcp_bulk_delete_logs',      [ $this, 'ajax_bulk_delete_logs' ] );
        add_action( 'wp_ajax_bcs_mcp_test_connection',       [ $this, 'ajax_test_connection' ] );
        add_action( 'wp_ajax_bcs_mcp_wizard_start_test',      [ $this, 'ajax_wizard_start_test' ] );
        add_action( 'wp_ajax_bcs_mcp_wizard_check_test',      [ $this, 'ajax_wizard_check_test' ] );
        add_action( 'wp_ajax_bcs_mcp_save_preferred_client',  [ $this, 'ajax_save_preferred_client' ] );
        add_action( 'wp_ajax_bcs_mcp_revoke_client',         [ $this, 'ajax_revoke_client' ] );
        add_action( 'wp_ajax_bcs_mcp_undo_log',              [ $this, 'ajax_undo_log' ] );
    }

    public function add_menus() {
        add_menu_page(
            __( 'ByteCoreStack - MCP Connector for AI Tools', 'bcs-mcp-manager' ),
            __( 'MCP Connector', 'bcs-mcp-manager' ),
            'manage_options',
            'bcs-mcp-manager',
            [ $this, 'render_dashboard_page' ],
            // phpcs:ignore WordPress.PHP.DiscouragedFunctions.Discouraged -- base64 required; WordPress core uses data:image/svg+xml;base64 for inline menu icons.
            'data:image/svg+xml;base64,' . base64_encode( '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="white" fill-rule="evenodd"><rect x="5" y="5" width="10" height="10" rx="2"/><rect x="7" y="7" width="6" height="6" rx=".75"/><rect x="7.5" y="2" width="1.5" height="4" rx=".75"/><rect x="11" y="2" width="1.5" height="4" rx=".75"/><rect x="7.5" y="14" width="1.5" height="4" rx=".75"/><rect x="11" y="14" width="1.5" height="4" rx=".75"/><rect x="2" y="7.5" width="4" height="1.5" rx=".75"/><rect x="2" y="11" width="4" height="1.5" rx=".75"/><rect x="14" y="7.5" width="4" height="1.5" rx=".75"/><rect x="14" y="11" width="4" height="1.5" rx=".75"/><circle cx="10" cy="10" r="1.5"/></svg>' ),
            79
        );

        add_submenu_page(
            'bcs-mcp-manager',
            __( 'Overview', 'bcs-mcp-manager' ),
            __( 'Overview', 'bcs-mcp-manager' ),
            'manage_options',
            'bcs-mcp-manager',
            [ $this, 'render_dashboard_page' ]
        );

        add_submenu_page(
            'bcs-mcp-manager',
            __( 'Connect & Settings', 'bcs-mcp-manager' ),
            __( 'Connect & Settings', 'bcs-mcp-manager' ),
            'manage_options',
            'bcs-mcp-settings',
            [ $this, 'render_settings_page' ]
        );

        add_submenu_page(
            'bcs-mcp-manager',
            __( 'Connection Health', 'bcs-mcp-manager' ),
            __( 'Connection Health', 'bcs-mcp-manager' ),
            'manage_options',
            'bcs-mcp-diagnostics',
            [ $this, 'render_diagnostics_page' ]
        );

        add_submenu_page(
            'bcs-mcp-manager',
            __( 'Activity', 'bcs-mcp-manager' ),
            __( 'Activity', 'bcs-mcp-manager' ),
            'manage_options',
            'bcs-mcp-logs',
            [ $this, 'render_logs_page' ]
        );
    }

    public function enqueue_assets( $hook ) {
        if ( strpos( $hook, 'bcs-mcp' ) === false && strpos( $hook, 'bcs_mcp' ) === false ) { return; }

        $this->is_plugin_page = true;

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
                'confirmReset' => __( 'Disconnect all clients? Each client will need to connect again.', 'bcs-mcp-manager' ),
                'confirmClear' => __( 'Clear all activity logs? This cannot be undone.', 'bcs-mcp-manager' ),
                'confirmDisconnect' => __( 'Disconnect this client? It will need to reconnect and re-authorize before it can use the MCP server again.', 'bcs-mcp-manager' ),
                'testing'      => __( 'Running checks…', 'bcs-mcp-manager' ),
                'lastTested'   => __( 'Last tested:', 'bcs-mcp-manager' ),
                'retestConnection' => __( 'Run test again', 'bcs-mcp-manager' ),
                'diagReady' => __( 'All checks passed.', 'bcs-mcp-manager' ),
                'diagAttention' => __( 'Some checks need attention.', 'bcs-mcp-manager' ),
                'diagError' => __( 'The test could not finish. Try again.', 'bcs-mcp-manager' ),
                'diagStateIdle' => __( 'Not tested', 'bcs-mcp-manager' ),
                'diagStateReady' => __( 'Ready', 'bcs-mcp-manager' ),
                'diagStateAttention' => __( 'Needs attention', 'bcs-mcp-manager' ),
                'diagStateRunning' => __( 'Checking', 'bcs-mcp-manager' ),
                'diagStateError' => __( 'Error', 'bcs-mcp-manager' ),
                'diagGroupPassed' => __( 'Passed', 'bcs-mcp-manager' ),
                'undoConfirm' => __( 'Undo this change? WordPress restores the previous version, or moves the item back out of Trash.', 'bcs-mcp-manager' ),
                'undoButton' => __( 'Undo', 'bcs-mcp-manager' ),
                'undoDone' => __( 'Undone', 'bcs-mcp-manager' ),
                'undoWorking' => __( 'Undoing…', 'bcs-mcp-manager' ),
                'undoAvailableUntil' => __( 'Can be undone until', 'bcs-mcp-manager' ),
                'undoUsedNote' => __( 'This change has already been undone.', 'bcs-mcp-manager' ),
                'diagChipPass' => __( 'Passed', 'bcs-mcp-manager' ),
                'diagChipWarn' => __( 'Warning', 'bcs-mcp-manager' ),
                'diagChipFail' => __( 'Failed', 'bcs-mcp-manager' ),
                'wizardChecking' => __( 'Checking your site...', 'bcs-mcp-manager' ),
                'wizardStarting' => __( 'Starting verification. Next, send the prompt in your AI app.', 'bcs-mcp-manager' ),
                'wizardReady' => __( 'Your site is ready. Choose an AI client in step 2.', 'bcs-mcp-manager' ),
                'wizardNotReady' => __( 'Fix the failed checks, then test again.', 'bcs-mcp-manager' ),
                'wizardWaiting' => __( 'Now paste the prompt into your connected AI app and press Send. Approve the tool call if asked. This page is listening for the result.', 'bcs-mcp-manager' ),
                'wizardVerified' => __( 'Connection verified. The client completed a read-only tool call.', 'bcs-mcp-manager' ),
                'wizardExpired' => __( 'The test expired. Start a new test and try the prompt again.', 'bcs-mcp-manager' ),
                'wizardTimedOut' => __( 'No successful call yet. Send the prompt in your AI app, then return here and select Check again.', 'bcs-mcp-manager' ),
                'wizardCopied' => __( 'Copied', 'bcs-mcp-manager' ),
                'wizardPromptCopied' => __( 'Prompt copied. After starting verification here, paste and send it in your AI app.', 'bcs-mcp-manager' ),
                'wizardStep1Of3' => __( 'Step 1 of 3', 'bcs-mcp-manager' ),
                'wizardStep2Of3' => __( 'Step 2 of 3', 'bcs-mcp-manager' ),
                'wizardStep3Of3' => __( 'Step 3 of 3', 'bcs-mcp-manager' ),
                'wizardNextConnect' => __( 'Continue to setup', 'bcs-mcp-manager' ),
                'wizardNextVerify' => __( 'Next: Verify connection', 'bcs-mcp-manager' ),
                'wizardFinish' => __( 'Finish', 'bcs-mcp-manager' ),
                'wizardPortalCopied' => __( 'Endpoint copied. Paste it in the client portal and approve the WordPress connection.', 'bcs-mcp-manager' ),
                'wizardPortalCopyFailed' => __( 'The client portal opened. Copy the endpoint URL from this page and paste it there.', 'bcs-mcp-manager' ),
                'enabledDesc'  => __( 'Enabled — your site is accepting AI client connections.', 'bcs-mcp-manager' ),
                'disabledDesc' => __( 'Disabled — turn this on so AI clients can connect to your site.', 'bcs-mcp-manager' ),
            ],
        ] );
    }

    /**
     * Applies the saved theme preference to <html> before the page paints,
     * so the plugin's admin pages don't flash light before switching to dark.
     */
    public function print_theme_bootstrap() {
        if ( ! $this->is_plugin_page ) { return; }
        // Must run in <head> before paint, so it is printed with core's inline-script API rather than enqueued in the footer.
        wp_print_inline_script_tag( "(function(){try{if(window.localStorage.getItem('bcsmcp_theme')==='dark'){document.documentElement.setAttribute('data-theme','dark');}}catch(e){}})();" );
    }

    public function register_settings() {
        register_setting( 'bcs_mcp_settings_group', 'bcs_mcp_settings', [
            'sanitize_callback' => [ $this, 'sanitize_settings' ],
        ] );
    }

    public function sanitize_settings( $input ) {
        if ( ! is_array( $input ) ) { $input = []; }
        $existing = get_option( 'bcs_mcp_settings', [] );
        $output   = $existing;

        // AJAX saves one toggle at a time; preserve settings omitted by that request.
        if ( array_key_exists( 'enabled', $input ) ) {
            $output['enabled'] = ! empty( $input['enabled'] );
        }
        if ( array_key_exists( 'require_confirmation_for_destructive', $input ) ) {
            $output['require_confirmation_for_destructive'] = ! empty( $input['require_confirmation_for_destructive'] );
        }

        if ( array_key_exists( 'ip_allowlist', $input ) ) {
            $output['ip_allowlist'] = self::sanitize_ip_allowlist( $input['ip_allowlist'] );
        }

        if ( isset( $input['oauth_client_id'] ) ) {
            $output['oauth_client_id'] = sanitize_text_field( $input['oauth_client_id'] );
        }
        if ( isset( $input['oauth_client_secret'] ) && '' !== $input['oauth_client_secret'] ) {
            $output['oauth_client_secret'] = sanitize_text_field( $input['oauth_client_secret'] );
        }

        return $output;
    }

    /**
     * Keeps only valid entries: single IPv4/IPv6 addresses or IPv4 CIDR ranges (/0–/32).
     * Accepts commas, spaces, or new lines as separators; stores a comma-separated list.
     */
    public static function sanitize_ip_allowlist( $raw ) {
        if ( ! is_string( $raw ) ) { return ''; }
        $valid = [];
        foreach ( preg_split( '/[\s,]+/', sanitize_textarea_field( $raw ), -1, PREG_SPLIT_NO_EMPTY ) as $entry ) {
            if ( filter_var( $entry, FILTER_VALIDATE_IP ) ) {
                $valid[] = $entry;
            } elseif ( preg_match( '#^([0-9.]+)/(\d{1,2})$#', $entry, $m ) && filter_var( $m[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) && (int) $m[2] <= 32 ) {
                $valid[] = $entry;
            }
        }
        return implode( ', ', array_unique( $valid ) );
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

    public function render_diagnostics_page() {
        if ( ! current_user_can( 'manage_options' ) ) { wp_die( esc_html__( 'Access denied.', 'bcs-mcp-manager' ) ); }
        include BCS_MCP_PLUGIN_DIR . 'templates/admin/diagnostics.php';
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
        wp_send_json_success( [ 'message' => __( 'Settings saved.', 'bcs-mcp-manager' ), 'ip_allowlist' => (string) ( $clean['ip_allowlist'] ?? '' ) ] );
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
        header( 'Content-Disposition: attachment; filename="bcs-mcp-logs-' . wp_date( 'Y-m-d' ) . '.csv"' );
        header( 'Cache-Control: no-store' );

        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
        $output = fopen( 'php://output', 'w' );
        fputcsv( $output, [ 'ID', 'Timestamp', 'Client', 'Action', 'Request', 'Response', 'Status' ] );
        foreach ( $logs as $row ) {
            fputcsv( $output, array_map( [ self::class, 'csv_cell' ], [ $row['id'], $row['timestamp'], $row['mcp_server'], $row['action'], $row['request_data'], $row['response_data'], $row['status'] ] ) );
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
        fclose( $output );
        exit;
    }

    /**
     * Activity data includes values an AI client or a self-registered OAuth client
     * controls (client name, tool name, arguments). Prefix cells that a spreadsheet
     * would run as a formula, so opening an export cannot execute anything.
     */
    public static function csv_cell( $value ) {
        $value = (string) $value;
        return ( '' !== $value && false !== strpos( "=+-@\t\r", $value[0] ) ) ? "'" . $value : $value;
    }
    public function ajax_filter_logs() {
        check_ajax_referer( 'bcs_mcp_admin', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) { wp_send_json_error( [ 'message' => 'Access denied.' ], 403 ); }

        global $wpdb;
        $table            = $wpdb->prefix . 'bcs_mcp_logs';
        $allowed_per_page = [ 10, 20, 50, 100 ];
        $per_page         = absint( wp_unslash( $_POST['per_page'] ?? '20' ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
        $per_page         = in_array( $per_page, $allowed_per_page, true ) ? $per_page : 20;
        $current_page     = max( 1, absint( wp_unslash( $_POST['paged'] ?? '1' ) ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
        $offset           = ( $current_page - 1 ) * $per_page;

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
        $clients = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT mcp_server FROM %i WHERE mcp_server != '' AND mcp_server != 'ByteCoreStack - MCP Connector for AI Tools' ORDER BY mcp_server", $table ) );

        wp_send_json_success( [
            'logs'         => \BCS_MCP\Log_Time::decorate( $logs ?: [] ),
            'undo'         => \BCS_MCP\MCP\Undo_Store::states_for_logs( wp_list_pluck( (array) $logs, 'id' ) ),
            'total'        => $total,
            'total_pages'  => max( 1, (int) ceil( $total / $per_page ) ),
            'current_page' => $current_page,
            'per_page'     => $per_page,
            'orderby'      => $orderby,
            'order'        => $order,
            'clients'      => $clients ?: [],
        ] );
    }

    /**
     * Undo a logged AI change from the Activity page. Requires manage_options;
     * Undo_Store::restore_by_log() re-checks every item's permissions and
     * conflicts as the current admin and keeps the undo record single-use.
     * The admin undo itself is written to the Activity log for an audit trail.
     */
    public function ajax_undo_log() {
        check_ajax_referer( 'bcs_mcp_admin', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) { wp_send_json_error( [ 'message' => __( 'Access denied.', 'bcs-mcp-manager' ) ], 403 ); }
        $log_id = isset( $_POST['log_id'] ) ? absint( wp_unslash( $_POST['log_id'] ) ) : 0;
        if ( ! $log_id ) { wp_send_json_error( [ 'message' => __( 'Missing activity entry.', 'bcs-mcp-manager' ) ], 400 ); }

        $status = 'error';
        try {
            $result = \BCS_MCP\MCP\Undo_Store::restore_by_log( $log_id );
            $restored = count( $result['restored'] ?? [] );
            $failed   = count( $result['failed'] ?? [] );
            if ( $restored ) {
                $status  = 'success';
                $message = $failed
                    /* translators: 1: number of items restored, 2: number of items that could not be restored. */
                    ? sprintf( __( 'Undone: %1$d item(s) restored, %2$d could not be restored.', 'bcs-mcp-manager' ), $restored, $failed )
                    /* translators: %d: number of items restored. */
                    : sprintf( _n( 'Undone: %d item restored.', 'Undone: %d items restored.', $restored, 'bcs-mcp-manager' ), $restored );
            } else {
                $message = __( 'Nothing could be restored. The item may have been permanently deleted or changed again.', 'bcs-mcp-manager' );
            }
        } catch ( \Throwable $e ) {
            $result  = [ 'error' => $e->getMessage() ];
            $message = $e->getMessage();
        }

        global $wpdb;
        $user = wp_get_current_user();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->insert(
            $wpdb->prefix . 'bcs_mcp_logs',
            [
                'mcp_server'    => 'WordPress admin',
                'action'        => 'bcs_undo_operation',
                'request_data'  => wp_json_encode( [ 'source' => 'wp-admin', 'activity_entry' => $log_id, 'user' => $user->user_login ] ),
                'response_data' => wp_json_encode( 'success' === $status ? $result : [ 'error' => $message ] ),
                'status'        => $status,
                'timestamp'     => \BCS_MCP\Log_Time::now(),
            ],
            [ '%s', '%s', '%s', '%s', '%s', '%s' ]
        );

        if ( 'success' === $status ) {
            wp_send_json_success( [ 'message' => $message, 'result' => $result ] );
        }
        wp_send_json_error( [ 'message' => $message ] );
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
        header( 'Content-Disposition: attachment; filename="bcs-mcp-logs-' . wp_date( 'Y-m-d' ) . '.csv"' );
        header( 'Cache-Control: no-store' );

        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
        $out = fopen( 'php://output', 'w' );
        fputcsv( $out, [ 'ID', 'Timestamp', 'Client', 'Action', 'Request', 'Response', 'Status' ] );
        foreach ( $logs as $row ) {
            fputcsv( $out, array_map( [ self::class, 'csv_cell' ], [ $row['id'], $row['timestamp'], $row['mcp_server'], $row['action'], $row['request_data'], $row['response_data'], $row['status'] ] ) );
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
        fclose( $out );
        exit;
    }

    /**
     * Self-diagnostic used by the "Test Connection" button in Settings.
     * Runs the same checks a support thread would walk a user through
     * manually (HTTPS, permalinks, REST reachability, OAuth discovery)
     * so a broken setup surfaces a specific reason instead of a generic
     * failure inside the AI client itself.
     */
    public function ajax_test_connection() {
        check_ajax_referer( 'bcs_mcp_admin', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) { wp_send_json_error( [ 'message' => 'Access denied.' ], 403 ); }

        // The "OAuth discovery" admin notice (Well_Known_Notice) caches its
        // own probe separately from the checks below. An admin clicking
        // "Test Connection" clearly wants fresh state everywhere, not just
        // in this panel — without this the notice can keep reporting a
        // block for up to its own TTL after the admin has already fixed it.
        \BCS_MCP\Admin\Well_Known_Notice::invalidate_check();

        $checks   = [];
        $settings = get_option( 'bcs_mcp_settings', [] );
        $enabled  = ! empty( $settings['enabled'] );

        $checks[] = [
            'id'     => 'server_enabled',
            'label'  => __( 'MCP server enabled', 'bcs-mcp-manager' ),
            'status' => $enabled ? 'pass' : 'fail',
            'detail' => $enabled
                ? __( 'The server will accept connections.', 'bcs-mcp-manager' )
                : __( 'Turn on "Enable MCP Server" above, then run this test again.', 'bcs-mcp-manager' ),
        ];

        $is_https = 'https' === wp_parse_url( home_url(), PHP_URL_SCHEME );
        $site_host = wp_parse_url( home_url(), PHP_URL_HOST );
        $is_local_host = in_array( $site_host, [ 'localhost', '127.0.0.1', '::1' ], true );
        $checks[] = [
            'id'     => 'https',
            'label'  => __( 'Site uses HTTPS', 'bcs-mcp-manager' ),
            'status' => $is_https ? 'pass' : ( $is_local_host ? 'warn' : 'fail' ),
            'detail' => $is_https
                ? __( 'Required for OAuth — looks good.', 'bcs-mcp-manager' )
                : ( $is_local_host
                    ? __( 'Local clients on this computer can use localhost. Cloud clients need a publicly reachable HTTPS site.', 'bcs-mcp-manager' )
                    : __( 'Most AI clients require HTTPS. Install an SSL certificate before connecting.', 'bcs-mcp-manager' ) ),
        ];

        $has_pretty_permalinks = (bool) get_option( 'permalink_structure' );
        $checks[] = [
            'id'     => 'permalinks',
            'label'  => __( 'Pretty permalinks enabled', 'bcs-mcp-manager' ),
            'status' => $has_pretty_permalinks ? 'pass' : 'warn',
            'detail' => $has_pretty_permalinks
                ? __( 'REST routes are addressable.', 'bcs-mcp-manager' )
                : __( 'Go to Settings → Permalinks and choose any structure other than "Plain" for the most reliable connections.', 'bcs-mcp-manager' ),
        ];

        $discovery_response = wp_remote_get( set_url_scheme( home_url( '/.well-known/oauth-protected-resource' ) ), [ 'timeout' => 8 ] );
        if ( is_wp_error( $discovery_response ) ) {
            $checks[] = [
                'id'     => 'oauth_discovery',
                'label'  => __( 'OAuth discovery endpoint reachable', 'bcs-mcp-manager' ),
                'status' => 'fail',
                'detail' => $discovery_response->get_error_message(),
            ];
        } else {
            $code = (int) wp_remote_retrieve_response_code( $discovery_response );
            $body = json_decode( wp_remote_retrieve_body( $discovery_response ), true );
            $ok   = 200 === $code && is_array( $body ) && isset( $body['authorization_servers'] );

            if ( $ok ) {
                $detail = __( 'AI clients can auto-discover your OAuth configuration.', 'bcs-mcp-manager' );
            } elseif ( 404 === $code ) {
                // A 404 has two very different causes that need different fixes:
                // (a) WordPress itself handled the request and found no matching
                //     rewrite rule (rules not flushed — fixable in wp-admin), or
                // (b) the web server / CDN intercepted the request before it ever
                //     reached PHP (common for dot-prefixed paths like .well-known,
                //     often blocked by a blanket "deny access to dotfiles" rule at
                //     the nginx/CDN level) — no WordPress setting can fix that.
                // Distinguish them by checking whether this response carries any
                // WordPress/PHP fingerprint at all, since a server-level block
                // returns a static error page with none of them.
                $content_type         = (string) wp_remote_retrieve_header( $discovery_response, 'content-type' );
                $looks_like_wordpress = ( false !== stripos( $content_type, 'charset' ) );

                if ( $looks_like_wordpress ) {
                    $detail = __( 'Rewrite rules may not be flushed. Go to Settings → Permalinks and click Save Changes.', 'bcs-mcp-manager' );
                } else {
                    $detail = __( 'This response never reached WordPress (no PHP fingerprint found). Something is blocking /.well-known/ before PHP runs — usually your host or CDN, but an active security plugin\'s own firewall can do the same. Check any security plugin\'s firewall settings, then your host/CDN allowlist.', 'bcs-mcp-manager' );
                }
            } elseif ( in_array( $code, [ 401, 403, 406 ], true ) ) {
                $detail = __( 'A firewall/security plugin (e.g. Wordfence, All In One WP Security, Sucuri) is blocking this request before WordPress handles it — the request never reached this plugin\'s code. Check that plugin\'s firewall/allowlist settings for this site\'s .well-known, /authorize, /token, /register, and /wp-json/bcs-mcp/* URLs, and disable any "restrict REST API to logged-in users" option.', 'bcs-mcp-manager' );
            } elseif ( 429 === $code ) {
                $detail = __( 'Rate-limited by a firewall or security plugin. Check its rate-limiting / brute-force protection settings for this URL.', 'bcs-mcp-manager' );
            } elseif ( $code >= 500 ) {
                $detail = __( 'The server returned an error for this request. Check your PHP/server error log for details.', 'bcs-mcp-manager' );
            } else {
                /* translators: %d: HTTP status code returned by the discovery endpoint. */
                $detail = sprintf( __( 'Unexpected response (HTTP %d) — this often means a security plugin or firewall intercepted the request instead of WordPress. Check its firewall/allowlist settings.', 'bcs-mcp-manager' ), $code );
            }

            $checks[] = [
                'id'     => 'oauth_discovery',
                'label'  => __( 'OAuth discovery endpoint reachable', 'bcs-mcp-manager' ),
                'status' => $ok ? 'pass' : 'fail',
                'detail' => $detail,
            ];
        }

        // An anonymous MCP GET must return this server's Bearer challenge.
        // A generic 401 from a firewall is not enough to prove clients can connect.
        $mcp_url = set_url_scheme( rest_url( 'bcs-mcp/v1/mcp' ) );
        $mcp_response = wp_remote_get( $mcp_url, [ 'timeout' => 6 ] );
        $mcp_challenge = is_wp_error( $mcp_response ) ? '' : (string) wp_remote_retrieve_header( $mcp_response, 'www-authenticate' );
        $mcp_ok = ! is_wp_error( $mcp_response )
            && 401 === (int) wp_remote_retrieve_response_code( $mcp_response )
            && false !== stripos( $mcp_challenge, 'Bearer' )
            && false !== stripos( $mcp_challenge, 'resource_metadata=' );
        if ( $mcp_ok ) {
            $mcp_detail = __( 'The endpoint responds with this plugin\'s expected OAuth sign-in challenge.', 'bcs-mcp-manager' );
        } elseif ( is_wp_error( $mcp_response ) ) {
            $mcp_detail = $mcp_response->get_error_message();
        } elseif ( 401 === (int) wp_remote_retrieve_response_code( $mcp_response ) ) {
            $mcp_detail = __( 'The endpoint returned HTTP 401 without this plugin\'s OAuth challenge. A firewall or security plugin may be intercepting the URL.', 'bcs-mcp-manager' );
        } else {
            $mcp_detail = sprintf(
                /* translators: %d: HTTP status returned by the MCP endpoint. */
                __( 'Expected this plugin\'s OAuth challenge, but received HTTP %d. Check that the server is enabled and that your firewall allows the MCP REST route.', 'bcs-mcp-manager' ),
                (int) wp_remote_retrieve_response_code( $mcp_response )
            );
        }
        $checks[] = [
            'id'     => 'mcp_endpoint',
            'label'  => __( 'MCP endpoint reachable', 'bcs-mcp-manager' ),
            'status' => $mcp_ok ? 'pass' : 'fail',
            'detail' => $mcp_detail,
        ];

        // AI clients send JSON-RPC over POST. A GET-only probe can pass even
        // when a firewall blocks the method the client actually needs.
        // The anonymous request stops at authentication, so it cannot run a tool.
        $mcp_post_response = wp_remote_post( $mcp_url, [
            'timeout'     => 6,
            'redirection' => 0,
            'headers'     => [ 'Content-Type' => 'application/json' ],
            'body'        => '{}',
        ] );
        $mcp_post_code = is_wp_error( $mcp_post_response ) ? 0 : (int) wp_remote_retrieve_response_code( $mcp_post_response );
        $mcp_post_challenge = is_wp_error( $mcp_post_response ) ? '' : (string) wp_remote_retrieve_header( $mcp_post_response, 'www-authenticate' );
        $mcp_post_ok = 401 === $mcp_post_code
            && false !== stripos( $mcp_post_challenge, 'Bearer' )
            && false !== stripos( $mcp_post_challenge, 'resource_metadata=' );

        if ( $mcp_post_ok ) {
            $mcp_post_detail = __( 'The MCP URL accepts POST and returns this plugin\'s expected sign-in challenge. This check runs from your WordPress server; a firewall may treat outside AI apps differently.', 'bcs-mcp-manager' );
        } elseif ( is_wp_error( $mcp_post_response ) ) {
            $mcp_post_detail = sprintf(
                /* translators: %s: network error returned while checking the MCP URL. */
                __( 'WordPress could not request its MCP URL: %s. Check DNS, HTTPS, and server loopback access.', 'bcs-mcp-manager' ),
                $mcp_post_response->get_error_message()
            );
        } elseif ( 401 === $mcp_post_code ) {
            $mcp_post_detail = __( 'The URL returned HTTP 401 without this plugin\'s OAuth challenge. A security plugin or firewall may be intercepting the request.', 'bcs-mcp-manager' );
        } elseif ( in_array( $mcp_post_code, [ 403, 406 ], true ) ) {
            $mcp_post_detail = __( 'POST was denied. Check your MCP IP allowlist and any security plugin, host, or CDN rules blocking POST to /wp-json/bcs-mcp/v1/mcp.', 'bcs-mcp-manager' );
        } elseif ( 429 === $mcp_post_code ) {
            $mcp_post_detail = __( 'POST was rate-limited. Check firewall and security plugin rate limits for the MCP URL.', 'bcs-mcp-manager' );
        } elseif ( 503 === $mcp_post_code && ! $enabled ) {
            $mcp_post_detail = __( 'Enable the MCP server, then run the connection test again.', 'bcs-mcp-manager' );
        } else {
            $mcp_post_detail = sprintf(
                /* translators: %d: HTTP status returned by an anonymous POST to the MCP URL. */
                __( 'The MCP URL returned HTTP %d instead of this plugin\'s sign-in challenge. Check redirects, REST API restrictions, and firewall rules for POST requests.', 'bcs-mcp-manager' ),
                $mcp_post_code
            );
        }
        $checks[] = [
            'id'     => 'mcp_post',
            'label'  => __( 'MCP URL accepts client POST requests', 'bcs-mcp-manager' ),
            'status' => $mcp_post_ok ? 'pass' : 'fail',
            'detail' => $mcp_post_detail,
        ];

        $security_plugins = [
            'wordfence/wordfence.php'                             => 'Wordfence Security',
            'all-in-one-wp-security-and-firewall/wp-security.php' => 'All In One WP Security & Firewall',
            'better-wp-security/better-wp-security.php'           => 'iThemes/Solid Security',
            'sucuri-scanner/sucuri.php'                           => 'Sucuri Security',
            'wp-cerber/wp-cerber.php'                              => 'WP Cerber Security',
        ];
        $active_security_plugins = [];
        if ( ! function_exists( 'is_plugin_active' ) ) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        foreach ( $security_plugins as $plugin_file => $plugin_label ) {
            if ( is_plugin_active( $plugin_file ) ) {
                $active_security_plugins[] = $plugin_label;
            }
        }
        if ( ! empty( $active_security_plugins ) ) {
            $checks[] = [
                'id'     => 'security_plugins',
                'label'  => __( 'Security plugin firewall settings', 'bcs-mcp-manager' ),
                'status' => 'warn',
                'detail' => sprintf(
                    /* translators: %s: comma-separated list of detected security plugin names. */
                    __( 'Detected: %s. These plugins can block AI clients even when every check above passes, because their firewall runs before WordPress and before this plugin gets a chance to respond. If an AI client still can\'t connect, add an allowlist rule for this site\'s .well-known, /authorize, /token, /register, and /wp-json/bcs-mcp/* URLs, disable any "restrict REST API to logged-in users" setting, and allow the HTTP DELETE method for those URLs.', 'bcs-mcp-manager' ),
                    esc_html( implode( ', ', $active_security_plugins ) )
                ),
            ];
        } else {
            $checks[] = [
                'id'     => 'security_plugins',
                'label'  => __( 'Security plugin firewall settings', 'bcs-mcp-manager' ),
                'status' => 'pass',
                'detail' => __( 'No common security plugin firewall was detected. Host or CDN rules may still affect outside AI apps.', 'bcs-mcp-manager' ),
            ];
        }

        // These checks above only confirm the server is *capable* of accepting
        // connections — they pass regardless of whether an AI client is
        // actually connected. Report the live session count separately so
        // "all checks passed" is never mistaken for "a client is connected."
        $active_client_count = count( \BCS_MCP\OAuth\Token_Store::get_active_clients() );
        $checks[] = [
            'label'  => __( 'Active AI client sessions', 'bcs-mcp-manager' ),
            'status' => $active_client_count > 0 ? 'pass' : 'warn',
            'detail' => $active_client_count > 0
                /* translators: %d: number of currently connected AI clients. */
                ? sprintf( _n( '%d client currently holds a valid session.', '%d clients currently hold a valid session.', $active_client_count, 'bcs-mcp-manager' ), $active_client_count )
                : __( 'No AI client is currently connected. The checks above only confirm the server is reachable. Open Overview to see active client sessions.', 'bcs-mcp-manager' ),
        ];

        $overall = 'pass';
        foreach ( $checks as $c ) {
            if ( 'fail' === $c['status'] ) { $overall = 'fail'; break; }
            if ( 'warn' === $c['status'] && 'fail' !== $overall ) { $overall = 'warn'; }
        }

        $timestamp = time();
        $result    = [
            'checks'           => $checks,
            'overall'          => $overall,
            'timestamp'        => $timestamp,
            'timestamp_display' => wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $timestamp ),
        ];
        update_option( 'bcs_mcp_last_test', $result, false );

        wp_send_json_success( $result );
    }

    /** Remember the last AI app this administrator selected in the setup wizard. */
    public function ajax_save_preferred_client() {
        check_ajax_referer( 'bcs_mcp_admin', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( [ 'message' => __( 'Access denied.', 'bcs-mcp-manager' ) ], 403 );
        }

        $client = isset( $_POST['client'] ) ? sanitize_key( wp_unslash( $_POST['client'] ) ) : '';
        if ( ! in_array( $client, [ 'claude-web', 'chatgpt', 'cursor', 'claude-desktop' ], true ) ) {
            wp_send_json_error( [ 'message' => __( 'Unknown AI app.', 'bcs-mcp-manager' ) ], 400 );
        }

        update_user_option( get_current_user_id(), 'bcs_mcp_preferred_ai_client', $client, false );
        wp_send_json_success( [ 'client' => $client ] );
    }

    /** Record a log ID before the user asks their AI client to run a harmless tool. */
    public function ajax_wizard_start_test() {
        check_ajax_referer( 'bcs_mcp_admin', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) { wp_send_json_error( [ 'message' => __( 'Access denied.', 'bcs-mcp-manager' ) ], 403 ); }
        if ( empty( get_option( 'bcs_mcp_settings', [] )['enabled'] ) ) {
            wp_send_json_error( [ 'message' => __( 'Enable the MCP server before testing a client.', 'bcs-mcp-manager' ) ], 400 );
        }

        global $wpdb;
        $table = $wpdb->prefix . 'bcs_mcp_logs';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        $last_id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(id) FROM %i', $table ) );
        set_transient( 'bcs_mcp_wizard_' . get_current_user_id(), $last_id, 15 * MINUTE_IN_SECONDS );
        wp_send_json_success( [ 'message' => __( 'Test started. Ask your AI client to run the read-only tool shown below.', 'bcs-mcp-manager' ) ] );
    }

    /** Check for a successful tool call made after this administrator started the test. */
    public function ajax_wizard_check_test() {
        check_ajax_referer( 'bcs_mcp_admin', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) { wp_send_json_error( [ 'message' => __( 'Access denied.', 'bcs-mcp-manager' ) ], 403 ); }

        $key     = 'bcs_mcp_wizard_' . get_current_user_id();
        $last_id = get_transient( $key );
        if ( false === $last_id ) {
            wp_send_json_success( [ 'status' => 'expired' ] );
        }

        global $wpdb;
        $table = $wpdb->prefix . 'bcs_mcp_logs';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        $call = $wpdb->get_row( $wpdb->prepare(
            "SELECT mcp_server, timestamp FROM %i WHERE id > %d AND action = %s AND status = %s ORDER BY id DESC LIMIT 1",
            $table, (int) $last_id, 'wp_get_site_info', 'success'
        ), ARRAY_A );

        if ( ! $call ) {
            wp_send_json_success( [ 'status' => 'waiting' ] );
        }

        update_user_option( get_current_user_id(), 'bcs_mcp_connection_verified', time(), false );
        $connected_clients = \BCS_MCP\OAuth\Token_Store::get_active_clients();
        $connected_clients_html = '';
        foreach ( $connected_clients as $bcs_mcp_manager_active_client ) {
            ob_start();
            include BCS_MCP_PLUGIN_DIR . 'templates/admin/partials/connected-client-row.php';
            $connected_clients_html .= ob_get_clean();
        }
        delete_transient( $key );
        wp_send_json_success( [
            'status' => 'verified',
            'client' => sanitize_text_field( $call['mcp_server'] ),
            'connected_clients_html' => $connected_clients_html,
            'connected_client_count' => count( $connected_clients ),
        ] );
    }

    /**
     * Manually marks a specific AI client "disconnected" by revoking all of
     * its tokens. Needed because most MCP clients don't call an OAuth
     * revocation endpoint when the user removes the connector on their end
     * — the token stays valid here until it naturally expires unless an
     * admin does this explicitly.
     */
    public function ajax_revoke_client() {
        check_ajax_referer( 'bcs_mcp_admin', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) { wp_send_json_error( [ 'message' => 'Access denied.' ], 403 ); }

        $client_id = isset( $_POST['client_id'] ) ? sanitize_text_field( wp_unslash( $_POST['client_id'] ) ) : '';
        if ( ! $client_id ) { wp_send_json_error( [ 'message' => __( 'Missing client_id.', 'bcs-mcp-manager' ) ], 400 ); }

        $revoked = \BCS_MCP\OAuth\Token_Store::revoke_client( $client_id );
        wp_send_json_success( [
            'message' => __( 'Client disconnected.', 'bcs-mcp-manager' ),
            'revoked' => $revoked,
        ] );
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
