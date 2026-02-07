<?php
/**
 * Import
 *
 * @copyright Copyright (c) 2026, Ashley Gibson
 * @license   MIT
 */

// Exit if accessed directly
if (! defined('ABSPATH')) {
    exit;
}

/**
 * Add import submenu page under Tools.
 */
function esp_add_import_menu_page(): void
{
    add_submenu_page(
        'tools.php',
        __('Import Single Post', 'export-single-post'),
        __('Import Single Post', 'export-single-post'),
        'manage_options',
        'import-single-post',
        'esp_render_import_page'
    );
}

add_action('admin_menu', 'esp_add_import_menu_page');

/**
 * Handle import form submission.
 */
function esp_handle_import_submission(): void
{
    if (! isset($_POST['esp_import_nonce'])) {
        return;
    }

    if (! current_user_can('manage_options')) {
        return;
    }

    if (! wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['esp_import_nonce'])), 'esp_import_post')) {
        wp_die(__('You do not have permission to perform this action.', 'export-single-post'));
    }

    // Check file upload
    if (! isset($_FILES['esp_import_file']) || $_FILES['esp_import_file']['error'] !== UPLOAD_ERR_OK) {
        wp_safe_redirect(add_query_arg('esp_error', 'upload', admin_url('tools.php?page=import-single-post')));
        exit;
    }

    $file = $_FILES['esp_import_file'];

    // Validate file type
    $file_info = wp_check_filetype($file['name']);
    if ($file_info['ext'] !== 'json') {
        wp_safe_redirect(add_query_arg('esp_error', 'filetype', admin_url('tools.php?page=import-single-post')));
        exit;
    }

    // Read and decode JSON
    $json_content = file_get_contents($file['tmp_name']); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
    if ($json_content === false) {
        wp_safe_redirect(add_query_arg('esp_error', 'read', admin_url('tools.php?page=import-single-post')));
        exit;
    }

    $data = json_decode($json_content, true);
    if (json_last_error() !== JSON_ERROR_NONE) {
        wp_safe_redirect(add_query_arg('esp_error', 'json', admin_url('tools.php?page=import-single-post')));
        exit;
    }

    // Validate JSON structure
    if (! esp_validate_import_structure($data)) {
        wp_safe_redirect(add_query_arg('esp_error', 'structure', admin_url('tools.php?page=import-single-post')));
        exit;
    }

    // Import post
    $post_id = esp_import_post($data['post']);
    if (is_wp_error($post_id)) {
        wp_safe_redirect(add_query_arg('esp_error', 'post', admin_url('tools.php?page=import-single-post')));
        exit;
    }

    // Import postmeta
    esp_import_postmeta($post_id, $data['postmeta']);

    // Import taxonomy terms
    esp_import_taxonomy_terms($post_id, $data['taxonomies']);

    wp_safe_redirect(add_query_arg(
        [
            'esp_success' => '1',
            'esp_post_id' => urlencode($post_id),
        ],
        admin_url('tools.php?page=import-single-post')
    ));
    exit;
}

add_action('admin_init', 'esp_handle_import_submission');

/**
 * Validate the import data structure.
 *
 * @param  array  $data  Decoded JSON data.
 *
 * @return bool True if valid, false otherwise.
 */
function esp_validate_import_structure(array $data): bool
{
    $required_keys = ['export_version', 'post', 'postmeta', 'taxonomies'];

    foreach ($required_keys as $key) {
        if (! array_key_exists($key, $data)) {
            return false;
        }
    }

    if (! is_array($data['post']) || ! is_array($data['postmeta']) || ! is_array($data['taxonomies'])) {
        return false;
    }

    return true;
}

/**
 * Import a post from export data.
 *
 * @param  array  $post_data  Post data from export.
 *
 * @return int|WP_Error New post ID or WP_Error on failure.
 */
function esp_import_post(array $post_data)
{
    // Remove fields that shouldn't be imported
    unset($post_data['ID']);
    unset($post_data['guid']);
    unset($post_data['post_author']);

    // Set author to current user
    $post_data['post_author'] = get_current_user_id();

    // Ensure we're inserting a new post
    $post_data['import_id'] = 0;

    return wp_insert_post($post_data, true);
}

/**
 * Import postmeta for a post.
 *
 * @param  int  $post_id  New post ID.
 * @param  array  $meta_data  Postmeta array from export.
 */
function esp_import_postmeta(int $post_id, array $meta_data): void
{
    $skip_meta = [
        '_edit_lock',
        '_edit_last',
        '_wp_old_slug',
        '_wp_old_date',
    ];

    foreach ($meta_data as $meta) {
        if (! isset($meta['meta_key']) || ! array_key_exists('meta_value', $meta)) {
            continue;
        }

        $meta_key = $meta['meta_key'];

        if (in_array($meta_key, $skip_meta, true)) {
            continue;
        }

        // Use original meta_value to preserve serialization
        add_post_meta($post_id, $meta_key, maybe_unserialize($meta['meta_value']));
    }
}

/**
 * Import taxonomy terms for a post.
 *
 * @param  int  $post_id  New post ID.
 * @param  array  $taxonomies  Taxonomy data from export.
 */
function esp_import_taxonomy_terms(int $post_id, array $taxonomies): void
{
    foreach ($taxonomies as $taxonomy => $terms) {
        if (! taxonomy_exists($taxonomy)) {
            continue;
        }

        $term_ids = [];

        foreach ($terms as $term_data) {
            $term_id = esp_get_or_create_term($term_data, $taxonomy);
            if ($term_id) {
                $term_ids[] = $term_id;
            }
        }

        if (! empty($term_ids)) {
            wp_set_object_terms($post_id, $term_ids, $taxonomy);
        }
    }
}

/**
 * Get existing term by slug or create new term.
 *
 * @param  array  $term_data  Term data from export.
 * @param  string  $taxonomy  Taxonomy name.
 *
 * @return int|null Term ID or null on failure.
 */
function esp_get_or_create_term(array $term_data, string $taxonomy): ?int
{
    if (empty($term_data['slug'])) {
        return null;
    }

    // Check if term exists by slug
    $existing_term = get_term_by('slug', $term_data['slug'], $taxonomy);

    if ($existing_term) {
        return $existing_term->term_id;
    }

    // Create new term
    $result = wp_insert_term(
        $term_data['name'] ?? $term_data['slug'],
        $taxonomy,
        [
            'slug'        => $term_data['slug'],
            'description' => $term_data['description'] ?? '',
        ]
    );

    if (is_wp_error($result)) {
        return null;
    }

    $term_id = $result['term_id'];

    // Import term meta if present
    if (! empty($term_data['termmeta'])) {
        foreach ($term_data['termmeta'] as $meta) {
            if (isset($meta['meta_key']) && array_key_exists('meta_value', $meta)) {
                add_term_meta($term_id, $meta['meta_key'], maybe_unserialize($meta['meta_value']));
            }
        }
    }

    return $term_id;
}

/**
 * Render the import page.
 */
function esp_render_import_page(): void
{
    $error   = isset($_GET['esp_error']) ? sanitize_text_field(wp_unslash($_GET['esp_error'])) : '';
    $success = isset($_GET['esp_success']);
    $post_id = isset($_GET['esp_post_id']) ? absint($_GET['esp_post_id']) : 0;

    $error_messages = [
        'upload'    => __('File upload failed. Please try again.', 'export-single-post'),
        'filetype'  => __('Invalid file type. Please upload a JSON file.', 'export-single-post'),
        'read'      => __('Could not read the uploaded file.', 'export-single-post'),
        'json'      => __('Invalid JSON format.', 'export-single-post'),
        'structure' => __('Invalid export file structure. Missing required fields.', 'export-single-post'),
        'post'      => __('Failed to create post.', 'export-single-post'),
    ];

    ?>
    <div class="wrap">
        <h1><?php esc_html_e('Import Single Post', 'export-single-post'); ?></h1>

        <?php if ($success && $post_id) : ?>
            <div class="notice notice-success is-dismissible">
                <p>
                    <?php esc_html_e('Post imported successfully!', 'export-single-post'); ?>
                    <a href="<?php echo esc_url(get_edit_post_link($post_id)); ?>">
                        <?php esc_html_e('Edit post', 'export-single-post'); ?>
                    </a>
                </p>
            </div>
        <?php endif; ?>

        <?php if ($error && isset($error_messages[$error])) : ?>
            <div class="notice notice-error is-dismissible">
                <p><?php echo esc_html($error_messages[$error]); ?></p>
            </div>
        <?php endif; ?>

        <form method="post" enctype="multipart/form-data">
            <?php wp_nonce_field('esp_import_post', 'esp_import_nonce'); ?>

            <table class="form-table">
                <tr>
                    <th scope="row">
                        <label for="esp_import_file"><?php esc_html_e('Export File', 'export-single-post'); ?></label>
                    </th>
                    <td>
                        <input type="file" name="esp_import_file" id="esp_import_file" accept=".json" required>
                        <p class="description">
                            <?php esc_html_e('Select a JSON file previously exported using Export Single Post.','export-single-post'); ?>
                        </p>
                    </td>
                </tr>
            </table>

            <?php submit_button(__('Import Post', 'export-single-post')); ?>
        </form>
    </div>
    <?php
}
