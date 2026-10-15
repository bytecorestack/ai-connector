<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

$bcs_mcp_manager_pages = [
    'bcs-mcp-manager'     => [ 'label' => __( 'Overview', 'bcs-mcp-manager' ), 'icon' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><rect x="3.5" y="3.5" width="7" height="7" rx="1.5"/><rect x="13.5" y="3.5" width="7" height="7" rx="1.5"/><rect x="3.5" y="13.5" width="7" height="7" rx="1.5"/><rect x="13.5" y="13.5" width="7" height="7" rx="1.5"/></svg>' ],
    'bcs-mcp-settings'    => [ 'label' => __( 'Connect & settings', 'bcs-mcp-manager' ), 'icon' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M8 12h8m-4-4v8M7 3v3m10-3v3M7 18v3m10-3v3M4 6h16v12H4z"/></svg>' ],
    'bcs-mcp-diagnostics' => [ 'label' => __( 'Connection health', 'bcs-mcp-manager' ), 'icon' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M3 12h4l2.5-7 5 14 2.5-7h4"/></svg>' ],
    'bcs-mcp-logs'        => [ 'label' => __( 'Activity', 'bcs-mcp-manager' ), 'icon' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path stroke-linecap="round" stroke-linejoin="round" d="M12 7v5l3 2"/></svg>' ],
];
?>
<nav class="bcsmcp-page-nav" aria-label="<?php esc_attr_e( 'MCP Connector pages', 'bcs-mcp-manager' ); ?>">
    <?php foreach ( $bcs_mcp_manager_pages as $bcs_mcp_manager_slug => $bcs_mcp_manager_item ) : ?>
        <a href="<?php echo esc_url( admin_url( 'admin.php?page=' . $bcs_mcp_manager_slug ) ); ?>" class="bcsmcp-page-nav__link<?php echo $active_page === $bcs_mcp_manager_slug ? ' is-active' : ''; ?>" <?php echo $active_page === $bcs_mcp_manager_slug ? 'aria-current="page"' : ''; ?>><?php echo $bcs_mcp_manager_item['icon']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static inline SVG icons. ?><span><?php echo esc_html( $bcs_mcp_manager_item['label'] ); ?></span></a>
    <?php endforeach; ?>
</nav>
