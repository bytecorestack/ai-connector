<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound

$settings = get_option( 'bcs_mcp_settings', [] );
$enabled  = ! empty( $settings['enabled'] );
$check_items = [
    [ 'label' => __( 'Server enabled', 'bcs-mcp-manager' ),           'detail' => __( 'The toggle in Settings.', 'bcs-mcp-manager' ) ],
    [ 'label' => __( 'HTTPS', 'bcs-mcp-manager' ),                    'detail' => __( 'Required by OAuth and most AI clients.', 'bcs-mcp-manager' ) ],
    [ 'label' => __( 'Pretty permalinks', 'bcs-mcp-manager' ),        'detail' => __( 'Plain permalinks can make REST routes unreliable.', 'bcs-mcp-manager' ) ],
    [ 'label' => __( 'OAuth discovery reachable', 'bcs-mcp-manager' ), 'detail' => __( 'Confirms rewrite rules were flushed and nothing is blocking the request before it reaches WordPress.', 'bcs-mcp-manager' ) ],
    [ 'label' => __( 'MCP endpoint reachable', 'bcs-mcp-manager' ), 'detail' => __( 'Confirms the MCP REST route returns its expected OAuth challenge to an unauthenticated request.', 'bcs-mcp-manager' ) ],
    [ 'label' => __( 'MCP URL accepts client POST requests', 'bcs-mcp-manager' ), 'detail' => __( 'Checks the request method AI apps use for tool calls and detects common firewall or REST API blocks.', 'bcs-mcp-manager' ) ],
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
$last_check_count = $has_last_test ? count( $last_test['checks'] ) : 0;
$last_pass_count = 0;
if ( $has_last_test ) {
    foreach ( $last_test['checks'] as $last_check ) {
        if ( 'pass' === ( $last_check['status'] ?? '' ) ) {
            $last_pass_count++;
        }
    }
}
$last_check_state = ! $has_last_test ? 'idle' : ( $last_pass_count === $last_check_count ? 'ready' : 'attention' );

?>

<div class="bcsmcp-wrap">
    <div class="bcsmcp-page-header">
        <div class="bcsmcp-page-header__left">
            <h1 class="bcsmcp-page-title">
                <svg width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M13 10V3L4 14h7v7l9-11h-7z"/></svg>
                <?php esc_html_e( 'Connection health', 'bcs-mcp-manager' ); ?>
            </h1>
            <span class="bcsmcp-version-badge">v<?php echo esc_html( BCS_MCP_VERSION ); ?></span>
        </div>
        <div class="bcsmcp-page-header__actions">
            <span class="bcsmcp-server-status <?php echo $enabled ? 'is-online' : 'is-offline'; ?>">
                <span class="bcsmcp-status-dot"></span>
                <?php echo $enabled ? esc_html__( 'Server enabled', 'bcs-mcp-manager' ) : esc_html__( 'Server disabled', 'bcs-mcp-manager' ); ?>
            </span>
            <?php include __DIR__ . '/partials/theme-toggle.php'; ?>
        </div>
    </div>

    <?php $active_page = 'bcs-mcp-diagnostics'; include __DIR__ . '/partials/page-nav.php'; ?>

    <?php
    $diag_pct = ( $has_last_test && $last_check_count > 0 ) ? (int) round( $last_pass_count / $last_check_count * 100 ) : 0;

    // Problems first: failures, then warnings, then passes.
    $grouped_checks = [ 'attention' => [], 'pass' => [] ];
    if ( $has_last_test ) {
        foreach ( $last_test['checks'] as $c ) {
            $c['status'] = in_array( $c['status'] ?? '', [ 'pass', 'warn', 'fail' ], true ) ? $c['status'] : 'warn';
            $grouped_checks[ 'pass' === $c['status'] ? 'pass' : 'attention' ][] = $c;
        }
        usort( $grouped_checks['attention'], fn( $a, $b ) => ( 'fail' === $b['status'] ) <=> ( 'fail' === $a['status'] ) );
    }
    $status_chip = [
        'pass' => __( 'Passed', 'bcs-mcp-manager' ),
        'warn' => __( 'Warning', 'bcs-mcp-manager' ),
        'fail' => __( 'Failed', 'bcs-mcp-manager' ),
    ];

    $allowlist_paths = [
        '/.well-known/oauth-protected-resource',
        '/.well-known/oauth-authorization-server',
        '/authorize',
        '/token',
        '/register',
        wp_parse_url( rest_url( 'bcs-mcp/v1/' ), PHP_URL_PATH ) . '*',
    ];
    $home_path      = untrailingslashit( (string) wp_parse_url( home_url(), PHP_URL_PATH ) );
    $allowlist_text = implode( "\n", array_map( function ( $path ) use ( $home_path ) {
        return 0 === strpos( $path, '/.well-known' ) || in_array( $path, [ '/authorize', '/token', '/register' ], true ) ? $home_path . $path : $path;
    }, $allowlist_paths ) );
    ?>
    <div class="bcsmcp-dash-body bcsmcp-diag-page">

        <!-- ── Status hero ── -->
        <section id="bcsmcp-diag-summary" class="bcsmcp-diag-hero is-<?php echo esc_attr( $last_check_state ); ?>" role="status" aria-live="polite">
            <div class="bcsmcp-diag-ring" style="--pct:<?php echo esc_attr( $diag_pct ); ?>" aria-hidden="true">
                <div class="bcsmcp-diag-ring__inner">
                    <strong id="bcsmcp-diag-pass-count"><?php echo $has_last_test ? esc_html( $last_pass_count ) : '—'; ?></strong>
                    <span><?php esc_html_e( 'of', 'bcs-mcp-manager' ); ?> <span id="bcsmcp-diag-total-count"><?php echo $has_last_test ? esc_html( $last_check_count ) : esc_html( count( $check_items ) ); ?></span></span>
                </div>
            </div>
            <div class="bcsmcp-diag-hero__body">
                <span id="bcsmcp-diag-state-label" class="bcsmcp-diag-state-pill is-<?php echo esc_attr( $last_check_state ); ?>">
                    <?php
                    if ( 'ready' === $last_check_state ) {
                        esc_html_e( 'Ready', 'bcs-mcp-manager' );
                    } elseif ( 'attention' === $last_check_state ) {
                        esc_html_e( 'Needs attention', 'bcs-mcp-manager' );
                    } else {
                        esc_html_e( 'Not tested', 'bcs-mcp-manager' );
                    }
                    ?>
                </span>
                <h2 class="bcsmcp-diag-hero__title"><?php esc_html_e( 'Can AI clients reach your site?', 'bcs-mcp-manager' ); ?></h2>
                <p id="bcsmcp-diag-status-text" class="bcsmcp-diag-hero__message">
                    <?php
                    if ( ! $has_last_test ) {
                        esc_html_e( 'Run a test to check that your site is ready for AI clients.', 'bcs-mcp-manager' );
                    } elseif ( 'ready' === $last_check_state ) {
                        esc_html_e( 'All checks passed.', 'bcs-mcp-manager' );
                    } else {
                        esc_html_e( 'Some checks need attention.', 'bcs-mcp-manager' );
                    }
                    ?>
                </p>
                <p id="bcsmcp-test-timestamp" class="bcsmcp-diag-hero__time" <?php echo ( $has_last_test && ! empty( $last_test['timestamp_display'] ) ) ? '' : 'hidden'; ?>>
                    <?php if ( $has_last_test && ! empty( $last_test['timestamp_display'] ) ) : ?>
                        <?php echo esc_html__( 'Last tested:', 'bcs-mcp-manager' ) . ' ' . esc_html( $last_test['timestamp_display'] ); ?>
                    <?php endif; ?>
                </p>
            </div>
            <div class="bcsmcp-diag-hero__actions">
                <button type="button" id="bcsmcp-test-connection" class="bcsmcp-btn bcsmcp-btn-primary">
                    <svg width="15" height="15" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M4 11a8 8 0 0 1 14-5l2 2M20 4v4h-4M20 13a8 8 0 0 1-14 5l-2-2M4 20v-4h4"/></svg>
                    <span id="bcsmcp-test-connection-label">
                        <?php echo $has_last_test ? esc_html__( 'Run test again', 'bcs-mcp-manager' ) : esc_html__( 'Run connection test', 'bcs-mcp-manager' ); ?>
                    </span>
                </button>
                <a class="bcsmcp-btn bcsmcp-btn-secondary" href="<?php echo esc_url( admin_url( 'admin.php?page=bcs-mcp-settings#bcsmcp-connection-wizard' ) ); ?>"><?php esc_html_e( 'Test from an AI app', 'bcs-mcp-manager' ); ?></a>
            </div>
        </section>

        <!-- ── Results ── -->
        <div class="bcsmcp-card bcsmcp-diag-results">
            <div class="bcsmcp-card-header bcsmcp-diag-results__header">
                <div>
                    <h2 class="bcsmcp-card-title">
                        <svg width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                        <?php esc_html_e( 'Check results', 'bcs-mcp-manager' ); ?>
                    </h2>
                    <p class="bcsmcp-card-desc"><?php esc_html_e( 'Problems are listed first, each with what it means and how to fix it.', 'bcs-mcp-manager' ); ?></p>
                </div>
            </div>
            <div class="bcsmcp-card-body">
                <div id="bcsmcp-test-results" class="bcsmcp-test-results">
                <?php if ( $has_last_test ) : ?>
                    <?php foreach ( [ 'attention' => __( 'Needs attention', 'bcs-mcp-manager' ), 'pass' => __( 'Passed', 'bcs-mcp-manager' ) ] as $group_key => $group_label ) :
                        if ( empty( $grouped_checks[ $group_key ] ) ) { continue; } ?>
                    <div class="bcsmcp-check-group bcsmcp-check-group--<?php echo esc_attr( $group_key ); ?>">
                        <h3 class="bcsmcp-check-group__title"><?php echo esc_html( $group_label ); ?> <span><?php echo esc_html( count( $grouped_checks[ $group_key ] ) ); ?></span></h3>
                        <ul class="bcsmcp-test-list">
                            <?php foreach ( $grouped_checks[ $group_key ] as $c ) : ?>
                            <li class="bcsmcp-test-item bcsmcp-test-item--<?php echo esc_attr( $c['status'] ); ?>">
                                <span class="bcsmcp-test-item__icon"><?php echo $status_icons[ $c['status'] ]; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static inline SVG, not user input. ?></span>
                                <span class="bcsmcp-test-item__body"><strong><?php echo esc_html( $c['label'] ?? '' ); ?></strong><span><?php echo esc_html( $c['detail'] ?? '' ); ?></span></span>
                                <span class="bcsmcp-test-item__chip"><?php echo esc_html( $status_chip[ $c['status'] ] ); ?></span>
                            </li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                    <?php endforeach; ?>
                <?php else : ?>
                    <div class="bcsmcp-diag-empty">
                        <span class="bcsmcp-diag-empty__icon" aria-hidden="true">?</span>
                        <strong><?php esc_html_e( 'No results yet', 'bcs-mcp-manager' ); ?></strong>
                        <span><?php esc_html_e( 'Run the connection test to see which checks pass and what needs attention.', 'bcs-mcp-manager' ); ?></span>
                    </div>
                <?php endif; ?>
                </div>
            </div>
        </div>

        <!-- ── Help cards ── -->
        <div class="bcsmcp-diag-help">
            <div class="bcsmcp-card">
                <div class="bcsmcp-card-header">
                    <h2 class="bcsmcp-card-title">
                        <svg width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path stroke-linecap="round" stroke-linejoin="round" d="M12 16v-4m0-4h.01"/></svg>
                        <?php esc_html_e( 'What the test covers', 'bcs-mcp-manager' ); ?>
                    </h2>
                    <p class="bcsmcp-card-desc"><?php esc_html_e( 'Each connection test runs these checks. Hover a check to see what it verifies.', 'bcs-mcp-manager' ); ?></p>
                </div>
                <div class="bcsmcp-card-body">
                    <ul class="bcsmcp-diag-covers">
                        <?php foreach ( $check_items as $item ) : ?>
                        <li title="<?php echo esc_attr( $item['detail'] ); ?>">
                            <svg width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg>
                            <span><?php echo esc_html( $item['label'] ); ?></span>
                            <span class="screen-reader-text"><?php echo esc_html( ' — ' . $item['detail'] ); ?></span>
                        </li>
                        <?php endforeach; ?>
                    </ul>
                    <p class="bcsmcp-diag-scope-note"><?php esc_html_e( 'Checks run from your own server. To confirm an outside AI app can connect, send a test call from Connect & settings.', 'bcs-mcp-manager' ); ?></p>
                </div>
            </div>
            <div class="bcsmcp-card bcsmcp-diag-allowlist">
                <div class="bcsmcp-card-header">
                    <h2 class="bcsmcp-card-title">
                        <svg width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M12 3l8 3v6c0 5-3.5 8-8 9-4.5-1-8-4-8-9V6l8-3z"/></svg>
                        <?php esc_html_e( 'Firewall allowlist', 'bcs-mcp-manager' ); ?>
                    </h2>
                    <p class="bcsmcp-card-desc"><?php esc_html_e( 'If a security plugin, host, or CDN blocks AI clients, allow these paths (GET, POST, DELETE and OPTIONS) and exclude them from page caching.', 'bcs-mcp-manager' ); ?></p>
                </div>
                <div class="bcsmcp-card-body">
                    <label class="screen-reader-text" for="bcsmcp-allowlist-paths"><?php esc_html_e( 'Paths to allowlist', 'bcs-mcp-manager' ); ?></label>
                    <textarea id="bcsmcp-allowlist-paths" class="bcsmcp-wizard-config bcsmcp-diag-allowlist__paths" rows="<?php echo esc_attr( count( $allowlist_paths ) ); ?>" readonly><?php echo esc_textarea( $allowlist_text ); ?></textarea>
                    <button type="button" class="bcsmcp-btn bcsmcp-btn-secondary bcsmcp-diag-copy" data-target="bcsmcp-allowlist-paths">
                        <svg width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><rect x="9" y="9" width="11" height="11" rx="2"/><path stroke-linecap="round" stroke-linejoin="round" d="M5 15V5a2 2 0 012-2h10"/></svg>
                        <span><?php esc_html_e( 'Copy paths', 'bcs-mcp-manager' ); ?></span>
                    </button>
                    <p class="bcsmcp-help"><?php esc_html_e( 'Also make sure POST requests to /register and /token are not redirected, for example by a trailing-slash rule.', 'bcs-mcp-manager' ); ?></p>
                </div>
            </div>
        </div>

    </div>
</div>
