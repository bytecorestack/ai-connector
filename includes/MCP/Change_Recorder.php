<?php
namespace BCS_MCP\MCP;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Records what a single MCP tool call changes so it can be undone later.
 *
 * While a supported tool runs, WordPress hooks fire just before data changes;
 * the recorder snapshots the original state the first time each object is
 * touched. When the tool finishes, the current ("after") state is stored too.
 * Undo then:
 *   1. checks every change still matches its "after" state (nothing was edited
 *      since) and that the current user may make the reverse change,
 *   2. reverts the changes in reverse order.
 *
 * Covers post fields, post/term/user/comment meta, post term assignments,
 * terms, comments, user profile fields, created and deleted posts/terms/comments,
 * a per-tool allow-list of options, cron events, plugin activation, WooCommerce
 * order status and attributes, Gravity Forms entries, BuddyPress groups and
 * activity, AffiliateWP status, and rows in a few plugin tables written
 * directly by tools (Redirection, Code Snippets, WPML).
 */
class Change_Recorder {

    /** Tools whose changes are recorded, mapped to the option names (patterns) they may change. */
    const TOOLS = [
        // Post details.
        'wp_update_seo_meta' => [], 'wp_update_post_meta' => [], 'wp_delete_post_meta' => [], 'wp_set_featured_image' => [],
        'wp_set_page_template' => [], 'wp_set_post_format' => [], 'wp_add_post_terms' => [], 'wp_restore_revision' => [],
        'wpml_set_post_language' => [], 'wp_search_replace_content' => [], 'elementor_bulk_replace_text' => [], 'elementor_swap_image' => [],
        // Block-level edits and bulk content.
        'wp_insert_block' => [], 'wp_update_block' => [], 'wp_move_block' => [], 'wp_delete_block' => [],
        'wp_bulk_create_posts' => [], 'wp_bulk_update_posts' => [],
        // Items the AI creates.
        'wp_create_post' => [], 'wp_create_page' => [], 'wp_duplicate_post' => [], 'wp_duplicate_page' => [], 'elementor_clone_page' => [],
        'bricks_clone_page' => [], 'divi_clone_page' => [], 'elementor_import_template' => [], 'wp_create_reusable_block' => [],
        'wpml_translate_post' => [], 'tec_create_event' => [], 'tec_create_venue' => [], 'wc_create_product' => [], 'wc_create_coupon' => [],
        'wc_create_variation' => [],
        // WooCommerce.
        'wc_update_product' => [], 'wc_update_stock' => [], 'wc_update_variation' => [], 'wc_batch_update_variations' => [],
        'wc_set_product_attributes' => [], 'wc_update_coupon' => [], 'wc_create_product_attribute' => [], 'wc_delete_product_attribute' => [],
        'wc_update_order_status' => [], 'wc_add_order_note' => [], 'wc_moderate_product_review' => [], 'wc_reply_to_product_review' => [],
        // Events.
        'tec_update_event' => [],
        // Comments.
        'wp_update_comment' => [], 'wp_approve_comment' => [], 'wp_spam_comment' => [], 'wp_create_comment' => [],
        // Categories, tags, term meta.
        'wp_create_term' => [], 'wp_update_term' => [], 'wp_delete_term' => [], 'wp_update_term_meta' => [], 'wp_delete_term_meta' => [],
        // Media.
        'wp_update_media' => [], 'wp_upload_media' => [], 'wp_upload_media_from_url' => [],
        // Menus and widgets.
        'wp_create_menu' => [], 'wp_create_menu_item' => [], 'wp_update_menu_item' => [], 'wp_delete_menu_item' => [],
        'wp_reorder_menu_items' => [], 'wp_duplicate_menu' => [],
        'wp_assign_menu_to_location' => [ 'theme_mods_*' ],
        'wp_add_widget' => [ 'widget_*', 'sidebars_widgets' ], 'wp_remove_widget' => [ 'widget_*', 'sidebars_widgets' ],
        // ACF.
        'wp_update_acf_field' => [ 'options_*', '_options_*' ], 'wp_acf_repeater_add_row' => [ 'options_*', '_options_*' ],
        'wp_acf_repeater_delete_row' => [ 'options_*', '_options_*' ], 'wp_update_acf_options_page' => [ 'options_*', '_options_*' ],
        'wp_create_acf_field_group' => [], 'wp_update_acf_field_group' => [], 'wp_duplicate_acf_field_group' => [],
        // Users.
        'wp_update_user' => [], 'wp_update_user_meta' => [], 'wp_delete_user_meta' => [], 'wp_assign_user_role' => [],
        // Other plugins.
        'redirection_create_redirect' => [], 'redirection_update_redirect' => [], 'redirection_delete_redirect' => [],
        'gf_create_entry' => [], 'gf_update_entry' => [], 'bbp_create_topic' => [], 'bbp_create_reply' => [], 'bbp_moderate_reply' => [],
        'bp_create_group' => [], 'bp_post_activity' => [],
        'cptui_create_post_type' => [ 'cptui_post_types' ], 'cptui_delete_post_type' => [ 'cptui_post_types' ],
        'cptui_create_taxonomy' => [ 'cptui_taxonomies' ], 'cptui_delete_taxonomy' => [ 'cptui_taxonomies' ],
        'code_snippets_set_active' => [], 'affwp_set_affiliate_status' => [],
        // Scheduled events and cached values.
        'wp_schedule_cron_event' => [], 'wp_delete_cron_event' => [],
        'wp_set_transient' => [ '_transient_bcs_mcp_custom_*', '_transient_timeout_bcs_mcp_custom_*' ],
        'wp_delete_transient' => [ '_transient_bcs_mcp_custom_*', '_transient_timeout_bcs_mcp_custom_*' ],
        // Plugins.
        'wp_activate_plugin' => [], 'wp_deactivate_plugin' => [],
    ];

    const CRON_TOOLS = [ 'wp_schedule_cron_event', 'wp_delete_cron_event' ];

    /** Plugin tables tools write to directly; the only tables db_row changes may touch. */
    const ROW_TABLES = [ 'redirection_items', 'snippets', 'icl_translations', 'woocommerce_attribute_taxonomies' ];

    /** Bookkeeping meta that changes on every save and must not block or be reverted by undo. */
    const SKIP_META = [ '_edit_lock', '_edit_last', '_wp_old_slug', '_wp_old_date', '_encloseme', '_pingme', '_wp_trash_meta_status', '_wp_trash_meta_time', '_wp_trash_meta_comments_status', 'session_tokens', 'last_update', '_elementor_css' ];

    /** @var Change_Recorder|null */
    private static $active = null;

    private $tool;
    private $option_patterns = [];
    private $changes = [];   // key => change, insertion order = order of first touch.
    private $hooks = [];
    private $cron_before = null;

    public static function supports( $tool ) {
        return isset( self::TOOLS[ $tool ] );
    }

    public function __construct( $tool ) {
        $this->tool            = $tool;
        $this->option_patterns = self::TOOLS[ $tool ] ?? [];
    }

    /* ── Recording ─────────────────────────────────────────────────────── */

    public function start() {
        self::$active = $this;
        $h = [
            [ 'pre_post_update', 'on_pre_post_update', 10, 1 ],
            [ 'wp_insert_post', 'on_insert_post', 10, 3 ],
            [ 'before_delete_post', 'on_before_delete_post', 1, 1 ],
            [ 'add_term_relationship', 'on_term_relationship', 1, 3 ],
            [ 'delete_term_relationships', 'on_term_relationship', 1, 3 ],
            [ 'edit_terms', 'on_edit_terms', 10, 2 ],
            [ 'created_term', 'on_created_term', 10, 3 ],
            [ 'pre_delete_term', 'on_pre_delete_term', 1, 2 ],
            [ 'wp_insert_comment', 'on_insert_comment', 10, 1 ],
            [ 'transition_comment_status', 'on_comment_status', 10, 3 ],
            [ 'add_option', 'on_add_option', 10, 1 ],
            [ 'update_option', 'on_update_option', 10, 2 ],
            [ 'delete_option', 'on_delete_option', 10, 1 ],
            [ 'activated_plugin', 'on_plugin_activated', 10, 1 ],
            [ 'deactivated_plugin', 'on_plugin_deactivated', 10, 1 ],
            [ 'woocommerce_order_status_changed', 'on_order_status', 10, 3 ],
            [ 'woocommerce_attribute_added', 'on_wc_attribute_added', 10, 1 ],
            [ 'woocommerce_before_attribute_delete', 'on_wc_attribute_delete', 1, 1 ],
            [ 'gform_post_add_entry', 'on_gf_entry_added', 10, 1 ],
            [ 'gform_post_update_entry', 'on_gf_entry_updated', 10, 2 ],
            [ 'groups_group_create_complete', 'on_bp_group_created', 10, 1 ],
            [ 'bp_activity_add', 'on_bp_activity_added', 10, 2 ],
            [ 'affwp_set_affiliate_status', 'on_affwp_status', 10, 3 ],
        ];
        foreach ( [ 'post', 'term', 'user', 'comment' ] as $type ) {
            $h[] = [ "add_{$type}_meta", 'on_add_meta_' . $type, 1, 2 ];
            $h[] = [ "update_{$type}_meta", 'on_update_meta_' . $type, 1, 3 ];
            $h[] = [ "delete_{$type}_meta", 'on_delete_meta_' . $type, 1, 3 ];
        }
        foreach ( $h as $hook ) {
            $cb = [ $this, $hook[1] ];
            add_action( $hook[0], $cb, $hook[2], $hook[3] );
            $this->hooks[] = [ $hook[0], $cb, $hook[2] ];
        }
        add_filter( 'wp_update_comment_data', [ $this, 'on_update_comment_data' ], 1, 2 );
        add_filter( 'wp_pre_insert_user_data', [ $this, 'on_pre_insert_user_data' ], 1, 3 );
        if ( in_array( $this->tool, self::CRON_TOOLS, true ) ) {
            $this->cron_before = self::cron_events();
        }
    }

    /** Stops recording and returns the list of changes (with after-states), or [] if nothing changed. */
    public function stop() {
        foreach ( $this->hooks as $hook ) { remove_action( $hook[0], $hook[1], $hook[2] ); }
        remove_filter( 'wp_update_comment_data', [ $this, 'on_update_comment_data' ], 1 );
        remove_filter( 'wp_pre_insert_user_data', [ $this, 'on_pre_insert_user_data' ], 1 );
        self::$active = null;

        if ( null !== $this->cron_before ) { $this->diff_cron(); }

        // Objects created or deleted in this call are handled as a whole; drop their finer-grained entries.
        $created_posts = $deleted_posts = $created_terms = $deleted_terms = $created_comments = [];
        foreach ( $this->changes as $c ) {
            if ( 'post_created' === $c['type'] ) $created_posts[ $c['id'] ] = true;
            if ( 'post_deleted' === $c['type'] ) $deleted_posts[ $c['id'] ] = true;
            if ( 'term_created' === $c['type'] ) $created_terms[ $c['id'] ] = true;
            if ( 'term_deleted' === $c['type'] ) $deleted_terms[ $c['id'] ] = true;
            if ( 'comment_created' === $c['type'] ) $created_comments[ $c['id'] ] = true;
        }
        $out = [];
        foreach ( $this->changes as $c ) {
            $id = (int) ( $c['id'] ?? 0 );
            $is_post_detail = in_array( $c['type'], [ 'post_fields', 'object_terms' ], true ) || ( 'meta' === $c['type'] && 'post' === $c['meta_type'] );
            if ( $is_post_detail && ( isset( $created_posts[ $id ] ) || isset( $deleted_posts[ $id ] ) ) ) continue;
            if ( ( 'term_fields' === $c['type'] || ( 'meta' === $c['type'] && 'term' === $c['meta_type'] ) ) && ( isset( $created_terms[ $id ] ) || isset( $deleted_terms[ $id ] ) ) ) continue;
            if ( ( 'comment_fields' === $c['type'] || ( 'meta' === $c['type'] && 'comment' === $c['meta_type'] ) ) && isset( $created_comments[ $id ] ) ) continue;
            if ( 'post_deleted' === $c['type'] && isset( $created_posts[ $id ] ) ) continue;
            if ( 'post_created' === $c['type'] && isset( $deleted_posts[ $id ] ) ) continue;
            $c = $this->with_after( $c );
            if ( null === $c ) continue; // Nothing actually changed.
            $out[] = $c;
        }
        return $out;
    }

    /** Called from tool code that writes plugin tables directly: snapshot a row (or its absence) before the write. */
    public static function row_before( $table_suffix, array $where ) {
        if ( ! self::$active || ! in_array( $table_suffix, self::ROW_TABLES, true ) ) return;
        $key = 'row:' . $table_suffix . ':' . wp_json_encode( $where );
        if ( isset( self::$active->changes[ $key ] ) ) return;
        self::$active->changes[ $key ] = [ 'type' => 'db_row', 'table' => $table_suffix, 'where' => $where, 'before' => self::read_row( $table_suffix, $where ) ];
    }

    /** Called from tool code after inserting a row whose id is only known afterwards. */
    public static function row_created( $table_suffix, array $where ) {
        if ( ! self::$active || ! in_array( $table_suffix, self::ROW_TABLES, true ) ) return;
        $key = 'row:' . $table_suffix . ':' . wp_json_encode( $where );
        self::$active->changes[ $key ] = [ 'type' => 'db_row', 'table' => $table_suffix, 'where' => $where, 'before' => null ];
    }

    private function add( $key, array $change ) {
        if ( ! isset( $this->changes[ $key ] ) ) { $this->changes[ $key ] = $change; }
    }

    // Posts.
    public function on_pre_post_update( $post_id ) {
        $post = get_post( $post_id );
        if ( ! $post || 'revision' === $post->post_type ) return;
        $this->add( 'post:' . $post_id, [ 'type' => 'post_fields', 'id' => (int) $post_id, 'post_type' => $post->post_type, 'before' => Undo_Store::post_fields( $post ) ] );
    }
    public function on_insert_post( $post_id, $post, $update ) {
        if ( $update || ! $post || in_array( $post->post_type, [ 'revision', 'customize_changeset', 'oembed_cache' ], true ) || 'auto-draft' === $post->post_status ) return;
        $this->add( 'post_created:' . $post_id, [ 'type' => 'post_created', 'id' => (int) $post_id, 'post_type' => $post->post_type, 'parent' => (int) $post->post_parent ] );
    }
    public function on_before_delete_post( $post_id ) {
        global $wpdb;
        $row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE ID = %d', $wpdb->posts, $post_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        if ( ! $row || 'revision' === $row['post_type'] ) return;
        $meta = $wpdb->get_results( $wpdb->prepare( 'SELECT meta_key, meta_value FROM %i WHERE post_id = %d ORDER BY meta_id', $wpdb->postmeta, $post_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $rels = $wpdb->get_col( $wpdb->prepare( 'SELECT term_taxonomy_id FROM %i WHERE object_id = %d', $wpdb->term_relationships, $post_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $this->add( 'post_deleted:' . $post_id, [ 'type' => 'post_deleted', 'id' => (int) $post_id, 'post_type' => $row['post_type'], 'blob' => self::pack( [ 'post' => $row, 'meta' => $meta, 'rels' => $rels ] ) ] );
    }
    /** Fires just before a term relationship row is added or removed, so the first touch sees the original assignment. */
    public function on_term_relationship( $object_id, $tt_ids, $taxonomy ) {
        if ( isset( $this->changes[ 'terms:' . $object_id . ':' . $taxonomy ] ) ) return;
        $this->add( 'terms:' . $object_id . ':' . $taxonomy, [ 'type' => 'object_terms', 'id' => (int) $object_id, 'taxonomy' => $taxonomy, 'before' => self::object_term_ids( (int) $object_id, $taxonomy ) ] );
    }

    // Terms.
    public function on_edit_terms( $term_id, $taxonomy ) {
        $this->add( 'term:' . $term_id, [ 'type' => 'term_fields', 'id' => (int) $term_id, 'taxonomy' => $taxonomy, 'before' => self::term_fields( $term_id, $taxonomy ) ] );
    }
    public function on_created_term( $term_id, $tt_id, $taxonomy ) {
        $this->add( 'term_created:' . $term_id, [ 'type' => 'term_created', 'id' => (int) $term_id, 'taxonomy' => $taxonomy ] );
    }
    public function on_pre_delete_term( $term_id, $taxonomy ) {
        global $wpdb;
        // phpcs:disable WordPress.DB.DirectDatabaseQuery
        $term = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE term_id = %d', $wpdb->terms, $term_id ), ARRAY_A );
        $tt   = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE term_id = %d AND taxonomy = %s', $wpdb->term_taxonomy, $term_id, $taxonomy ), ARRAY_A );
        if ( ! $term || ! $tt ) return;
        $meta = $wpdb->get_results( $wpdb->prepare( 'SELECT meta_key, meta_value FROM %i WHERE term_id = %d ORDER BY meta_id', $wpdb->termmeta, $term_id ), ARRAY_A );
        $rels = $wpdb->get_results( $wpdb->prepare( 'SELECT object_id, term_order FROM %i WHERE term_taxonomy_id = %d', $wpdb->term_relationships, $tt['term_taxonomy_id'] ), ARRAY_A );
        // phpcs:enable WordPress.DB.DirectDatabaseQuery
        $this->add( 'term_deleted:' . $term_id, [ 'type' => 'term_deleted', 'id' => (int) $term_id, 'taxonomy' => $taxonomy, 'blob' => self::pack( [ 'term' => $term, 'tt' => $tt, 'meta' => $meta, 'rels' => $rels ] ) ] );
    }

    // Comments.
    public function on_insert_comment( $comment_id ) {
        $comment = get_comment( $comment_id );
        $this->add( 'comment_created:' . $comment_id, [ 'type' => 'comment_created', 'id' => (int) $comment_id, 'comment_type' => $comment ? $comment->comment_type : '' ] );
    }
    public function on_update_comment_data( $data, $comment ) {
        if ( is_array( $comment ) && ! empty( $comment['comment_ID'] ) ) {
            $this->add( 'comment:' . $comment['comment_ID'], [ 'type' => 'comment_fields', 'id' => (int) $comment['comment_ID'], 'before' => self::comment_fields( $comment['comment_ID'] ) ] );
        }
        return $data;
    }
    public function on_comment_status( $new_status, $old_status, $comment ) {
        if ( ! $comment || isset( $this->changes[ 'comment_created:' . $comment->comment_ID ] ) ) return;
        $map    = [ 'approved' => '1', 'unapproved' => '0', 'spam' => 'spam', 'trash' => 'trash' ];
        $before = self::comment_fields( $comment->comment_ID );
        if ( $before && isset( $map[ $old_status ] ) ) { $before['comment_approved'] = $map[ $old_status ]; }
        $this->add( 'comment:' . $comment->comment_ID, [ 'type' => 'comment_fields', 'id' => (int) $comment->comment_ID, 'before' => $before ] );
    }

    // Users.
    public function on_pre_insert_user_data( $data, $update, $user_id ) {
        if ( $update && $user_id ) {
            $this->add( 'user:' . $user_id, [ 'type' => 'user_fields', 'id' => (int) $user_id, 'before' => self::user_fields( $user_id ) ] );
        }
        return $data;
    }

    // Meta (post, term, user, comment).
    public function __call( $name, $args ) {
        if ( preg_match( '/^on_(add|update|delete)_meta_(post|term|user|comment)$/', $name, $m ) ) {
            $type = $m[2];
            if ( 'add' === $m[1] )        { list( $object_id, $key ) = $args; }
            elseif ( 'update' === $m[1] ) { list( , $object_id, $key ) = $args; }
            else                          { list( , $object_id, $key ) = $args; }
            $this->record_meta( $type, (int) $object_id, (string) $key );
        }
    }
    private function record_meta( $type, $object_id, $key ) {
        if ( ! $object_id || '' === $key || in_array( $key, self::SKIP_META, true ) ) return;
        $this->add( "meta:{$type}:{$object_id}:{$key}", [ 'type' => 'meta', 'meta_type' => $type, 'id' => $object_id, 'key' => $key, 'before' => self::meta_rows( $type, $object_id, $key ) ] );
    }

    // Options (allow-listed per tool).
    private function option_allowed( $option ) {
        foreach ( $this->option_patterns as $pattern ) {
            if ( fnmatch( $pattern, $option ) ) return true;
        }
        return false;
    }
    public function on_add_option( $option ) {
        if ( $this->option_allowed( $option ) ) $this->add( 'option:' . $option, [ 'type' => 'option', 'name' => $option, 'before' => null ] );
    }
    public function on_update_option( $option, $old_value ) {
        if ( $this->option_allowed( $option ) ) $this->add( 'option:' . $option, [ 'type' => 'option', 'name' => $option, 'before' => base64_encode( maybe_serialize( $old_value ) ) ] );
    }
    public function on_delete_option( $option ) {
        if ( $this->option_allowed( $option ) ) $this->add( 'option:' . $option, [ 'type' => 'option', 'name' => $option, 'before' => self::option_raw( $option ) ] );
    }

    // Plugins, WooCommerce, Gravity Forms, BuddyPress, AffiliateWP.
    public function on_plugin_activated( $plugin )   { $this->add( 'plugin:' . $plugin, [ 'type' => 'plugin', 'plugin' => $plugin, 'activated' => true ] ); }
    public function on_plugin_deactivated( $plugin ) { $this->add( 'plugin:' . $plugin, [ 'type' => 'plugin', 'plugin' => $plugin, 'activated' => false ] ); }
    public function on_order_status( $order_id, $from, $to ) {
        $this->add( 'order:' . $order_id, [ 'type' => 'order_status', 'id' => (int) $order_id, 'from' => (string) $from, 'to' => (string) $to ] );
        if ( isset( $this->changes[ 'order:' . $order_id ] ) ) { $this->changes[ 'order:' . $order_id ]['to'] = (string) $to; }
    }
    public function on_wc_attribute_added( $attribute_id ) { $this->add( 'wc_attr_created:' . $attribute_id, [ 'type' => 'wc_attribute_created', 'id' => (int) $attribute_id ] ); }
    public function on_wc_attribute_delete( $attribute_id ) { self::row_before( 'woocommerce_attribute_taxonomies', [ 'attribute_id' => (int) $attribute_id ] ); }
    public function on_gf_entry_added( $entry ) {
        if ( ! empty( $entry['id'] ) ) $this->add( 'gf_created:' . $entry['id'], [ 'type' => 'gf_entry_created', 'id' => (int) $entry['id'] ] );
    }
    public function on_gf_entry_updated( $entry, $original ) {
        if ( ! empty( $entry['id'] ) && is_array( $original ) ) $this->add( 'gf:' . $entry['id'], [ 'type' => 'gf_entry_updated', 'id' => (int) $entry['id'], 'before' => self::pack( $original ) ] );
    }
    public function on_bp_group_created( $group_id ) { $this->add( 'bp_group:' . $group_id, [ 'type' => 'bp_group_created', 'id' => (int) $group_id ] ); }
    public function on_bp_activity_added( $r, $activity_id ) { if ( $activity_id ) $this->add( 'bp_activity:' . $activity_id, [ 'type' => 'bp_activity_created', 'id' => (int) $activity_id ] ); }
    public function on_affwp_status( $affiliate_id, $status, $old_status ) {
        $this->add( 'affwp:' . $affiliate_id, [ 'type' => 'affwp_status', 'id' => (int) $affiliate_id, 'from' => (string) $old_status, 'to' => (string) $status ] );
    }

    // Cron.
    private static function cron_events() {
        $events = [];
        foreach ( (array) _get_cron_array() as $ts => $hooks ) {
            foreach ( (array) $hooks as $hook => $instances ) {
                foreach ( (array) $instances as $sig => $event ) {
                    $events[ $ts . '|' . $hook . '|' . $sig ] = [ 'timestamp' => (int) $ts, 'hook' => $hook, 'args' => $event['args'] ?? [], 'schedule' => $event['schedule'] ?? false, 'interval' => $event['interval'] ?? null ];
                }
            }
        }
        return $events;
    }
    private function diff_cron() {
        $after = self::cron_events();
        foreach ( array_diff_key( $after, $this->cron_before ) as $k => $e ) { $this->changes[ 'cron+' . $k ] = [ 'type' => 'cron_added', 'event' => $e ]; }
        foreach ( array_diff_key( $this->cron_before, $after ) as $k => $e ) { $this->changes[ 'cron-' . $k ] = [ 'type' => 'cron_removed', 'event' => $e ]; }
    }

    /* ── After-state ───────────────────────────────────────────────────── */

    /** Adds the after-state; returns null when the change turned out to be a no-op. */
    private function with_after( array $c ) {
        switch ( $c['type'] ) {
            case 'post_fields':
                $post = get_post( $c['id'] );
                if ( ! $post ) return null;
                $c['after_hash'] = Undo_Store::post_fingerprint( $post );
                return hash( 'sha256', wp_json_encode( $c['before'] ) ) === hash( 'sha256', wp_json_encode( Undo_Store::post_fields( $post ) ) ) ? null : $c;
            case 'meta':
                $c['after'] = self::meta_rows( $c['meta_type'], $c['id'], $c['key'] );
                return $c['after'] === $c['before'] ? null : $c;
            case 'object_terms':
                $c['after'] = self::object_term_ids( $c['id'], $c['taxonomy'] );
                return self::same_set( $c['after'], $c['before'] ) ? null : $c;
            case 'term_fields':
                $c['after'] = self::term_fields( $c['id'], $c['taxonomy'] );
                return $c['after'] === $c['before'] ? null : $c;
            case 'comment_fields':
                $c['after'] = self::comment_fields( $c['id'] );
                return $c['after'] === $c['before'] ? null : $c;
            case 'user_fields':
                $c['after'] = self::user_fields( $c['id'] );
                return $c['after'] === $c['before'] ? null : $c;
            case 'option':
                $c['after'] = self::option_raw( $c['name'] );
                return $c['after'] === $c['before'] ? null : $c;
            case 'db_row':
                $c['after'] = self::read_row( $c['table'], $c['where'] );
                return $c['after'] === $c['before'] ? null : $c;
            case 'gf_entry_updated':
                $c['after_hash'] = self::gf_hash( $c['id'] );
                return $c;
            case 'order_status':
                return $c['from'] === $c['to'] ? null : $c;
            default:
                return $c;
        }
    }

    /* ── Undo ──────────────────────────────────────────────────────────── */

    /** Throws if any change can no longer be reverted safely, or the current user lacks permission. */
    public static function validate( array $changes ) {
        foreach ( $changes as $c ) {
            $why = self::check( $c );
            if ( true !== $why ) {
                throw new \Exception( esc_html( $why . ' Nothing was restored.' ) );
            }
        }
    }

    /** Reverts all changes in reverse order. Returns [ restored => [], failed => [] ]. */
    public static function revert( array $changes ) {
        $restored = [];
        $failed   = [];
        $touched_products = [];
        foreach ( array_reverse( $changes ) as $c ) {
            try {
                $ok = self::revert_one( $c );
            } catch ( \Throwable $e ) {
                $ok = false;
            }
            $label = [ 'kind' => $c['type'], 'id' => $c['id'] ?? ( $c['name'] ?? ( $c['plugin'] ?? ( $c['event']['hook'] ?? '' ) ) ) ];
            if ( $ok ) { $restored[] = $label; } else { $failed[] = $label; }
            $is_post_change = in_array( $c['type'], [ 'post_fields', 'post_created', 'post_deleted', 'object_terms' ], true ) || ( 'meta' === $c['type'] && 'post' === $c['meta_type'] );
            if ( $is_post_change && in_array( $c['post_type'] ?? get_post_type( (int) $c['id'] ), [ 'product', 'product_variation' ], true ) ) {
                $touched_products[ (int) $c['id'] ] = true;
            }
        }
        // Keep WooCommerce lookup tables and caches in sync with restored product data.
        if ( $touched_products && function_exists( 'wc_get_product' ) ) {
            foreach ( array_keys( $touched_products ) as $pid ) {
                $product = wc_get_product( $pid );
                if ( $product ) {
                    if ( $product->get_parent_id() && class_exists( '\WC_Product_Variable' ) ) { \WC_Product_Variable::sync( $product->get_parent_id() ); }
                    $product->save();
                }
                if ( function_exists( 'wc_delete_product_transients' ) ) { wc_delete_product_transients( $pid ); }
            }
        }
        if ( array_filter( $changes, fn( $c ) => 'option' === $c['type'] && 0 === strpos( $c['name'], 'cptui_' ) ) ) {
            flush_rewrite_rules( false );
        }
        return [ 'restored' => $restored, 'failed' => $failed ];
    }

    /** Short human summary for the undo preview / activity log. */
    public static function summary( array $changes ) {
        $counts = [];
        foreach ( $changes as $c ) { $counts[ $c['type'] ] = ( $counts[ $c['type'] ] ?? 0 ) + 1; }
        return $counts;
    }

    private static function check( array $c ) {
        $changed = 'Something changed after this AI action, so undoing it now could overwrite newer work.';
        switch ( $c['type'] ) {
            case 'post_fields':
                $post = get_post( $c['id'] );
                if ( ! $post || ! hash_equals( (string) $c['after_hash'], Undo_Store::post_fingerprint( $post ) ) ) return $changed;
                return self::can_edit_post( $post ) ? true : 'Permission to edit this content was lost.';
            case 'post_created':
                $post = get_post( $c['id'] );
                if ( ! $post ) return true; // Already gone; nothing to remove.
                return self::can_delete_post( $post ) ? true : 'Permission to remove this content was lost.';
            case 'post_deleted':
                if ( get_post( $c['id'] ) ) return 'The deleted item\'s ID is already in use again.';
                $type = get_post_type_object( $c['post_type'] );
                $ok   = 'nav_menu_item' === $c['post_type'] ? current_user_can( 'edit_theme_options' ) : ( $type ? current_user_can( $type->cap->edit_others_posts ) : current_user_can( 'manage_options' ) );
                return $ok ? true : 'Permission to restore this content is missing.';
            case 'meta':
                if ( self::meta_rows( $c['meta_type'], $c['id'], $c['key'] ) !== $c['after'] ) return $changed;
                return self::can_edit_object( $c['meta_type'], $c['id'], $c['key'] ) ? true : 'Permission to edit this item was lost.';
            case 'object_terms':
                if ( ! self::same_set( self::object_term_ids( $c['id'], $c['taxonomy'] ), $c['after'] ) ) return $changed;
                $post = get_post( $c['id'] );
                return ( $post && self::can_edit_post( $post ) ) ? true : 'Permission to edit this content was lost.';
            case 'term_fields':
                if ( self::term_fields( $c['id'], $c['taxonomy'] ) !== $c['after'] ) return $changed;
                return current_user_can( 'edit_term', $c['id'] ) ? true : 'Permission to edit this term was lost.';
            case 'term_created':
                if ( ! term_exists( (int) $c['id'], $c['taxonomy'] ) ) return true;
                return current_user_can( 'delete_term', $c['id'] ) || ( 'nav_menu' === $c['taxonomy'] && current_user_can( 'edit_theme_options' ) ) ? true : 'Permission to remove this term was lost.';
            case 'term_deleted':
                if ( get_term( $c['id'] ) ) return 'The deleted term\'s ID is already in use again.';
                $tax = get_taxonomy( $c['taxonomy'] );
                return ( $tax ? current_user_can( $tax->cap->manage_terms ) : current_user_can( 'manage_options' ) ) ? true : 'Permission to restore this term is missing.';
            case 'comment_fields':
                if ( self::comment_fields( $c['id'] ) !== $c['after'] ) return $changed;
                return current_user_can( 'edit_comment', $c['id'] ) ? true : 'Permission to edit this comment was lost.';
            case 'comment_created':
                if ( ! get_comment( $c['id'] ) ) return true;
                return current_user_can( 'edit_comment', $c['id'] ) || current_user_can( 'edit_shop_orders' ) ? true : 'Permission to remove this comment was lost.';
            case 'user_fields':
                if ( self::user_fields( $c['id'] ) !== $c['after'] ) return $changed;
                return current_user_can( 'edit_user', $c['id'] ) ? true : 'Permission to edit this user was lost.';
            case 'option':
                if ( self::option_raw( $c['name'] ) !== $c['after'] ) return $changed;
                $theme = 0 === strpos( $c['name'], 'theme_mods_' ) || 0 === strpos( $c['name'], 'widget_' ) || 'sidebars_widgets' === $c['name'];
                return current_user_can( $theme ? 'edit_theme_options' : 'manage_options' ) ? true : 'Permission to change site settings is missing.';
            case 'db_row':
                if ( ! in_array( $c['table'], self::ROW_TABLES, true ) ) return 'Undo record is invalid.';
                if ( self::read_row( $c['table'], $c['where'] ) !== $c['after'] ) return $changed;
                return current_user_can( 'manage_options' ) || ( 'woocommerce_attribute_taxonomies' === $c['table'] && current_user_can( 'manage_woocommerce' ) ) ? true : 'Permission to change this setting is missing.';
            case 'cron_added':
            case 'cron_removed':
                return current_user_can( 'manage_options' ) ? true : 'Permission to manage scheduled events is missing.';
            case 'plugin':
                if ( ! function_exists( 'is_plugin_active' ) ) require_once ABSPATH . 'wp-admin/includes/plugin.php';
                if ( is_plugin_active( $c['plugin'] ) !== (bool) $c['activated'] ) return $changed;
                return current_user_can( $c['activated'] ? 'deactivate_plugins' : 'activate_plugins' ) ? true : 'Permission to manage plugins is missing.';
            case 'order_status':
                $order = function_exists( 'wc_get_order' ) ? wc_get_order( $c['id'] ) : null;
                if ( ! $order || $order->get_status() !== $c['to'] ) return $changed;
                return current_user_can( 'edit_shop_orders' ) ? true : 'Permission to edit orders is missing.';
            case 'wc_attribute_created':
                return current_user_can( 'manage_woocommerce' ) ? true : 'Permission to manage product attributes is missing.';
            case 'gf_entry_created':
                return ( current_user_can( 'manage_options' ) || current_user_can( 'gform_full_access' ) ) ? true : 'Permission to manage form entries is missing.';
            case 'gf_entry_updated':
                if ( self::gf_hash( $c['id'] ) !== $c['after_hash'] ) return $changed;
                return ( current_user_can( 'manage_options' ) || current_user_can( 'gform_full_access' ) ) ? true : 'Permission to manage form entries is missing.';
            case 'bp_group_created':
            case 'bp_activity_created':
                return ( current_user_can( 'bp_moderate' ) || current_user_can( 'manage_options' ) ) ? true : 'Permission to moderate community content is missing.';
            case 'affwp_status':
                $aff = function_exists( 'affwp_get_affiliate' ) ? affwp_get_affiliate( $c['id'] ) : null;
                if ( ! $aff || (string) $aff->status !== $c['to'] ) return $changed;
                return current_user_can( 'manage_options' ) ? true : 'Permission to manage affiliates is missing.';
        }
        return 'Undo record contains an unsupported change.';
    }

    private static function revert_one( array $c ) {
        global $wpdb;
        switch ( $c['type'] ) {
            case 'post_fields':
                $r = wp_update_post( wp_slash( array_merge( [ 'ID' => $c['id'] ], $c['before'] ) ), true );
                return ! is_wp_error( $r ) && $r > 0;
            case 'post_created':
                $post = get_post( $c['id'] );
                if ( ! $post ) return true;
                if ( 'attachment' === $post->post_type ) return (bool) wp_delete_attachment( $post->ID, true );
                if ( in_array( $post->post_type, [ 'nav_menu_item', 'product_variation', 'acf-field' ], true ) || 'trash' === $post->post_status ) return (bool) wp_delete_post( $post->ID, true );
                return (bool) wp_trash_post( $post->ID );
            case 'post_deleted':
                $data = self::unpack( $c['blob'] );
                if ( empty( $data['post'] ) ) return false;
                // phpcs:disable WordPress.DB.DirectDatabaseQuery
                if ( false === $wpdb->insert( $wpdb->posts, $data['post'] ) ) return false;
                foreach ( (array) $data['meta'] as $m ) { $wpdb->insert( $wpdb->postmeta, [ 'post_id' => $c['id'], 'meta_key' => $m['meta_key'], 'meta_value' => $m['meta_value'] ] ); } // phpcs:ignore WordPress.DB.SlowDBQuery -- restoring rows, not querying by meta.
                foreach ( (array) $data['rels'] as $tt ) { $wpdb->insert( $wpdb->term_relationships, [ 'object_id' => $c['id'], 'term_taxonomy_id' => (int) $tt ] ); }
                // phpcs:enable WordPress.DB.DirectDatabaseQuery
                // Recount every restored term relationship in its own taxonomy.
                $by_tax = [];
                foreach ( (array) $data['rels'] as $tt ) {
                    $term = get_term_by( 'term_taxonomy_id', (int) $tt );
                    if ( $term && ! is_wp_error( $term ) ) { $by_tax[ $term->taxonomy ][] = (int) $tt; }
                }
                foreach ( $by_tax as $tax => $tts ) { wp_update_term_count_now( $tts, $tax ); }
                clean_post_cache( $c['id'] );
                return true;
            case 'meta':
                self::write_meta_rows( $c['meta_type'], $c['id'], $c['key'], $c['before'] );
                return true;
            case 'object_terms':
                $r = wp_set_object_terms( $c['id'], array_map( 'intval', (array) $c['before'] ), $c['taxonomy'], false );
                return ! is_wp_error( $r );
            case 'term_fields':
                if ( ! $c['before'] ) return false;
                $r = wp_update_term( $c['id'], $c['taxonomy'], [ 'name' => $c['before']['name'], 'slug' => $c['before']['slug'], 'description' => $c['before']['description'], 'parent' => (int) $c['before']['parent'] ] );
                return ! is_wp_error( $r );
            case 'term_created':
                if ( ! term_exists( (int) $c['id'], $c['taxonomy'] ) ) return true;
                if ( 'nav_menu' === $c['taxonomy'] ) { $r = wp_delete_nav_menu( (int) $c['id'] ); return ! is_wp_error( $r ) && $r; }
                $r = wp_delete_term( (int) $c['id'], $c['taxonomy'] );
                return ! is_wp_error( $r ) && $r;
            case 'term_deleted':
                $data = self::unpack( $c['blob'] );
                if ( empty( $data['term'] ) || empty( $data['tt'] ) ) return false;
                // phpcs:disable WordPress.DB.DirectDatabaseQuery
                if ( false === $wpdb->insert( $wpdb->terms, $data['term'] ) ) return false;
                $wpdb->insert( $wpdb->term_taxonomy, $data['tt'] );
                foreach ( (array) $data['meta'] as $m ) { $wpdb->insert( $wpdb->termmeta, [ 'term_id' => $c['id'], 'meta_key' => $m['meta_key'], 'meta_value' => $m['meta_value'] ] ); } // phpcs:ignore WordPress.DB.SlowDBQuery -- restoring rows, not querying by meta.
                foreach ( (array) $data['rels'] as $rel ) { $wpdb->insert( $wpdb->term_relationships, [ 'object_id' => (int) $rel['object_id'], 'term_taxonomy_id' => (int) $data['tt']['term_taxonomy_id'], 'term_order' => (int) $rel['term_order'] ] ); }
                // phpcs:enable WordPress.DB.DirectDatabaseQuery
                clean_term_cache( (int) $c['id'], $c['taxonomy'] );
                wp_update_term_count_now( [ (int) $data['tt']['term_taxonomy_id'] ], $c['taxonomy'] );
                return true;
            case 'comment_fields':
                if ( ! $c['before'] ) return false;
                $approved = $c['before']['comment_approved'];
                $fields   = $c['before'];
                unset( $fields['comment_approved'] );
                $r = wp_update_comment( wp_slash( array_merge( [ 'comment_ID' => $c['id'] ], $fields ) ), true );
                if ( is_wp_error( $r ) ) return false;
                $map = [ '1' => 'approve', '0' => 'hold', 'spam' => 'spam', 'trash' => 'trash' ];
                $current = get_comment( $c['id'] );
                if ( $current && (string) $current->comment_approved !== (string) $approved && isset( $map[ (string) $approved ] ) ) {
                    wp_set_comment_status( $c['id'], $map[ (string) $approved ] );
                }
                return true;
            case 'comment_created':
                $comment = get_comment( $c['id'] );
                if ( ! $comment ) return true;
                return 'order_note' === $comment->comment_type ? (bool) wp_delete_comment( $comment->comment_ID, true ) : (bool) wp_trash_comment( $comment->comment_ID );
            case 'user_fields':
                if ( ! $c['before'] ) return false;
                $wpdb->update( $wpdb->users, $c['before'], [ 'ID' => $c['id'] ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                clean_user_cache( $c['id'] );
                return true;
            case 'option':
                if ( null === $c['before'] ) { delete_option( $c['name'] ); return true; }
                update_option( $c['name'], maybe_unserialize( base64_decode( $c['before'] ) ) );
                return true;
            case 'db_row':
                $table = $wpdb->prefix . $c['table'];
                if ( null === $c['before'] ) { return false !== $wpdb->delete( $table, $c['where'] ); } // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                $row = self::unpack( $c['before'] );
                $ok  = false !== $wpdb->replace( $table, $row ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                if ( 'woocommerce_attribute_taxonomies' === $c['table'] ) { delete_transient( 'wc_attribute_taxonomies' ); if ( class_exists( '\WC_Cache_Helper' ) ) { \WC_Cache_Helper::invalidate_cache_group( 'woocommerce-attributes' ); } }
                return $ok;
            case 'cron_added':
                $e = $c['event'];
                wp_unschedule_event( $e['timestamp'], $e['hook'], (array) $e['args'] );
                return true;
            case 'cron_removed':
                $e = $c['event'];
                if ( wp_next_scheduled( $e['hook'], (array) $e['args'] ) ) return true;
                $ts = max( time() + 60, (int) $e['timestamp'] );
                $r  = $e['schedule'] ? wp_schedule_event( $ts, $e['schedule'], $e['hook'], (array) $e['args'] ) : wp_schedule_single_event( $ts, $e['hook'], (array) $e['args'] );
                return false !== $r && ! is_wp_error( $r );
            case 'plugin':
                if ( ! function_exists( 'activate_plugin' ) ) require_once ABSPATH . 'wp-admin/includes/plugin.php';
                if ( $c['activated'] ) { deactivate_plugins( $c['plugin'] ); return ! is_plugin_active( $c['plugin'] ); }
                $r = activate_plugin( $c['plugin'] );
                return ! is_wp_error( $r );
            case 'order_status':
                $order = wc_get_order( $c['id'] );
                if ( ! $order ) return false;
                $order->update_status( $c['from'], __( 'Status restored by undo.', 'bcs-mcp-manager' ) );
                return true;
            case 'wc_attribute_created':
                return function_exists( 'wc_delete_attribute' ) && ( ! wc_get_attribute( $c['id'] ) || wc_delete_attribute( $c['id'] ) );
            case 'gf_entry_created':
                if ( ! class_exists( '\GFAPI' ) ) return false;
                $r = \GFAPI::delete_entry( $c['id'] );
                return ! is_wp_error( $r );
            case 'gf_entry_updated':
                if ( ! class_exists( '\GFAPI' ) ) return false;
                $r = \GFAPI::update_entry( self::unpack( $c['before'] ) );
                return ! is_wp_error( $r );
            case 'bp_group_created':
                return function_exists( 'groups_delete_group' ) && groups_delete_group( $c['id'] );
            case 'bp_activity_created':
                return function_exists( 'bp_activity_delete' ) && bp_activity_delete( [ 'id' => $c['id'] ] );
            case 'affwp_status':
                return function_exists( 'affwp_set_affiliate_status' ) && affwp_set_affiliate_status( $c['id'], $c['from'] );
        }
        return false;
    }

    /* ── Helpers ───────────────────────────────────────────────────────── */

    private static function pack( $value ) { return base64_encode( serialize( $value ) ); } // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
    private static function unpack( $blob ) {
        $value = @unserialize( base64_decode( (string) $blob ), [ 'allowed_classes' => false ] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize,WordPress.PHP.NoSilencedErrors.Discouraged
        return is_array( $value ) ? $value : [];
    }

    private static function meta_table( $type ) {
        global $wpdb;
        // [ table, object column, id column ] — usermeta's primary key is umeta_id, not meta_id.
        return [ 'post' => [ $wpdb->postmeta, 'post_id', 'meta_id' ], 'term' => [ $wpdb->termmeta, 'term_id', 'meta_id' ], 'user' => [ $wpdb->usermeta, 'user_id', 'umeta_id' ], 'comment' => [ $wpdb->commentmeta, 'comment_id', 'meta_id' ] ][ $type ];
    }
    private static function meta_rows( $type, $object_id, $key ) {
        global $wpdb;
        list( $table, $col, $id_col ) = self::meta_table( $type );
        $values = $wpdb->get_col( $wpdb->prepare( 'SELECT meta_value FROM %i WHERE %i = %d AND meta_key = %s ORDER BY %i', $table, $col, $object_id, $key, $id_col ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        return array_map( 'base64_encode', array_map( 'strval', (array) $values ) );
    }
    private static function write_meta_rows( $type, $object_id, $key, array $rows ) {
        global $wpdb;
        list( $table, $col ) = self::meta_table( $type );
        // phpcs:disable WordPress.DB.DirectDatabaseQuery
        $wpdb->delete( $table, [ $col => $object_id, 'meta_key' => $key ] ); // phpcs:ignore WordPress.DB.SlowDBQuery -- keyed by object id.
        foreach ( $rows as $raw ) { $wpdb->insert( $table, [ $col => $object_id, 'meta_key' => $key, 'meta_value' => base64_decode( $raw ) ] ); } // phpcs:ignore WordPress.DB.SlowDBQuery -- restoring rows, not querying by meta.
        // phpcs:enable WordPress.DB.DirectDatabaseQuery
        wp_cache_delete( $object_id, $type . '_meta' );
        if ( 'post' === $type ) clean_post_cache( $object_id );
        if ( 'user' === $type ) clean_user_cache( $object_id );
        if ( 'term' === $type ) clean_term_cache( $object_id );
    }
    private static function can_edit_object( $type, $id, $key ) {
        global $wpdb;
        switch ( $type ) {
            case 'post':
                $post = get_post( $id );
                return $post && self::can_edit_post( $post );
            case 'term':
                return current_user_can( 'edit_term', $id );
            case 'comment':
                return current_user_can( 'edit_comment', $id );
            case 'user':
                $role_keys = [ $wpdb->get_blog_prefix() . 'capabilities', $wpdb->get_blog_prefix() . 'user_level' ];
                return current_user_can( 'edit_user', $id ) && ( ! in_array( $key, $role_keys, true ) || current_user_can( 'promote_users' ) );
        }
        return false;
    }
    private static function can_edit_post( $post ) {
        return 'nav_menu_item' === $post->post_type ? current_user_can( 'edit_theme_options' ) : current_user_can( 'edit_post', $post->ID );
    }
    private static function can_delete_post( $post ) {
        return 'nav_menu_item' === $post->post_type ? current_user_can( 'edit_theme_options' ) : current_user_can( 'delete_post', $post->ID );
    }
    /** Current term ids for an object, read from the database (not the object cache). */
    private static function object_term_ids( $object_id, $taxonomy ) {
        global $wpdb;
        $ids = $wpdb->get_col( $wpdb->prepare( 'SELECT tt.term_id FROM %i tr INNER JOIN %i tt ON tt.term_taxonomy_id = tr.term_taxonomy_id WHERE tr.object_id = %d AND tt.taxonomy = %s', $wpdb->term_relationships, $wpdb->term_taxonomy, $object_id, $taxonomy ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        return array_map( 'intval', (array) $ids );
    }
    private static function same_set( $a, $b ) {
        $a = array_map( 'intval', (array) $a ); $b = array_map( 'intval', (array) $b );
        sort( $a ); sort( $b );
        return $a === $b;
    }
    private static function term_fields( $term_id, $taxonomy ) {
        $t = get_term( (int) $term_id, $taxonomy );
        if ( ! $t || is_wp_error( $t ) ) return null;
        return [ 'name' => $t->name, 'slug' => $t->slug, 'description' => $t->description, 'parent' => (int) $t->parent ];
    }
    private static function comment_fields( $comment_id ) {
        $c = get_comment( (int) $comment_id );
        if ( ! $c ) return null;
        return [ 'comment_content' => $c->comment_content, 'comment_author' => $c->comment_author, 'comment_author_email' => $c->comment_author_email, 'comment_author_url' => $c->comment_author_url, 'comment_approved' => (string) $c->comment_approved ];
    }
    private static function user_fields( $user_id ) {
        $u = get_userdata( (int) $user_id );
        if ( ! $u ) return null;
        return [ 'user_email' => $u->user_email, 'display_name' => $u->display_name, 'user_url' => $u->user_url, 'user_nicename' => $u->user_nicename ];
    }
    private static function option_raw( $name ) {
        global $wpdb;
        $raw = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        return null === $raw ? null : base64_encode( $raw );
    }
    private static function read_row( $table_suffix, array $where ) {
        global $wpdb;
        $table = $wpdb->prefix . $table_suffix;
        $conds = []; $vals = [ $table ];
        foreach ( $where as $col => $val ) { $conds[] = '%i = %s'; $vals[] = $col; $vals[] = (string) $val; }
        // $conds only ever contains the literal placeholder '%i = %s'; every column name and value is passed to prepare().
        $row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE ' . implode( ' AND ', $conds ) . ' LIMIT 1', $vals ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter
        return $row ? self::pack( $row ) : null;
    }
    private static function gf_hash( $entry_id ) {
        if ( ! class_exists( '\GFAPI' ) ) return '';
        $entry = \GFAPI::get_entry( $entry_id );
        if ( is_wp_error( $entry ) ) return '';
        unset( $entry['date_updated'] );
        ksort( $entry );
        return hash( 'sha256', wp_json_encode( $entry ) );
    }
}
