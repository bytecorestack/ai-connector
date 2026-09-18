<?php
namespace BCS_MCP\API;

if ( ! defined( 'ABSPATH' ) ) { exit; }

class REST_Controller {

    public function register_routes() {
        $mcp_server = new \BCS_MCP\MCP\Server();

        register_rest_route( 'bcs-mcp/v1', '/', [
            'methods'             => 'GET',
            'callback'            => [ $mcp_server, 'handle_info' ],
            'permission_callback' => '__return_true',
        ] );

        register_rest_route( 'bcs-mcp/v1', '/mcp', [
            [
                'methods'             => 'GET',
                'callback'            => [ $mcp_server, 'handle_mcp' ],
                'permission_callback' => '__return_true',
            ],
            [
                'methods'             => 'POST',
                'callback'            => [ $mcp_server, 'handle_mcp' ],
                'permission_callback' => '__return_true',
            ],
            [
                'methods'             => 'DELETE',
                'callback'            => [ $mcp_server, 'handle_mcp' ],
                'permission_callback' => '__return_true',
            ],
            [
                'methods'             => 'OPTIONS',
                'callback'            => [ $mcp_server, 'handle_mcp' ],
                'permission_callback' => '__return_true',
            ],
        ] );

        register_rest_route( 'bcs-mcp/v1', '/sse', [
            'methods'             => 'GET',
            'callback'            => [ $mcp_server, 'handle_legacy_sse' ],
            'permission_callback' => '__return_true',
        ] );

        register_rest_route( 'bcs-mcp/v1', '/messages', [
            'methods'             => 'POST',
            'callback'            => [ $mcp_server, 'handle_legacy_message' ],
            'permission_callback' => '__return_true',
        ] );
    }
}
