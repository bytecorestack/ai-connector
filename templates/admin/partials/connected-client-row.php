<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

$bcs_mcp_manager_client_name = (string) ( $bcs_mcp_manager_active_client['client_name'] ?? __( 'Unknown client', 'bcs-mcp-manager' ) );
$bcs_mcp_manager_client_id = (string) ( $bcs_mcp_manager_active_client['client_id'] ?? '' );
$bcs_mcp_manager_connected_at = (string) ( $bcs_mcp_manager_active_client['connected_at'] ?? '' );
$bcs_mcp_manager_connected_timestamp = $bcs_mcp_manager_connected_at ? strtotime( $bcs_mcp_manager_connected_at . ' UTC' ) : false;
$bcs_mcp_manager_connected_display = $bcs_mcp_manager_connected_timestamp
    ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) . ' T', $bcs_mcp_manager_connected_timestamp )
    : __( 'Time unavailable', 'bcs-mcp-manager' );
?>
<li class="bcsmcp-connected-app" data-client-row data-client-id="<?php echo esc_attr( $bcs_mcp_manager_client_id ); ?>">
    <div class="bcsmcp-connected-app__top">
        <strong><?php echo esc_html( $bcs_mcp_manager_client_name ); ?></strong>
        <span class="bcsmcp-connected-app__status"><?php esc_html_e( 'Active', 'bcs-mcp-manager' ); ?></span>
    </div>
    <p class="bcsmcp-connected-app__time">
        <?php esc_html_e( 'Connected:', 'bcs-mcp-manager' ); ?>
        <time <?php echo $bcs_mcp_manager_connected_timestamp ? 'datetime="' . esc_attr( gmdate( DATE_ATOM, $bcs_mcp_manager_connected_timestamp ) ) . '"' : ''; ?>><?php echo esc_html( $bcs_mcp_manager_connected_display ); ?></time>
    </p>
    <button type="button" class="bcsmcp-btn bcsmcp-btn-danger bcsmcp-btn-sm bcsmcp-disconnect-client" data-client-id="<?php echo esc_attr( $bcs_mcp_manager_client_id ); ?>"><?php esc_html_e( 'Disconnect', 'bcs-mcp-manager' ); ?></button>
</li>
