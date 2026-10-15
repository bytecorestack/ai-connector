<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound

global $wpdb;
$table = $wpdb->prefix . 'bcs_mcp_logs';

$client_colors = [ 'Claude' => '#4f8ef7', 'ChatGPT' => '#34d399', 'Cursor' => '#a78bfa', 'Windsurf' => '#38bdf8', 'Gemini' => '#fbbf24' ];

$allowed_per_page = [ 10, 20, 50, 100 ];
$per_page      = absint( wp_unslash( $_GET['per_page'] ?? '20' ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.NonceVerification.Recommended
$per_page      = in_array( $per_page, $allowed_per_page, true ) ? $per_page : 20;
// phpcs:disable WordPress.Security.NonceVerification.Recommended
$current_page  = max( 1, absint( wp_unslash( $_GET['paged'] ?? '1' ) ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
$offset        = ( $current_page - 1 ) * $per_page;
$action_filter = sanitize_text_field( wp_unslash( $_GET['action_filter'] ?? '' ) );
$client_filter = sanitize_text_field( wp_unslash( $_GET['client_filter'] ?? '' ) );
$status_filter = sanitize_text_field( wp_unslash( $_GET['status_filter'] ?? '' ) );
$date_from     = sanitize_text_field( wp_unslash( $_GET['date_from'] ?? '' ) );
$date_to       = sanitize_text_field( wp_unslash( $_GET['date_to'] ?? '' ) );

$allowed_orderby = [ 'timestamp', 'action', 'mcp_server', 'status' ];
$orderby = in_array( sanitize_key( $_GET['orderby'] ?? '' ), $allowed_orderby, true ) ? sanitize_key( $_GET['orderby'] ) : 'timestamp'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
$order   = ( strtoupper( sanitize_text_field( wp_unslash( $_GET['order'] ?? '' ) ) ) === 'ASC' ) ? 'ASC' : 'DESC';
// phpcs:enable WordPress.Security.NonceVerification.Recommended

$where = []; $values = [];
if ( $action_filter ) { $where[] = 'action LIKE %s';        $values[] = '%' . $wpdb->esc_like( $action_filter ) . '%'; }
if ( $client_filter ) { $where[] = 'mcp_server = %s';       $values[] = $client_filter; }
if ( $status_filter ) { $where[] = 'status = %s';           $values[] = $status_filter; }
if ( $date_from )     { $where[] = 'DATE(timestamp) >= %s'; $values[] = $date_from; }
if ( $date_to )       { $where[] = 'DATE(timestamp) <= %s'; $values[] = $date_to; }

$where_sql   = $where ? 'WHERE ' . implode( ' AND ', $where ) : '';
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter
$count_sql   = "SELECT COUNT(*) FROM `{$table}` {$where_sql}";
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter
$data_sql    = "SELECT * FROM `{$table}` {$where_sql} ORDER BY `{$orderby}` {$order} LIMIT %d OFFSET %d";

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

$total_pages = max( 1, (int) ceil( $total / $per_page ) );

// Distinct clients for dropdown
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter
$distinct_clients = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT mcp_server FROM %i WHERE mcp_server != '' AND mcp_server != 'ByteCoreStack - MCP Connector for AI Tools' ORDER BY mcp_server", $table ) ) ?: [];

$has_filters = $action_filter || $client_filter || $status_filter || $date_from || $date_to;

// Summary strip (unfiltered).
$since_7d  = wp_date( 'Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS );
$since_24h = wp_date( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS );
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
$all_entries = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table ) );
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
$week_stats  = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) AS total, SUM(status = 'success') AS ok FROM %i WHERE timestamp >= %s", $table, $since_7d ), ARRAY_A );
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
$errors_24h  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE status = 'error' AND timestamp >= %s", $table, $since_24h ) );
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
$top_client  = $wpdb->get_row( $wpdb->prepare( "SELECT mcp_server, COUNT(*) AS cnt FROM %i WHERE timestamp >= %s AND mcp_server != '' AND mcp_server != 'ByteCoreStack - MCP Connector for AI Tools' GROUP BY mcp_server ORDER BY cnt DESC LIMIT 1", $table, $since_7d ), ARRAY_A );
$week_total  = (int) ( $week_stats['total'] ?? 0 );
$week_rate   = $week_total > 0 ? (int) round( (int) $week_stats['ok'] / $week_total * 100 ) : null;
$today_date  = wp_date( 'Y-m-d' );
$quick       = $status_filter ? $status_filter : ( ( $date_from === $today_date && $date_to === $today_date ) ? 'today' : ( $has_filters ? '' : 'all' ) );

$undo_states = \BCS_MCP\MCP\Undo_Store::states_for_logs( wp_list_pluck( (array) $logs, 'id' ) );

/** Short, human-readable failure reason stored with an entry, if any. */
$log_reason = static function ( $log ) {
    if ( 'error' !== ( $log['status'] ?? '' ) || empty( $log['response_data'] ) ) { return ''; }
    $data = json_decode( (string) $log['response_data'], true );
    if ( ! is_array( $data ) ) { return ''; }
    $reason = $data['reason'] ?? $data['error'] ?? $data['message'] ?? '';
    if ( is_array( $reason ) ) { $reason = $reason['message'] ?? ''; }
    $reason = wp_strip_all_tags( (string) $reason );
    return mb_strlen( $reason ) > 110 ? mb_substr( $reason, 0, 107 ) . '…' : $reason;
};
?>

<div class="bcsmcp-wrap bcsmcp-wrap--activity">
    <div class="bcsmcp-page-header">
        <div class="bcsmcp-page-header__left">
            <h1 class="bcsmcp-page-title">
                <svg width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/></svg>
                <?php esc_html_e( 'Activity', 'bcs-mcp-manager' ); ?>
            </h1>
            <span class="bcsmcp-badge bcsmcp-badge--info" id="bcsmcp-log-count"><?php echo esc_html( number_format_i18n( $total ) ); ?> <?php esc_html_e( 'entries', 'bcs-mcp-manager' ); ?></span>
        </div>
        <div class="bcsmcp-page-header__actions">
            <button class="bcsmcp-btn bcsmcp-btn-secondary bcsmcp-btn-sm<?php echo $total === 0 ? ' bcsmcp-btn--disabled' : ''; ?>" id="bcsmcp-export-logs"
                data-nonce="<?php echo esc_attr( wp_create_nonce( 'bcs_mcp_admin' ) ); ?>"
                <?php disabled( $total === 0 ); ?>>
                <svg width="15" height="15" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M12 10v6m0 0l-3-3m3 3l3-3m2 8H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/></svg>
                <?php esc_html_e( 'Export CSV', 'bcs-mcp-manager' ); ?>
            </button>
            <?php include __DIR__ . '/partials/theme-toggle.php'; ?>
        </div>
    </div>

    <?php $active_page = 'bcs-mcp-logs'; include __DIR__ . '/partials/page-nav.php'; ?>

    <div id="bcsmcp-save-notice" class="bcsmcp-notice bcsmcp-notice--success" role="status" aria-live="polite" hidden></div>

    <!-- Summary -->
    <div class="bcsmcp-log-summary">
        <div class="bcsmcp-log-stat">
            <span class="bcsmcp-log-stat__icon" style="--card-color:#2f6fd6"><svg width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/></svg></span>
            <span class="bcsmcp-log-stat__text"><strong><?php echo esc_html( number_format_i18n( $all_entries ) ); ?></strong><small><?php esc_html_e( 'Saved entries', 'bcs-mcp-manager' ); ?></small></span>
        </div>
        <div class="bcsmcp-log-stat">
            <span class="bcsmcp-log-stat__icon" style="--card-color:#08875a"><svg width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg></span>
            <span class="bcsmcp-log-stat__text"><strong><?php echo null === $week_rate ? '—' : esc_html( $week_rate . '%' ); ?></strong><small><?php esc_html_e( 'Success rate, 7 days', 'bcs-mcp-manager' ); ?></small></span>
        </div>
        <div class="bcsmcp-log-stat<?php echo $errors_24h ? ' is-alert' : ''; ?>">
            <span class="bcsmcp-log-stat__icon" style="--card-color:#d22c3c"><svg width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path stroke-linecap="round" d="M12 8v4m0 4h.01"/></svg></span>
            <span class="bcsmcp-log-stat__text"><strong><?php echo esc_html( number_format_i18n( $errors_24h ) ); ?></strong><small><?php esc_html_e( 'Errors, last 24 hours', 'bcs-mcp-manager' ); ?></small></span>
        </div>
        <div class="bcsmcp-log-stat">
            <span class="bcsmcp-log-stat__icon" style="--card-color:#6d4bd1"><svg width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="4" width="18" height="12" rx="2"/><path stroke-linecap="round" stroke-linejoin="round" d="M8 20h8m-4-4v4"/></svg></span>
            <span class="bcsmcp-log-stat__text"><strong><?php echo $top_client ? esc_html( $top_client['mcp_server'] ) : '—'; ?></strong><small><?php esc_html_e( 'Most active client, 7 days', 'bcs-mcp-manager' ); ?></small></span>
        </div>
    </div>

    <!-- Filters -->
    <div class="bcsmcp-card bcsmcp-filter-card">
        <div class="bcsmcp-quick-filters" role="group" aria-label="<?php esc_attr_e( 'Quick filters', 'bcs-mcp-manager' ); ?>" data-today="<?php echo esc_attr( $today_date ); ?>">
            <button type="button" class="bcsmcp-quick-filter<?php echo 'all' === $quick ? ' is-active' : ''; ?>" data-quick="all"><?php esc_html_e( 'All activity', 'bcs-mcp-manager' ); ?></button>
            <button type="button" class="bcsmcp-quick-filter<?php echo 'success' === $quick ? ' is-active' : ''; ?>" data-quick="success"><span class="bcsmcp-quick-filter__dot is-ok"></span><?php esc_html_e( 'Succeeded', 'bcs-mcp-manager' ); ?></button>
            <button type="button" class="bcsmcp-quick-filter<?php echo 'error' === $quick ? ' is-active' : ''; ?>" data-quick="error"><span class="bcsmcp-quick-filter__dot is-err"></span><?php esc_html_e( 'Failed', 'bcs-mcp-manager' ); ?></button>
            <button type="button" class="bcsmcp-quick-filter<?php echo 'today' === $quick ? ' is-active' : ''; ?>" data-quick="today"><?php esc_html_e( 'Today', 'bcs-mcp-manager' ); ?></button>
        </div>
        <div class="bcsmcp-filter-heading">
            <strong><?php esc_html_e( 'Find activity', 'bcs-mcp-manager' ); ?></strong>
            <span><?php esc_html_e( 'Search by tool, client, status, or date.', 'bcs-mcp-manager' ); ?></span>
        </div>
        <form method="GET" id="bcsmcp-log-filter-form">
            <input type="hidden" name="page" value="bcs-mcp-logs">
            <div class="bcsmcp-filter-grid">
                <div class="bcsmcp-filter-field bcsmcp-filter-field--search">
                    <label class="bcsmcp-filter-label" for="bcsmcp-log-search"><?php esc_html_e( 'Tool name', 'bcs-mcp-manager' ); ?></label>
                    <div class="bcsmcp-search-wrap">
                        <svg class="bcsmcp-search-icon" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><circle cx="11" cy="11" r="8"/><path stroke-linecap="round" stroke-linejoin="round" d="M21 21l-4.35-4.35"/></svg>
                        <input type="text" id="bcsmcp-log-search" name="action_filter" value="<?php echo esc_attr( $action_filter ); ?>" placeholder="<?php esc_attr_e( 'e.g. wp_get_posts', 'bcs-mcp-manager' ); ?>" class="bcsmcp-input bcsmcp-input--sm bcsmcp-search-input" autocomplete="off">
                        <button type="button" class="bcsmcp-search-clear" id="bcsmcp-search-clear" aria-label="<?php esc_attr_e( 'Clear search', 'bcs-mcp-manager' ); ?>" <?php echo $action_filter ? '' : 'hidden'; ?>>
                            <svg width="12" height="12" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/></svg>
                        </button>
                        <span class="bcsmcp-search-spinner" hidden>
                            <svg width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" class="bcsmcp-spin"><path stroke-linecap="round" d="M12 2a10 10 0 0 1 10 10"/></svg>
                        </span>
                    </div>
                </div>
                <div class="bcsmcp-filter-field">
                    <label class="bcsmcp-filter-label" for="bcsmcp-client-filter"><?php esc_html_e( 'Client', 'bcs-mcp-manager' ); ?></label>
                    <select id="bcsmcp-client-filter" name="client_filter" class="bcsmcp-filter-select">
                        <option value=""><?php esc_html_e( 'All clients', 'bcs-mcp-manager' ); ?></option>
                        <?php foreach ( $distinct_clients as $c ) : ?>
                        <option value="<?php echo esc_attr( $c ); ?>" <?php selected( $client_filter, $c ); ?>><?php echo esc_html( $c ); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="bcsmcp-filter-field">
                    <label class="bcsmcp-filter-label" for="bcsmcp-status-filter"><?php esc_html_e( 'Status', 'bcs-mcp-manager' ); ?></label>
                    <select id="bcsmcp-status-filter" name="status_filter" class="bcsmcp-filter-select">
                        <option value=""><?php esc_html_e( 'All', 'bcs-mcp-manager' ); ?></option>
                        <option value="success" <?php selected( $status_filter, 'success' ); ?>><?php esc_html_e( 'Success', 'bcs-mcp-manager' ); ?></option>
                        <option value="error"   <?php selected( $status_filter, 'error' ); ?>><?php esc_html_e( 'Error', 'bcs-mcp-manager' ); ?></option>
                    </select>
                </div>
                <div class="bcsmcp-filter-field">
                    <label class="bcsmcp-filter-label" for="bcsmcp-date-from"><?php esc_html_e( 'From', 'bcs-mcp-manager' ); ?></label>
                    <div class="bcsmcp-date-wrap">
                        <input type="date" id="bcsmcp-date-from" name="date_from" value="<?php echo esc_attr( $date_from ); ?>" class="bcsmcp-filter-date">
                        <svg class="bcsmcp-date-icon" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><rect x="3" y="4" width="18" height="18" rx="2"/><path stroke-linecap="round" d="M16 2v4M8 2v4M3 10h18"/></svg>
                    </div>
                </div>
                <div class="bcsmcp-filter-field">
                    <label class="bcsmcp-filter-label" for="bcsmcp-date-to"><?php esc_html_e( 'To', 'bcs-mcp-manager' ); ?></label>
                    <div class="bcsmcp-date-wrap">
                        <input type="date" id="bcsmcp-date-to" name="date_to" value="<?php echo esc_attr( $date_to ); ?>" class="bcsmcp-filter-date">
                        <svg class="bcsmcp-date-icon" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><rect x="3" y="4" width="18" height="18" rx="2"/><path stroke-linecap="round" d="M16 2v4M8 2v4M3 10h18"/></svg>
                    </div>
                </div>
                <div class="bcsmcp-filter-field bcsmcp-filter-field--actions">
                    <span class="bcsmcp-filter-label">&nbsp;</span>
                    <?php if ( $has_filters ) : ?>
                    <a href="<?php echo esc_url( admin_url( 'admin.php?page=bcs-mcp-logs' ) ); ?>" class="bcsmcp-btn bcsmcp-btn-ghost bcsmcp-btn-sm" id="bcsmcp-clear-filters">
                        <svg width="13" height="13" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/></svg>
                        <?php esc_html_e( 'Clear', 'bcs-mcp-manager' ); ?>
                    </a>
                    <?php endif; ?>
                </div>
            </div>
        </form>
    </div>

    <!-- Bulk-delete bar (shown via JS when rows are checked) -->
    <div id="bcsmcp-bulk-bar" class="bcsmcp-bulk-bar" hidden>
        <span id="bcsmcp-bulk-count" class="bcsmcp-bulk-bar__count">0 selected</span>
        <button class="bcsmcp-btn bcsmcp-btn-danger bcsmcp-btn-sm" id="bcsmcp-bulk-delete">
            <svg width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/></svg>
            <?php esc_html_e( 'Delete selected', 'bcs-mcp-manager' ); ?>
        </button>
        <button class="bcsmcp-btn bcsmcp-btn-ghost bcsmcp-btn-sm" id="bcsmcp-bulk-cancel"><?php esc_html_e( 'Cancel', 'bcs-mcp-manager' ); ?></button>
    </div>

    <div class="bcsmcp-card bcsmcp-log-card">
        <div class="bcsmcp-card-header bcsmcp-log-card__header">
            <div>
                <h2 class="bcsmcp-card-title"><?php esc_html_e( 'Tool activity', 'bcs-mcp-manager' ); ?></h2>
                <p class="bcsmcp-card-desc"><?php esc_html_e( 'Review what each client requested and open an entry for its details.', 'bcs-mcp-manager' ); ?></p>
            </div>
            <span class="bcsmcp-log-card__retention"><?php esc_html_e( 'Saved for 90 days', 'bcs-mcp-manager' ); ?></span>
        </div>
        <div id="bcsmcp-logs-results">
        <?php if ( empty( $logs ) ) : ?>
            <div class="bcsmcp-empty-state">
                <svg width="40" height="40" fill="none" stroke="currentColor" stroke-width="1.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/></svg>
                <?php if ( $has_filters ) : ?>
                <p><?php esc_html_e( 'No results match your filters.', 'bcs-mcp-manager' ); ?> <a href="#" id="bcsmcp-clear-filters"><?php esc_html_e( 'Clear filters', 'bcs-mcp-manager' ); ?></a></p>
                <?php else : ?>
                <p><?php esc_html_e( 'No activity logged yet.', 'bcs-mcp-manager' ); ?></p>
                <?php endif; ?>
            </div>
        <?php else : ?>
            <div class="bcsmcp-table-wrap">
                <table class="bcsmcp-table bcsmcp-log-table" id="bcsmcp-log-table">
                    <thead class="bcsmcp-sticky-head">
                        <tr>
                            <th class="bcsmcp-col-check"><input type="checkbox" id="bcsmcp-check-all" class="bcsmcp-checkbox" title="Select all"></th>
                            <?php
                            $cols = [
                                'timestamp' => __( 'Time', 'bcs-mcp-manager' ),
                                'action'    => __( 'Tool / Action', 'bcs-mcp-manager' ),
                                'mcp_server'=> __( 'Client', 'bcs-mcp-manager' ),
                                'status'    => __( 'Status', 'bcs-mcp-manager' ),
                            ];
                            foreach ( $cols as $col_key => $col_label ) :
                                $is_sorted = $orderby === $col_key;
                                $next_order = ( $is_sorted && $order === 'ASC' ) ? 'DESC' : 'ASC';
                                $sort_url   = add_query_arg( array_merge( [ 'page' => 'bcs-mcp-logs', 'orderby' => $col_key, 'order' => $next_order ], array_filter( [ 'action_filter' => $action_filter, 'client_filter' => $client_filter, 'status_filter' => $status_filter, 'date_from' => $date_from, 'date_to' => $date_to ] ) ), admin_url( 'admin.php' ) );
                            ?>
                            <th class="bcsmcp-th-sort <?php echo $is_sorted ? 'is-sorted' : ''; ?>"
                                data-col="<?php echo esc_attr( $col_key ); ?>"
                                data-order="<?php echo esc_attr( $is_sorted ? $order : '' ); ?>">
                                <a href="<?php echo esc_url( $sort_url ); ?>" class="bcsmcp-sort-link">
                                    <?php echo esc_html( $col_label ); ?>
                                    <span class="bcsmcp-sort-icon">
                                        <?php if ( $is_sorted && $order === 'ASC' ) : ?>
                                        <svg width="10" height="10" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M5 15l7-7 7 7"/></svg>
                                        <?php elseif ( $is_sorted ) : ?>
                                        <svg width="10" height="10" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7"/></svg>
                                        <?php else : ?>
                                        <svg width="10" height="10" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" style="opacity:.35"><path stroke-linecap="round" stroke-linejoin="round" d="M7 16V4m0 0L3 8m4-4l4 4M17 8v12m0 0l4-4m-4 4l-4-4"/></svg>
                                        <?php endif; ?>
                                    </span>
                                </a>
                            </th>
                            <?php endforeach; ?>
                            <th><?php esc_html_e( 'Actions', 'bcs-mcp-manager' ); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ( $logs as $log ) :
                            $client      = $log['mcp_server'] ?: 'Unknown';
                            $client_disp = ( $client === 'ByteCoreStack - MCP Connector for AI Tools' ) ? 'Unknown' : $client;
                            $ct_color    = $client_colors[ $client_disp ] ?? '#7e8fa6';
                            $status      = $log['status'];
                            $badge_type  = 'success' === $status ? 'success' : ( 'error' === $status ? 'danger' : 'info' );
                        ?>
                            <tr data-id="<?php echo esc_attr( $log['id'] ); ?>">
                                <td class="bcsmcp-col-check"><input type="checkbox" class="bcsmcp-checkbox bcsmcp-row-check" value="<?php echo esc_attr( $log['id'] ); ?>"></td>
                                <td class="bcsmcp-table-time">
                                    <div class="bcsmcp-log-time">
                                        <?php /* translators: %s: human-readable time difference, e.g. "5 hours". */ ?>
                                        <strong><?php printf( esc_html__( '%s ago', 'bcs-mcp-manager' ), esc_html( \BCS_MCP\Log_Time::ago( $log['timestamp'] ) ) ); ?></strong>
                                        <span><?php echo esc_html( \BCS_MCP\Log_Time::format( $log['timestamp'], 'M j, Y · H:i:s' ) ); ?></span>
                                    </div>
                                </td>
                                <td>
                                    <div class="bcsmcp-log-tool">
                                        <code class="bcsmcp-code"><?php echo esc_html( $log['action'] ); ?></code>
                                        <?php $reason = $log_reason( $log ); if ( $reason ) : ?>
                                        <span class="bcsmcp-log-reason" title="<?php echo esc_attr( $reason ); ?>"><?php echo esc_html( $reason ); ?></span>
                                        <?php endif; ?>
                                    </div>
                                </td>
                                <td><span class="bcsmcp-client-tag" style="--ct-color:<?php echo esc_attr( $ct_color ); ?>"><?php echo esc_html( $client_disp ); ?></span></td>
                                <td><span class="bcsmcp-status-pill is-<?php echo esc_attr( $badge_type ); ?>"><?php echo esc_html( 'success' === $status ? __( 'Success', 'bcs-mcp-manager' ) : ( 'error' === $status ? __( 'Error', 'bcs-mcp-manager' ) : ucfirst( $status ) ) ); ?></span></td>
                                <?php
                                $undo_state = $undo_states[ (int) $log['id'] ] ?? null;
                                $log_data   = $log;
                                $log_data['unix'] = \BCS_MCP\Log_Time::to_unix( $log['timestamp'] );
                                if ( $undo_state ) { $log_data['undo_state'] = $undo_state['state']; $log_data['undo_expires_at'] = $undo_state['expires_at']; $log_data['undo_expires_local'] = $undo_state['expires_local']; }
                                ?>
                                <td class="bcsmcp-log-actions">
                                    <button type="button" class="bcsmcp-btn bcsmcp-activity-action bcsmcp-log-view"
                                            data-log="<?php echo esc_attr( wp_json_encode( $log_data ) ); ?>">
                                        <svg width="13" height="13" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M2.036 12.322a1.012 1.012 0 010-.639C3.423 7.51 7.36 4.5 12 4.5c4.638 0 8.573 3.007 9.963 7.178.07.207.07.431 0 .639C20.577 16.49 16.64 19.5 12 19.5c-4.638 0-8.573-3.007-9.963-7.178z"/><path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/></svg>
                                        <?php esc_html_e( 'View', 'bcs-mcp-manager' ); ?>
                                    </button>
                                    <?php if ( $undo_state && 'available' === $undo_state['state'] ) : ?>
                                    <?php /* translators: %s: date and time until which the change can be undone. */ ?>
                                    <button type="button" class="bcsmcp-btn bcsmcp-log-undo" data-log-id="<?php echo esc_attr( $log['id'] ); ?>" title="<?php echo esc_attr( sprintf( __( 'Can be undone until %s', 'bcs-mcp-manager' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), strtotime( $undo_state['expires_at'] . ' UTC' ) ) ) ); ?>">
                                        <svg width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M9 14 4 9l5-5"/><path stroke-linecap="round" stroke-linejoin="round" d="M4 9h10.5a5.5 5.5 0 0 1 0 11H11"/></svg>
                                        <?php esc_html_e( 'Undo', 'bcs-mcp-manager' ); ?>
                                    </button>
                                    <?php elseif ( $undo_state && 'used' === $undo_state['state'] ) : ?>
                                    <span class="bcsmcp-undo-done"><?php esc_html_e( 'Undone', 'bcs-mcp-manager' ); ?></span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <div class="bcsmcp-pagination-bar">
                <div class="bcsmcp-per-page">
                    <label for="bcsmcp-per-page"><?php esc_html_e( 'Show', 'bcs-mcp-manager' ); ?></label>
                    <select id="bcsmcp-per-page" class="bcsmcp-filter-select bcsmcp-filter-select--sm">
                        <?php foreach ( $allowed_per_page as $pp ) : ?>
                        <option value="<?php echo esc_attr( $pp ); ?>" <?php selected( $per_page, $pp ); ?>><?php echo esc_html( $pp ); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <span><?php esc_html_e( 'per page', 'bcs-mcp-manager' ); ?></span>
                </div>
                <?php if ( $total_pages > 1 ) : ?>
                <div class="bcsmcp-pagination">
                    <?php
                    $base_args = array_filter( [ 'page' => 'bcs-mcp-logs', 'action_filter' => $action_filter, 'client_filter' => $client_filter, 'status_filter' => $status_filter, 'date_from' => $date_from, 'date_to' => $date_to, 'orderby' => $orderby !== 'timestamp' ? $orderby : '', 'order' => $order !== 'DESC' ? $order : '', 'per_page' => $per_page !== 20 ? $per_page : '' ] );

                    // Build page list: always show first/last 2 + window of ±2 around current; null = ellipsis.
                    $pages_to_show = [];
                    for ( $p = 1; $p <= $total_pages; $p++ ) {
                        if ( $p <= 2 || $p > $total_pages - 2 || abs( $p - $current_page ) <= 2 ) {
                            $pages_to_show[] = $p;
                        }
                    }
                    $with_ellipsis = [];
                    $prev = null;
                    foreach ( $pages_to_show as $p ) {
                        if ( $prev !== null && $p - $prev > 1 ) {
                            $with_ellipsis[] = null;
                        }
                        $with_ellipsis[] = $p;
                        $prev = $p;
                    }

                    foreach ( $with_ellipsis as $p ) :
                        if ( $p === null ) : ?>
                            <span class="bcsmcp-pagination__ellipsis">&hellip;</span>
                        <?php else :
                            $url     = add_query_arg( array_merge( $base_args, [ 'paged' => $p ] ), admin_url( 'admin.php' ) );
                            $current = $p === $current_page ? ' bcsmcp-pagination__item--active' : '';
                            ?>
                            <a href="<?php echo esc_url( $url ); ?>" class="bcsmcp-pagination__item<?php echo esc_attr( $current ); ?>" data-page="<?php echo esc_attr( $p ); ?>">
                                <?php echo esc_html( $p ); ?>
                            </a>
                        <?php endif;
                    endforeach; ?>
                </div>
                <?php endif; ?>
            </div>
        <?php endif; ?>
        </div><!-- #bcsmcp-logs-results -->
    </div>
    <details class="bcsmcp-danger-zone">
        <summary><?php esc_html_e( 'Manage saved activity', 'bcs-mcp-manager' ); ?></summary>
        <div class="bcsmcp-danger-zone__body">
            <p><?php esc_html_e( 'Logs are kept for 90 days. Clearing them removes all saved activity entries.', 'bcs-mcp-manager' ); ?></p>
            <button class="bcsmcp-btn bcsmcp-btn-danger bcsmcp-btn-sm" id="bcsmcp-clear-logs" data-nonce="<?php echo esc_attr( wp_create_nonce( 'bcs_mcp_admin' ) ); ?>"><?php esc_html_e( 'Clear all activity', 'bcs-mcp-manager' ); ?></button>
        </div>
    </details>
</div>

<!-- Log Detail Modal -->
<div id="bcsmcp-log-modal" class="bcsmcp-modal" role="dialog" aria-modal="true" aria-labelledby="bcsmcp-log-modal-title" hidden>
    <div class="bcsmcp-modal__backdrop"></div>
    <div class="bcsmcp-modal__dialog">
        <div class="bcsmcp-modal__header">
            <h3 id="bcsmcp-log-modal-title" class="bcsmcp-modal__title"><?php esc_html_e( 'Log Entry Details', 'bcs-mcp-manager' ); ?></h3>
            <button class="bcsmcp-modal__close" id="bcsmcp-log-modal-close" aria-label="<?php esc_attr_e( 'Close', 'bcs-mcp-manager' ); ?>">
                <svg width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/></svg>
            </button>
        </div>
        <div class="bcsmcp-modal__body" id="bcsmcp-log-modal-body">
        </div>
    </div>
</div>
