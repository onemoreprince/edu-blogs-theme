<?php
/**
 * Custom Functions - Main Loader
 * 
 * This file loads all custom functionality modules.
 * Each module is organized by feature type for better maintainability.
 * 
 */

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

// Define the includes directory path
define('CUSTOM_INCLUDES_PATH', get_stylesheet_directory() . '/includes/');

/**
 * Load all custom function modules
 */
function load_custom_modules() {
    $modules = array(
        'speed.php',                     // Page cache, script delay, Core Web Vitals (first: a cached page skips the rest)
        'ads-and-scripts.php',           // AdSense, Instant Page, Menu scripts
        'content-enhancements.php',      // ToC, References, Text Hover, Markdown, Last Updated date
        'admin-features.php',            // Word Count, TextHover Cleaner
        'admin-post-filters.php',        // "Last updated" stale-post filter on Posts list
        'shortcodes.php',                // All shortcodes
        'breadcrumbs.php',               // Single posts: Home > Category trail above the title, BreadcrumbList schema
        'welcome-email.php',             // Welcome email & magic link
        'post-content-fixer.php',        // Dash fixer & self-link remover (cron)
        'category-redirect-manager.php', // Auto 301 redirects on category slug rename
        'syllabus-trailing-slash.php',   // Trailing slash on syllabus links, on save and once for existing ones
        'orphan-post-cleaner.php',       // Posts > Orphan Posts: delete posts missing from every syllabus
        'nofollow-external-links.php',   // Nofollow external links except network sites (list from footer)
        'sheet-modified-date.php',       // Google Sheet sets post modified date via REST
        'footer-sites.php',              // Show "other sites" footer block only on homepage & contact
        'svg-figures.php',               // Inline SVG figures ([edu_svg]), SVG uploads, Image Status log
        'template-resets.php',           // One-time reset of Site Editor copies of fixed templates
    );

    foreach ($modules as $module) {
        $file_path = CUSTOM_INCLUDES_PATH . $module;
        if (file_exists($file_path)) {
            require_once $file_path;
        }
    }
}
add_action('after_setup_theme', 'load_custom_modules');