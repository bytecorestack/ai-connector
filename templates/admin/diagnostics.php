<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound

$settings = get_option( 'bcs_mcp_settings', [] );
$enabled  = ! empty( $settings['enabled'] );
$mcp_url  = rest_url( 'bcs-mcp/v1/mcp' );

$check_items = [
    [ 'label' => __( 'Server enabled', 'bcs-mcp-manager' ),           'detail' => __( 'The toggle in Settings.', 'bcs-mcp-manager' ) ],
    [ 'label' => __( 'HTTPS', 'bcs-mcp-manager' ),                    'detail' => __( 'Required by OAuth and most AI clients.', 'bcs-mcp-manager' ) ],
    [ 'label' => __( 'Pretty permalinks', 'bcs-mcp-manager' ),        'detail' => __( 'Plain permalinks can make REST routes unreliable.', 'bcs-mcp-manager' ) ],
    [ 'label' => __( 'OAuth discovery reachable', 'bcs-mcp-manager' ), 'detail' => __( 'Confirms rewrite rules were flushed and nothing is blocking the request before it reaches WordPress.', 'bcs-mcp-manager' ) ],
    [ 'label' => __( 'Security plugin firewall settings', 'bcs-mcp-manager' ), 'detail' => __( 'Flags Wordfence, All In One WP Security, and similar plugins whose firewall can block AI clients even when every other check passes.', 'bcs-mcp-manager' ) ],
    [ 'label' => __( 'Active AI client sessions', 'bcs-mcp-manager' ), 'detail' => __( 'Whether any AI client currently holds a valid session — separate from whether the server is merely reachable.', 'bcs-mcp-manager' ) ],
];

$status_icons = [
    'pass' => '<svg width="13" height="13" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg>',
    'warn' => '<svg width="13" height="13" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/></svg>',
    'fail' => '<svg width="13" height="13" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/></svg>',
];

// Show the last saved test result on load; the button re-runs it live via AJAX.
$last_test = get_option( 'bcs_mcp_last_test' );
$has_last_test = ! empty( $last_test['checks'] ) && is_array( $last_test['checks'] );

// Clients that currently hold a valid session — the actual "is anyone
// connected right now" answer, independent of the config checks above.
$active_clients = \BCS_MCP\MCP\Server::get_active_clients_with_activity();
$client_colors  = [ 'Claude' => '#4f8ef7', 'ChatGPT' => '#10b981', 'Cursor' => '#a855f7', 'Windsurf' => '#0ea5e9', 'Gemini' => '#f59e0b', 'Copilot' => '#f97316', 'Unknown' => '#6b7280' ];
?>

<div class="bcsmcp-wrap">
    <div class="bcsmcp-page-header">
        <div class="bcsmcp-page-header__left">
            <h1 class="bcsmcp-page-title">
                <svg width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M13 10V3L4 14h7v7l9-11h-7z"/></svg>
                <?php esc_html_e( 'Connection Test', 'bcs-mcp-manager' ); ?>
            </h1>
            <span class="bcsmcp-version-badge">v<?php echo esc_html( BCS_MCP_VERSION ); ?></span>
        </div>
        <div class="bcsmcp-page-header__actions">
            <span class="bcsmcp-server-status <?php echo $enabled ? 'is-online' : 'is-offline'; ?>">
                <span class="bcsmcp-status-dot"></span>
                <?php echo $enabled ? esc_html__( 'Server Online', 'bcs-mcp-manager' ) : esc_html__( 'Server Offline', 'bcs-mcp-manager' ); ?>
            </span>
            <?php include __DIR__ . '/partials/theme-toggle.php'; ?>
        </div>
    </div>

    <div class="bcsmcp-dash-body">

        <div class="bcsmcp-activity-tools-row">

        <div class="bcsmcp-card">
            <div class="bcsmcp-card-header bcsmcp-diag-header">
                <div>
                    <h2 class="bcsmcp-card-title">
                        <svg width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M13.828 10.172a4 4 0 00-5.656 0l-4 4a4 4 0 105.656 5.656l1.102-1.101m-.758-4.899a4 4 0 005.656 0l4-4a4 4 0 00-5.656-5.656l-1.1 1.1"/></svg>
                        <?php esc_html_e( 'Run Diagnostics', 'bcs-mcp-manager' ); ?>
                    </h2>
                    <p class="bcsmcp-card-desc"><?php esc_html_e( 'One click checks whether an AI client can actually reach this site right now, and tells you exactly what to fix if not.', 'bcs-mcp-manager' ); ?></p>
                </div>
                <button type="button" id="bcsmcp-test-connection" class="bcsmcp-btn bcsmcp-btn-primary">
                    <svg width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M13 10V3L4 14h7v7l9-11h-7z"/></svg>
                    <span id="bcsmcp-test-connection-label">
                        <?php echo $has_last_test ? esc_html__( 'Re-test Connection', 'bcs-mcp-manager' ) : esc_html__( 'Test Connection', 'bcs-mcp-manager' ); ?>
                    </span>
                </button>
            </div>
            <div class="bcsmcp-card-body">
                <div id="bcsmcp-test-results" class="bcsmcp-test-results" <?php echo $has_last_test ? '' : 'hidden'; ?>>
                    <?php if ( $has_last_test ) : ?>
                        <ul class="bcsmcp-test-list">
                            <?php foreach ( $last_test['checks'] as $c ) :
                                $status = in_array( $c['status'] ?? '', [ 'pass', 'warn', 'fail' ], true ) ? $c['status'] : 'warn';
                            ?>
                            <li class="bcsmcp-test-item bcsmcp-test-item--<?php echo esc_attr( $status ); ?>">
                                <span class="bcsmcp-test-item__icon"><?php echo $status_icons[ $status ]; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static inline SVG, not user input. ?></span>
                                <span class="bcsmcp-test-item__body"><strong><?php echo esc_html( $c['label'] ?? '' ); ?></strong><span><?php echo esc_html( $c['detail'] ?? '' ); ?></span></span>
                            </li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                </div>
                <p id="bcsmcp-test-timestamp" class="bcsmcp-help bcsmcp-test-timestamp" <?php echo ( $has_last_test && ! empty( $last_test['timestamp_display'] ) ) ? '' : 'hidden'; ?>>
                    <?php if ( $has_last_test && ! empty( $last_test['timestamp_display'] ) ) : ?>
                        <?php echo esc_html__( 'Last tested:', 'bcs-mcp-manager' ) . ' ' . esc_html( $last_test['timestamp_display'] ); ?>
                    <?php endif; ?>
                </p>
            </div>
            <details class="bcsmcp-diag-details">
                <summary><?php esc_html_e( 'What does this check?', 'bcs-mcp-manager' ); ?></summary>
                <ul class="bcsmcp-diag-checklist">
                    <?php foreach ( $check_items as $item ) : ?>
                    <li><strong><?php echo esc_html( $item['label'] ); ?></strong> — <?php echo esc_html( $item['detail'] ); ?></li>
                    <?php endforeach; ?>
                </ul>
            </details>
        </div>

        <div class="bcsmcp-card">
            <div class="bcsmcp-card-header">
                <div>
                    <h2 class="bcsmcp-card-title">
                        <svg width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M13.828 10.172a4 4 0 00-5.656 0l-4 4a4 4 0 105.656 5.656l1.102-1.101m-.758-4.899a4 4 0 005.656 0l4-4a4 4 0 00-5.656-5.656l-1.1 1.1"/></svg>
                        <?php esc_html_e( 'Connected AI Clients', 'bcs-mcp-manager' ); ?>
                        <?php if ( ! empty( $active_clients ) ) : ?>
                        <span class="bcsmcp-badge bcsmcp-badge--success" id="bcsmcp-connected-count"><?php echo esc_html( number_format_i18n( count( $active_clients ) ) ); ?></span>
                        <?php endif; ?>
                    </h2>
                    <p class="bcsmcp-card-desc"><?php esc_html_e( 'Clients currently holding a valid session token. Most AI clients don\'t tell your site when you remove the connector on their end — if you know one was removed, disconnect it here.', 'bcs-mcp-manager' ); ?></p>
                </div>
            </div>
            <div class="bcsmcp-card-body" style="padding:0" id="bcsmcp-connected-clients">
                <?php if ( empty( $active_clients ) ) : ?>
                    <div class="bcsmcp-empty-state" style="padding:32px 20px">
                        <svg width="32" height="32" fill="none" stroke="currentColor" stroke-width="1.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M18.364 5.636a9 9 0 010 12.728m-3.536-3.536a4 4 0 010-5.656M12 12h.01M6 12a6 6 0 1112 0 6 6 0 01-12 0z"/></svg>
                        <p><?php esc_html_e( 'No AI client is currently connected.', 'bcs-mcp-manager' ); ?></p>
                        <p class="bcsmcp-help"><?php esc_html_e( 'Connect Claude, ChatGPT, or another MCP-compatible client using the URL and credentials in Settings — it will show up here as soon as it authenticates.', 'bcs-mcp-manager' ); ?></p>
                    </div>
                <?php else : ?>
                    <?php foreach ( array_slice( $active_clients, 0, 4 ) as $ac ) :
                        $canon    = \BCS_MCP\MCP\Server::canonicalize_client_name( $ac['client_name'] );
                        $color    = $client_colors[ $canon ] ?? $client_colors['Unknown'];
                        $initials = strtoupper( substr( trim( $ac['client_name'] ), 0, 2 ) );

                        $last_seen_text = $ac['last_seen']
                            ? sprintf( /* translators: %s: relative time, e.g. "3 hours". */ esc_html__( '%s ago', 'bcs-mcp-manager' ), human_time_diff( strtotime( $ac['last_seen'] ) ) )
                            : esc_html__( 'no activity recorded', 'bcs-mcp-manager' );

                        $expires_in = strtotime( $ac['expires_at'] ) - time();
                        $expiry_text = $expires_in > 0
                            ? sprintf( /* translators: %s: relative time until session expiry, e.g. "2 days". */ esc_html__( 'Session expires in %s', 'bcs-mcp-manager' ), human_time_diff( time(), strtotime( $ac['expires_at'] ) ) )
                            : esc_html__( 'Session expired', 'bcs-mcp-manager' );
                    ?>
                    <div class="bcsmcp-connector-row" data-client-row data-client-id="<?php echo esc_attr( $ac['client_id'] ); ?>">
                        <div class="bcsmcp-connector-row__top">
                            <div class="bcsmcp-connector-row__icon is-active" style="background:<?php echo esc_attr( $color ); ?>;color:#fff"><?php echo esc_html( $initials ); ?></div>
                            <div class="bcsmcp-connector-row__name">
                                <?php echo esc_html( $ac['client_name'] ); ?>
                                <span class="bcsmcp-client-tag" style="--ct-color:<?php echo esc_attr( $color ); ?>"><?php echo esc_html( $canon ); ?></span>
                                <div class="bcsmcp-help" style="margin-top:2px">
                                    <?php
                                    printf(
                                        /* translators: 1: relative connected-since time, 2: relative last-activity time or "no activity recorded". */
                                        esc_html__( 'Connected %1$s ago · Last activity: %2$s', 'bcs-mcp-manager' ),
                                        esc_html( human_time_diff( strtotime( $ac['connected_at'] ) ) ),
                                        esc_html( $last_seen_text )
                                    );
                                    ?>
                                </div>
                                <div class="bcsmcp-connector-row__stats">
                                    <span>
                                        <?php
                                        /* translators: %s: number of tool calls made today. */
                                        printf( esc_html__( '%s today', 'bcs-mcp-manager' ), esc_html( number_format_i18n( $ac['calls_today'] ) ) );
                                        ?>
                                    </span>
                                    <span>
                                        <?php
                                        /* translators: %s: total number of tool calls ever made. */
                                        printf( esc_html__( '%s total calls', 'bcs-mcp-manager' ), esc_html( number_format_i18n( $ac['total_calls'] ) ) );
                                        ?>
                                    </span>
                                    <span><?php echo esc_html( $expiry_text ); ?></span>
                                </div>
                            </div>
                        </div>
                        <div class="bcsmcp-connector-row__status">
                            <a href="<?php echo esc_url( admin_url( 'admin.php?page=bcs-mcp-logs&client_filter=' . rawurlencode( $canon ) ) ); ?>" class="bcsmcp-btn bcsmcp-btn-secondary bcsmcp-btn-xs">
                                <svg width="13" height="13" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M2.036 12.322a1.012 1.012 0 010-.639C3.423 7.51 7.36 4.5 12 4.5c4.638 0 8.573 3.007 9.963 7.178.07.207.07.431 0 .639C20.577 16.49 16.64 19.5 12 19.5c-4.638 0-8.573-3.007-9.963-7.178z"/><path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/></svg>
                                <?php esc_html_e( 'View activity', 'bcs-mcp-manager' ); ?>
                            </a>
                            <button type="button" class="bcsmcp-btn bcsmcp-btn-danger bcsmcp-btn-xs bcsmcp-disconnect-client" data-client-id="<?php echo esc_attr( $ac['client_id'] ); ?>">
                                <?php esc_html_e( 'Disconnect', 'bcs-mcp-manager' ); ?>
                            </button>
                        </div>
                    </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>

        </div>

    </div>
</div>
