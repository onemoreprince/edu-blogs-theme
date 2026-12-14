<?php
/**
 * Syllabus Trailing Slashes
 *
 * Post URLs end with a slash, so a syllabus link without one costs visitors
 * and search engines a 301 redirect. This adds the missing slashes:
 *
 * - whenever a category's "syllabus" field is saved (wp-admin, Google Sheet
 *   via REST, or code), before it reaches the database;
 * - once per site for the syllabuses that already exist.
 */

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

/** Whether this site's post URLs end with a slash (Settings > Permalinks). */
function edu_syllabus_site_uses_slashes() {
    return substr((string) get_option('permalink_structure'), -1) === '/';
}

/**
 * Add a trailing slash to every internal link that lacks one
 *
 * Left alone: other websites, files (notes.pdf), mailto: and similar links,
 * and links with only a #fragment or ?query.
 *
 * @param mixed $html Syllabus field content
 * @return mixed Content with the slashes added
 */
function edu_syllabus_add_trailing_slashes($html) {
    if (!is_string($html) || stripos($html, 'href') === false || !edu_syllabus_site_uses_slashes()) {
        return $html;
    }

    $fixed = preg_replace_callback('/(<a\s[^>]*?\bhref\s*=\s*)(["\'])(.*?)\2/is', function ($match) {
        return $match[1] . $match[2] . edu_syllabus_slash_url($match[3]) . $match[2];
    }, $html);

    return $fixed === null ? $html : $fixed;
}

/**
 * Add a trailing slash to one URL, before any ?query or #fragment
 *
 * @param string $url
 * @return string
 */
function edu_syllabus_slash_url($url) {
    $trimmed = trim($url);
    $length  = strcspn($trimmed, '?#');
    $path    = substr($trimmed, 0, $length);

    if ($path === '' || substr($path, -1) === '/') {
        return $url;
    }

    if (preg_match('~^(?:https?:)?//([^/]+)(.*)$~is', $path, $parts)) {
        $strip_www = function ($host) {
            return preg_replace('/^www\./', '', strtolower($host));
        };
        if ($strip_www($parts[1]) !== $strip_www((string) wp_parse_url(home_url(), PHP_URL_HOST))) {
            return $url;
        }
        $local = $parts[2];
    } elseif (preg_match('/^[a-z][a-z0-9+.-]*:/i', $path)) {
        return $url; // mailto:, tel:, javascript: ...
    } else {
        $local = $path;
    }

    if (preg_match('~\.[a-z0-9]{2,5}$~i', $local)) {
        return $url; // A file.
    }

    return $path . '/' . substr($trimmed, $length);
}
// Runs on every save of the field, whichever way it is saved.
add_filter('sanitize_term_meta_syllabus', 'edu_syllabus_add_trailing_slashes');

/**
 * Fix the syllabuses saved before this feature existed, once per site
 *
 * @return void
 */
function edu_syllabus_fix_existing() {
    if (get_option('edu_syllabus_slashes_done') || !edu_syllabus_site_uses_slashes()) {
        return;
    }

    $term_ids = get_terms(array('taxonomy' => 'category', 'hide_empty' => false, 'fields' => 'ids'));
    if (is_wp_error($term_ids)) {
        return;
    }

    $changed = false;
    foreach ($term_ids as $term_id) {
        $syllabus = get_term_meta($term_id, 'syllabus', true);
        $fixed    = edu_syllabus_add_trailing_slashes($syllabus);
        if ($fixed !== $syllabus) {
            update_term_meta($term_id, 'syllabus', wp_slash($fixed));
            $changed = true;
        }
    }

    update_option('edu_syllabus_slashes_done', 1);

    // Cached pages still show the old links.
    if ($changed && function_exists('edu_cache_queue_clear')) {
        edu_cache_queue_clear();
    }
}
add_action('init', 'edu_syllabus_fix_existing', 20);
