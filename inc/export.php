<?php
/**
 * Export
 *
 * @copyright Copyright (c) 2026, Ashley Gibson
 * @license   MIT
 */

// Exit if accessed directly
if (! defined('ABSPATH')) {
    exit;
}

/**
 * Add "Export" link to post row actions.
 *
 * @param  array|mixed  $actions  Row actions.
 * @param  WP_Post|mixed  $post  Post object.
 *
 * @return array|mixed Modified row actions.
 */
function esp_add_export_row_action($actions, $post)
{
    if (! current_user_can('manage_options')) {
        return $actions;
    }

    $export_url = add_query_arg(
        [
            'action'   => 'export_single_post',
            'post_id'  => urlencode($post->ID),
            '_wpnonce' => wp_create_nonce('export_single_post_'.$post->ID),
        ],
        admin_url('admin.php')
    );

    $actions['export'] = sprintf(
        '<a href="%s">%s</a>',
        esc_url($export_url),
        esc_html__('Export', 'export-single-post')
    );

    return $actions;
}

add_filter('post_row_actions', 'esp_add_export_row_action', 10, 2);
add_filter('page_row_actions', 'esp_add_export_row_action', 10, 2);

/**
 * Handle export request.
 */
function esp_handle_export_request(): void
{
    // Verify capability
    if (! current_user_can('manage_options')) {
        wp_die(esc_html__('You do not have permission to export posts.', 'export-single-post'));
    }

    // Get and validate post ID
    $post_id = isset($_GET['post_id']) ? absint($_GET['post_id']) : 0;
    if (! $post_id) {
        wp_die(esc_html__('Invalid post ID.', 'export-single-post'));
    }

    // Verify nonce
    if (
        ! isset($_GET['_wpnonce']) ||
        ! wp_verify_nonce(sanitize_text_field(wp_unslash($_GET['_wpnonce'])), 'export_single_post_'.$post_id)
    ) {
        wp_die(esc_html__('Security check failed.', 'export-single-post'));
    }

    // Get post
    $post = get_post($post_id);
    if (! $post) {
        wp_die(esc_html__('Post not found.', 'export-single-post'));
    }

    // Collect export data
    $export_data = esp_collect_post_data($post);

    // Generate filename
    $filename = sprintf(
        'post-%d-%s-%s.json',
        $post->ID,
        sanitize_title($post->post_title),
        gmdate('Y-m-d')
    );

    // Output JSON file
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="'.$filename.'"');
    header('Cache-Control: no-cache, no-store, must-revalidate');
    header('Pragma: no-cache');
    header('Expires: 0');

    echo wp_json_encode($export_data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

add_action('admin_action_export_single_post', 'esp_handle_export_request');

/**
 * Collect all post data for export.
 *
 * @param  WP_Post  $post  Post object.
 *
 * @return array Export data.
 */
function esp_collect_post_data(WP_Post $post): array
{
    return [
        'export_version' => '1.0.0',
        'exported_at'    => gmdate('c'),
        'site_url'       => home_url(),
        'post'           => $post->to_array(),
        'postmeta'       => esp_get_post_meta_data($post->ID),
        'taxonomies'     => esp_get_taxonomy_data($post->ID),
    ];
}

/**
 * Get all post meta with unserialized values where applicable.
 *
 * @param  int  $post_id  Post ID.
 *
 * @return array Post meta data.
 */
function esp_get_post_meta_data(int $post_id): array
{
    $meta_data = [];
    $all_meta  = get_post_meta($post_id);

    foreach ($all_meta as $meta_key => $meta_values) {
        foreach ($meta_values as $meta_value) {
            $meta_entry = [
                'meta_key'   => $meta_key,
                'meta_value' => $meta_value,
            ];

            // Check if value is serialized and add unserialized version
            if (is_serialized($meta_value)) {
                $meta_entry['meta_value_unserialized'] = maybe_unserialize($meta_value);
            }

            $meta_data[] = $meta_entry;
        }
    }

    return $meta_data;
}

/**
 * Get all taxonomy terms attached to the post.
 *
 * @param  int  $post_id  Post ID.
 *
 * @return array Taxonomy data keyed by taxonomy name.
 */
function esp_get_taxonomy_data(int $post_id): array
{
    $taxonomy_data = [];

    // Get all taxonomies for this post type
    $post_type  = get_post_type($post_id);
    $taxonomies = get_object_taxonomies($post_type);

    // UBB taxonomies to prioritize (will be included if registered)
    $ubb_taxonomies = [
        'book-author',
        'audiobook-narrator',
        'book-illustrator',
        'book-series',
        'book-publisher',
        'book-genre',
        'book-source',
        'book-format',
    ];

    // Combine UBB taxonomies with post type taxonomies, removing duplicates
    $all_taxonomies = array_unique(array_merge($ubb_taxonomies, $taxonomies));

    foreach ($all_taxonomies as $taxonomy) {
        // Skip if taxonomy doesn't exist
        if (! taxonomy_exists($taxonomy)) {
            continue;
        }

        $terms = wp_get_object_terms($post_id, $taxonomy);

        if (! is_wp_error($terms) && ! empty($terms)) {
            $taxonomy_data[$taxonomy] = [];

            foreach ($terms as $term) {
                $term_data = [
                    'term_id'          => $term->term_id,
                    'name'             => $term->name,
                    'slug'             => $term->slug,
                    'term_group'       => $term->term_group,
                    'term_taxonomy_id' => $term->term_taxonomy_id,
                    'taxonomy'         => $term->taxonomy,
                    'description'      => $term->description,
                    'parent'           => $term->parent,
                    'count'            => $term->count,
                ];

                // Get term meta
                $term_meta = get_term_meta($term->term_id);
                if (! empty($term_meta)) {
                    $term_data['termmeta'] = [];
                    foreach ($term_meta as $meta_key => $meta_values) {
                        foreach ($meta_values as $meta_value) {
                            $meta_entry = [
                                'meta_key'   => $meta_key,
                                'meta_value' => $meta_value,
                            ];
                            if (is_serialized($meta_value)) {
                                $meta_entry['meta_value_unserialized'] = maybe_unserialize($meta_value);
                            }
                            $term_data['termmeta'][] = $meta_entry;
                        }
                    }
                }

                $taxonomy_data[$taxonomy][] = $term_data;
            }
        }
    }

    return $taxonomy_data;
}
