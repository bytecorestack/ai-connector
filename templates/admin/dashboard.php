<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound

global $wpdb;

$settings      = get_option( 'bcs_mcp_settings', [] );
$enabled       = ! empty( $settings['enabled'] );
$log_table     = $wpdb->prefix . 'bcs_mcp_logs';

// Stats
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
$calls_90_days = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE timestamp >= %s', $log_table, wp_date( 'Y-m-d H:i:s', time() - 90 * DAY_IN_SECONDS ) ) );
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
$calls_today   = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE DATE(timestamp) = %s', $log_table, current_time( 'Y-m-d' ) ) );
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
$success_today = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE DATE(timestamp) = %s AND status = 'success'", $log_table, current_time( 'Y-m-d' ) ) );
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
$failed_today  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE DATE(timestamp) = %s AND status = 'error'", $log_table, current_time( 'Y-m-d' ) ) );
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
$top_tools   = $wpdb->get_results( $wpdb->prepare( 'SELECT action, COUNT(*) as cnt FROM %i GROUP BY action ORDER BY cnt DESC LIMIT 8', $log_table ), ARRAY_A ) ?: [];
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
$recent_logs = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY timestamp DESC LIMIT 8', $log_table ), ARRAY_A ) ?: [];

// Last 7 days (site timezone), success vs. error per day, for the activity chart.
$week_start = wp_date( 'Y-m-d', time() - 6 * DAY_IN_SECONDS );
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
$week_rows  = $wpdb->get_results( $wpdb->prepare( "SELECT DATE(timestamp) AS day, SUM(status = 'success') AS ok, SUM(status = 'error') AS err FROM %i WHERE timestamp >= %s GROUP BY DATE(timestamp)", $log_table, $week_start . ' 00:00:00' ), ARRAY_A ) ?: [];
$week_days  = [];
for ( $d = 6; $d >= 0; $d-- ) {
    $key               = wp_date( 'Y-m-d', time() - $d * DAY_IN_SECONDS );
    $week_days[ $key ] = [ 'ok' => 0, 'err' => 0 ];
}
foreach ( $week_rows as $row ) {
    if ( isset( $week_days[ $row['day'] ] ) ) {
        $week_days[ $row['day'] ] = [ 'ok' => (int) $row['ok'], 'err' => (int) $row['err'] ];
    }
}
$week_total = array_sum( array_map( fn( $v ) => $v['ok'] + $v['err'], $week_days ) );
$week_ok    = array_sum( wp_list_pluck( $week_days, 'ok' ) );
$week_max   = max( 1, max( array_map( fn( $v ) => $v['ok'] + $v['err'], $week_days ) ) );
$today_rate = $calls_today > 0 ? (int) round( $success_today / $calls_today * 100 ) : null;
$mcp_url    = set_url_scheme( rest_url( 'bcs-mcp/v1/mcp' ) );

$server           = new \BCS_MCP\MCP\Server();
$total_tools      = count( $server->get_tools() );

// Active OAuth clients = distinct clients that have a valid (non-expired, non-revoked) refresh token
$active_clients = \BCS_MCP\MCP\Server::get_active_clients_with_activity();
$oauth_clients   = count( $active_clients );

$client_colors = [ 'Claude' => '#4f8ef7', 'ChatGPT' => '#10b981', 'Cursor' => '#a855f7', 'Windsurf' => '#0ea5e9', 'Gemini' => '#f59e0b', 'Copilot' => '#f97316', 'Unknown' => '#6b7280' ];

// Setup Health — cheap, no outbound requests; the live reachability checks
// (REST/OAuth discovery) live behind the "Test Connection" button in Settings
// so this card stays instant on every dashboard load.
$health_checks = [
    [
        'label'  => __( 'Server enabled', 'bcs-mcp-manager' ),
        'ok'     => $enabled,
        'fix_url' => admin_url( 'admin.php?page=bcs-mcp-settings' ),
    ],
    [
        'label'  => __( 'HTTPS active', 'bcs-mcp-manager' ),
        'ok'     => 'https' === wp_parse_url( home_url(), PHP_URL_SCHEME ),
        'fix_url' => '',
    ],
    [
        'label'  => __( 'Pretty permalinks', 'bcs-mcp-manager' ),
        'ok'     => (bool) get_option( 'permalink_structure' ),
        'fix_url' => admin_url( 'options-permalink.php' ),
    ],
    [
        'key'    => 'active_sessions',
        'label'  => __( 'Active AI client sessions', 'bcs-mcp-manager' ),
        'ok'     => $oauth_clients > 0,
        'fix_url' => admin_url( 'admin.php?page=bcs-mcp-diagnostics' ),
    ],
];
$health_pass_count = count( array_filter( wp_list_pluck( $health_checks, 'ok' ) ) );
$health_all_pass   = $health_pass_count === count( $health_checks );

$tool_groups = [
    [
        'label' => 'Posts', 'color' => '#4f8ef7',
        'icon'  => 'M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z',
        'tools' => [
            [ 'name' => 'bcs_undo_operation', 'method' => 'POST', 'path' => '/undo', 'desc' => 'Undo a supported AI change within 7 days' ],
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
            [ 'name' => 'wp_bulk_create_posts',    'method' => 'POST', 'path' => '/posts/bulk',     'desc' => 'Create up to 25 posts or pages in one call' ],
            [ 'name' => 'wp_bulk_update_posts',    'method' => 'PUT',  'path' => '/posts/bulk',     'desc' => 'Update up to 50 posts or pages in one call' ],
            [ 'name' => 'wp_get_content_calendar', 'method' => 'GET',  'path' => '/posts/calendar', 'desc' => 'Published, scheduled, and draft content by day' ],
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
            [ 'name' => 'wp_bulk_delete_comments', 'method' => 'DELETE', 'path' => '/comments/bulk-delete', 'desc' => 'Delete or trash multiple comments by ID' ],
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
            [ 'name' => 'wp_export_users_csv',      'method' => 'GET',    'path' => '/users/export',          'desc' => 'Export all users as CSV text' ],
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
            [ 'name' => 'wp_duplicate_menu',     'method' => 'POST',   'path' => '/menus/{id}/duplicate', 'desc' => 'Duplicate a nav menu including all its items' ],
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
            [ 'name' => 'wp_install_plugin', 'method' => 'POST', 'path' => '/plugins/install', 'desc' => 'Install a plugin from WordPress.org by slug' ],
            [ 'name' => 'wp_update_plugin',  'method' => 'POST', 'path' => '/plugins/update',  'desc' => 'Update an installed plugin to the latest version' ],
            [ 'name' => 'wp_install_theme',  'method' => 'POST', 'path' => '/themes/install',  'desc' => 'Install a theme from WordPress.org by slug' ],
            [ 'name' => 'wp_update_theme',   'method' => 'POST', 'path' => '/themes/update',   'desc' => 'Update an installed theme to the latest version' ],
        ],
    ],
    [
        'label' => 'Site Editor', 'color' => '#38bdf8',
        'icon'  => 'M4 5a1 1 0 011-1h14a1 1 0 011 1v2a1 1 0 01-1 1H5a1 1 0 01-1-1V5zM4 13a1 1 0 011-1h6a1 1 0 011 1v6a1 1 0 01-1 1H5a1 1 0 01-1-1v-6zM16 13a1 1 0 011-1h2a1 1 0 011 1v6a1 1 0 01-1 1h-2a1 1 0 01-1-1v-6z',
        'tools' => [
            [ 'name' => 'wp_get_templates',        'method' => 'GET',    'path' => '/templates',             'desc' => 'List block theme templates and template parts (read-only)' ],
            [ 'name' => 'wp_get_template',         'method' => 'GET',    'path' => '/templates/{id}',        'desc' => 'Get a template or template part with its blocks' ],
            [ 'name' => 'wp_get_global_styles',    'method' => 'GET',    'path' => '/global-styles',         'desc' => 'Get the site-wide Global Styles (read-only)' ],
        ],
    ],
    [
        'label' => 'SEO, Redirects & Content Quality', 'color' => '#4ade80',
        'icon'  => 'M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z',
        'tools' => [
            [ 'name' => 'wp_get_seo_meta',    'method' => 'GET', 'path' => '/posts/{id}/seo', 'desc' => 'Get SEO meta (6 SEO plugins supported)' ],
            [ 'name' => 'wp_update_seo_meta', 'method' => 'PUT', 'path' => '/posts/{id}/seo', 'desc' => 'Update SEO meta for a post' ],
            [ 'name' => 'seo_bulk_get_meta',    'method' => 'GET', 'path' => '/seo/bulk-meta', 'desc' => 'Get SEO meta for multiple posts at once' ],
            [ 'name' => 'seo_get_site_settings', 'method' => 'GET', 'path' => '/seo/settings',  'desc' => 'Get site-wide SEO settings' ],
            [ 'name' => 'redirection_get_redirects',   'method' => 'GET',    'path' => '/redirects',      'desc' => 'List all URL redirects (requires Redirection)' ],
            [ 'name' => 'redirection_create_redirect', 'method' => 'POST',   'path' => '/redirects',      'desc' => 'Create a new URL redirect (requires Redirection)' ],
            [ 'name' => 'redirection_delete_redirect', 'method' => 'DELETE', 'path' => '/redirects/{id}', 'desc' => 'Delete a URL redirect by ID (requires Redirection)' ],
            [ 'name' => 'redirection_update_redirect', 'method' => 'PUT',    'path' => '/redirects/{id}', 'desc' => 'Update an existing URL redirect (requires Redirection)' ],
            [ 'name' => 'wp_get_media_missing_alt_text', 'method' => 'GET', 'path' => '/audits/missing-alt-text', 'desc' => 'List images with no alt text set' ],
            [ 'name' => 'wp_find_broken_links',          'method' => 'GET', 'path' => '/audits/broken-links',     'desc' => 'Scan posts for links that return an error' ],
            [ 'name' => 'wp_get_orphaned_media',         'method' => 'GET', 'path' => '/audits/orphaned-media',   'desc' => 'List media not attached to or referenced by any post' ],
            [ 'name' => 'wp_get_content_gaps',           'method' => 'GET', 'path' => '/audits/content-gaps',     'desc' => 'Audit posts for missing image, excerpt, categories, or SEO meta' ],
            [ 'name' => 'blc_get_broken_links', 'method' => 'GET', 'path' => '/blc/broken-links', 'desc' => 'List links already flagged broken by Broken Link Checker (requires Broken Link Checker)' ],
        ],
    ],
    [
        'label' => 'Site / Options', 'color' => '#94a3b8',
        'icon'  => 'M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 002.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 001.065 2.572c1.756.426 1.756 2.924 0 3.35a1.724 1.724 0 00-1.066 2.573c.94 1.543-.826 3.31-2.37 2.37a1.724 1.724 0 00-2.572 1.065c-.426 1.756-2.924 1.756-3.35 0a1.724 1.724 0 00-2.573-1.066c-1.543.94-3.31-.826-2.37-2.37a1.724 1.724 0 00-1.065-2.572c-1.756-.426-1.756-2.924 0-3.35a1.724 1.724 0 001.066-2.573c-.94-1.543.826-3.31 2.37-2.37.996.608 2.296.07 2.572-1.065z',
        'tools' => [
            [ 'name' => 'wp_get_site_info',       'method' => 'GET',  'path' => '/site',           'desc' => 'Get basic site information' ],
            [ 'name' => 'wp_search',              'method' => 'GET',  'path' => '/search',         'desc' => 'Search WordPress content' ],
            [ 'name' => 'wp_get_site_health',     'method' => 'GET',  'path' => '/site/health',    'desc' => 'Get site health info' ],
            [ 'name' => 'wp_get_multisite_info',  'method' => 'GET',  'path' => '/site/multisite', 'desc' => 'Get multisite status and network sites' ],
            [ 'name' => 'wp_get_site_health_tests', 'method' => 'GET', 'path' => '/site/health/tests', 'desc' => 'Run the full Site Health diagnostic tests' ],
            [ 'name' => 'wp_get_option',          'method' => 'GET',  'path' => '/options/{name}',   'desc' => 'Get a WordPress option value' ],            [ 'name' => 'wp_get_plugin_settings', 'method' => 'GET',  'path' => '/options/plugin',   'desc' => 'Get plugin option values by slug' ],
            [ 'name' => 'wp_send_email',          'method' => 'POST', 'path' => '/email',            'desc' => 'Send an email via wp_mail' ],
            [ 'name' => 'wp_list_cron_jobs',      'method' => 'GET',  'path' => '/cron',             'desc' => 'List scheduled WP-Cron jobs' ],
            [ 'name' => 'wp_schedule_cron_event', 'method' => 'POST', 'path' => '/cron',             'desc' => 'Schedule a new one-off or recurring cron event' ],
            [ 'name' => 'wp_delete_cron_event',   'method' => 'DELETE', 'path' => '/cron',           'desc' => 'Unschedule a cron event by hook' ],
            [ 'name' => 'wp_flush_rewrite_rules', 'method' => 'POST', 'path' => '/site/flush-rewrites','desc' => 'Flush and regenerate rewrite rules' ],
            [ 'name' => 'wp_run_shortcode',       'method' => 'POST', 'path' => '/shortcode',        'desc' => 'Execute a shortcode and return the HTML output' ],
            [ 'name' => 'wp_get_post_meta',    'method' => 'GET',    'path' => '/posts/{id}/meta',       'desc' => 'Get post meta values' ],
            [ 'name' => 'wp_update_post_meta', 'method' => 'PUT',    'path' => '/posts/{id}/meta',       'desc' => 'Update a post meta value' ],
            [ 'name' => 'wp_delete_post_meta', 'method' => 'DELETE', 'path' => '/posts/{id}/meta/{key}', 'desc' => 'Delete a post meta key' ],
            [ 'name' => 'wp_get_user_meta',    'method' => 'GET',    'path' => '/users/{id}/meta',       'desc' => 'Get user meta values' ],
            [ 'name' => 'wp_update_user_meta', 'method' => 'PUT',    'path' => '/users/{id}/meta',       'desc' => 'Update an allowed user profile field' ],
            [ 'name' => 'wp_delete_user_meta', 'method' => 'DELETE', 'path' => '/users/{id}/meta/{key}', 'desc' => 'Delete a user meta key' ],
        ],
    ],
    [
        'label' => 'Content Structure & Revisions', 'color' => '#67e8f9',
        'icon'  => 'M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z',
        'tools' => [
            [ 'name' => 'wp_get_post_revisions',        'method' => 'GET',  'path' => '/posts/{id}/revisions',   'desc' => 'List revisions for a post' ],
            [ 'name' => 'wp_restore_revision',          'method' => 'PUT',  'path' => '/revisions/{id}/restore', 'desc' => 'Restore post to a previous revision' ],
            [ 'name' => 'wp_get_permalink_structure', 'method' => 'GET',  'path' => '/site/permalinks', 'desc' => 'Get the permalink structure' ],
            [ 'name' => 'wp_get_reusable_blocks',     'method' => 'GET',  'path' => '/blocks',          'desc' => 'List reusable blocks' ],
            [ 'name' => 'wp_create_reusable_block', 'method' => 'POST', 'path' => '/blocks', 'desc' => 'Create a new reusable block' ],
            [ 'name' => 'wp_parse_blocks',       'method' => 'POST', 'path' => '/blocks/parse',    'desc' => 'Parse Gutenberg block structure from post content' ],
            [ 'name' => 'wp_get_block_patterns', 'method' => 'GET',  'path' => '/blocks/patterns', 'desc' => 'List all registered block patterns' ],
            [ 'name' => 'wp_get_post_blocks', 'method' => 'GET',    'path' => '/posts/{id}/blocks',        'desc' => 'List a post\'s blocks with editable paths' ],
            [ 'name' => 'wp_insert_block',    'method' => 'POST',   'path' => '/posts/{id}/blocks',        'desc' => 'Insert blocks at a position in a post' ],
            [ 'name' => 'wp_update_block',    'method' => 'PUT',    'path' => '/posts/{id}/blocks/{path}', 'desc' => 'Replace a single block in a post' ],
            [ 'name' => 'wp_move_block',      'method' => 'PUT',    'path' => '/posts/{id}/blocks/move',   'desc' => 'Move a block to another position' ],
            [ 'name' => 'wp_delete_block',    'method' => 'DELETE', 'path' => '/posts/{id}/blocks/{path}', 'desc' => 'Remove a single block from a post' ],
            [ 'name' => 'wp_get_registered_sidebars', 'method' => 'GET', 'path' => '/widgets/sidebars',           'desc' => 'List all registered widget areas' ],
            [ 'name' => 'wp_get_sidebar_widgets',     'method' => 'GET', 'path' => '/widgets/sidebars/{sidebar}', 'desc' => 'Get widgets in a specific sidebar' ],
            [ 'name' => 'wp_add_widget',    'method' => 'POST',   'path' => '/widgets', 'desc' => 'Add a classic widget to a sidebar' ],
            [ 'name' => 'wp_remove_widget', 'method' => 'DELETE', 'path' => '/widgets/{widget_id}', 'desc' => 'Remove a classic widget from its sidebar' ],
        ],
    ],
    [
        'label' => 'Site Health & Diagnostics', 'color' => '#f97316',
        'icon'  => 'M5 12h14M5 12a2 2 0 01-2-2V6a2 2 0 012-2h14a2 2 0 012 2v4a2 2 0 01-2 2M5 12a2 2 0 00-2 2v4a2 2 0 002 2h14a2 2 0 002-2v-4a2 2 0 00-2-2m-2-4h.01M17 16h.01',
        'tools' => [
            [ 'name' => 'wp_get_cache_status', 'method' => 'GET',    'path' => '/cache/status',          'desc' => 'Detect active page-caching and object-caching plugins' ],
            [ 'name' => 'wp_get_transient',    'method' => 'GET',    'path' => '/cache/transient/{key}', 'desc' => 'Get a transient value' ],
            [ 'name' => 'wp_set_transient',    'method' => 'PUT',    'path' => '/cache/transient/{key}', 'desc' => 'Set a transient value with expiration' ],
            [ 'name' => 'wp_delete_transient', 'method' => 'DELETE', 'path' => '/cache/transient/{key}', 'desc' => 'Delete a transient' ],
            [ 'name' => 'wp_flush_cache',      'method' => 'POST',   'path' => '/cache/flush',           'desc' => 'Flush the WordPress object cache' ],
            [ 'name' => 'wp_purge_cache',      'method' => 'POST',   'path' => '/cache/purge',           'desc' => 'Purge full-page cache (Rocket, W3TC, etc.)' ],
            [ 'name' => 'wp_get_server_info',        'method' => 'GET',  'path' => '/dev/server-info',      'desc' => 'PHP version, memory limits, WordPress environment' ],
            [ 'name' => 'wp_get_database_size',      'method' => 'GET',  'path' => '/dev/db-size',          'desc' => 'Size and row count for every database table' ],
            [ 'name' => 'wp_optimize_tables',        'method' => 'POST', 'path' => '/dev/db-optimize',      'desc' => 'Optimize all WordPress database tables' ],
            [ 'name' => 'wp_search_replace_content', 'method' => 'POST', 'path' => '/dev/search-replace',   'desc' => 'Find & replace text in post content (bulk, dry-run support)' ],
            [ 'name' => 'wp_get_debug_log',          'method' => 'GET',  'path' => '/dev/debug-log',        'desc' => 'Read last N lines from wp-content/debug.log' ],
            [ 'name' => 'wp_get_error_log',                'method' => 'GET', 'path' => '/diagnostics/error-log',      'desc' => 'Tail the PHP error log with an optional filter' ],
            [ 'name' => 'wp_get_plugin_updates_available', 'method' => 'GET', 'path' => '/diagnostics/plugin-updates', 'desc' => 'List plugins with an update available' ],
            [ 'name' => 'wp_get_core_update_status',       'method' => 'GET', 'path' => '/diagnostics/core-update',   'desc' => 'Check whether a WordPress core update is available' ],
            [ 'name' => 'wp_update_core', 'method' => 'POST', 'path' => '/diagnostics/core-update', 'desc' => 'Update WordPress core to the latest version' ],
            [ 'name' => 'wp_get_php_info',                 'method' => 'GET', 'path' => '/diagnostics/php-info',      'desc' => 'Get PHP version and key runtime settings' ],
            [ 'name' => 'wp_get_ssl_status',               'method' => 'GET', 'path' => '/diagnostics/ssl',           'desc' => 'Check HTTPS status and SSL certificate expiry' ],
            [ 'name' => 'wpmailsmtp_get_status', 'method' => 'GET', 'path' => '/diagnostics/mail-smtp', 'desc' => 'Get configured mailer and from-address (requires WP Mail SMTP)' ],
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
            [ 'name' => 'wc_delete_product_attribute', 'method' => 'DELETE', 'path' => '/wc/attributes/{id}',              'desc' => 'Delete a global product attribute' ],
            [ 'name' => 'wc_set_product_attributes',   'method' => 'PUT',    'path' => '/wc/products/{id}/attributes',     'desc' => 'Set attributes on a product' ],
            [ 'name' => 'wc_get_subscriptions',   'method' => 'GET', 'path' => '/wc/subscriptions',             'desc' => 'List WooCommerce subscriptions' ],
            [ 'name' => 'wc_cancel_subscription', 'method' => 'PUT', 'path' => '/wc/subscriptions/{id}/cancel', 'desc' => 'Cancel a subscription' ],
            [ 'name' => 'wc_get_bookings',        'method' => 'GET', 'path' => '/wc/bookings',                  'desc' => 'List WooCommerce bookings' ],
            [ 'name' => 'wc_get_sales_report',      'method' => 'GET',  'path' => '/wc/reports/sales',      'desc' => 'Get sales totals for a period' ],
            [ 'name' => 'wc_get_top_sellers',       'method' => 'GET',  'path' => '/wc/reports/top-sellers', 'desc' => 'Get best-selling products by units sold' ],
            [ 'name' => 'wc_get_low_stock_products', 'method' => 'GET', 'path' => '/wc/reports/low-stock',  'desc' => 'List products at or below a stock threshold' ],
            [ 'name' => 'wc_refund_order_items',    'method' => 'POST', 'path' => '/wc/orders/{id}/refund-items', 'desc' => 'Refund specific line items on an order' ],
            [ 'name' => 'wc_get_customer_lifetime_value', 'method' => 'GET', 'path' => '/wc/customers/{id}/ltv', 'desc' => 'Get a customer\'s total orders and lifetime spend' ],
            [ 'name' => 'wc_get_product_performance',     'method' => 'GET', 'path' => '/wc/products/{id}/performance', 'desc' => 'Get units sold and revenue for a product over a period' ],
            [ 'name' => 'wc_create_order',              'method' => 'POST',   'path' => '/wc/orders',                          'desc' => 'Create a manual order with products, addresses, and coupons' ],
            [ 'name' => 'wc_get_product_reviews',       'method' => 'GET',    'path' => '/wc/reviews',                         'desc' => 'List product reviews with ratings' ],
            [ 'name' => 'wc_moderate_product_review',   'method' => 'PUT',    'path' => '/wc/reviews/{id}/status',             'desc' => 'Approve, hold, spam, or trash a review' ],
            [ 'name' => 'wc_reply_to_product_review',   'method' => 'POST',   'path' => '/wc/reviews/{id}/reply',              'desc' => 'Reply publicly to a product review' ],
            [ 'name' => 'wc_create_shipping_zone',      'method' => 'POST',   'path' => '/wc/shipping-zones',                  'desc' => 'Create a shipping zone with regions' ],
            [ 'name' => 'wc_update_shipping_zone',      'method' => 'PUT',    'path' => '/wc/shipping-zones/{id}',             'desc' => 'Rename, reorder, or change a zone\'s regions' ],
            [ 'name' => 'wc_delete_shipping_zone',      'method' => 'DELETE', 'path' => '/wc/shipping-zones/{id}',             'desc' => 'Delete a shipping zone' ],
            [ 'name' => 'wc_add_shipping_method',       'method' => 'POST',   'path' => '/wc/shipping-zones/{id}/methods',     'desc' => 'Add a shipping method to a zone' ],
            [ 'name' => 'wc_update_shipping_method',    'method' => 'PUT',    'path' => '/wc/shipping-zones/{id}/methods/{i}', 'desc' => 'Change or enable/disable a shipping method' ],
            [ 'name' => 'wc_delete_shipping_method',    'method' => 'DELETE', 'path' => '/wc/shipping-zones/{id}/methods/{i}', 'desc' => 'Remove a shipping method from a zone' ],
            [ 'name' => 'wc_create_tax_rate',           'method' => 'POST',   'path' => '/wc/tax-rates',                       'desc' => 'Create a tax rate' ],
            [ 'name' => 'wc_update_tax_rate',           'method' => 'PUT',    'path' => '/wc/tax-rates/{id}',                  'desc' => 'Update a tax rate' ],
            [ 'name' => 'wc_delete_tax_rate',           'method' => 'DELETE', 'path' => '/wc/tax-rates/{id}',                  'desc' => 'Delete a tax rate' ],
        ],
    ],
    [
        'label' => 'Easy Digital Downloads', 'color' => '#2196f3', 'addon' => true,
        'icon'  => 'M3 3h2l.4 2M7 13h10l4-8H5.4M7 13L5.4 5M7 13l-2.293 2.293c-.63.63-.184 1.707.707 1.707H17m0 0a2 2 0 100 4 2 2 0 000-4zm-8 2a2 2 0 11-4 0 2 2 0 014 0z',
        'tools' => [
            [ 'name' => 'edd_get_products',    'method' => 'GET', 'path' => '/edd/products',           'desc' => 'List Easy Digital Downloads products (requires EDD)' ],
            [ 'name' => 'edd_get_orders',      'method' => 'GET', 'path' => '/edd/orders',             'desc' => 'List Easy Digital Downloads orders (requires EDD)' ],
            [ 'name' => 'edd_get_order',       'method' => 'GET', 'path' => '/edd/orders/{order_id}',  'desc' => 'Get full details of a single order (requires EDD)' ],
            [ 'name' => 'edd_get_customers',   'method' => 'GET', 'path' => '/edd/customers',          'desc' => 'List Easy Digital Downloads customers (requires EDD)' ],
            [ 'name' => 'edd_get_store_stats', 'method' => 'GET', 'path' => '/edd/stats',              'desc' => 'Get store earnings and sales statistics (requires EDD)' ],
            [ 'name' => 'edd_refund_order',    'method' => 'POST', 'path' => '/edd/orders/{order_id}/refund', 'desc' => 'Refund an order (requires EDD 3.0+)' ],
        ],
    ],
    [
        'label' => 'ACF', 'color' => '#0ea5e9', 'addon' => true,
        'icon'  => 'M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-3 7h3m-3 4h3m-6-4h.01M9 16h.01',
        'tools' => [
            [ 'name' => 'wp_get_acf_fields',       'method' => 'GET', 'path' => '/acf/fields/{post_id}', 'desc' => 'Get all ACF fields for a post' ],
            [ 'name' => 'wp_update_acf_field',     'method' => 'PUT', 'path' => '/acf/fields/{post_id}', 'desc' => 'Update an ACF field value' ],
            [ 'name' => 'wp_get_acf_field_groups', 'method' => 'GET', 'path' => '/acf/groups',           'desc' => 'List all ACF field groups' ],
            [ 'name' => 'wp_get_acf_options_page',    'method' => 'GET', 'path' => '/acf/options',  'desc' => 'Get field values from an ACF options page' ],
            [ 'name' => 'wp_update_acf_options_page', 'method' => 'PUT', 'path' => '/acf/options',  'desc' => 'Update a field on an ACF options page' ],
            [ 'name' => 'wp_get_acf_options_pages', 'method' => 'GET', 'path' => '/acf/options-pages', 'desc' => 'List all registered ACF options pages' ],
            [ 'name' => 'wp_get_acf_field_group',      'method' => 'GET',    'path' => '/acf/groups/{key}', 'desc' => 'Get one field group with full field definitions' ],
            [ 'name' => 'wp_create_acf_field_group',   'method' => 'POST',   'path' => '/acf/groups',       'desc' => 'Create a new field group with location rules and fields' ],
            [ 'name' => 'wp_update_acf_field_group',   'method' => 'PUT',    'path' => '/acf/groups/{key}', 'desc' => 'Update an existing field group\'s title, location, or fields' ],
            [ 'name' => 'wp_delete_acf_field_group',   'method' => 'DELETE', 'path' => '/acf/groups/{key}', 'desc' => 'Delete a field group' ],
            [ 'name' => 'wp_duplicate_acf_field_group', 'method' => 'POST', 'path' => '/acf/groups/{key}/duplicate', 'desc' => 'Duplicate a field group' ],
            [ 'name' => 'wp_acf_repeater_add_row',    'method' => 'POST',   'path' => '/acf/fields/{post_id}/rows',       'desc' => 'Append a row to a repeater/flexible content field' ],
            [ 'name' => 'wp_acf_repeater_delete_row', 'method' => 'DELETE', 'path' => '/acf/fields/{post_id}/rows/{idx}', 'desc' => 'Delete a row from a repeater/flexible content field' ],
            [ 'name' => 'wp_get_acf_json_sync_status', 'method' => 'GET', 'path' => '/acf/json-sync', 'desc' => 'Check which field groups are out of sync with Local JSON files' ],
        ],
    ],
    [
        'label' => 'Page Builders', 'color' => '#e2334d', 'addon' => true,
        'icon'  => 'M11 4H4a2 2 0 00-2 2v14a2 2 0 002 2h14a2 2 0 002-2v-7M18.5 2.5a2.121 2.121 0 013 3L12 15l-4 1 1-4 9.5-9.5z',
        'tools' => [
            [ 'name' => 'elementor_list_templates',   'method' => 'GET',  'path' => '/elementor/templates',          'desc' => 'List all saved Elementor templates' ],
            [ 'name' => 'elementor_clone_page',       'method' => 'POST', 'path' => '/elementor/pages/{id}/clone',   'desc' => 'Clone a page and its Elementor data' ],
            [ 'name' => 'elementor_get_page_outline', 'method' => 'GET',  'path' => '/elementor/pages/{id}/outline', 'desc' => 'Get sections/widgets structure of a page' ],
            [ 'name' => 'elementor_bulk_replace_text','method' => 'POST', 'path' => '/elementor/replace-text',       'desc' => 'Find and replace text across all Elementor pages' ],
            [ 'name' => 'elementor_swap_image',       'method' => 'POST', 'path' => '/elementor/swap-image',         'desc' => 'Replace an image URL across all pages' ],
            [ 'name' => 'elementor_import_template',  'method' => 'POST', 'path' => '/elementor/templates',          'desc' => 'Import an Elementor template from JSON' ],
            [ 'name' => 'elementor_get_global_widgets', 'method' => 'GET', 'path' => '/elementor/global-widgets', 'desc' => 'List global widgets/templates in the site library' ],
            [ 'name' => 'bricks_get_page_data', 'method' => 'GET',  'path' => '/bricks/pages/{post_id}',        'desc' => 'Get the raw Bricks Builder element tree for a page (requires Bricks)' ],
            [ 'name' => 'bricks_clone_page',    'method' => 'POST', 'path' => '/bricks/pages/{post_id}/clone',  'desc' => 'Duplicate a page including its Bricks Builder content (requires Bricks)' ],
            [ 'name' => 'divi_get_page_data', 'method' => 'GET',  'path' => '/divi/pages/{post_id}',       'desc' => 'Get the raw Divi Builder shortcode content for a page (requires Divi)' ],
            [ 'name' => 'divi_clone_page',    'method' => 'POST', 'path' => '/divi/pages/{post_id}/clone', 'desc' => 'Duplicate a page including its Divi Builder content (requires Divi)' ],
        ],
    ],
    [
        'label' => 'Forms', 'color' => '#10b981', 'addon' => true,
        'icon'  => 'M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z',
        'tools' => [
            [ 'name' => 'gf_get_forms',   'method' => 'GET', 'path' => '/gf/forms',              'desc' => 'List Gravity Forms' ],
            [ 'name' => 'gf_get_entries', 'method' => 'GET', 'path' => '/gf/forms/{id}/entries', 'desc' => 'Get entries for a Gravity Form' ],
            [ 'name' => 'gf_create_entry', 'method' => 'POST', 'path' => '/gf/entries',      'desc' => 'Create a new Gravity Forms entry' ],
            [ 'name' => 'gf_update_entry', 'method' => 'PUT',  'path' => '/gf/entries/{id}', 'desc' => 'Update field values on an existing entry' ],
            [ 'name' => 'gf_delete_entry', 'method' => 'DELETE', 'path' => '/gf/entries/{id}', 'desc' => 'Permanently delete a Gravity Forms entry' ],
            [ 'name' => 'wpforms_get_forms',   'method' => 'GET', 'path' => '/wpforms/forms',              'desc' => 'List WPForms forms' ],
            [ 'name' => 'wpforms_get_entries', 'method' => 'GET', 'path' => '/wpforms/forms/{id}/entries', 'desc' => 'Get entries for a WPForms form' ],
            [ 'name' => 'cf7_get_forms', 'method' => 'GET', 'path' => '/cf7/forms',      'desc' => 'List all Contact Form 7 forms' ],
            [ 'name' => 'cf7_get_form',  'method' => 'GET', 'path' => '/cf7/forms/{id}', 'desc' => 'Get a single Contact Form 7 form\'s fields and mail settings' ],
            [ 'name' => 'ninjaforms_get_forms',   'method' => 'GET', 'path' => '/ninjaforms/forms',              'desc' => 'List all Ninja Forms forms' ],
            [ 'name' => 'ninjaforms_get_entries', 'method' => 'GET', 'path' => '/ninjaforms/forms/{id}/entries', 'desc' => 'Get submissions for a Ninja Forms form' ],
            [ 'name' => 'frm_get_forms',   'method' => 'GET', 'path' => '/frm/forms',              'desc' => 'List Formidable Forms (requires Formidable Forms)' ],
            [ 'name' => 'frm_get_entries', 'method' => 'GET', 'path' => '/frm/forms/{id}/entries', 'desc' => 'List entries for a Formidable Forms form (requires Formidable Forms)' ],
            [ 'name' => 'um_get_forms',       'method' => 'GET', 'path' => '/um/forms',              'desc' => 'List Ultimate Member forms (requires Ultimate Member)' ],
            [ 'name' => 'um_get_form_fields', 'method' => 'GET', 'path' => '/um/forms/{id}/fields',  'desc' => 'Get the custom fields on an Ultimate Member form (requires Ultimate Member)' ],
            [ 'name' => 'urm_get_forms', 'method' => 'GET', 'path' => '/urm/forms', 'desc' => 'List User Registration plugin forms (requires User Registration)' ],
        ],
    ],
    [
        'label' => 'Backup & Migration', 'color' => '#22c55e', 'addon' => true,
        'icon'  => 'M4 16v2a2 2 0 002 2h12a2 2 0 002-2v-2M7 10l5 5 5-5M12 15V3',
        'tools' => [
            [ 'name' => 'backup_list_backups', 'method' => 'GET',  'path' => '/backup/backups',       'desc' => 'List UpdraftPlus backup sets' ],
            [ 'name' => 'backup_run_backup',    'method' => 'POST', 'path' => '/backup/run',           'desc' => 'Trigger a new UpdraftPlus backup' ],
            [ 'name' => 'backup_get_status',    'method' => 'GET',  'path' => '/backup/status',        'desc' => 'Check if a backup job is running and when the last one completed' ],
            [ 'name' => 'duplicator_list_packages', 'method' => 'GET', 'path' => '/duplicator/packages', 'desc' => 'List Duplicator backup packages on disk (requires Duplicator)' ],
            [ 'name' => 'ai1wm_list_backups',       'method' => 'GET', 'path' => '/ai1wm/backups',       'desc' => 'List All-in-One WP Migration backup files on disk (requires All-in-One WP Migration)' ],
        ],
    ],
    [
        'label' => 'Marketing & CRM', 'color' => '#eab308', 'addon' => true,
        'icon'  => 'M3 8l7.89 5.26a2 2 0 002.22 0L21 8M5 19h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z',
        'tools' => [
            [ 'name' => 'fluentcrm_get_contacts',  'method' => 'GET',  'path' => '/fluentcrm/contacts',  'desc' => 'List FluentCRM contacts (requires FluentCRM)' ],
            [ 'name' => 'fluentcrm_add_contact',   'method' => 'POST', 'path' => '/fluentcrm/contacts',  'desc' => 'Create or update a FluentCRM contact by email (requires FluentCRM)' ],
            [ 'name' => 'fluentcrm_get_campaigns', 'method' => 'GET',  'path' => '/fluentcrm/campaigns', 'desc' => 'List FluentCRM email campaigns (requires FluentCRM)' ],
            [ 'name' => 'mc4wp_get_lists',       'method' => 'GET',  'path' => '/mc4wp/lists',              'desc' => 'List connected Mailchimp audiences/lists (requires Mailchimp for WP)' ],
            [ 'name' => 'mc4wp_get_subscribers', 'method' => 'GET',  'path' => '/mc4wp/lists/{id}/subscribers', 'desc' => 'List subscribers on a list (requires Mailchimp for WP)' ],
            [ 'name' => 'mc4wp_add_subscriber',  'method' => 'POST', 'path' => '/mc4wp/lists/{id}/subscribers', 'desc' => 'Add or update a subscriber (requires Mailchimp for WP)' ],
            [ 'name' => 'affwp_get_affiliates', 'method' => 'GET', 'path' => '/affwp/affiliates', 'desc' => 'List affiliates with earnings and referral counts (requires AffiliateWP)' ],
            [ 'name' => 'affwp_get_referrals',  'method' => 'GET', 'path' => '/affwp/referrals',  'desc' => 'List referrals, optionally for one affiliate (requires AffiliateWP)' ],
            [ 'name' => 'affwp_get_creatives',  'method' => 'GET', 'path' => '/affwp/creatives',  'desc' => 'List promotional creatives (requires AffiliateWP)' ],
            [ 'name' => 'affwp_set_affiliate_status', 'method' => 'PUT', 'path' => '/affwp/affiliates/{id}/status', 'desc' => 'Approve, reject, or otherwise change an affiliate\'s status (requires AffiliateWP)' ],
            [ 'name' => 'givewp_get_forms',     'method' => 'GET', 'path' => '/givewp/forms',      'desc' => 'List GiveWP donation forms (requires GiveWP)' ],
            [ 'name' => 'givewp_get_donations', 'method' => 'GET', 'path' => '/givewp/donations',  'desc' => 'List GiveWP donations (requires GiveWP)' ],
            [ 'name' => 'givewp_get_donors',    'method' => 'GET', 'path' => '/givewp/donors',     'desc' => 'List GiveWP donors (requires GiveWP)' ],
            [ 'name' => 'givewp_get_stats',     'method' => 'GET', 'path' => '/givewp/stats',      'desc' => 'Get total earnings and donation count (requires GiveWP)' ],
            [ 'name' => 'givewp_create_donation', 'method' => 'POST', 'path' => '/givewp/donations', 'desc' => 'Manually record a donation, e.g. offline/check (requires GiveWP)' ],
            [ 'name' => 'givewp_refund_donation', 'method' => 'POST', 'path' => '/givewp/donations/{id}/refund', 'desc' => 'Mark a donation as refunded (requires GiveWP)' ],
            [ 'name' => 'wpsp_get_forms',       'method' => 'GET', 'path' => '/wpsp/forms',        'desc' => 'List WP Simple Pay payment forms (requires WP Simple Pay)' ],
        ],
    ],
    [
        'label' => 'Membership & LMS', 'color' => '#ff6600', 'addon' => true,
        'icon'  => 'M12 14l9-5-9-5-9 5 9 5zm0 0l6.16-3.422A12.083 12.083 0 0121 15.5V17a2 2 0 01-2 2H5a2 2 0 01-2-2v-1.5c0-2.023.717-3.87 1.84-5.322L12 14z',
        'tools' => [
            [ 'name' => 'learndash_get_courses',         'method' => 'GET', 'path' => '/learndash/courses',                     'desc' => 'List all LearnDash courses (requires LearnDash)' ],
            [ 'name' => 'learndash_get_course_progress', 'method' => 'GET', 'path' => '/learndash/courses/{course_id}/progress', 'desc' => 'Get a user\'s progress on a course (requires LearnDash)' ],
            [ 'name' => 'learndash_enroll_user',         'method' => 'PUT', 'path' => '/learndash/courses/{course_id}/enroll',   'desc' => 'Enroll or unenroll a user in a course (requires LearnDash)' ],
            [ 'name' => 'memberpress_get_memberships', 'method' => 'GET', 'path' => '/memberpress/memberships',      'desc' => 'List all MemberPress membership products (requires MemberPress)' ],
            [ 'name' => 'memberpress_get_members',     'method' => 'GET', 'path' => '/memberpress/members',          'desc' => 'List MemberPress members with active subscriptions (requires MemberPress)' ],
            [ 'name' => 'memberpress_get_member',      'method' => 'GET', 'path' => '/memberpress/members/{user_id}', 'desc' => 'Get a single member\'s subscriptions and transactions (requires MemberPress)' ],
            [ 'name' => 'rcp_get_members',             'method' => 'GET', 'path' => '/rcp/members',                'desc' => 'List members with their membership status (requires Restrict Content Pro)' ],
            [ 'name' => 'rcp_get_membership_levels',   'method' => 'GET', 'path' => '/rcp/levels',                 'desc' => 'List membership levels (requires Restrict Content Pro)' ],
            [ 'name' => 'rcp_get_member_subscription', 'method' => 'GET', 'path' => '/rcp/members/{user_id}',      'desc' => 'Get a member\'s subscription history (requires Restrict Content Pro)' ],
            [ 'name' => 'wcm_get_membership_plans', 'method' => 'GET',  'path' => '/wcm/plans',              'desc' => 'List WooCommerce Memberships plans (requires WooCommerce Memberships)' ],
            [ 'name' => 'wcm_get_user_memberships', 'method' => 'GET',  'path' => '/wcm/members/{user_id}',  'desc' => 'Get a user\'s WooCommerce Memberships (requires WooCommerce Memberships)' ],
            [ 'name' => 'wcm_grant_membership',     'method' => 'POST', 'path' => '/wcm/members/{user_id}',  'desc' => 'Grant a user a membership plan (requires WooCommerce Memberships)' ],
        ],
    ],
    [
        'label' => 'Community & Forums', 'color' => '#d63e3e', 'addon' => true,
        'icon'  => 'M17 20h5v-2a4 4 0 00-3-3.87M9 20H4v-2a4 4 0 013-3.87m6-1.13a4 4 0 100-8 4 4 0 000 8zm6 3a4 4 0 00-3-3.87M7 8a4 4 0 013.87-1',
        'tools' => [
            [ 'name' => 'bp_get_members',       'method' => 'GET',  'path' => '/bp/members',              'desc' => 'List community members with last-active time (requires BuddyPress)' ],
            [ 'name' => 'bp_get_member_profile', 'method' => 'GET',  'path' => '/bp/members/{id}/profile',  'desc' => 'Get a member\'s extended profile fields (requires BuddyPress)' ],
            [ 'name' => 'bp_get_activity',       'method' => 'GET',  'path' => '/bp/activity',              'desc' => 'List recent activity stream items (requires BuddyPress)' ],
            [ 'name' => 'bp_post_activity',      'method' => 'POST', 'path' => '/bp/activity',              'desc' => 'Post a new activity update (requires BuddyPress)' ],
            [ 'name' => 'bp_get_groups',         'method' => 'GET',  'path' => '/bp/groups',                'desc' => 'List groups with member counts (requires BuddyPress)' ],
            [ 'name' => 'bp_create_group',       'method' => 'POST', 'path' => '/bp/groups',                'desc' => 'Create a new group (requires BuddyPress)' ],
            [ 'name' => 'bp_get_group_members',  'method' => 'GET',  'path' => '/bp/groups/{id}/members',   'desc' => 'List the members of a group (requires BuddyPress)' ],
            [ 'name' => 'bp_get_friends',        'method' => 'GET',  'path' => '/bp/members/{id}/friends',  'desc' => 'List a user\'s friend connections (requires BuddyPress)' ],
            [ 'name' => 'bbp_get_forums',   'method' => 'GET',  'path' => '/bbp/forums',              'desc' => 'List forums (requires bbPress)' ],
            [ 'name' => 'bbp_get_topics',   'method' => 'GET',  'path' => '/bbp/topics',              'desc' => 'List topics, optionally within one forum (requires bbPress)' ],
            [ 'name' => 'bbp_get_replies',  'method' => 'GET',  'path' => '/bbp/topics/{id}/replies', 'desc' => 'List replies to a topic (requires bbPress)' ],
            [ 'name' => 'bbp_create_topic', 'method' => 'POST', 'path' => '/bbp/topics',              'desc' => 'Create a new topic in a forum (requires bbPress)' ],
            [ 'name' => 'bbp_create_reply',   'method' => 'POST', 'path' => '/bbp/topics/{id}/replies', 'desc' => 'Post a reply to a topic (requires bbPress)' ],
            [ 'name' => 'bbp_moderate_reply', 'method' => 'PUT',  'path' => '/bbp/replies/{id}/moderate', 'desc' => 'Spam/unspam, trash/untrash, or delete a reply (requires bbPress)' ],
        ],
    ],
    [
        'label' => 'The Events Calendar', 'color' => '#334aff', 'addon' => true,
        'icon'  => 'M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z',
        'tools' => [
            [ 'name' => 'tec_get_events',     'method' => 'GET',    'path' => '/events',              'desc' => 'List events (upcoming by default)' ],
            [ 'name' => 'tec_get_event',      'method' => 'GET',    'path' => '/events/{id}',         'desc' => 'Get full details of a single event' ],
            [ 'name' => 'tec_create_event',   'method' => 'POST',   'path' => '/events',              'desc' => 'Create a new event' ],
            [ 'name' => 'tec_update_event',   'method' => 'PUT',    'path' => '/events/{id}',         'desc' => 'Update an event\'s title, content, or dates' ],
            [ 'name' => 'tec_delete_event',   'method' => 'DELETE', 'path' => '/events/{id}',         'desc' => 'Delete or trash an event' ],
            [ 'name' => 'tec_get_venues',     'method' => 'GET',    'path' => '/events/venues',       'desc' => 'List venues' ],
            [ 'name' => 'tec_create_venue',   'method' => 'POST',   'path' => '/events/venues',       'desc' => 'Create a new venue' ],
            [ 'name' => 'tec_get_organizers', 'method' => 'GET',    'path' => '/events/organizers',   'desc' => 'List organizers' ],
            [ 'name' => 'tec_get_categories', 'method' => 'GET',    'path' => '/events/categories',   'desc' => 'List event categories' ],
        ],
    ],
    [
        'label' => 'WPML / Polylang / TranslatePress', 'color' => '#dc2626', 'addon' => true,
        'icon'  => 'M3 5h12M9 3v2m1.048 9.5A18.022 18.022 0 016.412 9m6.088 9h7M11 21l5-10 5 10M12.751 5C11.783 10.77 8.07 15.61 3 18.129',
        'tools' => [
            [ 'name' => 'wpml_get_languages',    'method' => 'GET',  'path' => '/wpml/languages',           'desc' => 'List active site languages' ],
            [ 'name' => 'wpml_get_translations', 'method' => 'GET',  'path' => '/wpml/posts/{id}/translations', 'desc' => 'Get a post\'s translations across languages' ],
            [ 'name' => 'wpml_translate_post',   'method' => 'POST', 'path' => '/wpml/posts/{id}/translate',    'desc' => 'Create a linked translation as a draft' ],
            [ 'name' => 'wpml_get_post_language', 'method' => 'GET', 'path' => '/wpml/posts/{id}/language', 'desc' => 'Get a single post\'s language code' ],
            [ 'name' => 'wpml_set_post_language', 'method' => 'PUT', 'path' => '/wpml/posts/{id}/language', 'desc' => 'Set or change a post\'s language directly' ],
            [ 'name' => 'wpml_get_term_translations', 'method' => 'GET', 'path' => '/wpml/terms/{id}/translations', 'desc' => 'Get a taxonomy term\'s translations across languages' ],
            [ 'name' => 'polylang_translate_string',            'method' => 'GET', 'path' => '/polylang/translate-string',       'desc' => 'Translate a registered UI/string translation (requires Polylang)' ],
            [ 'name' => 'polylang_get_translatable_post_types', 'method' => 'GET', 'path' => '/polylang/translatable-post-types', 'desc' => 'List post types/taxonomies Polylang is set to translate (requires Polylang)' ],
            [ 'name' => 'translatepress_get_languages',       'method' => 'GET', 'path' => '/translatepress/languages',    'desc' => 'Get the default language and configured translation languages (requires TranslatePress)' ],
            [ 'name' => 'translatepress_search_translations', 'method' => 'GET', 'path' => '/translatepress/translations', 'desc' => 'Search string translations for a target language (requires TranslatePress)' ],
        ],
    ],
    [
        'label' => 'Analytics', 'color' => '#0891b2', 'addon' => true,
        'icon'  => 'M9 19v-6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2a2 2 0 002-2zm0 0V9a2 2 0 012-2h2a2 2 0 012 2v10m0 0V5a2 2 0 012-2h2a2 2 0 012 2v14a2 2 0 01-2 2h-2a2 2 0 01-2-2z',
        'tools' => [
            [ 'name' => 'sitekit_get_analytics_report',       'method' => 'GET', 'path' => '/sitekit/analytics-report', 'desc' => 'Get a Google Analytics report via Site Kit (requires Google Site Kit)' ],
            [ 'name' => 'sitekit_get_search_console_queries', 'method' => 'GET', 'path' => '/sitekit/search-console',   'desc' => 'Get top Search Console queries via Site Kit (requires Google Site Kit)' ],
            [ 'name' => 'sitekit_get_top_pages',      'method' => 'GET', 'path' => '/sitekit/top-pages', 'desc' => 'Get top pages by pageviews via Site Kit Analytics (requires Google Site Kit)' ],
            [ 'name' => 'sitekit_get_adsense_report', 'method' => 'GET', 'path' => '/sitekit/adsense',   'desc' => 'Get AdSense earnings via Site Kit (requires Google Site Kit + AdSense)' ],
            [ 'name' => 'wpstatistics_get_summary', 'method' => 'GET', 'path' => '/wpstatistics/summary', 'desc' => 'Get visit counts for today and the last 7 days (requires WP Statistics)' ],
            [ 'name' => 'wpstatistics_get_top_pages',         'method' => 'GET', 'path' => '/wpstatistics/top-pages',  'desc' => 'Get the most-viewed pages over a period (requires WP Statistics)' ],
            [ 'name' => 'wpstatistics_get_online_users',      'method' => 'GET', 'path' => '/wpstatistics/online',     'desc' => 'Get the current count of online visitors (requires WP Statistics)' ],
            [ 'name' => 'wpstatistics_get_referrers',         'method' => 'GET', 'path' => '/wpstatistics/referrers',  'desc' => 'Get top external referrer domains over a period (requires WP Statistics)' ],
            [ 'name' => 'wpstatistics_get_visitor_breakdown', 'method' => 'GET', 'path' => '/wpstatistics/breakdown',  'desc' => 'Get a browser/platform/country breakdown of visitors (requires WP Statistics)' ],
            [ 'name' => 'monsterinsights_get_status',   'method' => 'GET', 'path' => '/monsterinsights/status',   'desc' => 'Get Google Analytics connection status (requires MonsterInsights)' ],
            [ 'name' => 'monsterinsights_get_settings', 'method' => 'GET', 'path' => '/monsterinsights/settings', 'desc' => 'Get MonsterInsights plugin settings (requires MonsterInsights)' ],
        ],
    ],
    [
        'label' => 'Developer & Import Tools', 'color' => '#4338ca', 'addon' => true,
        'icon'  => 'M8 9l3 3-3 3m5 0h3M5 20h14a2 2 0 002-2V6a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z',
        'tools' => [
            [ 'name' => 'wpai_get_imports',  'method' => 'GET', 'path' => '/wpai/imports',  'desc' => 'List saved WP All Import definitions and last run counts (requires WP All Import)' ],
            [ 'name' => 'wpaex_get_exports', 'method' => 'GET', 'path' => '/wpaex/exports', 'desc' => 'List saved WP All Export export definitions (requires WP All Export)' ],
            [ 'name' => 'cptui_get_post_types',    'method' => 'GET',    'path' => '/cptui/post-types',      'desc' => 'List post types registered through Custom Post Type UI (requires CPT UI)' ],
            [ 'name' => 'cptui_get_taxonomies',    'method' => 'GET',    'path' => '/cptui/taxonomies',      'desc' => 'List taxonomies registered through Custom Post Type UI (requires CPT UI)' ],
            [ 'name' => 'cptui_create_post_type',  'method' => 'POST',   'path' => '/cptui/post-types',      'desc' => 'Register a new custom post type through Custom Post Type UI (requires CPT UI)' ],
            [ 'name' => 'cptui_delete_post_type',  'method' => 'DELETE', 'path' => '/cptui/post-types/{name}', 'desc' => 'Remove a custom post type through Custom Post Type UI (requires CPT UI)' ],
            [ 'name' => 'cptui_create_taxonomy',   'method' => 'POST',   'path' => '/cptui/taxonomies',      'desc' => 'Register a new custom taxonomy through Custom Post Type UI (requires CPT UI)' ],
            [ 'name' => 'cptui_delete_taxonomy',   'method' => 'DELETE', 'path' => '/cptui/taxonomies/{name}', 'desc' => 'Remove a custom taxonomy through Custom Post Type UI (requires CPT UI)' ],
            [ 'name' => 'code_snippets_get_snippets', 'method' => 'GET', 'path' => '/code-snippets/snippets', 'desc' => 'List Code Snippets plugin snippets for auditing custom code (requires Code Snippets)' ],
            [ 'name' => 'code_snippets_set_active', 'method' => 'PUT', 'path' => '/code-snippets/snippets/{id}', 'desc' => 'Activate or deactivate a snippet by ID (requires Code Snippets)' ],
        ],
    ],
    [
        'label' => 'Security & Compliance', 'color' => '#b91c1c', 'addon' => true,
        'icon'  => 'M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z',
        'tools' => [
            [ 'name' => 'wordfence_get_scan_results',    'method' => 'GET', 'path' => '/wordfence/scan-results', 'desc' => 'List open Wordfence scan issues (requires Wordfence)' ],
            [ 'name' => 'wordfence_get_firewall_status', 'method' => 'GET', 'path' => '/wordfence/firewall',     'desc' => 'Get Wordfence firewall status and last scan time (requires Wordfence)' ],
            [ 'name' => 'wp_get_2fa_status', 'method' => 'GET', 'path' => '/security/2fa-status', 'desc' => 'Check which users have two-factor authentication enabled (requires Two Factor)' ],
            [ 'name' => 'wp_reset_2fa', 'method' => 'POST', 'path' => '/security/2fa-reset/{user_id}', 'desc' => 'Disable and reset 2FA for a user, e.g. after a lost device (requires Two Factor)' ],
            [ 'name' => 'cookieyes_get_status', 'method' => 'GET', 'path' => '/cookieyes/status', 'desc' => 'Get CookieYes cookie banner status and settings (requires CookieYes)' ],
            [ 'name' => 'complianz_get_status', 'method' => 'GET', 'path' => '/complianz/status', 'desc' => 'Get Complianz compliance status and region settings (requires Complianz)' ],
            [ 'name' => 'akismet_get_stats', 'method' => 'GET', 'path' => '/akismet/stats', 'desc' => 'Get Akismet spam-filtering statistics (requires Akismet)' ],
            [ 'name' => 'jetpack_get_status', 'method' => 'GET', 'path' => '/jetpack/status', 'desc' => 'Get Jetpack connection status and active modules (requires Jetpack)' ],
            [ 'name' => 'sucuri_get_scan_status',     'method' => 'GET', 'path' => '/sucuri/scan-status', 'desc' => 'Get the last malware scan time and scan frequency (requires Sucuri Security)' ],
            [ 'name' => 'sucuri_get_firewall_status', 'method' => 'GET', 'path' => '/sucuri/firewall',    'desc' => 'Check whether the Sucuri Firewall (CloudProxy WAF) is connected (requires Sucuri Security)' ],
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
                <?php esc_html_e( 'Overview', 'bcs-mcp-manager' ); ?>
            </h1>
            <span class="bcsmcp-version-badge">v<?php echo esc_html( BCS_MCP_VERSION ); ?></span>
        </div>
        <div class="bcsmcp-page-header__actions">
            <span class="bcsmcp-server-status <?php echo $enabled ? 'is-online' : 'is-offline'; ?>">
                <span class="bcsmcp-status-dot"></span>
                <?php echo $enabled ? esc_html__( 'Server enabled', 'bcs-mcp-manager' ) : esc_html__( 'Server disabled', 'bcs-mcp-manager' ); ?>
            </span>
            <a href="<?php echo esc_url( admin_url( 'admin.php?page=bcs-mcp-settings' ) ); ?>" class="bcsmcp-btn bcsmcp-btn-secondary">
                <svg width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 002.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 001.065 2.572c1.756.426 1.756 2.924 0 3.35a1.724 1.724 0 00-1.066 2.573c.94 1.543-.826 3.31-2.37 2.37a1.724 1.724 0 00-2.572 1.065c-.426 1.756-2.924 1.756-3.35 0a1.724 1.724 0 00-2.573-1.066c-1.543.94-3.31-.826-2.37-2.37a1.724 1.724 0 00-1.065-2.572c-1.756-.426-1.756-2.924 0-3.35a1.724 1.724 0 001.066-2.573c-.94-1.543.826-3.31 2.37-2.37.996.608 2.296.07 2.572-1.065z"/><circle cx="12" cy="12" r="3"/></svg>
                <?php esc_html_e( 'Settings', 'bcs-mcp-manager' ); ?>
            </a>
            <?php include __DIR__ . '/partials/theme-toggle.php'; ?>
        </div>
    </div>

    <?php $active_page = 'bcs-mcp-manager'; include __DIR__ . '/partials/page-nav.php'; ?>

    <div class="bcsmcp-dash-body">

        <!-- ── Status hero ── -->
        <?php
        if ( ! $enabled ) {
            $hero_state = 'off';
            $hero_title = __( 'Your MCP server is turned off', 'bcs-mcp-manager' );
            $hero_text  = __( 'AI clients cannot connect until you enable the server in Connect & settings.', 'bcs-mcp-manager' );
        } elseif ( 0 === $oauth_clients ) {
            $hero_state = 'ready';
            $hero_title = __( 'Ready to connect your first AI client', 'bcs-mcp-manager' );
            $hero_text  = __( 'Add this endpoint to Claude, ChatGPT, Cursor, or another MCP client, then approve the connection.', 'bcs-mcp-manager' );
        } else {
            $hero_state = 'live';
            /* translators: %s: number of connected AI clients. */
            $hero_title = sprintf( _n( 'Live — %s AI client connected', 'Live — %s AI clients connected', $oauth_clients, 'bcs-mcp-manager' ), number_format_i18n( $oauth_clients ) );
            $hero_text  = __( 'Your site is accepting MCP requests. Every call is checked against the connected user\'s WordPress permissions.', 'bcs-mcp-manager' );
        }
        ?>
        <section class="bcsmcp-hero bcsmcp-hero--<?php echo esc_attr( $hero_state ); ?>" aria-labelledby="bcsmcp-hero-title">
            <div class="bcsmcp-hero__main">
                <span class="bcsmcp-hero__state">
                    <span class="bcsmcp-hero__pulse" aria-hidden="true"></span>
                    <?php
                    if ( 'off' === $hero_state ) {
                        esc_html_e( 'Offline', 'bcs-mcp-manager' );
                    } elseif ( 'ready' === $hero_state ) {
                        esc_html_e( 'Online · waiting for a client', 'bcs-mcp-manager' );
                    } else {
                        esc_html_e( 'Online', 'bcs-mcp-manager' );
                    }
                    ?>
                </span>
                <h2 id="bcsmcp-hero-title" class="bcsmcp-hero__title"><?php echo esc_html( $hero_title ); ?></h2>
                <p class="bcsmcp-hero__text"><?php echo esc_html( $hero_text ); ?></p>
                <div class="bcsmcp-hero__endpoint">
                    <label for="bcsmcp-hero-endpoint"><?php esc_html_e( 'MCP endpoint', 'bcs-mcp-manager' ); ?></label>
                    <div class="bcsmcp-hero__endpoint-row">
                        <input type="text" id="bcsmcp-hero-endpoint" class="bcsmcp-input bcsmcp-input--mono" value="<?php echo esc_attr( $mcp_url ); ?>" readonly>
                        <button type="button" class="bcsmcp-btn bcsmcp-btn-secondary bcsmcp-copy-btn" data-target="bcsmcp-hero-endpoint" aria-label="<?php esc_attr_e( 'Copy MCP endpoint', 'bcs-mcp-manager' ); ?>">
                            <svg width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><rect x="9" y="9" width="11" height="11" rx="2"/><path stroke-linecap="round" stroke-linejoin="round" d="M5 15V5a2 2 0 012-2h10"/></svg>
                        </button>
                    </div>
                </div>
            </div>
            <nav class="bcsmcp-hero__actions" aria-label="<?php esc_attr_e( 'Quick actions', 'bcs-mcp-manager' ); ?>">
                <a class="bcsmcp-quick-action bcsmcp-quick-action--primary" href="<?php echo esc_url( admin_url( 'admin.php?page=bcs-mcp-settings#bcsmcp-connection-wizard' ) ); ?>">
                    <span class="bcsmcp-quick-action__icon"><svg width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M12 4v16m8-8H4"/></svg></span>
                    <span class="bcsmcp-quick-action__text">
                        <strong><?php echo 'off' === $hero_state ? esc_html__( 'Enable the server', 'bcs-mcp-manager' ) : ( 0 === $oauth_clients ? esc_html__( 'Start setup', 'bcs-mcp-manager' ) : esc_html__( 'Connect another app', 'bcs-mcp-manager' ) ); ?></strong>
                        <small><?php esc_html_e( 'Guided steps for each AI client', 'bcs-mcp-manager' ); ?></small>
                    </span>
                </a>
                <a class="bcsmcp-quick-action" href="<?php echo esc_url( admin_url( 'admin.php?page=bcs-mcp-diagnostics' ) ); ?>">
                    <span class="bcsmcp-quick-action__icon"><svg width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M3 12h4l2.5-7 5 14 2.5-7h4"/></svg></span>
                    <span class="bcsmcp-quick-action__text">
                        <strong><?php esc_html_e( 'Check connection', 'bcs-mcp-manager' ); ?></strong>
                        <small><?php esc_html_e( 'HTTPS, OAuth and firewall checks', 'bcs-mcp-manager' ); ?></small>
                    </span>
                </a>
                <a class="bcsmcp-quick-action" href="<?php echo esc_url( admin_url( 'admin.php?page=bcs-mcp-logs' ) ); ?>">
                    <span class="bcsmcp-quick-action__icon"><svg width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path stroke-linecap="round" stroke-linejoin="round" d="M12 7v5l3 2"/></svg></span>
                    <span class="bcsmcp-quick-action__text">
                        <strong><?php esc_html_e( 'View activity', 'bcs-mcp-manager' ); ?></strong>
                        <small><?php esc_html_e( 'Every tool call, filterable and exportable', 'bcs-mcp-manager' ); ?></small>
                    </span>
                </a>
            </nav>
        </section>

        <!-- ── Key metrics ── -->
        <div class="bcsmcp-kpis">
            <div class="bcsmcp-kpi bcsmcp-kpi--today">
                <div class="bcsmcp-kpi__top">
                    <span class="bcsmcp-kpi__label"><?php esc_html_e( 'Calls today', 'bcs-mcp-manager' ); ?></span>
                    <span class="bcsmcp-kpi__icon" style="--card-color:#2f6fd6"><svg width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M13 10V3L4 14h7v7l9-11h-7z"/></svg></span>
                </div>
                <div class="bcsmcp-kpi__value"><?php echo esc_html( number_format_i18n( $calls_today ) ); ?></div>
                <div class="bcsmcp-kpi__meter<?php echo null === $today_rate ? ' is-empty' : ''; ?>" role="img" aria-label="<?php echo esc_attr( null === $today_rate ? __( 'No calls today', 'bcs-mcp-manager' ) : sprintf( /* translators: %d: success percentage. */ __( '%d%% of today\'s calls succeeded', 'bcs-mcp-manager' ), $today_rate ) ); ?>">
                    <span style="width:<?php echo esc_attr( null === $today_rate ? 0 : $today_rate ); ?>%"></span>
                </div>
                <div class="bcsmcp-kpi__meta">
                    <span class="is-ok"><?php /* translators: %s: number of successful calls. */ printf( esc_html__( '%s succeeded', 'bcs-mcp-manager' ), esc_html( number_format_i18n( $success_today ) ) ); ?></span>
                    <span class="<?php echo $failed_today ? 'is-err' : ''; ?>"><?php /* translators: %s: number of failed calls. */ printf( esc_html__( '%s failed', 'bcs-mcp-manager' ), esc_html( number_format_i18n( $failed_today ) ) ); ?></span>
                </div>
            </div>
            <div class="bcsmcp-kpi">
                <div class="bcsmcp-kpi__top">
                    <span class="bcsmcp-kpi__label"><?php esc_html_e( 'Calls, last 90 days', 'bcs-mcp-manager' ); ?></span>
                    <span class="bcsmcp-kpi__icon" style="--card-color:#08875a"><svg width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M4 19V9m6 10V5m6 14v-7m4 7H2"/></svg></span>
                </div>
                <div class="bcsmcp-kpi__value"><?php echo esc_html( number_format_i18n( $calls_90_days ) ); ?></div>
                <div class="bcsmcp-kpi__meta"><span><?php /* translators: %s: number of calls in the last 7 days. */ printf( esc_html__( '%s in the last 7 days', 'bcs-mcp-manager' ), esc_html( number_format_i18n( $week_total ) ) ); ?></span></div>
            </div>
            <div class="bcsmcp-kpi">
                <div class="bcsmcp-kpi__top">
                    <span class="bcsmcp-kpi__label"><?php esc_html_e( 'Connected clients', 'bcs-mcp-manager' ); ?></span>
                    <span class="bcsmcp-kpi__icon" style="--card-color:#b45309"><svg width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="4" width="18" height="12" rx="2"/><path stroke-linecap="round" stroke-linejoin="round" d="M8 20h8m-4-4v4"/></svg></span>
                </div>
                <div class="bcsmcp-kpi__value"><?php echo esc_html( number_format_i18n( $oauth_clients ) ); ?></div>
                <div class="bcsmcp-kpi__meta"><a href="<?php echo esc_url( admin_url( 'admin.php?page=bcs-mcp-diagnostics' ) ); ?>"><?php esc_html_e( 'Manage connections', 'bcs-mcp-manager' ); ?> →</a></div>
            </div>
            <div class="bcsmcp-kpi">
                <div class="bcsmcp-kpi__top">
                    <span class="bcsmcp-kpi__label"><?php esc_html_e( 'Available tools', 'bcs-mcp-manager' ); ?></span>
                    <span class="bcsmcp-kpi__icon" style="--card-color:#6d4bd1"><svg width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><rect x="4" y="4" width="6" height="6" rx="1.5"/><rect x="14" y="4" width="6" height="6" rx="1.5"/><rect x="4" y="14" width="6" height="6" rx="1.5"/><rect x="14" y="14" width="6" height="6" rx="1.5"/></svg></span>
                </div>
                <div class="bcsmcp-kpi__value"><?php echo esc_html( number_format_i18n( $total_tools ) ); ?></div>
                <div class="bcsmcp-kpi__meta"><a href="#bcsmcp-tool-catalog" class="bcsmcp-open-catalog"><?php esc_html_e( 'Browse tools', 'bcs-mcp-manager' ); ?> →</a></div>
            </div>
        </div>

        <!-- ── 7-day chart + Setup health ── -->
        <div class="bcsmcp-health-stats-row bcsmcp-chart-row">

            <div class="bcsmcp-card bcsmcp-chart-card">
                <div class="bcsmcp-card-header bcsmcp-chart-card__header">
                    <div>
                        <h2 class="bcsmcp-card-title">
                            <svg width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M4 19V9m6 10V5m6 14v-7m4 7H2"/></svg>
                            <?php esc_html_e( 'Activity, last 7 days', 'bcs-mcp-manager' ); ?>
                        </h2>
                    </div>
                    <div class="bcsmcp-chart-legend">
                        <span class="is-ok"><?php esc_html_e( 'Succeeded', 'bcs-mcp-manager' ); ?> <strong><?php echo esc_html( number_format_i18n( $week_ok ) ); ?></strong></span>
                        <span class="is-err"><?php esc_html_e( 'Failed', 'bcs-mcp-manager' ); ?> <strong><?php echo esc_html( number_format_i18n( $week_total - $week_ok ) ); ?></strong></span>
                    </div>
                </div>
                <div class="bcsmcp-card-body">
                    <?php if ( 0 === $week_total ) : ?>
                        <div class="bcsmcp-chart-empty"><?php esc_html_e( 'No tool calls in the last 7 days. Activity will appear here once an AI client starts using your site.', 'bcs-mcp-manager' ); ?></div>
                    <?php endif; ?>
                    <ol class="bcsmcp-chart" aria-label="<?php esc_attr_e( 'Tool calls per day', 'bcs-mcp-manager' ); ?>">
                        <?php foreach ( $week_days as $day => $v ) :
                            $day_total = $v['ok'] + $v['err'];
                            $is_today  = wp_date( 'Y-m-d' ) === $day;
                            $ts        = strtotime( $day . ' 12:00:00' );
                        ?>
                        <li class="bcsmcp-chart__day<?php echo $is_today ? ' is-today' : ''; ?><?php echo $day_total ? '' : ' is-empty'; ?>" title="<?php echo esc_attr( sprintf( /* translators: 1: date, 2: succeeded count, 3: failed count. */ __( '%1$s: %2$d succeeded, %3$d failed', 'bcs-mcp-manager' ), date_i18n( get_option( 'date_format' ), $ts ), $v['ok'], $v['err'] ) ); ?>">
                            <span class="bcsmcp-chart__count"><?php echo esc_html( number_format_i18n( $day_total ) ); ?></span>
                            <span class="bcsmcp-chart__bar" style="height:<?php echo esc_attr( max( $day_total ? 4 : 2, round( $day_total / $week_max * 100 ) ) ); ?>%">
                                <?php if ( $v['err'] ) : ?><span class="bcsmcp-chart__err" style="height:<?php echo esc_attr( round( $v['err'] / max( 1, $day_total ) * 100 ) ); ?>%"></span><?php endif; ?>
                            </span>
                            <span class="bcsmcp-chart__label"><?php echo $is_today ? esc_html__( 'Today', 'bcs-mcp-manager' ) : esc_html( date_i18n( 'D', $ts ) ); ?></span>
                        </li>
                        <?php endforeach; ?>
                    </ol>
                </div>
            </div>

            <!-- Setup Health -->
            <div class="bcsmcp-card bcsmcp-health-card">
                <div class="bcsmcp-card-header" style="display:flex;align-items:center;justify-content:space-between">
                    <h2 class="bcsmcp-card-title">
                        <svg width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M4.318 6.318a4.5 4.5 0 000 6.364L12 20.364l7.682-7.682a4.5 4.5 0 00-6.364-6.364L12 7.636l-1.318-1.318a4.5 4.5 0 00-6.364 0z"/></svg>
                        <?php esc_html_e( 'Setup Health', 'bcs-mcp-manager' ); ?>
                    </h2>
                    <span class="bcsmcp-badge bcsmcp-badge--<?php echo $health_all_pass ? 'success' : 'warning'; ?>">
                        <?php
                        if ( $health_all_pass ) {
                            esc_html_e( 'All good', 'bcs-mcp-manager' );
                        } else {
                            /* translators: 1: Number of setup checks currently passing. 2: Total number of setup checks. */
                            printf( esc_html__( '%1$d/%2$d ready', 'bcs-mcp-manager' ), (int) $health_pass_count, count( $health_checks ) );
                        }
                        ?>
                    </span>
                </div>
                <div class="bcsmcp-card-body">
                    <div class="bcsmcp-health-progress" aria-hidden="true"><span style="width:<?php echo esc_attr( round( $health_pass_count / max( 1, count( $health_checks ) ) * 100 ) ); ?>%"></span></div>
                    <div class="bcsmcp-health-list">
                        <?php foreach ( $health_checks as $check ) : ?>
                        <div class="bcsmcp-health-row <?php echo $check['ok'] ? 'is-ok' : 'is-warn'; ?>">
                            <span class="bcsmcp-health-row__icon">
                                <?php if ( $check['ok'] ) : ?>
                                <svg width="15" height="15" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg>
                                <?php else : ?>
                                <svg width="15" height="15" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/></svg>
                                <?php endif; ?>
                            </span>
                            <span class="bcsmcp-health-row__label"><?php echo esc_html( $check['label'] ); ?></span>
                            <span class="bcsmcp-health-row__status">
                                <?php if ( $check['ok'] ) : ?>
                                    <?php esc_html_e( 'Ready', 'bcs-mcp-manager' ); ?>
                                <?php else : ?>
                                    <a href="<?php echo esc_url( $check['fix_url'] ?: admin_url( 'admin.php?page=bcs-mcp-diagnostics' ) ); ?>"><?php esc_html_e( 'Fix', 'bcs-mcp-manager' ); ?> →</a>
                                <?php endif; ?>
                            </span>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>

        </div>

        <!-- ── Recent Activity + Most Used Tools (2/3 + 1/3, always side by side) ── -->
        <div class="bcsmcp-activity-tools-row">

            <div class="bcsmcp-card">
                <div class="bcsmcp-card-header" style="display:flex;align-items:center;justify-content:space-between">
                    <h2 class="bcsmcp-card-title">
                        <svg width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                        <?php esc_html_e( 'Recent Activity', 'bcs-mcp-manager' ); ?>
                    </h2>
                    <a href="<?php echo esc_url( admin_url( 'admin.php?page=bcs-mcp-logs' ) ); ?>" class="bcsmcp-btn bcsmcp-activity-action">
                        <?php esc_html_e( 'View all', 'bcs-mcp-manager' ); ?>
                        <svg width="15" height="15" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M5 12h14m-6-6 6 6-6 6"/></svg>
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
                                $client_disp = ( $client === 'ByteCoreStack - MCP Connector for AI Tools' ) ? 'Unknown' : $client;
                                $ct_color    = $client_colors[ $client_disp ] ?? '#6b7280';
                            ?>
                            <div class="bcsmcp-activity-item">
                                <div class="bcsmcp-activity-item__dot <?php echo $is_error ? 'is-error' : ''; ?>"></div>
                                <div class="bcsmcp-activity-item__body">
                                    <code class="bcsmcp-code bcsmcp-code--sm"><?php echo esc_html( $log['action'] ); ?></code>
                                    <span class="bcsmcp-client-tag" style="--ct-color:<?php echo esc_attr( $ct_color ); ?>"><?php echo esc_html( $client_disp ); ?></span>
                                    <span class="bcsmcp-activity-item__time"><?php echo esc_html( \BCS_MCP\Log_Time::ago( $log['timestamp'] ) ); ?> ago</span>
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

            <div class="bcsmcp-card">
                <div class="bcsmcp-card-header">
                    <h2 class="bcsmcp-card-title">
                        <svg width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M11.049 2.927c.3-.921 1.603-.921 1.902 0l1.519 4.674a1 1 0 00.95.69h4.915c.969 0 1.371 1.24.588 1.81l-3.976 2.888a1 1 0 00-.363 1.118l1.518 4.674c.3.922-.755 1.688-1.538 1.118l-3.976-2.888a1 1 0 00-1.176 0l-3.976 2.888c-.783.57-1.838-.197-1.538-1.118l1.518-4.674a1 1 0 00-.363-1.118l-3.976-2.888c-.784-.57-.38-1.81.588-1.81h4.914a1 1 0 00.951-.69l1.519-4.674z"/></svg>
                        <?php esc_html_e( 'Most Used Tools', 'bcs-mcp-manager' ); ?>
                    </h2>
                </div>
                <div class="bcsmcp-card-body" style="<?php echo empty( $top_tools ) ? 'padding:0' : ''; ?>">
                    <?php if ( empty( $top_tools ) ) : ?>
                        <div class="bcsmcp-empty-state" style="padding:32px 20px">
                            <svg width="32" height="32" fill="none" stroke="currentColor" stroke-width="1.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M11.049 2.927c.3-.921 1.603-.921 1.902 0l1.519 4.674a1 1 0 00.95.69h4.915c.969 0 1.371 1.24.588 1.81l-3.976 2.888a1 1 0 00-.363 1.118l1.518 4.674c.3.922-.755 1.688-1.538 1.118l-3.976-2.888a1 1 0 00-1.176 0l-3.976 2.888c-.783.57-1.838-.197-1.538-1.118l1.518-4.674a1 1 0 00-.363-1.118l-3.976-2.888c-.784-.57-.38-1.81.588-1.81h4.914a1 1 0 00.951-.69l1.519-4.674z"/></svg>
                            <p><?php esc_html_e( 'No tool calls yet.', 'bcs-mcp-manager' ); ?></p>
                        </div>
                    <?php else : ?>
                        <?php
                        $max_cnt = (int) ( $top_tools[0]['cnt'] ?? 1 );
                        foreach ( $top_tools as $i => $t ) :
                            $pct = $max_cnt > 0 ? round( $t['cnt'] / $max_cnt * 100 ) : 0;
                            $colors = [ '#4f8ef7', '#34d399', '#fbbf24', '#f87171', '#a78bfa', '#22d3ee', '#fb923c', '#f472b6' ];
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
                    <?php endif; ?>
                </div>
            </div>

        </div>

        <!-- Keep the full catalog available without making it the whole dashboard. -->
        <details class="bcsmcp-catalog-disclosure" id="bcsmcp-tool-catalog">
            <summary>
                <span><strong><?php esc_html_e( 'Explore available tools', 'bcs-mcp-manager' ); ?></strong><small><?php
					// Translators: %1$d is the number of tools and %2$d is the number of categories.
					printf( esc_html__( '%1$d tools in %2$d categories', 'bcs-mcp-manager' ), (int) $total_tools, count( $tool_groups ) );
					?></small></span>
                <span class="bcsmcp-catalog-disclosure__action">
                    <?php esc_html_e( 'Browse tools', 'bcs-mcp-manager' ); ?>
                    <svg class="bcsmcp-catalog-disclosure__chevron" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>
                </span>
            </summary>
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
                            <button type="button" id="bcsmcp-expand-tools" class="bcsmcp-btn bcsmcp-btn-secondary">
                                <svg width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M4 8V4m0 0h4M4 4l5 5m11-5v4m0-4h-4m4 0l-5 5M4 16v4m0 0h4m-4 0l5-5m11 5v-4m0 4h-4m4 0l-5-5"/></svg>
                                <span id="bcsmcp-expand-tools-label"><?php esc_html_e( 'Expand all', 'bcs-mcp-manager' ); ?></span>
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
                                <div class="bcsmcp-accordion-body">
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
                        <?php esc_html_e( 'Tools for WooCommerce, ACF, Elementor, Bricks, Divi, forms plugins, MemberPress, LearnDash, Easy Digital Downloads, Redirection, UpdraftPlus, FluentCRM, BuddyPress, and The Events Calendar only appear when the matching plugin is active on your site.', 'bcs-mcp-manager' ); ?>
                    </div>
                </div>
        </details>

    </div><!-- .bcsmcp-dash-body -->

</div><!-- .bcsmcp-wrap -->
