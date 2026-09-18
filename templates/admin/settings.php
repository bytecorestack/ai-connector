<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound

$settings = get_option( 'bcs_mcp_settings', [] );
$enabled  = ! empty( $settings['enabled'] );
$mcp_url  = rest_url( 'bcs-mcp/v1/mcp' );

?>

<div class="bcsmcp-wrap">
    <div class="bcsmcp-page-header">
        <div class="bcsmcp-page-header__left">
            <h1 class="bcsmcp-page-title">
                <svg width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 002.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 001.065 2.572c1.756.426 1.756 2.924 0 3.35a1.724 1.724 0 00-1.066 2.573c.94 1.543-.826 3.31-2.37 2.37a1.724 1.724 0 00-2.572 1.065c-.426 1.756-2.924 1.756-3.35 0a1.724 1.724 0 00-2.573-1.066c-1.543.94-3.31-.826-2.37-2.37a1.724 1.724 0 00-1.065-2.572c-1.756-.426-1.756-2.924 0-3.35a1.724 1.724 0 001.066-2.573c-.94-1.543.826-3.31 2.37-2.37.996.608 2.296.07 2.572-1.065z"/><circle cx="12" cy="12" r="3"/></svg>
                <?php esc_html_e( 'ByteCoreStack - MCP Connector for AI Tools Settings', 'bcs-mcp-manager' ); ?>
            </h1>
            <span class="bcsmcp-version-badge">v<?php echo esc_html( BCS_MCP_VERSION ); ?></span>
        </div>
        <div class="bcsmcp-page-header__actions">
            <?php include __DIR__ . '/partials/theme-toggle.php'; ?>
        </div>
    </div>

    <div id="bcsmcp-save-notice" class="bcsmcp-notice bcsmcp-notice--success" hidden>
        <svg width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg>
        <?php esc_html_e( 'Settings saved successfully.', 'bcs-mcp-manager' ); ?>
    </div>

    <!-- ENABLE BANNER -->
    <div id="bcsmcp-enable-banner" class="bcsmcp-enable-banner <?php echo $enabled ? 'is-on' : 'is-off'; ?>">
        <div class="bcsmcp-enable-banner__info">
            <span class="bcsmcp-enable-banner__dot"></span>
            <div>
                <strong class="bcsmcp-enable-banner__title"><?php esc_html_e( 'MCP Server', 'bcs-mcp-manager' ); ?></strong>
                <p id="bcsmcp-enable-banner-desc" class="bcsmcp-enable-banner__desc">
                    <?php
                    echo $enabled
                        ? esc_html__( 'Enabled — your site is accepting AI client connections.', 'bcs-mcp-manager' )
                        : esc_html__( 'Disabled — turn this on so AI clients can connect to your site.', 'bcs-mcp-manager' );
                    ?>
                </p>
            </div>
        </div>
        <label class="bcsmcp-toggle bcsmcp-toggle--lg" for="bcsmcp-enabled">
            <input type="checkbox" id="bcsmcp-enabled" name="settings[enabled]" value="1" <?php checked( $enabled ); ?>>
            <span class="bcsmcp-toggle__track"></span>
        </label>
    </div>

    <div class="bcsmcp-settings-grid">

        <!-- LEFT COLUMN -->
        <div class="bcsmcp-settings-main">

            <!-- STATUS CARD -->
            <div class="bcsmcp-card">
                <div class="bcsmcp-card-header">
                    <h2 class="bcsmcp-card-title">
                        <svg width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><circle cx="12" cy="12" r="10"/><path stroke-linecap="round" stroke-linejoin="round" d="M12 8v4l3 3"/></svg>
                        <?php esc_html_e( 'Server Status', 'bcs-mcp-manager' ); ?>
                    </h2>
                </div>
                <div class="bcsmcp-card-body">
                    <div class="bcsmcp-field">
                        <label class="bcsmcp-label"><?php esc_html_e( 'MCP Endpoint URL', 'bcs-mcp-manager' ); ?></label>
                        <div class="bcsmcp-copy-group">
                            <input type="text" class="bcsmcp-input bcsmcp-input--mono" value="<?php echo esc_attr( $mcp_url ); ?>" readonly id="bcsmcp-mcp-url">
                            <button class="bcsmcp-btn bcsmcp-btn-secondary bcsmcp-copy-btn" data-target="bcsmcp-mcp-url">
                                <svg width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><rect x="9" y="9" width="13" height="13" rx="2"/><path stroke-linecap="round" d="M5 15H4a2 2 0 01-2-2V4a2 2 0 012-2h9a2 2 0 012 2v1"/></svg>
                            </button>
                        </div>
                        <p class="bcsmcp-help"><?php esc_html_e( 'Use this URL when adding the MCP server in Claude Desktop, Cursor, or other clients.', 'bcs-mcp-manager' ); ?></p>
                    </div>

                    <div class="bcsmcp-field" style="border-top:1px solid var(--bcsmcp-border);padding-top:16px;margin-top:4px">
                        <label class="bcsmcp-toggle" for="bcsmcp-require-confirmation">
                            <input type="checkbox" id="bcsmcp-require-confirmation" value="1" <?php checked( ! empty( $settings['require_confirmation_for_destructive'] ) ); ?>>
                            <span class="bcsmcp-toggle__track"></span>
                            <span class="bcsmcp-toggle__label">
                                <strong><?php esc_html_e( 'Require confirmation for destructive actions', 'bcs-mcp-manager' ); ?></strong>
                                <small><?php esc_html_e( 'Delete-type tool calls (posts, media, users, products, and similar) return a preview first and only run once the AI client resubmits the same call with confirm: true.', 'bcs-mcp-manager' ); ?></small>
                            </span>
                        </label>
                    </div>

                    <div class="bcsmcp-field" style="border-top:1px solid var(--bcsmcp-border);padding-top:16px;margin-top:4px">
                        <button type="button" id="bcsmcp-reset-oauth" class="bcsmcp-btn bcsmcp-btn-danger bcsmcp-btn-sm">
                            <svg width="13" height="13" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15"/></svg>
                            <?php esc_html_e( 'Reset OAuth State', 'bcs-mcp-manager' ); ?>
                        </button>
                        <p class="bcsmcp-help"><?php esc_html_e( 'Revokes all tokens and clears registered clients. Claude will need to reconnect.', 'bcs-mcp-manager' ); ?></p>
                    </div>
                </div>
            </div>

            <!-- SETUP GUIDES CARD -->
            <div class="bcsmcp-card">
                <div class="bcsmcp-card-header">
                    <h2 class="bcsmcp-card-title">
                        <svg width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M12 6.253v13m0-13C10.832 5.477 9.246 5 7.5 5S4.168 5.477 3 6.253v13C4.168 18.477 5.754 18 7.5 18s3.332.477 4.5 1.253m0-13C13.168 5.477 14.754 5 16.5 5c1.747 0 3.332.477 4.5 1.253v13C19.832 18.477 18.247 18 16.5 18c-1.746 0-3.332.477-4.5 1.253"/></svg>
                        <?php esc_html_e( 'Client Setup Guides', 'bcs-mcp-manager' ); ?>
                    </h2>
                </div>
                <div class="bcsmcp-card-body">
                    <div class="bcsmcp-guide-tabs">
                        <?php foreach ( [ 'Claude.ai' => 'claude-web', 'Claude Desktop' => 'claude-desktop', 'Cursor' => 'cursor', 'ChatGPT' => 'chatgpt' ] as $label => $tab ) : ?>
                            <button class="bcsmcp-guide-tab <?php echo $tab === 'claude-web' ? 'is-active' : ''; ?>" data-tab="<?php echo esc_attr( $tab ); ?>">
                                <?php echo esc_html( $label ); ?>
                            </button>
                        <?php endforeach; ?>
                    </div>

                    <div class="bcsmcp-guide-content">
                        <div class="bcsmcp-guide-panel is-active" data-panel="claude-web">
                            <ol class="bcsmcp-guide-steps">
                                <li><?php esc_html_e( 'Open Claude.ai and go to Settings → Integrations.', 'bcs-mcp-manager' ); ?></li>
                                <li><?php esc_html_e( 'Click "Add integration" and select "Custom MCP".', 'bcs-mcp-manager' ); ?></li>
                                <?php /* translators: %s: MCP server URL in a code element. */ ?>
                                <li><?php printf( esc_html__( 'Paste the MCP URL: %s', 'bcs-mcp-manager' ), '<code class="bcsmcp-code bcsmcp-code--sm">' . esc_html( $mcp_url ) . '</code>' ); ?></li>
                                <li><?php esc_html_e( 'Claude will redirect to your site for OAuth consent.', 'bcs-mcp-manager' ); ?></li>
                            </ol>
                        </div>

                        <div class="bcsmcp-guide-panel" data-panel="claude-desktop" hidden>
                            <p class="bcsmcp-help"><?php esc_html_e( 'Add to your claude_desktop_config.json:', 'bcs-mcp-manager' ); ?></p>
                            <pre class="bcsmcp-pre"><?php echo esc_html( wp_json_encode( [
                                'mcpServers' => [
                                    'bcs-mcp' => [ 'url' => $mcp_url ],
                                ],
                            ], JSON_PRETTY_PRINT ) ); ?></pre>
                        </div>

                        <div class="bcsmcp-guide-panel" data-panel="cursor" hidden>
                            <p class="bcsmcp-help"><?php esc_html_e( 'In Cursor: Settings → MCP → Add New Server:', 'bcs-mcp-manager' ); ?></p>
                            <pre class="bcsmcp-pre"><?php echo esc_html( wp_json_encode( [
                                'name' => 'ByteCoreStack - MCP Connector for AI Tools',
                                'type' => 'http',
                                'url'  => $mcp_url,
                            ], JSON_PRETTY_PRINT ) ); ?></pre>
                        </div>

                        <div class="bcsmcp-guide-panel" data-panel="chatgpt" hidden>
                            <ol class="bcsmcp-guide-steps">
                                <li><?php esc_html_e( 'Open ChatGPT and go to Settings → Connectors.', 'bcs-mcp-manager' ); ?></li>
                                <li><?php esc_html_e( 'Click "Add connector" → "MCP Server".', 'bcs-mcp-manager' ); ?></li>
                                <?php /* translators: %s: MCP server URL in a code element. */ ?>
                                <li><?php printf( esc_html__( 'Enter URL: %s', 'bcs-mcp-manager' ), '<code class="bcsmcp-code bcsmcp-code--sm">' . esc_html( $mcp_url ) . '</code>' ); ?></li>
                                <li><?php esc_html_e( 'Complete the OAuth authorization flow.', 'bcs-mcp-manager' ); ?></li>
                            </ol>
                        </div>
                    </div>
                </div>
            </div>

        </div><!-- .bcsmcp-settings-main -->

        <!-- RIGHT SIDEBAR -->
        <div class="bcsmcp-settings-sidebar">

            <!-- STATS CARD -->
            <div class="bcsmcp-card">
                <div class="bcsmcp-card-header">
                    <h2 class="bcsmcp-card-title">
                        <svg width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M9 19v-6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2a2 2 0 002-2zm0 0V9a2 2 0 012-2h2a2 2 0 012 2v10m-6 0a2 2 0 002 2h2a2 2 0 002-2m0 0V5a2 2 0 012-2h2a2 2 0 012 2v14a2 2 0 01-2 2h-2a2 2 0 01-2-2z"/></svg>
                        <?php esc_html_e( 'Tool Statistics', 'bcs-mcp-manager' ); ?>
                    </h2>
                </div>
                <div class="bcsmcp-card-body">
                    <?php
                    global $wpdb;
                    $table = $wpdb->prefix . 'bcs_mcp_logs';
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
                    $top_tools = $wpdb->get_results( $wpdb->prepare( 'SELECT action, COUNT(*) as cnt FROM %i GROUP BY action ORDER BY cnt DESC LIMIT 8', $table ), ARRAY_A );
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
                    $total_calls = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table ) );
                    ?>
                    <div class="bcsmcp-stat-row">
                        <span><?php esc_html_e( 'Total calls', 'bcs-mcp-manager' ); ?></span>
                        <strong><?php echo esc_html( number_format_i18n( $total_calls ) ); ?></strong>
                    </div>
                    <div class="bcsmcp-stat-row">
                        <span><?php esc_html_e( 'Available tools', 'bcs-mcp-manager' ); ?></span>
                        <?php $srv = new \BCS_MCP\MCP\Server(); ?>
                        <strong><?php echo esc_html( count( $srv->get_tools() ) ); ?></strong>
                    </div>
                    <?php if ( $top_tools ) : ?>
                        <div class="bcsmcp-stat-divider"></div>
                        <p class="bcsmcp-help" style="margin:0 0 10px"><?php esc_html_e( 'Most used tools', 'bcs-mcp-manager' ); ?></p>
                        <?php
                        $max_cnt = (int) ( $top_tools[0]['cnt'] ?? 1 );
                        $colors  = [ '#4f8ef7', '#34d399', '#fbbf24', '#f87171', '#a78bfa', '#22d3ee', '#fb923c', '#f472b6' ];
                        foreach ( $top_tools as $i => $t ) :
                            $pct   = $max_cnt > 0 ? round( $t['cnt'] / $max_cnt * 100 ) : 0;
                            $color = $colors[ $i ] ?? '#4f8ef7';
                        ?>
                        <div class="bcsmcp-top-tool">
                            <div class="bcsmcp-top-tool__header">
                                <code class="bcsmcp-code bcsmcp-code--xs"><?php echo esc_html( $t['action'] ); ?></code>
                                <span style="font-size:.75rem;color:var(--bcsmcp-text-muted)"><?php echo esc_html( number_format_i18n( (int) $t['cnt'] ) ); ?></span>
                            </div>
                            <div class="bcsmcp-top-tool__bar">
                                <div class="bcsmcp-top-tool__fill" style="width:<?php echo esc_attr( $pct ); ?>%;background:<?php echo esc_attr( $color ); ?>"></div>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                    <div class="bcsmcp-flex-spacer"></div>
                    <div class="bcsmcp-stat-divider"></div>
                    <div class="bcsmcp-retention-info">
                        <svg width="13" height="13" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><circle cx="12" cy="12" r="10"/><path stroke-linecap="round" stroke-linejoin="round" d="M12 8v4l3 3"/></svg>
                        <?php esc_html_e( 'Logs are kept for 90 days, then auto-deleted.', 'bcs-mcp-manager' ); ?>
                    </div>
                    <a href="<?php echo esc_url( admin_url( 'admin.php?page=bcs-mcp-logs' ) ); ?>" class="bcsmcp-btn bcsmcp-btn-ghost bcsmcp-btn-xs bcsmcp-mt-2">
                        <?php esc_html_e( 'View full log →', 'bcs-mcp-manager' ); ?>
                    </a>
                </div>
            </div>


        </div><!-- .bcsmcp-settings-sidebar -->

    </div><!-- .bcsmcp-settings-grid -->

</div><!-- .bcsmcp-wrap -->
