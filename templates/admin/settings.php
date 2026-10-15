<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound

$settings = get_option( 'bcs_mcp_settings', [] );
$enabled  = ! empty( $settings['enabled'] );
$mcp_url  = rest_url( 'bcs-mcp/v1/mcp' );

?>

<div class="bcsmcp-wrap bcsmcp-wrap--settings">
    <div class="bcsmcp-page-header">
        <div class="bcsmcp-page-header__left">
            <h1 class="bcsmcp-page-title">
                <svg width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 002.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 001.065 2.572c1.756.426 1.756 2.924 0 3.35a1.724 1.724 0 00-1.066 2.573c.94 1.543-.826 3.31-2.37 2.37a1.724 1.724 0 00-2.572 1.065c-.426 1.756-2.924 1.756-3.35 0a1.724 1.724 0 00-2.573-1.066c-1.543.94-3.31-.826-2.37-2.37a1.724 1.724 0 00-1.065-2.572c-1.756-.426-1.756-2.924 0-3.35a1.724 1.724 0 001.066-2.573c-.94-1.543.826-3.31 2.37-2.37.996.608 2.296.07 2.572-1.065z"/><circle cx="12" cy="12" r="3"/></svg>
                <?php esc_html_e( 'Connect & settings', 'bcs-mcp-manager' ); ?>
            </h1>
            <span class="bcsmcp-version-badge">v<?php echo esc_html( BCS_MCP_VERSION ); ?></span>
        </div>
        <div class="bcsmcp-page-header__actions">
            <?php include __DIR__ . '/partials/theme-toggle.php'; ?>
        </div>
    </div>

    <?php $active_page = 'bcs-mcp-settings'; include __DIR__ . '/partials/page-nav.php'; ?>

    <div id="bcsmcp-save-notice" class="bcsmcp-notice bcsmcp-notice--success" hidden>
        <svg width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg>
        <?php esc_html_e( 'Settings saved successfully.', 'bcs-mcp-manager' ); ?>
    </div>

    <!-- ENABLE BANNER -->
    <div id="bcsmcp-enable-banner" class="bcsmcp-enable-banner <?php echo $enabled ? 'is-on' : 'is-off'; ?>">
        <div class="bcsmcp-enable-banner__info">
            <span class="bcsmcp-enable-banner__dot"></span>
            <span class="bcsmcp-enable-banner__icon" aria-hidden="true"><svg width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><rect x="3" y="4" width="18" height="7" rx="2"/><rect x="3" y="13" width="18" height="7" rx="2"/><path stroke-linecap="round" d="M7 7.5h.01M7 16.5h.01"/></svg></span>
            <div>
                <strong class="bcsmcp-enable-banner__title"><?php esc_html_e( 'MCP Server', 'bcs-mcp-manager' ); ?>
                    <span class="bcsmcp-enable-banner__pill bcsmcp-enable-banner__pill--on"><?php esc_html_e( 'Online', 'bcs-mcp-manager' ); ?></span>
                    <span class="bcsmcp-enable-banner__pill bcsmcp-enable-banner__pill--off"><?php esc_html_e( 'Offline', 'bcs-mcp-manager' ); ?></span>
                </strong>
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

    <?php include __DIR__ . '/partials/connection-wizard.php'; ?>

</div><!-- .bcsmcp-wrap -->
