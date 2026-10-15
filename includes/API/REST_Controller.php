<?php
namespace BCS_MCP\API;

if ( ! defined( 'ABSPATH' ) ) { exit; }

class REST_Controller {

    public function register_routes() {
        $mcp_server = new \BCS_MCP\MCP\Server();
        // Transport routes require an enabled server, an allowed IP and a valid OAuth bearer token (see Server::rest_permission).
        $protected  = [ $mcp_server, 'rest_permission' ];
        // A denied check is turned back into the MCP error response, including the WWW-Authenticate
        // header that AI clients use to discover OAuth.
        add_filter( 'rest_post_dispatch', [ $mcp_server, 'rest_denied_response' ], 10, 3 );

        register_rest_route( 'bcs-mcp/v1', '/', [
            'methods'             => 'GET',
            'callback'            => [ $mcp_server, 'handle_info' ],
            // Public by design: MCP discovery. Returns only the server name, endpoint URL and protocol version.
            'permission_callback' => '__return_true',
        ] );

        register_rest_route( 'bcs-mcp/v1', '/mcp', [
            [
                'methods'             => 'GET',
                'callback'            => [ $mcp_server, 'handle_mcp' ],
                'permission_callback' => $protected,
            ],
            [
                'methods'             => 'POST',
                'callback'            => [ $mcp_server, 'handle_mcp' ],
                'permission_callback' => $protected,
            ],
            [
                'methods'             => 'DELETE',
                'callback'            => [ $mcp_server, 'handle_mcp' ],
                'permission_callback' => $protected,
            ],
            [
                'methods'             => 'OPTIONS',
                'callback'            => [ $mcp_server, 'handle_mcp' ],
                // Public by design: CORS preflight requests never carry credentials.
                'permission_callback' => '__return_true',
            ],
        ] );

        register_rest_route( 'bcs-mcp/v1', '/sse', [
            'methods'             => 'GET',
            'callback'            => [ $mcp_server, 'handle_legacy_sse' ],
            'permission_callback' => $protected,
        ] );

        register_rest_route( 'bcs-mcp/v1', '/messages', [
            'methods'             => 'POST',
            'callback'            => [ $mcp_server, 'handle_legacy_message' ],
            'permission_callback' => $protected,
        ] );
    }
}
