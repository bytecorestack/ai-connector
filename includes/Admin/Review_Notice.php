<?php
namespace BCS_MCP\Admin;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Nudges an active user toward a WordPress.org review after the plugin has
 * demonstrably worked for them a while — never on first activation, only
 * once real tool calls have succeeded, and only on this plugin's own screens.
 */
class Review_Notice {

    const SUCCESS_THRESHOLD = 25;
    const SNOOZE_SECONDS    = 14 * DAY_IN_SECONDS;
    const REVIEW_URL        = 'https://wordpress.org/support/plugin/bcs-mcp-manager/reviews/#new-post';

    public function __construct() {
        add_action( 'admin_notices', [ $this, 'maybe_render' ] );
        add_action( 'wp_ajax_bcs_mcp_review_notice', [ $this, 'ajax_handle' ] );
    }

    private function is_plugin_screen() {
        if ( ! function_exists( 'get_current_screen' ) ) { return false; }
        $screen = get_current_screen();
        return $screen && false !== strpos( $screen->id, 'bcs-mcp' );
    }

    public function maybe_render() {
        if ( ! $this->is_plugin_screen() || ! current_user_can( 'manage_options' ) ) { return; }

        $state = get_option( 'bcs_mcp_review_notice', [] );
        if ( ! empty( $state['dismissed'] ) ) { return; }
        if ( ! empty( $state['remind_after'] ) && time() < (int) $state['remind_after'] ) { return; }

        global $wpdb;
        $table          = $wpdb->prefix . 'bcs_mcp_logs';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        $success_count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE status = 'success'", $table ) );
        if ( $success_count < self::SUCCESS_THRESHOLD ) { return; }

        $nonce = wp_create_nonce( 'bcs_mcp_admin' );
        ?>
        <div class="notice bcsmcp-review-notice" id="bcsmcp-review-notice" data-nonce="<?php echo esc_attr( $nonce ); ?>">
            <p>
                <?php esc_html_e( 'Glad ByteCoreStack - MCP Connector for AI Tools has been working for you — it\'s handled quite a few tool calls already.', 'bcs-mcp-manager' ); ?>
                <?php esc_html_e( 'Mind leaving a quick review? It genuinely helps a small free plugin get found.', 'bcs-mcp-manager' ); ?>
            </p>
            <p>
                <a href="<?php echo esc_url( self::REVIEW_URL ); ?>" target="_blank" rel="noopener noreferrer" class="button button-primary" id="bcsmcp-review-notice-review">
                    <?php esc_html_e( 'Leave a review', 'bcs-mcp-manager' ); ?>
                </a>
                <button type="button" class="button button-secondary" id="bcsmcp-review-notice-later">
                    <?php esc_html_e( 'Remind me later', 'bcs-mcp-manager' ); ?>
                </button>
                <button type="button" class="button-link" id="bcsmcp-review-notice-dismiss">
                    <?php esc_html_e( 'No thanks', 'bcs-mcp-manager' ); ?>
                </button>
            </p>
        </div>
        <?php
    }

    public function ajax_handle() {
        check_ajax_referer( 'bcs_mcp_admin', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) { wp_send_json_error( [ 'message' => 'Access denied.' ], 403 ); }

        $action = isset( $_POST['notice_action'] ) ? sanitize_key( wp_unslash( $_POST['notice_action'] ) ) : '';
        $state  = get_option( 'bcs_mcp_review_notice', [] );

        if ( 'later' === $action ) {
            $state['remind_after'] = time() + self::SNOOZE_SECONDS;
        } elseif ( in_array( $action, [ 'dismiss', 'reviewed' ], true ) ) {
            $state['dismissed'] = true;
        } else {
            wp_send_json_error( [ 'message' => 'Unknown action.' ] );
        }

        update_option( 'bcs_mcp_review_notice', $state );
        wp_send_json_success();
    }
}
