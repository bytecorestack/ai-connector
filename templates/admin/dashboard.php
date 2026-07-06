<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound

global $wpdb;

$settings      = get_option( 'bcs_mcp_settings', [] );
$enabled       = ! empty( $settings['enabled'] );
$mcp_url       = rest_url( 'bcs-mcp/v1/mcp' );
$log_table     = $wpdb->prefix . 'bcs_mcp_logs';

// Stats
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
$total_calls = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $log_table ) );
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
$calls_today   = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE DATE(timestamp) = %s', $log_table, current_time( 'Y-m-d' ) ) );
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
$success_today = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE DATE(timestamp) = %s AND status = 'success'", $log_table, current_time( 'Y-m-d' ) ) );
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
$failed_today  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE DATE(timestamp) = %s AND status = 'error'", $log_table, current_time( 'Y-m-d' ) ) );
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
$top_tools   = $wpdb->get_results( $wpdb->prepare( 'SELECT action, COUNT(*) as cnt FROM %i GROUP BY action ORDER BY cnt DESC LIMIT 5', $log_table ), ARRAY_A ) ?: [];
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
$recent_logs = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY timestamp DESC LIMIT 8', $log_table ), ARRAY_A ) ?: [];

$server           = new \BCS_MCP\MCP\Server();
$total_tools      = count( $server->get_tools() );

// Active OAuth clients = distinct clients that have a valid (non-expired, non-revoked) refresh token
$oauth_table = $wpdb->prefix . 'bcs_mcp_oauth';
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
$oauth_clients = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT client_id) FROM %i WHERE record_type = 'token' AND token_type = 'refresh' AND revoked = 0 AND expires_at > %s", $oauth_table, gmdate( 'Y-m-d H:i:s' ) ) );

$client_colors = [ 'Claude' => '#4f8ef7', 'ChatGPT' => '#10b981', 'Cursor' => '#a855f7', 'Windsurf' => '#0ea5e9', 'Gemini' => '#f59e0b', 'Copilot' => '#f97316', 'Unknown' => '#6b7280' ];

$tool_groups = [
    [
        'label' => 'Posts', 'color' => '#4f8ef7',
        'icon'  => 'M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z',
        'tools' => [
            [ 'name' => 'wp_get_posts',      'method' => 'GET',    'path' => '/posts',               'desc' => 'List posts with filters' ],
            [ 'name' => 'wp_get_post',       'method' => 'GET',    'path' => '/posts/{id}',          'desc' => 'Get a single post by ID' ],
            [ 'name' => 'wp_create_post',    'method' => 'POST',   'path' => '/posts',               'desc' => 'Create a new post' ],
            [ 'name' => 'wp_update_post',    'method' => 'PUT',    'path' => '/posts/{id}',          'desc' => 'Update an existing post' ],
            [ 'name' => 'wp_delete_post',    'method' => 'DELETE', 'path' => '/posts/{id}',          'desc' => 'Delete or trash a post' ],
            [ 'name' => 'wp_count_posts',    'method' => 'GET',    'path' => '/posts/count',         'desc' => 'Count posts by type and status' ],
            [ 'name' => 'wp_get_post_types', 'method' => 'GET',    'path' => '/post-types',          'desc' => 'List all registered post types' ],
            [ 'name' => 'wp_duplicate_post', 'method' => 'POST',   'path' => '/posts/{id}/duplicate','desc' => 'Duplicate a post as draft' ],
            [ 'name' => 'wp_schedule_post',   'method' => 'PUT',  'path' => '/posts/{id}/schedule', 'desc' => 'Schedule post for future publishing' ],
            [ 'name' => 'wp_get_post_format',  'method' => 'GET',    'path' => '/posts/{id}/format',   'desc' => 'Get the post format' ],
            [ 'name' => 'wp_set_post_format',  'method' => 'PUT',    'path' => '/posts/{id}/format',   'desc' => 'Set the post format' ],
            [ 'name' => 'wp_bulk_trash_posts', 'method' => 'DELETE', 'path' => '/posts/bulk-trash',    'desc' => 'Trash multiple posts by ID in one call' ],
            [ 'name' => 'wp_set_post_password','method' => 'PUT',    'path' => '/posts/{id}/password', 'desc' => 'Set or clear the password on a post' ],
            [ 'name' => 'wp_get_post_statuses','method' => 'GET',    'path' => '/post-statuses',       'desc' => 'List all registered post statuses' ],
        ],
    ],
    [
        'label' => 'Pages', 'color' => '#60a5fa',
        'icon'  => 'M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z',
        'tools' => [
            [ 'name' => 'wp_get_pages',   'method' => 'GET',    'path' => '/pages',      'desc' => 'List pages' ],
            [ 'name' => 'wp_get_page',    'method' => 'GET',    'path' => '/pages/{id}', 'desc' => 'Get a single page by ID' ],
            [ 'name' => 'wp_create_page', 'method' => 'POST',   'path' => '/pages',      'desc' => 'Create a new page' ],
            [ 'name' => 'wp_update_page', 'method' => 'PUT',    'path' => '/pages/{id}', 'desc' => 'Update an existing page' ],
            [ 'name' => 'wp_delete_page',       'method' => 'DELETE', 'path' => '/pages/{id}',          'desc' => 'Delete or trash a page' ],
            [ 'name' => 'wp_duplicate_page',    'method' => 'POST',   'path' => '/pages/{id}/duplicate','desc' => 'Duplicate a page as draft' ],
            [ 'name' => 'wp_get_page_template', 'method' => 'GET',    'path' => '/pages/{id}/template', 'desc' => 'Get the page template' ],
            [ 'name' => 'wp_set_page_template', 'method' => 'PUT',    'path' => '/pages/{id}/template', 'desc' => 'Set the page template' ],
        ],
    ],
    [
        'label' => 'Media', 'color' => '#a78bfa',
        'icon'  => 'M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z',
        'tools' => [
            [ 'name' => 'wp_get_media',               'method' => 'GET',    'path' => '/media',                     'desc' => 'List media library items' ],
            [ 'name' => 'wp_get_media_item',        'method' => 'GET',    'path' => '/media/{id}',                'desc' => 'Get a single media item' ],
            [ 'name' => 'wp_upload_media_from_url', 'method' => 'POST',   'path' => '/media/upload-url',          'desc' => 'Upload image from a URL' ],
            [ 'name' => 'wp_upload_media',          'method' => 'POST',   'path' => '/media/upload',              'desc' => 'Upload file from base64 content' ],
            [ 'name' => 'wp_set_featured_image',    'method' => 'PUT',    'path' => '/posts/{id}/featured-image', 'desc' => 'Set the featured image on a post' ],
            [ 'name' => 'wp_update_media',          'method' => 'PUT',    'path' => '/media/{id}',                'desc' => 'Update media metadata' ],
            [ 'name' => 'wp_delete_media',          'method' => 'DELETE', 'path' => '/media/{id}',                'desc' => 'Delete a media item' ],
            [ 'name' => 'wp_count_media',           'method' => 'GET',    'path' => '/media/count',               'desc' => 'Count media items by MIME type' ],
            [ 'name' => 'wp_get_image_sizes',         'method' => 'GET',  'path' => '/media/image-sizes',         'desc' => 'List all registered image sizes' ],
            [ 'name' => 'wp_regenerate_thumbnails',   'method' => 'POST', 'path' => '/media/regenerate',          'desc' => 'Regenerate thumbnails for one or all images' ],
            [ 'name' => 'wp_get_attachment_metadata', 'method' => 'GET',  'path' => '/media/{id}/metadata',       'desc' => 'Get full attachment metadata (dimensions, alt, EXIF)' ],
        ],
    ],
    [
        'label' => 'Taxonomies', 'color' => '#34d399',
        'icon'  => 'M7 7h.01M7 3h5c.512 0 1.024.195 1.414.586l7 7a2 2 0 010 2.828l-7 7a2 2 0 01-2.828 0l-7-7A1.994 1.994 0 013 12V7a4 4 0 014-4z',
        'tools' => [
            [ 'name' => 'wp_get_categories',   'method' => 'GET',    'path' => '/categories',       'desc' => 'List all categories' ],
            [ 'name' => 'wp_get_tags',         'method' => 'GET',    'path' => '/tags',             'desc' => 'List all tags' ],
            [ 'name' => 'wp_get_taxonomies',   'method' => 'GET',    'path' => '/taxonomies',       'desc' => 'List registered taxonomies' ],
            [ 'name' => 'wp_create_term',      'method' => 'POST',   'path' => '/terms',            'desc' => 'Create a term in a taxonomy' ],
            [ 'name' => 'wp_update_term',      'method' => 'PUT',    'path' => '/terms/{id}',       'desc' => 'Update a term' ],
            [ 'name' => 'wp_delete_term',      'method' => 'DELETE', 'path' => '/terms/{id}',       'desc' => 'Delete a term from a taxonomy' ],
            [ 'name' => 'wp_add_post_terms',   'method' => 'PUT',    'path' => '/posts/{id}/terms', 'desc' => 'Add terms to a post' ],
            [ 'name' => 'wp_count_terms',      'method' => 'GET',    'path' => '/terms/count',      'desc' => 'Count terms in a taxonomy' ],
            [ 'name' => 'wp_get_term_meta',    'method' => 'GET',    'path' => '/terms/{id}/meta',  'desc' => 'Get term meta values' ],
            [ 'name' => 'wp_update_term_meta', 'method' => 'PUT',    'path' => '/terms/{id}/meta',  'desc' => 'Update term meta value' ],
            [ 'name' => 'wp_delete_term_meta', 'method' => 'DELETE', 'path' => '/terms/{id}/meta',  'desc' => 'Delete a term meta key' ],
        ],
    ],
    [
        'label' => 'Comments', 'color' => '#fbbf24',
        'icon'  => 'M8 12h.01M12 12h.01M16 12h.01M21 12c0 4.418-4.03 8-9 8a9.863 9.863 0 01-4.255-.949L3 20l1.395-3.72C3.512 15.042 3 13.574 3 12c0-4.418 4.03-8 9-8s9 3.582 9 8z',
        'tools' => [
            [ 'name' => 'wp_get_comments',         'method' => 'GET',    'path' => '/comments',              'desc' => 'List comments' ],
            [ 'name' => 'wp_create_comment',       'method' => 'POST',   'path' => '/comments',              'desc' => 'Create a new comment on a post' ],
            [ 'name' => 'wp_delete_comment',       'method' => 'DELETE', 'path' => '/comments/{id}',         'desc' => 'Delete or trash a comment' ],
            [ 'name' => 'wp_get_pending_comments', 'method' => 'GET',    'path' => '/comments/pending',      'desc' => 'Get comments awaiting moderation' ],
            [ 'name' => 'wp_approve_comment',      'method' => 'PUT',    'path' => '/comments/{id}/approve', 'desc' => 'Approve a pending comment' ],
            [ 'name' => 'wp_spam_comment',         'method' => 'PUT',    'path' => '/comments/{id}/spam',    'desc' => 'Mark a comment as spam' ],
            [ 'name' => 'wp_trash_comment',   'method' => 'PUT', 'path' => '/comments/{id}/trash', 'desc' => 'Trash a comment' ],
            [ 'name' => 'wp_update_comment', 'method' => 'PUT', 'path' => '/comments/{id}',       'desc' => 'Update comment content or author fields' ],
        ],
    ],
    [
        'label' => 'Users', 'color' => '#f87171',
        'icon'  => 'M12 4.354a4 4 0 110 5.292M15 21H3v-1a6 6 0 0112 0v1zm0 0h6v-1a6 6 0 00-9-5.197M13 7a4 4 0 11-8 0 4 4 0 018 0z',
        'tools' => [
            [ 'name' => 'wp_get_users',   'method' => 'GET',    'path' => '/users',      'desc' => 'List WordPress users' ],
            [ 'name' => 'wp_get_user',    'method' => 'GET',    'path' => '/users/{id}', 'desc' => 'Get a single user by ID' ],
            [ 'name' => 'wp_update_user', 'method' => 'PUT',    'path' => '/users/{id}', 'desc' => 'Update an existing user' ],
            [ 'name' => 'wp_delete_user',           'method' => 'DELETE', 'path' => '/users/{id}',           'desc' => 'Delete a WordPress user' ],
            [ 'name' => 'wp_get_user_sessions',     'method' => 'GET',    'path' => '/users/{id}/sessions',  'desc' => 'Get active sessions for a user' ],
            [ 'name' => 'wp_destroy_user_sessions', 'method' => 'DELETE', 'path' => '/users/{id}/sessions',  'desc' => 'Destroy all sessions for a user' ],
            [ 'name' => 'wp_get_user_roles',        'method' => 'GET',    'path' => '/users/roles',           'desc' => 'List all registered user roles and capabilities' ],
            [ 'name' => 'wp_assign_user_role',      'method' => 'PUT',    'path' => '/users/{id}/role',       'desc' => 'Change a user\'s role' ],
            [ 'name' => 'wp_get_users_by_role',     'method' => 'GET',    'path' => '/users/by-role/{role}',  'desc' => 'List users filtered by role' ],
            [ 'name' => 'wp_reset_user_password',   'method' => 'POST',   'path' => '/users/{id}/reset-pass', 'desc' => 'Send a password reset email to a user' ],
        ],
    ],
    [
        'label' => 'Meta', 'color' => '#38bdf8',
        'icon'  => 'M10 20l4-16m4 4l4 4-4 4M6 16l-4-4 4-4',
        'tools' => [
            [ 'name' => 'wp_get_post_meta',    'method' => 'GET',    'path' => '/posts/{id}/meta',       'desc' => 'Get post meta values' ],
            [ 'name' => 'wp_update_post_meta', 'method' => 'PUT',    'path' => '/posts/{id}/meta',       'desc' => 'Update a post meta value' ],
            [ 'name' => 'wp_delete_post_meta', 'method' => 'DELETE', 'path' => '/posts/{id}/meta/{key}', 'desc' => 'Delete a post meta key' ],
            [ 'name' => 'wp_get_user_meta',    'method' => 'GET',    'path' => '/users/{id}/meta',       'desc' => 'Get user meta values' ],
            [ 'name' => 'wp_update_user_meta', 'method' => 'PUT',    'path' => '/users/{id}/meta',       'desc' => 'Update a user meta value' ],
            [ 'name' => 'wp_delete_user_meta', 'method' => 'DELETE', 'path' => '/users/{id}/meta/{key}', 'desc' => 'Delete a user meta key' ],
        ],
    ],
    [
        'label' => 'Menus', 'color' => '#fb923c',
        'icon'  => 'M4 6h16M4 12h8m-8 6h16',
        'tools' => [
            [ 'name' => 'wp_get_menus',          'method' => 'GET',    'path' => '/menus',              'desc' => 'List all nav menus' ],
            [ 'name' => 'wp_get_menu_items',     'method' => 'GET',    'path' => '/menus/{id}/items',   'desc' => 'List items in a nav menu' ],
            [ 'name' => 'wp_create_menu_item',   'method' => 'POST',   'path' => '/menus/{id}/items',   'desc' => 'Create a new menu item' ],
            [ 'name' => 'wp_update_menu_item',   'method' => 'PUT',    'path' => '/menu-items/{id}',    'desc' => 'Update a menu item' ],
            [ 'name' => 'wp_delete_menu_item',   'method' => 'DELETE', 'path' => '/menu-items/{id}',    'desc' => 'Delete a menu item' ],
            [ 'name' => 'wp_reorder_menu_items', 'method' => 'PUT',    'path' => '/menus/{id}/reorder', 'desc' => 'Reorder menu items' ],
            [ 'name' => 'wp_create_menu',               'method' => 'POST',   'path' => '/menus',                   'desc' => 'Create a new navigation menu' ],
            [ 'name' => 'wp_delete_menu',               'method' => 'DELETE', 'path' => '/menus/{id}',              'desc' => 'Delete a navigation menu' ],
            [ 'name' => 'wp_get_nav_menu_locations',    'method' => 'GET',    'path' => '/menus/locations',         'desc' => 'List theme menu locations and assigned menus' ],
            [ 'name' => 'wp_assign_menu_to_location',   'method' => 'PUT',    'path' => '/menus/locations/{slug}',  'desc' => 'Assign a menu to a theme location' ],
        ],
    ],
    [
        'label' => 'Plugins & Themes', 'color' => '#e879f9',
        'icon'  => 'M7 21a4 4 0 01-4-4V5a2 2 0 012-2h4a2 2 0 012 2v12a4 4 0 01-4 4zm0 0h12a2 2 0 002-2v-4a2 2 0 00-2-2h-2.343M11 7.343l1.657-1.657a2 2 0 012.828 0l2.829 2.829a2 2 0 010 2.828l-8.486 8.485M7 17h.01',
        'tools' => [
            [ 'name' => 'wp_get_plugins',        'method' => 'GET',  'path' => '/plugins',           'desc' => 'List all installed plugins' ],
            [ 'name' => 'wp_activate_plugin',    'method' => 'POST', 'path' => '/plugins/activate',  'desc' => 'Activate an installed plugin' ],
            [ 'name' => 'wp_deactivate_plugin',  'method' => 'POST', 'path' => '/plugins/deactivate','desc' => 'Deactivate an active plugin' ],
            [ 'name' => 'wp_get_themes',         'method' => 'GET',  'path' => '/themes',            'desc' => 'List all installed themes' ],
            [ 'name' => 'wp_get_active_theme',   'method' => 'GET',  'path' => '/themes/active',     'desc' => 'Get active theme info' ],
            [ 'name' => 'wp_get_theme_mods',     'method' => 'GET',  'path' => '/themes/mods',       'desc' => 'Get all theme modifications' ],
            [ 'name' => 'wp_get_custom_css',     'method' => 'GET',  'path' => '/themes/custom-css', 'desc' => 'Get the active theme custom CSS' ],
        ],
    ],
    [
        'label' => 'SEO', 'color' => '#4ade80',
        'icon'  => 'M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z',
        'tools' => [
            [ 'name' => 'wp_get_seo_meta',    'method' => 'GET', 'path' => '/posts/{id}/seo', 'desc' => 'Get SEO meta (Yoast / Rank Math)' ],
            [ 'name' => 'wp_update_seo_meta', 'method' => 'PUT', 'path' => '/posts/{id}/seo', 'desc' => 'Update SEO meta for a post' ],
        ],
    ],
    [
        'label' => 'Site / Options', 'color' => '#94a3b8',
        'icon'  => 'M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 002.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 001.065 2.572c1.756.426 1.756 2.924 0 3.35a1.724 1.724 0 00-1.066 2.573c.94 1.543-.826 3.31-2.37 2.37a1.724 1.724 0 00-2.572 1.065c-.426 1.756-2.924 1.756-3.35 0a1.724 1.724 0 00-2.573-1.066c-1.543.94-3.31-.826-2.37-2.37a1.724 1.724 0 00-1.065-2.572c-1.756-.426-1.756-2.924 0-3.35a1.724 1.724 0 001.066-2.573c-.94-1.543.826-3.31 2.37-2.37.996.608 2.296.07 2.572-1.065z',
        'tools' => [
            [ 'name' => 'wp_get_site_info',       'method' => 'GET',  'path' => '/site',           'desc' => 'Get basic site information' ],
            [ 'name' => 'wp_search',              'method' => 'GET',  'path' => '/search',         'desc' => 'Search WordPress content' ],
            [ 'name' => 'wp_get_site_health',     'method' => 'GET',  'path' => '/site/health',    'desc' => 'Get site health info' ],
            [ 'name' => 'wp_get_option',          'method' => 'GET',  'path' => '/options/{name}',   'desc' => 'Get a WordPress option value' ],
            [ 'name' => 'wp_get_plugin_settings', 'method' => 'GET',  'path' => '/options/plugin',   'desc' => 'Get plugin option values by slug' ],
            [ 'name' => 'wp_send_email',          'method' => 'POST', 'path' => '/email',            'desc' => 'Send an email via wp_mail' ],
            [ 'name' => 'wp_list_cron_jobs',      'method' => 'GET',  'path' => '/cron',             'desc' => 'List scheduled WP-Cron jobs' ],
            [ 'name' => 'wp_flush_rewrite_rules', 'method' => 'POST', 'path' => '/site/flush-rewrites','desc' => 'Flush and regenerate rewrite rules' ],
            [ 'name' => 'wp_run_shortcode',       'method' => 'POST', 'path' => '/shortcode',        'desc' => 'Execute a shortcode and return the HTML output' ],
        ],
    ],
    [
        'label' => 'Revisions', 'color' => '#67e8f9',
        'icon'  => 'M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z',
        'tools' => [
            [ 'name' => 'wp_get_post_revisions',        'method' => 'GET',  'path' => '/posts/{id}/revisions',   'desc' => 'List revisions for a post' ],
            [ 'name' => 'wp_restore_revision',          'method' => 'PUT',  'path' => '/revisions/{id}/restore', 'desc' => 'Restore post to a previous revision' ],
            [ 'name' => 'wp_get_permalink_structure', 'method' => 'GET',  'path' => '/site/permalinks', 'desc' => 'Get the permalink structure' ],
            [ 'name' => 'wp_get_reusable_blocks',     'method' => 'GET',  'path' => '/blocks',          'desc' => 'List reusable blocks' ],
            [ 'name' => 'wp_create_reusable_block', 'method' => 'POST', 'path' => '/blocks', 'desc' => 'Create a new reusable block' ],
        ],
    ],
    [
        'label' => 'Cache', 'color' => '#f97316',
        'icon'  => 'M5 12h14M5 12a2 2 0 01-2-2V6a2 2 0 012-2h14a2 2 0 012 2v4a2 2 0 01-2 2M5 12a2 2 0 00-2 2v4a2 2 0 002 2h14a2 2 0 002-2v-4a2 2 0 00-2-2m-2-4h.01M17 16h.01',
        'tools' => [
            [ 'name' => 'wp_get_transient',    'method' => 'GET',    'path' => '/cache/transient/{key}', 'desc' => 'Get a transient value' ],
            [ 'name' => 'wp_set_transient',    'method' => 'PUT',    'path' => '/cache/transient/{key}', 'desc' => 'Set a transient value with expiration' ],
            [ 'name' => 'wp_delete_transient', 'method' => 'DELETE', 'path' => '/cache/transient/{key}', 'desc' => 'Delete a transient' ],
            [ 'name' => 'wp_flush_cache',      'method' => 'POST',   'path' => '/cache/flush',           'desc' => 'Flush the WordPress object cache' ],
            [ 'name' => 'wp_purge_cache',      'method' => 'POST',   'path' => '/cache/purge',           'desc' => 'Purge full-page cache (Rocket, W3TC, etc.)' ],
        ],
    ],
    [
        'label' => 'Blocks', 'color' => '#818cf8',
        'icon'  => 'M4 5a1 1 0 011-1h4a1 1 0 011 1v4a1 1 0 01-1 1H5a1 1 0 01-1-1V5zM14 5a1 1 0 011-1h4a1 1 0 011 1v4a1 1 0 01-1 1h-4a1 1 0 01-1-1V5zM4 15a1 1 0 011-1h4a1 1 0 011 1v4a1 1 0 01-1 1H5a1 1 0 01-1-1v-4zM14 15a1 1 0 011-1h4a1 1 0 011 1v4a1 1 0 01-1 1h-4a1 1 0 01-1-1v-4z',
        'tools' => [
            [ 'name' => 'wp_parse_blocks',       'method' => 'POST', 'path' => '/blocks/parse',    'desc' => 'Parse Gutenberg block structure from post content' ],
            [ 'name' => 'wp_get_block_patterns', 'method' => 'GET',  'path' => '/blocks/patterns', 'desc' => 'List all registered block patterns' ],
        ],
    ],
    [
        'label' => 'WooCommerce', 'color' => '#7c3aed', 'addon' => true,
        'icon'  => 'M3 3h2l.4 2M7 13h10l4-8H5.4M7 13L5.4 5M7 13l-2.293 2.293c-.63.63-.184 1.707.707 1.707H17m0 0a2 2 0 100 4 2 2 0 000-4zm-8 2a2 2 0 11-4 0 2 2 0 014 0z',
        'tools' => [
            [ 'name' => 'wc_get_products',        'method' => 'GET',    'path' => '/wc/products',            'desc' => 'List WooCommerce products' ],
            [ 'name' => 'wc_create_product',      'method' => 'POST',   'path' => '/wc/products',            'desc' => 'Create a new WooCommerce product' ],
            [ 'name' => 'wc_update_product',      'method' => 'PUT',    'path' => '/wc/products/{id}',       'desc' => 'Update a WooCommerce product' ],
            [ 'name' => 'wc_delete_product',      'method' => 'DELETE', 'path' => '/wc/products/{id}',       'desc' => 'Delete a WooCommerce product' ],
            [ 'name' => 'wc_get_orders',          'method' => 'GET',    'path' => '/wc/orders',              'desc' => 'List WooCommerce orders' ],
            [ 'name' => 'wc_update_order_status', 'method' => 'PUT',    'path' => '/wc/orders/{id}/status',  'desc' => 'Update order status' ],
            [ 'name' => 'wc_refund_order',        'method' => 'POST',   'path' => '/wc/orders/{id}/refund',  'desc' => 'Create a refund for an order' ],
            [ 'name' => 'wc_get_customers',       'method' => 'GET',    'path' => '/wc/customers',           'desc' => 'List WooCommerce customers' ],
            [ 'name' => 'wc_get_coupons',         'method' => 'GET',    'path' => '/wc/coupons',             'desc' => 'List WooCommerce coupons' ],
            [ 'name' => 'wc_create_coupon',       'method' => 'POST',   'path' => '/wc/coupons',             'desc' => 'Create a new coupon' ],
            [ 'name' => 'wc_get_inventory',            'method' => 'GET',    'path' => '/wc/inventory',                    'desc' => 'Get product inventory levels' ],
            [ 'name' => 'wc_update_stock',             'method' => 'PUT',    'path' => '/wc/products/{id}/stock',           'desc' => 'Update product stock quantity' ],
            [ 'name' => 'wc_get_product_categories',   'method' => 'GET',    'path' => '/wc/categories',                   'desc' => 'List WooCommerce product categories' ],
            [ 'name' => 'wc_get_store_stats',          'method' => 'GET',    'path' => '/wc/stats',                        'desc' => 'Get store revenue, orders, and customer stats' ],
            [ 'name' => 'wc_get_shipping_zones',       'method' => 'GET',    'path' => '/wc/shipping-zones',               'desc' => 'List shipping zones and their methods' ],
            [ 'name' => 'wc_get_payment_gateways',     'method' => 'GET',    'path' => '/wc/payment-gateways',             'desc' => 'List configured payment gateways' ],
            [ 'name' => 'wc_get_tax_rates',            'method' => 'GET',    'path' => '/wc/tax-rates',                    'desc' => 'List WooCommerce tax rates and classes' ],
            [ 'name' => 'wc_get_order',                'method' => 'GET',    'path' => '/wc/orders/{id}',                  'desc' => 'Get full details of a single order' ],
            [ 'name' => 'wc_get_order_notes',          'method' => 'GET',    'path' => '/wc/orders/{id}/notes',            'desc' => 'List notes and history for an order' ],
            [ 'name' => 'wc_add_order_note',           'method' => 'POST',   'path' => '/wc/orders/{id}/notes',            'desc' => 'Add a private or customer note to an order' ],
            [ 'name' => 'wc_get_coupon',               'method' => 'GET',    'path' => '/wc/coupons/{id}',                 'desc' => 'Get a single coupon by ID or code' ],
            [ 'name' => 'wc_update_coupon',            'method' => 'PUT',    'path' => '/wc/coupons/{id}',                 'desc' => 'Update an existing coupon' ],
            [ 'name' => 'wc_delete_coupon',            'method' => 'DELETE', 'path' => '/wc/coupons/{id}',                 'desc' => 'Delete a coupon' ],
            [ 'name' => 'wc_get_product_variations',   'method' => 'GET',    'path' => '/wc/products/{id}/variations',     'desc' => 'List all variations of a variable product' ],
            [ 'name' => 'wc_get_variation',            'method' => 'GET',    'path' => '/wc/products/{id}/variations/{v}', 'desc' => 'Get a single product variation' ],
            [ 'name' => 'wc_create_variation',         'method' => 'POST',   'path' => '/wc/products/{id}/variations',     'desc' => 'Create a variation on a variable product' ],
            [ 'name' => 'wc_update_variation',         'method' => 'PUT',    'path' => '/wc/products/{id}/variations/{v}', 'desc' => 'Update variation price/stock/attributes' ],
            [ 'name' => 'wc_delete_variation',         'method' => 'DELETE', 'path' => '/wc/products/{id}/variations/{v}', 'desc' => 'Delete a product variation' ],
            [ 'name' => 'wc_batch_update_variations',  'method' => 'PUT',    'path' => '/wc/products/{id}/variations',     'desc' => 'Bulk-update multiple variations at once' ],
            [ 'name' => 'wc_get_product_attributes',   'method' => 'GET',    'path' => '/wc/attributes',                   'desc' => 'List all global product attributes' ],
            [ 'name' => 'wc_create_product_attribute', 'method' => 'POST',   'path' => '/wc/attributes',                   'desc' => 'Create a new global product attribute' ],
            [ 'name' => 'wc_get_attribute_terms',      'method' => 'GET',    'path' => '/wc/attributes/{id}/terms',        'desc' => 'List terms for a product attribute' ],
            [ 'name' => 'wc_set_product_attributes',   'method' => 'PUT',    'path' => '/wc/products/{id}/attributes',     'desc' => 'Set attributes on a product' ],
        ],
    ],
    [
        'label' => 'ACF', 'color' => '#0ea5e9', 'addon' => true,
        'icon'  => 'M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-3 7h3m-3 4h3m-6-4h.01M9 16h.01',
        'tools' => [
            [ 'name' => 'wp_get_acf_fields',       'method' => 'GET', 'path' => '/acf/fields/{post_id}', 'desc' => 'Get all ACF fields for a post' ],
            [ 'name' => 'wp_update_acf_field',     'method' => 'PUT', 'path' => '/acf/fields/{post_id}', 'desc' => 'Update an ACF field value' ],
            [ 'name' => 'wp_get_acf_field_groups', 'method' => 'GET', 'path' => '/acf/groups',           'desc' => 'List all ACF field groups' ],
        ],
    ],
    [
        'label' => 'Widgets', 'color' => '#f59e0b',
        'icon'  => 'M4 5a1 1 0 011-1h14a1 1 0 011 1v2a1 1 0 01-1 1H5a1 1 0 01-1-1V5zM4 13a1 1 0 011-1h6a1 1 0 011 1v6a1 1 0 01-1 1H5a1 1 0 01-1-1v-6zM16 13a1 1 0 011-1h2a1 1 0 011 1v6a1 1 0 01-1 1h-2a1 1 0 01-1-1v-6z',
        'tools' => [
            [ 'name' => 'wp_get_registered_sidebars', 'method' => 'GET', 'path' => '/widgets/sidebars',           'desc' => 'List all registered widget areas' ],
            [ 'name' => 'wp_get_sidebar_widgets',     'method' => 'GET', 'path' => '/widgets/sidebars/{sidebar}', 'desc' => 'Get widgets in a specific sidebar' ],
        ],
    ],
    [
        'label' => 'Dev Tools', 'color' => '#6366f1',
        'icon'  => 'M8 9l3 3-3 3m5 0h3M5 20h14a2 2 0 002-2V6a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z',
        'tools' => [
            [ 'name' => 'wp_get_server_info',        'method' => 'GET',  'path' => '/dev/server-info',      'desc' => 'PHP version, memory limits, WordPress environment' ],
            [ 'name' => 'wp_get_database_size',      'method' => 'GET',  'path' => '/dev/db-size',          'desc' => 'Size and row count for every database table' ],
            [ 'name' => 'wp_optimize_tables',        'method' => 'POST', 'path' => '/dev/db-optimize',      'desc' => 'Optimize all WordPress database tables' ],
            [ 'name' => 'wp_search_replace_content', 'method' => 'POST', 'path' => '/dev/search-replace',   'desc' => 'Find & replace text in post content (bulk, dry-run support)' ],
            [ 'name' => 'wp_get_debug_log',          'method' => 'GET',  'path' => '/dev/debug-log',        'desc' => 'Read last N lines from wp-content/debug.log' ],
        ],
    ],
    [
        'label' => 'Elementor', 'color' => '#e2334d', 'addon' => true,
        'icon'  => 'M11 4H4a2 2 0 00-2 2v14a2 2 0 002 2h14a2 2 0 002-2v-7M18.5 2.5a2.121 2.121 0 013 3L12 15l-4 1 1-4 9.5-9.5z',
        'tools' => [
            [ 'name' => 'elementor_list_templates',   'method' => 'GET',  'path' => '/elementor/templates',          'desc' => 'List all saved Elementor templates' ],
            [ 'name' => 'elementor_clone_page',       'method' => 'POST', 'path' => '/elementor/pages/{id}/clone',   'desc' => 'Clone a page and its Elementor data' ],
            [ 'name' => 'elementor_get_page_outline', 'method' => 'GET',  'path' => '/elementor/pages/{id}/outline', 'desc' => 'Get sections/widgets structure of a page' ],
            [ 'name' => 'elementor_bulk_replace_text','method' => 'POST', 'path' => '/elementor/replace-text',       'desc' => 'Find and replace text across all Elementor pages' ],
            [ 'name' => 'elementor_swap_image',       'method' => 'POST', 'path' => '/elementor/swap-image',         'desc' => 'Replace an image URL across all pages' ],
            [ 'name' => 'elementor_import_template',  'method' => 'POST', 'path' => '/elementor/templates',          'desc' => 'Import an Elementor template from JSON' ],
        ],
    ],
    [
        'label' => 'Forms', 'color' => '#10b981', 'addon' => true,
        'icon'  => 'M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z',
        'tools' => [
            [ 'name' => 'gf_get_forms',   'method' => 'GET', 'path' => '/gf/forms',              'desc' => 'List Gravity Forms' ],
            [ 'name' => 'gf_get_entries', 'method' => 'GET', 'path' => '/gf/forms/{id}/entries', 'desc' => 'Get entries for a Gravity Form' ],
        ],
    ],
];

usort( $tool_groups, fn( $a, $b ) => (int) ! empty( $a['addon'] ) - (int) ! empty( $b['addon'] ) );
?>

<div class="bcsmcp-wrap">

    <!-- ── Header ── -->
    <div class="bcsmcp-page-header">
        <div class="bcsmcp-page-header__left">
            <h1 class="bcsmcp-page-title">
                <svg width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M9 3H5a2 2 0 00-2 2v4m6-6h10a2 2 0 012 2v4M9 3v18m0 0h10a2 2 0 002-2V9M9 21H5a2 2 0 01-2-2V9m0 0h18"/></svg>
                <?php esc_html_e( 'Dashboard', 'bcs-mcp-manager' ); ?>
            </h1>
            <span class="bcsmcp-version-badge">v<?php echo esc_html( BCS_MCP_VERSION ); ?></span>
        </div>
        <div class="bcsmcp-page-header__actions">
            <span class="bcsmcp-server-status <?php echo $enabled ? 'is-online' : 'is-offline'; ?>">
                <span class="bcsmcp-status-dot"></span>
                <?php echo $enabled ? esc_html__( 'Server Online', 'bcs-mcp-manager' ) : esc_html__( 'Server Offline', 'bcs-mcp-manager' ); ?>
            </span>
            <a href="<?php echo esc_url( admin_url( 'admin.php?page=bcs-mcp-settings' ) ); ?>" class="bcsmcp-btn bcsmcp-btn-secondary">
                <svg width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 002.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 001.065 2.572c1.756.426 1.756 2.924 0 3.35a1.724 1.724 0 00-1.066 2.573c.94 1.543-.826 3.31-2.37 2.37a1.724 1.724 0 00-2.572 1.065c-.426 1.756-2.924 1.756-3.35 0a1.724 1.724 0 00-2.573-1.066c-1.543.94-3.31-.826-2.37-2.37a1.724 1.724 0 00-1.065-2.572c-1.756-.426-1.756-2.924 0-3.35a1.724 1.724 0 001.066-2.573c-.94-1.543.826-3.31 2.37-2.37.996.608 2.296.07 2.572-1.065z"/><circle cx="12" cy="12" r="3"/></svg>
                <?php esc_html_e( 'Settings', 'bcs-mcp-manager' ); ?>
            </a>
        </div>
    </div>

    <div class="bcsmcp-dash-body">

        <!-- ── MCP URL banner ── -->
        <div class="bcsmcp-url-banner">
            <div class="bcsmcp-url-banner__label">
                <svg width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M13.828 10.172a4 4 0 00-5.656 0l-4 4a4 4 0 105.656 5.656l1.102-1.101m-.758-4.899a4 4 0 005.656 0l4-4a4 4 0 00-5.656-5.656l-1.1 1.1"/></svg>
                <?php esc_html_e( 'MCP Endpoint', 'bcs-mcp-manager' ); ?>
            </div>
            <div class="bcsmcp-url-banner__url">
                <input type="text" id="bcsmcp-dash-mcp-url" class="bcsmcp-input bcsmcp-input--mono" value="<?php echo esc_attr( $mcp_url ); ?>" readonly>
                <button class="bcsmcp-btn bcsmcp-btn-secondary bcsmcp-copy-btn" data-target="bcsmcp-dash-mcp-url">
                    <svg width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><rect x="9" y="9" width="13" height="13" rx="2"/><path stroke-linecap="round" d="M5 15H4a2 2 0 01-2-2V4a2 2 0 012-2h9a2 2 0 012 2v1"/></svg>
                    <?php esc_html_e( 'Copy', 'bcs-mcp-manager' ); ?>
                </button>
            </div>
            <?php if ( ! $enabled ) : ?>
            <div class="bcsmcp-url-banner__warning">
                <svg width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/></svg>
                <?php esc_html_e( 'Server is disabled. Enable it in Settings to accept connections.', 'bcs-mcp-manager' ); ?>
                <a href="<?php echo esc_url( admin_url( 'admin.php?page=bcs-mcp-settings' ) ); ?>"><?php esc_html_e( 'Enable now →', 'bcs-mcp-manager' ); ?></a>
            </div>
            <?php endif; ?>
        </div>

        <!-- ── Stat cards ── -->
        <div class="bcsmcp-stat-cards">
            <div class="bcsmcp-stat-card">
                <div class="bcsmcp-stat-card__icon" style="--card-color:#4f8ef7">
                    <svg width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M13 10V3L4 14h7v7l9-11h-7z"/></svg>
                </div>
                <div class="bcsmcp-stat-card__body">
                    <div class="bcsmcp-stat-card__value"><?php echo esc_html( number_format_i18n( $total_tools ) ); ?></div>
                    <div class="bcsmcp-stat-card__label"><?php esc_html_e( 'Available Tools', 'bcs-mcp-manager' ); ?></div>
                </div>
            </div>
            <div class="bcsmcp-stat-card">
                <div class="bcsmcp-stat-card__icon" style="--card-color:#34d399">
                    <svg width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M9 19v-6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2a2 2 0 002-2zm0 0V9a2 2 0 012-2h2a2 2 0 012 2v10m-6 0a2 2 0 002 2h2a2 2 0 002-2m0 0V5a2 2 0 012-2h2a2 2 0 012 2v14a2 2 0 01-2 2h-2a2 2 0 01-2-2z"/></svg>
                </div>
                <div class="bcsmcp-stat-card__body">
                    <div class="bcsmcp-stat-card__value"><?php echo esc_html( number_format_i18n( $total_calls ) ); ?></div>
                    <div class="bcsmcp-stat-card__label"><?php esc_html_e( 'Calls (90 days)', 'bcs-mcp-manager' ); ?></div>
                </div>
            </div>
            <div class="bcsmcp-stat-card">
                <div class="bcsmcp-stat-card__icon" style="--card-color:#fbbf24">
                    <svg width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                </div>
                <div class="bcsmcp-stat-card__body">
                    <div class="bcsmcp-stat-card__value"><?php echo esc_html( number_format_i18n( $calls_today ) ); ?></div>
                    <div class="bcsmcp-stat-card__label"><?php esc_html_e( 'Calls Today', 'bcs-mcp-manager' ); ?></div>
                </div>
            </div>
            <div class="bcsmcp-stat-card">
                <div class="bcsmcp-stat-card__icon" style="--card-color:#34d399">
                    <svg width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg>
                </div>
                <div class="bcsmcp-stat-card__body">
                    <div class="bcsmcp-stat-card__value"><?php echo esc_html( number_format_i18n( $success_today ) ); ?></div>
                    <div class="bcsmcp-stat-card__label"><?php esc_html_e( 'Success Today', 'bcs-mcp-manager' ); ?></div>
                </div>
            </div>
            <div class="bcsmcp-stat-card">
                <div class="bcsmcp-stat-card__icon" style="--card-color:#f87171">
                    <svg width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/></svg>
                </div>
                <div class="bcsmcp-stat-card__body">
                    <div class="bcsmcp-stat-card__value"><?php echo esc_html( number_format_i18n( $failed_today ) ); ?></div>
                    <div class="bcsmcp-stat-card__label"><?php esc_html_e( 'Failed Today', 'bcs-mcp-manager' ); ?></div>
                </div>
            </div>
            <div class="bcsmcp-stat-card">
                <div class="bcsmcp-stat-card__icon" style="--card-color:#f87171">
                    <svg width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z"/></svg>
                </div>
                <div class="bcsmcp-stat-card__body">
                    <div class="bcsmcp-stat-card__value"><?php echo esc_html( $oauth_clients ); ?></div>
                    <div class="bcsmcp-stat-card__label"><?php esc_html_e( 'OAuth Clients', 'bcs-mcp-manager' ); ?></div>
                </div>
            </div>
        </div>

        <!-- ── Recent Activity (full-width, above grid) ── -->
        <div class="bcsmcp-card">
            <div class="bcsmcp-card-header" style="display:flex;align-items:center;justify-content:space-between">
                <h2 class="bcsmcp-card-title">
                    <svg width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                    <?php esc_html_e( 'Recent Activity', 'bcs-mcp-manager' ); ?>
                </h2>
                <a href="<?php echo esc_url( admin_url( 'admin.php?page=bcs-mcp-logs' ) ); ?>" class="bcsmcp-btn bcsmcp-btn-ghost bcsmcp-btn-xs">
                    <?php esc_html_e( 'View all →', 'bcs-mcp-manager' ); ?>
                </a>
            </div>
            <div class="bcsmcp-card-body" style="padding:0">
                <?php if ( empty( $recent_logs ) ) : ?>
                    <div class="bcsmcp-empty-state" style="padding:32px 20px">
                        <svg width="32" height="32" fill="none" stroke="currentColor" stroke-width="1.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/></svg>
                        <p><?php esc_html_e( 'No activity yet. Connect an AI client to get started.', 'bcs-mcp-manager' ); ?></p>
                    </div>
                <?php else : ?>
                    <div class="bcsmcp-activity-list">
                        <?php foreach ( $recent_logs as $log ) :
                            $is_error    = $log['status'] === 'error';
                            $client      = $log['mcp_server'] ?: 'Unknown';
                            $client_disp = ( $client === 'AI Connector' ) ? 'Unknown' : $client;
                            $ct_color    = $client_colors[ $client_disp ] ?? '#6b7280';
                        ?>
                        <div class="bcsmcp-activity-item">
                            <div class="bcsmcp-activity-item__dot <?php echo $is_error ? 'is-error' : ''; ?>"></div>
                            <div class="bcsmcp-activity-item__body">
                                <code class="bcsmcp-code bcsmcp-code--sm"><?php echo esc_html( $log['action'] ); ?></code>
                                <span class="bcsmcp-client-tag" style="--ct-color:<?php echo esc_attr( $ct_color ); ?>"><?php echo esc_html( $client_disp ); ?></span>
                                <span class="bcsmcp-activity-item__time"><?php echo esc_html( human_time_diff( strtotime( $log['timestamp'] ) ) ); ?> ago</span>
                            </div>
                            <span class="bcsmcp-badge bcsmcp-badge--<?php echo $is_error ? 'danger' : 'success'; ?>" style="font-size:.7rem">
                                <?php echo esc_html( ucfirst( $log['status'] ) ); ?>
                            </span>
                        </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <!-- ── Main two-column grid ── -->
        <div class="bcsmcp-dash-grid">

            <!-- LEFT: tools only -->
            <div class="bcsmcp-dash-col bcsmcp-dash-col--main">

                <!-- Tool Groups -->
                <div class="bcsmcp-card">
                    <div class="bcsmcp-card-header" style="display:flex;align-items:flex-start;justify-content:space-between;gap:12px;flex-wrap:wrap">
                        <div>
                            <h2 class="bcsmcp-card-title">
                                <svg width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M4 6a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2H6a2 2 0 01-2-2V6zm10 0a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2h-2a2 2 0 01-2-2V6zM4 16a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2H6a2 2 0 01-2-2v-2zm10 0a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2h-2a2 2 0 01-2-2v-2z"/></svg>
                                <?php esc_html_e( 'WordPress Tools', 'bcs-mcp-manager' ); ?>
                            </h2>
                            <?php /* translators: 1: Total number of tools. 2: Number of tool categories. */ ?>
                            <p class="bcsmcp-card-desc"><?php printf( esc_html__( '%1$d tools across %2$d categories — callable by any connected AI client.', 'bcs-mcp-manager' ), (int) $total_tools, count( $tool_groups ) ); ?></p>
                        </div>
                        <div class="bcsmcp-tools-header-actions">
                            <div class="bcsmcp-tools-search-wrap">
                                <input type="search" id="bcsmcp-tools-search" class="bcsmcp-tools-search-input" placeholder="<?php esc_attr_e( 'Search tools…', 'bcs-mcp-manager' ); ?>" autocomplete="off" spellcheck="false">
                                <svg class="bcsmcp-tools-search-icon" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><circle cx="11" cy="11" r="8"/><path stroke-linecap="round" stroke-linejoin="round" d="M21 21l-4.35-4.35"/></svg>
                            </div>
                            <button type="button" id="bcsmcp-expand-tools" class="bcsmcp-btn bcsmcp-btn-secondary bcsmcp-btn-sm">
                                <?php esc_html_e( 'Expand all', 'bcs-mcp-manager' ); ?>
                            </button>
                        </div>
                    </div>
                    <p id="bcsmcp-tools-no-results" class="bcsmcp-help" style="padding:12px 20px;margin:0;display:none;border-bottom:1px solid var(--bcsmcp-border-light)"><?php esc_html_e( 'No tools match your search.', 'bcs-mcp-manager' ); ?></p>
                    <div class="bcsmcp-card-body" style="padding:0">
                        <div class="bcsmcp-accordion" id="bcsmcp-tools-accordion">
                            <?php foreach ( $tool_groups as $group ) :
                                $count = count( $group['tools'] );
                            ?>
                            <div class="bcsmcp-accordion-item">
                                <button class="bcsmcp-accordion-header" type="button">
                                    <div class="bcsmcp-accordion-header__left">
                                        <div class="bcsmcp-tool-group__icon" style="--tg-color:<?php echo esc_attr( $group['color'] ); ?>">
                                            <svg width="14" height="14" fill="none" stroke="currentColor" stroke-width="1.75" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="<?php echo esc_attr( $group['icon'] ); ?>"/></svg>
                                        </div>
                                        <span class="bcsmcp-accordion-header__name"><?php echo esc_html( $group['label'] ); ?></span>
                                        <span class="bcsmcp-accordion-header__count"><?php echo esc_html( $count ); ?> <?php esc_html_e( 'tools', 'bcs-mcp-manager' ); ?></span>
                                        <?php if ( ! empty( $group['addon'] ) ) : ?>
                                        <span class="bcsmcp-addon-badge"><?php esc_html_e( 'requires plugin', 'bcs-mcp-manager' ); ?></span>
                                        <?php endif; ?>
                                    </div>
                                    <svg class="bcsmcp-accordion-chevron" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7"/></svg>
                                </button>
                                <div class="bcsmcp-accordion-body" hidden>
                                    <div class="bcsmcp-tool-list">
                                        <?php foreach ( $group['tools'] as $tool ) : ?>
                                        <div class="bcsmcp-tool-row">
                                            <code class="bcsmcp-code bcsmcp-code--xs"><?php echo esc_html( $tool['name'] ); ?></code>
                                            <span class="bcsmcp-method-badge bcsmcp-method-badge--<?php echo esc_attr( strtolower( $tool['method'] ) ); ?>"><?php echo esc_html( $tool['method'] ); ?></span>
                                            <span class="bcsmcp-tool-row__path"><?php echo esc_html( $tool['path'] ); ?></span>
                                            <span class="bcsmcp-tool-row__desc"><?php echo esc_html( $tool['desc'] ); ?></span>
                                        </div>
                                        <?php endforeach; ?>
                                    </div>
                                </div>
                            </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <div class="bcsmcp-tools-note">
                        <svg width="13" height="13" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
                        <?php esc_html_e( 'WooCommerce, ACF, Elementor, and Gravity Forms tools only appear when those plugins are active on your site.', 'bcs-mcp-manager' ); ?>
                    </div>
                </div>

            </div>

            <!-- RIGHT: connectors + top tools + quick connect -->
            <div class="bcsmcp-dash-col bcsmcp-dash-col--side">

                <!-- Top Tools -->
                <?php if ( ! empty( $top_tools ) ) : ?>
                <div class="bcsmcp-card">
                    <div class="bcsmcp-card-header">
                        <h2 class="bcsmcp-card-title">
                            <svg width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M11.049 2.927c.3-.921 1.603-.921 1.902 0l1.519 4.674a1 1 0 00.95.69h4.915c.969 0 1.371 1.24.588 1.81l-3.976 2.888a1 1 0 00-.363 1.118l1.518 4.674c.3.922-.755 1.688-1.538 1.118l-3.976-2.888a1 1 0 00-1.176 0l-3.976 2.888c-.783.57-1.838-.197-1.538-1.118l1.518-4.674a1 1 0 00-.363-1.118l-3.976-2.888c-.784-.57-.38-1.81.588-1.81h4.914a1 1 0 00.951-.69l1.519-4.674z"/></svg>
                            <?php esc_html_e( 'Most Used Tools', 'bcs-mcp-manager' ); ?>
                        </h2>
                    </div>
                    <div class="bcsmcp-card-body" style="padding:12px 20px">
                        <?php
                        $max_cnt = (int) ( $top_tools[0]['cnt'] ?? 1 );
                        foreach ( $top_tools as $i => $t ) :
                            $pct = $max_cnt > 0 ? round( $t['cnt'] / $max_cnt * 100 ) : 0;
                            $colors = [ '#4f8ef7', '#34d399', '#fbbf24', '#f87171', '#a78bfa' ];
                            $color  = $colors[ $i ] ?? '#4f8ef7';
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
                    </div>
                </div>
                <?php endif; ?>

                <!-- Quick Connect -->
                <div class="bcsmcp-card">
                    <div class="bcsmcp-card-header">
                        <h2 class="bcsmcp-card-title">
                            <svg width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                            <?php esc_html_e( 'Quick Connect', 'bcs-mcp-manager' ); ?>
                        </h2>
                    </div>
                    <div class="bcsmcp-card-body" style="padding:12px 20px 20px">
                        <p class="bcsmcp-help" style="margin:0 0 14px"><?php esc_html_e( 'Add this MCP server to your AI client in one step:', 'bcs-mcp-manager' ); ?></p>

                        <div class="bcsmcp-qc-clients">
                            <?php
                            $clients = [
                                [ 'name' => 'Claude.ai',      'step' => __( 'Settings → Integrations → Add integration → Custom MCP', 'bcs-mcp-manager' ) ],
                                [ 'name' => 'Claude Desktop', 'step' => __( 'claude_desktop_config.json → mcpServers', 'bcs-mcp-manager' ) ],
                                [ 'name' => 'Cursor',         'step' => __( 'Settings → MCP → Add New Server → HTTP', 'bcs-mcp-manager' ) ],
                                [ 'name' => 'ChatGPT',        'step' => __( 'Settings → Connectors → MCP Server', 'bcs-mcp-manager' ) ],
                            ];
                            foreach ( $clients as $c ) : ?>
                            <div class="bcsmcp-qc-client">
                                <div class="bcsmcp-qc-client__name"><?php echo esc_html( $c['name'] ); ?></div>
                                <div class="bcsmcp-qc-client__step"><?php echo esc_html( $c['step'] ); ?></div>
                            </div>
                            <?php endforeach; ?>
                        </div>

                    </div>
                </div>

            </div>

        </div><!-- .bcsmcp-dash-grid -->

    </div><!-- .bcsmcp-dash-body -->

</div><!-- .bcsmcp-wrap -->
