<?php
/**
 * Plugin Name: Export Single Post
 * Description: Export a single post with all associated data (post, meta, taxonomy terms) for debugging.
 * Version: 1.0.0
 * Author: Ashley
 * License: MIT
 */

// Exit if accessed directly
if (! defined('ABSPATH')) {
    exit;
}

require_once __DIR__.'/inc/export.php';
require_once __DIR__.'/inc/import.php';
