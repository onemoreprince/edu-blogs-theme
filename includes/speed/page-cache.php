<?php
/**
 * Page Cache: installation, clearing and preloading
 */

if (!defined('ABSPATH')) {
    exit;
}

define('EDU_CACHE_DIR', WP_CONTENT_DIR . '/cache/edu-blogs');
define('EDU_CACHE_DROPIN', WP_CONTENT_DIR . '/advanced-cache.php');
define('EDU_CACHE_SIGNATURE', 'EDU_BLOGS_PAGE_CACHE');
define('EDU_CACHE_CONFIG_NOTE', '// Added by Edu Blogs Theme');

require_once __DIR__ . '/page-cache-engine.php';

/** Settings the engine needs before WordPress is loaded. */
function edu_cache_engine_config() {
    $home = wp_parse_url(home_url());
    return array(
        'dir'  => EDU_CACHE_DIR,
        'host' => strtolower($home['host'] . (isset($home['port']) ? ':' . $home['port'] : '')),
    );
}

/*--------------------------------------------------------------
# Drop-in and WP_CACHE
--------------------------------------------------------------*/

/** Whose advanced-cache.php is installed: 'none', 'ours' or 'other'. */
function edu_cache_dropin_owner() {
    if (!file_exists(EDU_CACHE_DROPIN)) {
        return 'none';
    }
    return strpos((string) @file_get_contents(EDU_CACHE_DROPIN), EDU_CACHE_SIGNATURE) !== false ? 'ours' : 'other';
}

/**
 * Install the drop-in and turn on WP_CACHE.
 *
 * Only called when no other caching plugin is active, so any other drop-in
 * still present is a leftover of a removed plugin. It is kept as a backup.
 */
function edu_cache_install() {
    wp_mkdir_p(EDU_CACHE_DIR);

    if (edu_cache_dropin_owner() === 'other') {
        @rename(EDU_CACHE_DROPIN, EDU_CACHE_DROPIN . '.edu-backup');
    }

    $engine = __DIR__ . '/page-cache-engine.php';
    $code   = "<?php\n"
        . '// ' . EDU_CACHE_SIGNATURE . " - created by the Education Blogs theme, do not edit.\n"
        . "if (!defined('ABSPATH')) {\n    exit;\n}\n"
        . '$edu_cache_engine = ' . var_export($engine, true) . ";\n"
        . "if (is_readable(\$edu_cache_engine)) {\n"
        . "    require_once \$edu_cache_engine;\n"
        . '    Edu_Page_Cache::run(' . var_export(edu_cache_engine_config(), true) . ", 'early');\n"
        . "}\n";

    if (@file_get_contents(EDU_CACHE_DROPIN) !== $code) {
        edu_cache_replace_file(EDU_CACHE_DROPIN, $code);
    }
    if (edu_cache_dropin_owner() === 'ours') {
        edu_cache_set_wp_cache(true);
    }
}

/** Remove our drop-in and our WP_CACHE line. Leaves other plugins' files alone. */
function edu_cache_uninstall() {
    if (edu_cache_dropin_owner() === 'ours') {
        @unlink(EDU_CACHE_DROPIN);
        edu_cache_set_wp_cache(false);
    }
}

/** Replace a PHP file in one step, keeping its permissions. */
function edu_cache_replace_file($file, $code) {
    $temp = $file . '.' . uniqid('', true) . '.tmp';
    $mode = file_exists($file) ? fileperms($file) & 0777 : 0644;

    if (@file_put_contents($temp, $code) !== strlen($code)) {
        @unlink($temp);
        return false;
    }
    @chmod($temp, $mode);
    if (!@rename($temp, $file)) {
        @unlink($temp);
        return false;
    }
    if (function_exists('opcache_invalidate')) {
        @opcache_invalidate($file, true);
    }
    return true;
}

/**
 * Add or remove the WP_CACHE constant in wp-config.php.
 *
 * The result is parsed before it is saved. If anything looks off the file is
 * left untouched and the theme uses its slower fallback instead.
 */
function edu_cache_set_wp_cache($enable) {
    $file = ABSPATH . 'wp-config.php';
    if (!file_exists($file)) {
        $file = dirname(ABSPATH) . '/wp-config.php';
        if (!@file_exists($file) || @file_exists(dirname(ABSPATH) . '/wp-settings.php')) {
            return false;
        }
    }
    $file = realpath($file);
    if (!$file || !is_writable($file) || !is_writable(dirname($file))) {
        return false;
    }

    $old = file_get_contents($file);
    if (!$old || strpos($old, 'wp-settings.php') === false) {
        return false;
    }

    $line = "define('WP_CACHE', true); " . EDU_CACHE_CONFIG_NOTE;
    $new  = preg_replace('/^.*' . preg_quote(EDU_CACHE_CONFIG_NOTE, '/') . '.*\R?/m', '', $old);

    if ($enable) {
        // Any live define, e.g. one another caching plugin set to false. Commented-out lines are skipped.
        $define = '/^([ \t]*)define\s*\(\s*[\'"]WP_CACHE[\'"]\s*,\s*(true|false|1|0)\s*\)\s*;/mi';
        if (preg_match($define, $new, $match)) {
            if (in_array(strtolower($match[2]), array('true', '1'), true)) {
                return true;
            }
            $new = preg_replace($define, '$1define(\'WP_CACHE\', true);', $new);
        } else {
            $new = preg_replace('/^<\?php\b[^\S\r\n]*\R?/', "<?php\n" . $line . "\n", $new, 1, $count);
            if (!$count) {
                return false;
            }
        }
    }

    if ($new === null || $new === $old) {
        return false;
    }
    try {
        token_get_all($new, TOKEN_PARSE);
    } catch (Throwable $e) {
        return false;
    }
    return edu_cache_replace_file($file, $new);
}

/*--------------------------------------------------------------
# Clearing
--------------------------------------------------------------*/

/**
 * Queue a full clear. It runs once at the end of the request, after everything
 * (categories, meta, ...) is saved, however many posts were changed.
 */
function edu_cache_queue_clear() {
    if (!has_action('shutdown', 'edu_cache_clear')) {
        add_action('shutdown', 'edu_cache_clear', 100);
    }
}

/** Clear every cached page now, and start rebuilding them in the background. */
function edu_cache_clear() {
    if (!is_dir(EDU_CACHE_DIR)) {
        return;
    }
    touch(EDU_CACHE_DIR . '/.cleared'); // From here on every stored page counts as stale.
    foreach ((array) glob(EDU_CACHE_DIR . '/??/*') as $file) {
        @unlink($file);
    }
    edu_cache_schedule_preload();
}

/** Clear one post's page. */
function edu_cache_clear_post($post_id) {
    $url = get_permalink($post_id);
    if ($url) {
        edu_cache_clear_url($url);
    }
}

function edu_cache_clear_url($url) {
    $config = edu_cache_engine_config();
    $path   = (string) wp_parse_url($url, PHP_URL_PATH);
    foreach (array('http', 'https') as $scheme) {
        @unlink(Edu_Page_Cache::file_for($scheme, $config['host'], $path === '' ? '/' : $path, $config['dir']));
    }
}

/** Whether saving this post type changes what visitors see. */
function edu_cache_is_public_type($post_type) {
    $design = array('wp_template', 'wp_template_part', 'wp_navigation', 'wp_global_styles', 'wp_block', 'nav_menu_item');
    return in_array($post_type, $design, true) || is_post_type_viewable($post_type);
}

/**
 * Clear everything when a post is published, updated or unpublished.
 *
 * Everything, because a post also appears in the syllabus sidebar, archives
 * and previous/next links of other pages.
 */
function edu_cache_on_post_status($new_status, $old_status, $post) {
    if (($new_status === 'publish' || $old_status === 'publish') && edu_cache_is_public_type($post->post_type)) {
        edu_cache_queue_clear();
    }
}

function edu_cache_on_delete_post($post_id, $post) {
    if ($post->post_status === 'publish' && edu_cache_is_public_type($post->post_type)) {
        edu_cache_queue_clear();
    }
}

/** A comment only changes its own post's page, and only once approved. */
function edu_cache_on_comment_count($post_id, $new, $old) {
    if ((int) $new !== (int) $old) {
        edu_cache_clear_post($post_id);
    }
}

function edu_cache_on_edit_comment($comment_id) {
    $comment = get_comment($comment_id);
    if ($comment && $comment->comment_approved === '1') {
        edu_cache_clear_post($comment->comment_post_ID);
    }
}

function edu_cache_on_term_change($term_id, $tt_id, $taxonomy) {
    if (is_taxonomy_viewable($taxonomy)) {
        edu_cache_queue_clear();
    }
}

function edu_cache_register_clearing() {
    add_action('transition_post_status', 'edu_cache_on_post_status', 10, 3);
    add_action('deleted_post', 'edu_cache_on_delete_post', 10, 2);
    add_action('wp_update_comment_count', 'edu_cache_on_comment_count', 10, 3);
    add_action('edit_comment', 'edu_cache_on_edit_comment');
    add_action('edited_term', 'edu_cache_on_term_change', 10, 3);
    add_action('delete_term', 'edu_cache_on_term_change', 10, 3);

    // Changes to the site itself: cached pages would point to old files or show old settings.
    $site_changes = array(
        'customize_save_after', 'permalink_structure_changed', 'upgrader_process_complete',
        'activated_plugin', 'deactivated_plugin',
    );
    foreach ($site_changes as $hook) {
        add_action($hook, 'edu_cache_queue_clear', 10, 0);
    }
    $options = array(
        'blogname', 'blogdescription', 'site_logo', 'site_icon', 'show_on_front',
        'page_on_front', 'page_for_posts', 'posts_per_page', 'edu_blog_adsense_code', 'edu_speed',
    );
    foreach ($options as $option) {
        add_action('update_option_' . $option, 'edu_cache_queue_clear', 10, 0);
        add_action('add_option_' . $option, 'edu_cache_queue_clear', 10, 0);
    }
}

/*--------------------------------------------------------------
# Long-lived nonces for logged-out visitors
--------------------------------------------------------------*/

/**
 * Rate My Post and Perfecty Push print a nonce in the page. WordPress nonces
 * expire after 12-24 hours, so ratings and push sign-ups would fail on pages
 * cached longer than that.
 *
 * Every logged-out visitor already shares the same nonce, so it offers no
 * protection there. Logged-in users keep the normal lifetime.
 */
function edu_cache_nonce_life($life) {
    // A nonce is valid for at least half its life, which must exceed the cache lifetime.
    return is_user_logged_in() ? $life : max($life, 2 * Edu_Page_Cache::MAX_AGE + DAY_IN_SECONDS);
}

/*--------------------------------------------------------------
# Preloading
--------------------------------------------------------------*/

function edu_cache_schedule_preload() {
    if (!edu_speed_setting('preload')) {
        return;
    }
    wp_clear_scheduled_hook('edu_cache_preload');
    update_option('edu_cache_preload_offset', 0, false);
    wp_schedule_single_event(time() + 30, 'edu_cache_preload');
}

/**
 * Rebuild cleared pages a few at a time, newest posts first.
 * One request at a time with pauses in between, to stay gentle on shared hosting.
 */
function edu_cache_preload() {
    if (!edu_speed_is_active('page_cache') || !edu_speed_setting('preload')) {
        return;
    }

    $batch  = 15;
    $offset = (int) get_option('edu_cache_preload_offset', 0);
    $extra  = array();

    if ($offset === 0) {
        $extra[] = home_url('/');
        foreach (get_categories() as $category) {
            $extra[] = get_category_link($category);
        }
    }
    $ids = get_posts(array(
        'post_type'        => array('post', 'page'),
        'post_status'      => 'publish',
        'has_password'     => false,
        'posts_per_page'   => $batch,
        'offset'           => $offset,
        'orderby'          => array('date' => 'DESC', 'ID' => 'DESC'),
        'fields'           => 'ids',
        'suppress_filters' => true,
    ));

    // Queue the next batch first, so a killed process neither stops the run nor repeats this batch.
    update_option('edu_cache_preload_offset', $offset + $batch, false);
    if (count($ids) === $batch) {
        wp_schedule_single_event(time() + MINUTE_IN_SECONDS, 'edu_cache_preload');
    }

    $config = edu_cache_engine_config();
    $stop   = time() + 25;
    foreach (array_merge($extra, array_map('get_permalink', $ids)) as $index => $url) {
        $file = Edu_Page_Cache::file_for(wp_parse_url($url, PHP_URL_SCHEME), $config['host'], (string) wp_parse_url($url, PHP_URL_PATH), $config['dir']);
        if (Edu_Page_Cache::is_fresh($file, $config['dir'])) {
            continue;
        }
        if (time() >= $stop) {
            // Out of time: continue from this post in the next batch.
            update_option('edu_cache_preload_offset', $offset + max(0, $index - count($extra)), false);
            if (!wp_next_scheduled('edu_cache_preload')) {
                wp_schedule_single_event(time() + MINUTE_IN_SECONDS, 'edu_cache_preload');
            }
            break;
        }
        wp_remote_get($url, array(
            'timeout'    => 10,
            'sslverify'  => false, // Request to this same site.
            'user-agent' => 'Edu Blogs Theme Preload',
        ));
        usleep(250000);
    }
}
add_action('edu_cache_preload', 'edu_cache_preload');

/*--------------------------------------------------------------
# Browser caching of static files (.htaccess)
--------------------------------------------------------------*/

/** Let browsers keep CSS, JS, fonts and images. The server currently sends no lifetime at all. */
function edu_cache_write_htaccess($enable) {
    require_once ABSPATH . 'wp-admin/includes/file.php';
    require_once ABSPATH . 'wp-admin/includes/misc.php';

    $file = get_home_path() . '.htaccess';
    if (!file_exists($file) || !is_writable($file)) {
        return;
    }

    $rules = $enable ? array(
        '<IfModule mod_expires.c>',
        'ExpiresActive On',
        'ExpiresByType text/css "access plus 1 year"',
        'ExpiresByType text/javascript "access plus 1 year"',
        'ExpiresByType application/javascript "access plus 1 year"',
        'ExpiresByType application/x-javascript "access plus 1 year"',
        'ExpiresByType font/woff2 "access plus 1 year"',
        'ExpiresByType font/woff "access plus 1 year"',
        'ExpiresByType font/ttf "access plus 1 year"',
        'ExpiresByType image/jpeg "access plus 3 months"',
        'ExpiresByType image/png "access plus 3 months"',
        'ExpiresByType image/gif "access plus 3 months"',
        'ExpiresByType image/webp "access plus 3 months"',
        'ExpiresByType image/avif "access plus 3 months"',
        'ExpiresByType image/svg+xml "access plus 3 months"',
        'ExpiresByType image/x-icon "access plus 3 months"',
        '</IfModule>',
    ) : array();

    $current = array_values(array_filter(extract_from_markers($file, 'Edu Blogs Theme'), 'strlen'));
    if ($current !== $rules) {
        insert_with_markers($file, 'Edu Blogs Theme', $rules);
    }
}
