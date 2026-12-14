<?php
/**
 * Front End: script delay and Core Web Vitals
 */

if (!defined('ABSPATH')) {
    exit;
}

/*--------------------------------------------------------------
# WP Rocket
--------------------------------------------------------------*/

/** Where WP Rocket is still active, keep it from delaying the menu scripts. */
function edu_speed_rocket_exclusions($patterns) {
    $patterns   = (array) $patterns;
    $patterns[] = 'edu-submenu-toggle';
    $patterns[] = '/script-modules/block-library/navigation/';
    $patterns[] = '/script-modules/interactivity/';
    return $patterns;
}
add_filter('rocket_delay_js_exclusions', 'edu_speed_rocket_exclusions');

/*--------------------------------------------------------------
# Setup
--------------------------------------------------------------*/

function edu_speed_front_end() {
    if (is_admin() || !edu_speed_is_active()) {
        return;
    }

    // Every current browser draws emoji itself.
    remove_action('wp_head', 'print_emoji_detection_script', 7);
    remove_action('wp_enqueue_scripts', 'wp_enqueue_emoji_styles');
    remove_action('wp_print_styles', 'print_emoji_styles');

    add_action('wp_head', 'edu_speed_preload_fonts', 1);
    add_action('wp_enqueue_scripts', 'edu_speed_inline_styles', 9999);
    add_filter('styles_inline_size_limit', 'edu_speed_inline_limit');

    // Just before WordPress prints the header and the footer scripts.
    add_action('wp_head', 'edu_speed_defer_scripts', 8);
    add_action('wp_footer', 'edu_speed_defer_scripts', 19);

    add_filter('wp_template_enhancement_output_buffer', 'edu_speed_process_html');
}
add_action('init', 'edu_speed_front_end');

/*--------------------------------------------------------------
# Fonts and styles
--------------------------------------------------------------*/

/** Fetch the text and heading fonts straight away, so text doesn't reflow when they arrive. */
function edu_speed_preload_fonts() {
    foreach (array('400', '700') as $weight) {
        printf(
            '<link rel="preload" href="%s" as="font" type="font/woff2" crossorigin>' . "\n",
            esc_url(get_theme_file_uri("assets/fonts/outfit/outfit-{$weight}-normal.woff2"))
        );
    }
}

/**
 * Tell WordPress where local stylesheets live on disk, so it can print small
 * ones into the page instead of each one blocking the first paint.
 */
function edu_speed_inline_styles() {
    $content = set_url_scheme(content_url('/'), 'https');
    foreach (wp_styles()->queue as $handle) {
        $style = isset(wp_styles()->registered[$handle]) ? wp_styles()->registered[$handle] : null;
        if (!$style || !is_string($style->src) || $style->args !== 'all' || !empty($style->extra['path'])) {
            continue;
        }
        $src = set_url_scheme(strtok($style->src, '?'), 'https');
        if (strpos($src, $content) === 0 && substr($src, -4) === '.css') {
            $path = WP_CONTENT_DIR . '/' . substr($src, strlen($content));
            if (is_readable($path)) {
                wp_style_add_data($handle, 'path', $path);
            }
        }
    }
}

/** Enough for the theme, search, rating and menu styles; the large share-button file stays separate. */
function edu_speed_inline_limit($limit) {
    return max((int) $limit, 100000);
}

/*--------------------------------------------------------------
# Scripts
--------------------------------------------------------------*/

/**
 * Load enqueued scripts after the page is parsed instead of blocking it.
 *
 * WordPress keeps the order, and itself falls back to a normal load for any
 * script that other code needs immediately.
 */
function edu_speed_defer_scripts() {
    $scripts = wp_scripts();
    $handles = $scripts->queue;
    $seen    = array();

    while ($handles) {
        $handle = array_pop($handles);
        if (isset($seen[$handle]) || !isset($scripts->registered[$handle])) {
            continue;
        }
        $seen[$handle] = true;
        $script        = $scripts->registered[$handle];
        $handles       = array_merge($handles, $script->deps);
        if ($script->src && empty($script->extra['strategy'])) {
            wp_script_add_data($handle, 'strategy', 'defer');
        }
    }
}

function edu_speed_contains($text, $words) {
    foreach ($words as $word) {
        if ($word !== '' && strpos($text, $word) !== false) {
            return true;
        }
    }
    return false;
}

/**
 * Final pass over the finished page.
 *
 * @param string $html Whole page.
 * @return string
 */
function edu_speed_process_html($html) {
    // Ajax Search Lite loads Open Sans from Google, but the theme styles it with Outfit.
    $clean = preg_replace('#<link\b[^>]*fonts\.googleapis\.com/css\?family=Open(?:\+|%20)Sans(?:&[^>"\']*)?["\'][^>]*>#i', '', $html);
    $html  = null === $clean ? $html : $clean;

    $delay = edu_speed_setting('delay') && !edu_speed_contains($_SERVER['REQUEST_URI'], edu_speed_setting('delay_skip'));
    $words = $delay ? edu_speed_setting('delay_list') : array();
    $tags  = new WP_HTML_Tag_Processor($html);

    $needs_jquery = false;
    $delayed      = false;
    while ($tags->next_tag('SCRIPT')) {
        $type = strtolower((string) $tags->get_attribute('type'));
        // Skip data blocks such as JSON-LD and import maps.
        if (!in_array($type, array('', 'text/javascript', 'application/javascript', 'module'), true) || $tags->get_attribute('data-edu-now') !== null) {
            continue;
        }
        $src  = (string) $tags->get_attribute('src');
        $id   = (string) $tags->get_attribute('id');
        $code = $src === '' ? $tags->get_modifiable_text() : '';

        if (edu_speed_contains($src . ' ' . $id . ' ' . $code, $words)) {
            if ($type !== '') {
                $tags->set_attribute('data-edu-type', $type);
            }
            $tags->set_attribute('type', 'edu/delayed');
            $delayed = true;
        } elseif ($code !== '' && !preg_match('/-js-(extra|before|after|translations)$/', $id) && preg_match('/\bjQuery\s*[(.]/', $code)) {
            $needs_jquery = true; // Hand-written script that expects jQuery to be there already.
        }
    }

    if ($needs_jquery) {
        $html = $tags->get_updated_html();
        $tags = new WP_HTML_Tag_Processor($html);
        while ($tags->next_tag('SCRIPT')) {
            if (in_array($tags->get_attribute('id'), array('jquery-core-js', 'jquery-migrate-js'), true)) {
                $tags->remove_attribute('defer');
            }
        }
    }
    $html = $tags->get_updated_html();

    if ($delayed) {
        $loader = '<script data-edu-now data-timeout="' . (int) edu_speed_setting('timeout') . '">'
            . file_get_contents(get_theme_file_path('assets/js/delay-scripts.js')) . '</script>';
        $end    = strripos($html, '</body>');
        $html   = $end === false ? $html . $loader : substr_replace($html, $loader, $end, 0);
    }
    return $html;
}

/*--------------------------------------------------------------
# Faster next page
--------------------------------------------------------------*/

/** Fetch a link when the visitor hovers over it or touches it. */
function edu_speed_speculation($config) {
    return is_array($config) ? array('mode' => 'prefetch', 'eagerness' => 'moderate') : $config;
}
add_filter('wp_speculation_rules_configuration', 'edu_speed_speculation');
