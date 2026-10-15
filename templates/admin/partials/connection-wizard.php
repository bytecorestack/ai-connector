<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

$bcs_mcp_manager_wizard_prompt = __( 'Use my WordPress MCP connection to call wp_get_site_info. Do not change anything on the site. Tell me the site name returned by the tool.', 'bcs-mcp-manager' );
$bcs_mcp_manager_wizard_host = wp_parse_url( home_url(), PHP_URL_HOST );
$bcs_mcp_manager_wizard_is_local = in_array( $bcs_mcp_manager_wizard_host, [ 'localhost', '127.0.0.1', '::1' ], true );
$bcs_mcp_manager_client_labels = [
    'claude-web'     => 'Claude.ai',
    'chatgpt'        => 'ChatGPT',
    'cursor'         => 'Cursor',
    'claude-desktop' => 'Claude Desktop',
];
$bcs_mcp_manager_preferred_client = get_user_option( 'bcs_mcp_preferred_ai_client', get_current_user_id() );
$bcs_mcp_manager_default_client = is_string( $bcs_mcp_manager_preferred_client ) && isset( $bcs_mcp_manager_client_labels[ $bcs_mcp_manager_preferred_client ] )
    ? $bcs_mcp_manager_preferred_client
    : 'claude-web';
$bcs_mcp_manager_default_client_label = $bcs_mcp_manager_client_labels[ $bcs_mcp_manager_default_client ];
$bcs_mcp_manager_cursor_config = wp_json_encode( [ 'mcpServers' => [ 'WordPress' => [ 'url' => $mcp_url ] ] ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
$bcs_mcp_manager_health_link = sprintf( '<a href="%s">%s</a>', esc_url( admin_url( 'admin.php?page=bcs-mcp-diagnostics' ) ), esc_html__( 'Connection health', 'bcs-mcp-manager' ) );
$bcs_mcp_manager_blocking_tip = sprintf(
    /* translators: %s is a link to the Connection health page. */
    esc_html__( 'If your AI app cannot connect, run %s. If that test passes but the app still fails, check your security plugin or host firewall block log for this MCP URL.', 'bcs-mcp-manager' ),
    $bcs_mcp_manager_health_link
);
$bcs_mcp_manager_active_clients = \BCS_MCP\OAuth\Token_Store::get_active_clients();
$bcs_mcp_manager_is_connected = ! empty( $bcs_mcp_manager_active_clients );
$bcs_mcp_manager_is_verified = $bcs_mcp_manager_is_connected && (bool) get_user_option( 'bcs_mcp_connection_verified', get_current_user_id() );
// Active app sessions belong to the site, so any admin can see existing connections.
$bcs_mcp_manager_show_success = $bcs_mcp_manager_is_connected;
?>

<div class="bcsmcp-card bcsmcp-wizard" id="bcsmcp-connection-wizard" data-verified="<?php echo $bcs_mcp_manager_is_verified ? '1' : '0'; ?>">
    <div class="bcsmcp-card-header">
        <span class="bcsmcp-wizard-eyebrow"><?php echo esc_html( $bcs_mcp_manager_show_success ? __( 'AI connections', 'bcs-mcp-manager' ) : __( 'Connection setup', 'bcs-mcp-manager' ) ); ?></span>
        <h2 class="bcsmcp-card-title"><?php echo esc_html( $bcs_mcp_manager_show_success ? __( 'Your AI connections', 'bcs-mcp-manager' ) : __( 'Connect an AI client', 'bcs-mcp-manager' ) ); ?></h2>
        <p class="bcsmcp-card-desc"><?php echo esc_html( $bcs_mcp_manager_show_success ? __( 'Your WordPress site is ready to use with your connected AI apps.', 'bcs-mcp-manager' ) : __( 'Choose the app you use, follow its connection steps, then send a test message in that app.', 'bcs-mcp-manager' ) ); ?></p>
    </div>
    <div class="bcsmcp-card-body">
        <div class="bcsmcp-wizard-workspace">
        <div class="bcsmcp-wizard-layout" id="bcsmcp-wizard-layout">
        <div class="bcsmcp-wizard-primary">
        <section class="bcsmcp-connection-success" id="bcsmcp-connection-success" aria-labelledby="bcsmcp-connection-success-title" <?php echo $bcs_mcp_manager_show_success ? '' : 'hidden'; ?>>
            <div class="bcsmcp-connection-success__intro">
                <span class="bcsmcp-connection-success__icon" aria-hidden="true">&#10003;</span>
                <div>
                    <span class="bcsmcp-connection-success__eyebrow"><?php esc_html_e( 'Connection complete', 'bcs-mcp-manager' ); ?></span>
                    <h3 id="bcsmcp-connection-success-title"><?php esc_html_e( 'Site connected', 'bcs-mcp-manager' ); ?></h3>
                    <p><?php esc_html_e( 'You can now use this WordPress site from your connected AI apps.', 'bcs-mcp-manager' ); ?></p>
                </div>
            </div>
            <div class="bcsmcp-connection-success__apps">
                <h4><?php esc_html_e( 'Connected AI apps', 'bcs-mcp-manager' ); ?></h4>
                <ul>
                    <?php foreach ( $bcs_mcp_manager_active_clients as $bcs_mcp_manager_active_client ) :
                        $bcs_mcp_manager_success_connected_at = (string) ( $bcs_mcp_manager_active_client['connected_at'] ?? '' );
                        $bcs_mcp_manager_success_timestamp = $bcs_mcp_manager_success_connected_at ? strtotime( $bcs_mcp_manager_success_connected_at . ' UTC' ) : false;
                    ?>
                        <li>
                            <span class="bcsmcp-connection-success__app-dot" aria-hidden="true"></span>
                            <span class="bcsmcp-connection-success__app-detail">
                                <strong><?php echo esc_html( (string) ( $bcs_mcp_manager_active_client['client_name'] ?? __( 'Unknown client', 'bcs-mcp-manager' ) ) ); ?></strong>
                                <?php if ( $bcs_mcp_manager_success_timestamp ) : ?><small><?php echo esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $bcs_mcp_manager_success_timestamp ) ); ?></small><?php endif; ?>
                            </span>
                            <span class="bcsmcp-connection-success__app-status"><?php esc_html_e( 'Connected', 'bcs-mcp-manager' ); ?></span>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </div>
            <button type="button" class="bcsmcp-btn bcsmcp-btn-primary bcsmcp-connection-success__another" id="bcsmcp-connect-another" aria-controls="bcsmcp-wizard-main"><?php esc_html_e( 'Connect another AI app', 'bcs-mcp-manager' ); ?></button>
        </section>
        <div class="bcsmcp-wizard-main" id="bcsmcp-wizard-main" <?php echo $bcs_mcp_manager_show_success ? 'hidden' : ''; ?>>

        <ol class="bcsmcp-setup-flow" aria-label="<?php esc_attr_e( 'Connection steps', 'bcs-mcp-manager' ); ?>">
            <?php
            $bcs_mcp_manager_steps = [
                [ __( 'Choose app', 'bcs-mcp-manager' ), __( 'Pick your AI app', 'bcs-mcp-manager' ) ],
                [ __( 'Add this site', 'bcs-mcp-manager' ), __( 'Paste the URL & approve', 'bcs-mcp-manager' ) ],
                [ __( 'Verify', 'bcs-mcp-manager' ), __( 'Send a test message', 'bcs-mcp-manager' ) ],
            ];
            foreach ( $bcs_mcp_manager_steps as $bcs_mcp_manager_step_index => $bcs_mcp_manager_step ) : ?>
            <li class="<?php echo 0 === $bcs_mcp_manager_step_index ? 'is-current ' : ''; ?><?php echo $bcs_mcp_manager_is_verified ? 'is-complete' : ''; ?>" <?php echo 0 === $bcs_mcp_manager_step_index ? 'aria-current="step"' : ''; ?>>
                <button type="button" class="bcsmcp-step-jump" data-step="<?php echo esc_attr( $bcs_mcp_manager_step_index ); ?>">
                    <span class="bcsmcp-step-marker" aria-hidden="true"><?php echo esc_html( $bcs_mcp_manager_step_index + 1 ); ?></span>
                    <span class="bcsmcp-step-text"><strong><?php echo esc_html( $bcs_mcp_manager_step[0] ); ?></strong><small><?php echo esc_html( $bcs_mcp_manager_step[1] ); ?></small></span>
                    <span class="screen-reader-text bcsmcp-step-complete-text"><?php esc_html_e( 'Completed', 'bcs-mcp-manager' ); ?></span>
                </button>
            </li>
            <?php endforeach; ?>
        </ol>

        <div class="bcsmcp-wizard-panels">
        <section class="bcsmcp-connect-section bcsmcp-wizard-step" data-step="0" aria-labelledby="bcsmcp-choose-client-title">
            <div class="bcsmcp-connect-section__heading">
                <span class="bcsmcp-setup-label"><?php esc_html_e( 'Step 1', 'bcs-mcp-manager' ); ?></span>
                <h3 id="bcsmcp-choose-client-title" tabindex="-1"><?php esc_html_e( 'Choose your AI app', 'bcs-mcp-manager' ); ?></h3>
                <p><?php esc_html_e( 'Click the app you use. Its exact setup steps open next.', 'bcs-mcp-manager' ); ?></p>
            </div>
            <?php if ( $bcs_mcp_manager_wizard_is_local ) : ?>
                <p class="bcsmcp-help bcsmcp-wizard-local-note"><strong><?php esc_html_e( 'Local site:', 'bcs-mcp-manager' ); ?></strong> <?php esc_html_e( 'Claude, ChatGPT, and Claude Desktop connect from the internet and cannot open this localhost URL. Use Cursor on this computer, or use a public HTTPS WordPress URL.', 'bcs-mcp-manager' ); ?></p>
            <?php endif; ?>
            <div class="bcsmcp-guide-tabs" role="group" aria-label="<?php esc_attr_e( 'AI client', 'bcs-mcp-manager' ); ?>">
                <?php foreach ( [ 'Claude.ai' => [ 'claude-web', __( 'Web connector', 'bcs-mcp-manager' ) ], 'ChatGPT' => [ 'chatgpt', __( 'Custom MCP app', 'bcs-mcp-manager' ) ], 'Cursor' => [ 'cursor', __( 'Editor client', 'bcs-mcp-manager' ) ], 'Claude Desktop' => [ 'claude-desktop', __( 'Desktop connector', 'bcs-mcp-manager' ) ] ] as $bcs_mcp_manager_client_label => $bcs_mcp_manager_client_option ) :
                    $bcs_mcp_manager_client_tab = $bcs_mcp_manager_client_option[0];
                ?>
                    <button type="button" class="bcsmcp-guide-tab <?php echo $bcs_mcp_manager_default_client === $bcs_mcp_manager_client_tab ? 'is-active' : ''; ?>" data-tab="<?php echo esc_attr( $bcs_mcp_manager_client_tab ); ?>" aria-pressed="<?php echo $bcs_mcp_manager_default_client === $bcs_mcp_manager_client_tab ? 'true' : 'false'; ?>"><strong><?php echo esc_html( $bcs_mcp_manager_client_label ); ?></strong><small><?php echo esc_html( $bcs_mcp_manager_client_option[1] ); ?></small></button>
                <?php endforeach; ?>
            </div>
            <div class="bcsmcp-selected-app">
                <span><?php esc_html_e( 'Selected app', 'bcs-mcp-manager' ); ?></span>
                <strong id="bcsmcp-selected-app-step1"><?php echo esc_html( $bcs_mcp_manager_default_client_label ); ?></strong>
                <p><?php esc_html_e( 'Continue to see the setup instructions for this app.', 'bcs-mcp-manager' ); ?></p>
            </div>
        </section>

        <section class="bcsmcp-connect-section bcsmcp-connect-section--site bcsmcp-wizard-step" data-step="1" aria-labelledby="bcsmcp-add-site-title" hidden>
            <div class="bcsmcp-connect-section__heading">
                <span class="bcsmcp-setup-label"><?php esc_html_e( 'Step 2', 'bcs-mcp-manager' ); ?></span>
                <h3 id="bcsmcp-add-site-title" tabindex="-1"><?php esc_html_e( 'Add this site to your AI app', 'bcs-mcp-manager' ); ?></h3>
                <p><?php esc_html_e( 'Copy the URL, open your app, and follow the short checklist.', 'bcs-mcp-manager' ); ?></p>
            </div>
            <p class="bcsmcp-step-app-context"><?php esc_html_e( 'Instructions for', 'bcs-mcp-manager' ); ?> <strong id="bcsmcp-selected-app-step2"><?php echo esc_html( $bcs_mcp_manager_default_client_label ); ?></strong></p>
            <div class="bcsmcp-step-endpoint">
                <label class="bcsmcp-label" for="bcsmcp-step-url"><?php esc_html_e( 'Your site URL for the AI app', 'bcs-mcp-manager' ); ?></label>
                <div class="bcsmcp-copy-group">
                    <input type="text" class="bcsmcp-input bcsmcp-input--mono" id="bcsmcp-step-url" value="<?php echo esc_attr( $mcp_url ); ?>" readonly>
                    <button type="button" class="bcsmcp-btn bcsmcp-btn-secondary bcsmcp-wizard-copy" data-copy-target="bcsmcp-step-url"><?php esc_html_e( 'Copy URL', 'bcs-mcp-manager' ); ?></button>
                </div>
            </div>
            <div class="bcsmcp-guide-panel <?php echo 'claude-web' === $bcs_mcp_manager_default_client ? 'is-active' : ''; ?>" data-panel="claude-web" <?php echo 'claude-web' === $bcs_mcp_manager_default_client ? '' : 'hidden'; ?>>
                <div class="bcsmcp-guide-panel__intro">
                    <span class="bcsmcp-setup-label"><?php esc_html_e( 'Claude.ai setup', 'bcs-mcp-manager' ); ?></span>
                    <h4><?php esc_html_e( 'Connect WordPress to Claude', 'bcs-mcp-manager' ); ?></h4>
                    <p><?php esc_html_e( 'Follow these steps in Claude, then return here to verify the connection.', 'bcs-mcp-manager' ); ?></p>
                </div>
                <ol class="bcsmcp-guide-steps">
                    <li><?php esc_html_e( 'Copy the WordPress MCP URL above.', 'bcs-mcp-manager' ); ?></li>
                    <li><?php esc_html_e( 'In Claude, open Customize → Connectors. Click +, then Add custom connector. Paste the URL and click Add.', 'bcs-mcp-manager' ); ?></li>
                    <li><?php esc_html_e( 'Click Connect for the new connector. Sign in to WordPress and approve access when asked.', 'bcs-mcp-manager' ); ?></li>
                    <li><?php esc_html_e( 'Open a new Claude chat. Click + → Connectors and turn on your WordPress connector for that chat.', 'bcs-mcp-manager' ); ?></li>
                    <li class="bcsmcp-guide-steps__troubleshooting"><?php echo wp_kses_post( $bcs_mcp_manager_blocking_tip ); ?></li>
                </ol>
                <p class="bcsmcp-help bcsmcp-guide-note"><?php esc_html_e( 'On a Team or Enterprise plan, a workspace owner must add the custom connector in Organization settings → Connectors first.', 'bcs-mcp-manager' ); ?></p>
                <a class="bcsmcp-btn bcsmcp-btn-primary bcsmcp-wizard-launch" href="https://claude.ai/customize/connectors" target="_blank" rel="noopener noreferrer" data-copy-target="bcsmcp-wizard-url"><?php esc_html_e( 'Copy URL and open Claude', 'bcs-mcp-manager' ); ?></a>
                <p class="bcsmcp-help"><a href="https://support.claude.com/en/articles/11175166-get-started-with-custom-connectors-using-remote-mcp" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Claude connector instructions', 'bcs-mcp-manager' ); ?></a></p>
            </div>
            <div class="bcsmcp-guide-panel" data-panel="chatgpt" hidden>
                <div class="bcsmcp-guide-panel__intro">
                    <span class="bcsmcp-setup-label"><?php esc_html_e( 'ChatGPT setup', 'bcs-mcp-manager' ); ?></span>
                    <h4><?php esc_html_e( 'Create a WordPress app in ChatGPT', 'bcs-mcp-manager' ); ?></h4>
                    <p><?php esc_html_e( 'Create the app, approve WordPress access, and select it in a new chat.', 'bcs-mcp-manager' ); ?></p>
                </div>
                <p class="bcsmcp-help bcsmcp-guide-note"><?php esc_html_e( 'Requires ChatGPT Business, Enterprise, or Edu on the web, with permission to create custom apps.', 'bcs-mcp-manager' ); ?></p>
                <ol class="bcsmcp-guide-steps">
                    <li><?php esc_html_e( 'Ask a workspace admin to enable developer mode. If you have permission, turn it on in Settings → Apps → Advanced Settings.', 'bcs-mcp-manager' ); ?></li>
                    <li><?php esc_html_e( 'Copy the WordPress MCP URL above. In ChatGPT, open Settings → Apps → Create (or Workspace settings → Apps → Create if you are an admin).', 'bcs-mcp-manager' ); ?></li>
                    <li><?php esc_html_e( 'Enter a name and the copied MCP URL, then choose OAuth for authentication. Click Scan Tools.', 'bcs-mcp-manager' ); ?></li>
                    <li><?php esc_html_e( 'When WordPress opens, sign in and approve access. Wait for the tool scan to finish, then click Create.', 'bcs-mcp-manager' ); ?></li>
                    <li><?php esc_html_e( 'Start a new ChatGPT chat and select the new app from the tools menu before sending a message.', 'bcs-mcp-manager' ); ?></li>
                    <li class="bcsmcp-guide-steps__troubleshooting"><?php echo wp_kses_post( $bcs_mcp_manager_blocking_tip ); ?></li>
                </ol>
                <a class="bcsmcp-btn bcsmcp-btn-primary bcsmcp-wizard-launch" href="https://chatgpt.com/apps" target="_blank" rel="noopener noreferrer" data-copy-target="bcsmcp-wizard-url"><?php esc_html_e( 'Copy URL and open ChatGPT Apps', 'bcs-mcp-manager' ); ?></a>
                <p class="bcsmcp-help"><a href="https://help.openai.com/en/articles/12584461-developer-mode-and-mcp-apps-in-chatgpt" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'ChatGPT MCP app instructions', 'bcs-mcp-manager' ); ?></a></p>
            </div>
            <div class="bcsmcp-guide-panel <?php echo 'cursor' === $bcs_mcp_manager_default_client ? 'is-active' : ''; ?>" data-panel="cursor" <?php echo 'cursor' === $bcs_mcp_manager_default_client ? '' : 'hidden'; ?>>
                <div class="bcsmcp-guide-panel__intro">
                    <span class="bcsmcp-setup-label"><?php esc_html_e( 'Cursor setup', 'bcs-mcp-manager' ); ?></span>
                    <h4><?php esc_html_e( 'Add WordPress to Cursor', 'bcs-mcp-manager' ); ?></h4>
                    <p><?php esc_html_e( 'Use the configuration below to add this site as a Cursor MCP server.', 'bcs-mcp-manager' ); ?></p>
                </div>
                <ol class="bcsmcp-guide-steps">
                    <li><?php esc_html_e( 'Copy the ready-made Cursor configuration below.', 'bcs-mcp-manager' ); ?></li>
                    <li><?php esc_html_e( 'In Cursor, open Customize → MCP. Open your personal MCP configuration file and paste the copied text into it. If it already lists servers, add only the WordPress entry inside mcpServers.', 'bcs-mcp-manager' ); ?></li>
                    <li><?php esc_html_e( 'Save the file. In Cursor, find the WordPress server, click Connect or sign in if shown, and approve access in WordPress.', 'bcs-mcp-manager' ); ?></li>
                    <li><?php esc_html_e( 'Open Cursor chat in Agent mode. Make sure WordPress tools are enabled and approve the read-only test call if Cursor asks.', 'bcs-mcp-manager' ); ?></li>
                    <li class="bcsmcp-guide-steps__troubleshooting"><?php echo wp_kses_post( $bcs_mcp_manager_blocking_tip ); ?></li>
                </ol>
                <label class="bcsmcp-label" for="bcsmcp-cursor-config"><?php esc_html_e( 'Cursor MCP configuration', 'bcs-mcp-manager' ); ?></label>
                <textarea id="bcsmcp-cursor-config" class="bcsmcp-wizard-config" readonly rows="6"><?php echo esc_textarea( $bcs_mcp_manager_cursor_config ); ?></textarea>
                <button type="button" class="bcsmcp-btn bcsmcp-btn-secondary bcsmcp-wizard-copy" data-copy-target="bcsmcp-cursor-config"><?php esc_html_e( 'Copy Cursor configuration', 'bcs-mcp-manager' ); ?></button>
                <p class="bcsmcp-help"><a href="https://cursor.com/docs/mcp" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Cursor MCP instructions', 'bcs-mcp-manager' ); ?></a></p>
            </div>
            <div class="bcsmcp-guide-panel" data-panel="claude-desktop" hidden>
                <div class="bcsmcp-guide-panel__intro">
                    <span class="bcsmcp-setup-label"><?php esc_html_e( 'Claude Desktop setup', 'bcs-mcp-manager' ); ?></span>
                    <h4><?php esc_html_e( 'Connect WordPress to Claude Desktop', 'bcs-mcp-manager' ); ?></h4>
                    <p><?php esc_html_e( 'Add this site as a remote connector and enable it in your chat.', 'bcs-mcp-manager' ); ?></p>
                </div>
                <ol class="bcsmcp-guide-steps">
                    <li><?php esc_html_e( 'Copy the WordPress MCP URL above.', 'bcs-mcp-manager' ); ?></li>
                    <li><?php esc_html_e( 'In Claude Desktop, open Customize → Connectors. Click +, then Add custom connector. Paste the URL and click Add.', 'bcs-mcp-manager' ); ?></li>
                    <li><?php esc_html_e( 'Click Connect, sign in to WordPress, and approve access.', 'bcs-mcp-manager' ); ?></li>
                    <li><?php esc_html_e( 'Open a new chat. Click + → Connectors and turn on your WordPress connector.', 'bcs-mcp-manager' ); ?></li>
                    <li class="bcsmcp-guide-steps__troubleshooting"><?php echo wp_kses_post( $bcs_mcp_manager_blocking_tip ); ?></li>
                </ol>
                <p class="bcsmcp-help bcsmcp-guide-note"><?php esc_html_e( 'Claude Desktop remote connectors still reach WordPress through Anthropic servers, so localhost URLs will not work.', 'bcs-mcp-manager' ); ?></p>
                <a class="bcsmcp-btn bcsmcp-btn-primary bcsmcp-wizard-launch" href="https://claude.ai/customize/connectors" target="_blank" rel="noopener noreferrer" data-copy-target="bcsmcp-wizard-url"><?php esc_html_e( 'Copy URL and open Claude Connectors', 'bcs-mcp-manager' ); ?></a>
                <p class="bcsmcp-help"><a href="https://support.claude.com/en/articles/11175166-get-started-with-custom-connectors-using-remote-mcp" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Claude Desktop connector instructions', 'bcs-mcp-manager' ); ?></a></p>
            </div>
        </section>

        <section class="bcsmcp-connect-section bcsmcp-verify-section bcsmcp-wizard-step" data-step="2" id="bcsmcp-verify-connection" aria-labelledby="bcsmcp-verify-title" hidden>
            <div class="bcsmcp-connect-section__heading">
                <span class="bcsmcp-setup-label"><?php esc_html_e( 'Step 3', 'bcs-mcp-manager' ); ?></span>
                <h3 id="bcsmcp-verify-title" tabindex="-1"><?php esc_html_e( 'Verify your connection', 'bcs-mcp-manager' ); ?></h3>
                <p><?php esc_html_e( 'Three quick actions confirm that your AI app can reach this site.', 'bcs-mcp-manager' ); ?></p>
            </div>
        <div class="bcsmcp-verify-content">
            <ol class="bcsmcp-verify-timeline">
                <li class="bcsmcp-verify-step bcsmcp-verify-step--important">
                    <span class="bcsmcp-verify-step__number" aria-hidden="true">1</span>
                    <div>
                        <h4><?php esc_html_e( 'Copy the test message', 'bcs-mcp-manager' ); ?></h4>
                        <p><?php esc_html_e( 'It only reads your site name. Nothing on your site is changed.', 'bcs-mcp-manager' ); ?></p>
                        <div class="bcsmcp-verify-prompt">
                            <textarea id="bcsmcp-wizard-prompt" class="bcsmcp-wizard-config" readonly rows="2" aria-label="<?php esc_attr_e( 'Read-only test prompt', 'bcs-mcp-manager' ); ?>"><?php echo esc_textarea( $bcs_mcp_manager_wizard_prompt ); ?></textarea>
                            <button type="button" class="bcsmcp-btn bcsmcp-btn-secondary bcsmcp-wizard-copy" data-copy-target="bcsmcp-wizard-prompt"><?php esc_html_e( 'Copy message', 'bcs-mcp-manager' ); ?></button>
                        </div>
                    </div>
                </li>
                <li class="bcsmcp-verify-step">
                    <span class="bcsmcp-verify-step__number" aria-hidden="true">2</span>
                    <div>
                        <h4><?php esc_html_e( 'Start listening on this page', 'bcs-mcp-manager' ); ?></h4>
                        <p><?php esc_html_e( 'This page waits up to 30 seconds for your AI app to call WordPress.', 'bcs-mcp-manager' ); ?></p>
                        <button type="button" class="bcsmcp-btn bcsmcp-btn-primary" id="bcsmcp-wizard-start-test"><?php esc_html_e( 'Start verification', 'bcs-mcp-manager' ); ?></button>
                    </div>
                </li>
                <li class="bcsmcp-verify-step">
                    <span class="bcsmcp-verify-step__number" aria-hidden="true">3</span>
                    <div>
                        <h4><?php esc_html_e( 'Send the message in your AI app', 'bcs-mcp-manager' ); ?></h4>
                        <p><?php esc_html_e( 'Paste it into a new chat with your WordPress connection turned on, press Send, and approve the tool call if asked.', 'bcs-mcp-manager' ); ?></p>
                    </div>
                </li>
                <li class="bcsmcp-verify-step bcsmcp-verify-step--result">
                    <span class="bcsmcp-verify-step__number" aria-hidden="true">
                        <svg width="14" height="14" fill="none" stroke="currentColor" stroke-width="3" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg>
                    </span>
                    <div>
                        <h4><?php esc_html_e( 'Result', 'bcs-mcp-manager' ); ?></h4>
                        <div class="bcsmcp-wizard-result" id="bcsmcp-wizard-test-result" role="status" aria-live="polite"></div>
                        <p class="bcsmcp-verify-idle"><?php esc_html_e( 'The result appears here as soon as your AI app calls WordPress.', 'bcs-mcp-manager' ); ?></p>
                        <button type="button" class="bcsmcp-btn bcsmcp-btn-secondary" id="bcsmcp-wizard-check-again" hidden><?php esc_html_e( 'Check again', 'bcs-mcp-manager' ); ?></button>
                    </div>
                </li>
            </ol>
            <p class="bcsmcp-help bcsmcp-verify-footnote"><?php esc_html_e( 'Never paste an OAuth token or password here or in the chat.', 'bcs-mcp-manager' ); ?></p>
        </div>        </section>
        </div><!-- .bcsmcp-wizard-panels -->

        <div class="bcsmcp-wizard-navigation">
            <button type="button" class="bcsmcp-btn bcsmcp-btn-secondary" id="bcsmcp-wizard-previous" disabled><?php esc_html_e( 'Previous', 'bcs-mcp-manager' ); ?></button>
            <span class="bcsmcp-wizard-position" id="bcsmcp-wizard-position" role="status" aria-live="polite"><?php esc_html_e( 'Step 1 of 3', 'bcs-mcp-manager' ); ?></span>
            <button type="button" class="bcsmcp-btn bcsmcp-btn-primary" id="bcsmcp-wizard-next"><?php esc_html_e( 'Continue to setup', 'bcs-mcp-manager' ); ?></button>
        </div>
        </div><!-- .bcsmcp-wizard-main -->
        </div><!-- .bcsmcp-wizard-primary -->

        <aside class="bcsmcp-wizard-side" aria-label="<?php esc_attr_e( 'Connection details', 'bcs-mcp-manager' ); ?>">
            <div class="bcsmcp-side-card bcsmcp-wizard-endpoint">
                <div class="bcsmcp-side-card__head">
                    <span class="bcsmcp-side-card__icon" aria-hidden="true"><svg width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M13.8 10.2a4 4 0 0 0-5.6 0l-3 3a4 4 0 0 0 5.6 5.6l1-1m-1.6-7.6 1-1a4 4 0 0 1 5.6 5.6l-3 3a4 4 0 0 1-5.6 0"/></svg></span>
                    <div>
                        <label class="bcsmcp-side-card__title" for="bcsmcp-wizard-url"><?php esc_html_e( 'Your MCP endpoint', 'bcs-mcp-manager' ); ?></label>
                        <span class="bcsmcp-side-card__sub"><?php esc_html_e( 'Paste this URL into your AI app', 'bcs-mcp-manager' ); ?></span>
                    </div>
                </div>
                <div class="bcsmcp-copy-group">
                    <input type="text" class="bcsmcp-input bcsmcp-input--mono" id="bcsmcp-wizard-url" value="<?php echo esc_attr( $mcp_url ); ?>" readonly>
                    <button type="button" class="bcsmcp-btn bcsmcp-btn-primary bcsmcp-wizard-copy" data-copy-target="bcsmcp-wizard-url">
                        <svg width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><rect x="9" y="9" width="11" height="11" rx="2"/><path stroke-linecap="round" stroke-linejoin="round" d="M5 15V5a2 2 0 012-2h10"/></svg>
                        <?php esc_html_e( 'Copy URL', 'bcs-mcp-manager' ); ?>
                    </button>
                </div>
                <ul class="bcsmcp-endpoint-tags" aria-label="<?php esc_attr_e( 'Endpoint details', 'bcs-mcp-manager' ); ?>">
                    <li><?php esc_html_e( 'OAuth 2.0 + PKCE', 'bcs-mcp-manager' ); ?></li>
                    <li><?php esc_html_e( 'Streamable HTTP', 'bcs-mcp-manager' ); ?></li>
                    <li><?php esc_html_e( 'No API key needed', 'bcs-mcp-manager' ); ?></li>
                </ul>
                <p class="bcsmcp-help"><?php esc_html_e( 'After pasting the URL in your app, sign in to WordPress and approve access when asked.', 'bcs-mcp-manager' ); ?></p>
            </div>

            <section class="bcsmcp-side-card bcsmcp-connected-apps" aria-labelledby="bcsmcp-connected-apps-title">
                <div class="bcsmcp-side-card__head">
                    <span class="bcsmcp-side-card__icon" aria-hidden="true"><svg width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><rect x="3" y="4" width="18" height="12" rx="2"/><path stroke-linecap="round" stroke-linejoin="round" d="M8 20h8m-4-4v4"/></svg></span>
                    <div>
                        <h3 id="bcsmcp-connected-apps-title" class="bcsmcp-side-card__title"><?php esc_html_e( 'Connected AI apps', 'bcs-mcp-manager' ); ?></h3>
                        <span class="bcsmcp-side-card__sub"><?php esc_html_e( 'Apps that can use this site right now', 'bcs-mcp-manager' ); ?></span>
                    </div>
                    <span id="bcsmcp-connected-clients-count" class="bcsmcp-connected-apps__count"><?php echo esc_html( count( $bcs_mcp_manager_active_clients ) ); ?></span>
                </div>
                <p id="bcsmcp-connected-clients-empty" class="bcsmcp-connected-apps__empty" <?php echo $bcs_mcp_manager_is_connected ? 'hidden' : ''; ?>><?php esc_html_e( 'No AI apps connected yet. Connect an app to see its details here.', 'bcs-mcp-manager' ); ?></p>
                <ul id="bcsmcp-connected-clients" class="bcsmcp-connected-apps__list" <?php echo $bcs_mcp_manager_is_connected ? '' : 'hidden'; ?>>
                    <?php foreach ( $bcs_mcp_manager_active_clients as $bcs_mcp_manager_active_client ) : ?>
                        <?php include __DIR__ . '/connected-client-row.php'; ?>
                    <?php endforeach; ?>
                </ul>
            </section>

            <section class="bcsmcp-side-card bcsmcp-connection-settings" aria-labelledby="bcsmcp-settings-title">
                <div class="bcsmcp-side-card__head">
                    <span class="bcsmcp-side-card__icon" aria-hidden="true"><svg width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M4 6h10m4 0h2M4 12h4m4 0h8M4 18h12m4 0h0"/><circle cx="16" cy="6" r="2"/><circle cx="10" cy="12" r="2"/><circle cx="18" cy="18" r="2"/></svg></span>
                    <div>
                        <h3 id="bcsmcp-settings-title" class="bcsmcp-side-card__title"><?php esc_html_e( 'Settings', 'bcs-mcp-manager' ); ?></h3>
                        <span class="bcsmcp-side-card__sub"><?php esc_html_e( 'Optional safeguards for AI access', 'bcs-mcp-manager' ); ?></span>
                    </div>
                </div>
                <div class="bcsmcp-setting-row">
                    <label class="bcsmcp-toggle" for="bcsmcp-require-confirmation">
                        <input type="checkbox" id="bcsmcp-require-confirmation" value="1" <?php checked( ! empty( $settings['require_confirmation_for_destructive'] ) ); ?>>
                        <span class="bcsmcp-toggle__track"></span>
                        <span class="bcsmcp-toggle__label">
                            <strong><?php esc_html_e( 'Ask before destructive actions', 'bcs-mcp-manager' ); ?></strong>
                            <small><?php esc_html_e( 'Require the AI app to confirm before it deletes content or users.', 'bcs-mcp-manager' ); ?></small>
                        </span>
                    </label>
                </div>
                <details class="bcsmcp-setting-row bcsmcp-advanced-settings">
                    <summary>
                        <span class="bcsmcp-setting-row__text"><strong><?php esc_html_e( 'Restrict by IP address', 'bcs-mcp-manager' ); ?></strong><small><?php echo ! empty( $settings['ip_allowlist'] ) ? esc_html__( 'On — only listed addresses can connect', 'bcs-mcp-manager' ) : esc_html__( 'Off — any address can connect', 'bcs-mcp-manager' ); ?></small></span>
                        <svg class="bcsmcp-setting-row__chevron" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m6 9 6 6 6-6"/></svg>
                    </summary>
                    <div class="bcsmcp-field">
                        <label for="bcsmcp-ip-allowlist" class="bcsmcp-label"><?php esc_html_e( 'Allowed IP addresses', 'bcs-mcp-manager' ); ?></label>
                        <textarea id="bcsmcp-ip-allowlist" rows="3" class="large-text code" placeholder="203.0.113.10, 198.51.100.0/24"><?php echo esc_textarea( $settings['ip_allowlist'] ?? '' ); ?></textarea>
                        <p class="bcsmcp-help"><?php esc_html_e( 'Leave empty to allow any address. When set, only these IPv4/IPv6 addresses or IPv4 CIDR ranges can call the MCP endpoint. Hosted AI apps connect from their provider\'s servers, so only use this if you know those addresses or run a local client.', 'bcs-mcp-manager' ); ?></p>
                        <button type="button" id="bcsmcp-save-ip-allowlist" class="bcsmcp-btn bcsmcp-btn-secondary bcsmcp-btn-sm"><?php esc_html_e( 'Save IP list', 'bcs-mcp-manager' ); ?></button>
                    </div>
                </details>
                <details class="bcsmcp-setting-row bcsmcp-advanced-settings bcsmcp-setting-row--danger">
                    <summary>
                        <span class="bcsmcp-setting-row__text"><strong><?php esc_html_e( 'Disconnect all AI apps', 'bcs-mcp-manager' ); ?></strong><small><?php esc_html_e( 'Revoke every connection at once', 'bcs-mcp-manager' ); ?></small></span>
                        <svg class="bcsmcp-setting-row__chevron" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m6 9 6 6 6-6"/></svg>
                    </summary>
                    <div class="bcsmcp-field">
                        <p class="bcsmcp-help"><?php esc_html_e( 'Revokes all tokens and clears registered clients. Each client will need to connect again.', 'bcs-mcp-manager' ); ?></p>
                        <button type="button" id="bcsmcp-reset-oauth" class="bcsmcp-btn bcsmcp-btn-danger bcsmcp-btn-sm">
                            <svg width="13" height="13" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15"/></svg>
                            <?php esc_html_e( 'Disconnect all clients', 'bcs-mcp-manager' ); ?>
                        </button>
                    </div>
                </details>
            </section>
        </aside>
        </div><!-- .bcsmcp-wizard-layout -->
        </div><!-- .bcsmcp-wizard-workspace -->
    </div>
</div>
