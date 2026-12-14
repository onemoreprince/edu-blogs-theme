<?php
/**
 * Speed Optimisation
 *
 * Replaces the Cache Enabler and Flying Scripts plugins:
 * - speed/page-cache-engine.php  Serves and stores cached pages
 * - speed/page-cache.php         Installs, clears and preloads the cache
 * - speed/front-end.php          Script delay and Core Web Vitals
 * - speed/admin.php              Settings > Theme Speed, admin bar button
 *
 * Switches itself off while another caching plugin (e.g. WP Rocket) is active
 * and takes over automatically once that plugin is deactivated.
 */

if (!defined('ABSPATH')) {
    exit;
}

/*--------------------------------------------------------------
# Settings
--------------------------------------------------------------*/

function edu_speed_defaults() {
    return array(
        'page_cache' => 1,
        'preload'    => 1,
        'delay'      => 1,
        'timeout'    => 5,
        // Scripts whose tag or code contains one of these words wait for the visitor.
        'delay_list' => array('adsbygoogle.js', 'perfecty-push-sdk'),
        // Script delay is off on URLs containing one of these words.
        'delay_skip' => array(),
    );
}

function edu_speed_setting($key) {
    $saved = get_option('edu_speed', array());
    $all   = array_merge(edu_speed_defaults(), is_array($saved) ? $saved : array());
    return $all[$key];
}

/*--------------------------------------------------------------
# Other plugins
--------------------------------------------------------------*/

/** The plugins this module replaces. */
function edu_speed_replaced_plugins() {
    return array(
        'page_cache' => 'cache-enabler/cache-enabler.php',
        'delay'      => 'flying-scripts/flying-scripts.php',
    );
}

/**
 * Name of an active plugin that does the same job but isn't ours to remove.
 *
 * @return string Empty when there is none.
 */
function edu_speed_conflict() {
    $known = array(
        'wp-rocket'          => 'WP Rocket',
        'litespeed-cache'    => 'LiteSpeed Cache',
        'w3-total-cache'     => 'W3 Total Cache',
        'wp-super-cache'     => 'WP Super Cache',
        'wp-fastest-cache'   => 'WP Fastest Cache',
        'sg-cachepress'      => 'SiteGround Optimizer',
        'flying-press'       => 'FlyingPress',
        'wp-optimize'        => 'WP-Optimize',
        'hummingbird-performance' => 'Hummingbird',
        'breeze'             => 'Breeze',
    );
    foreach ((array) get_option('active_plugins', array()) as $plugin) {
        $folder = dirname($plugin);
        if (isset($known[$folder])) {
            return $known[$folder];
        }
    }
    return '';
}

/** Whether a feature ('page_cache' or 'delay') is switched on and allowed to run. */
function edu_speed_is_active($feature = '') {
    if (is_multisite() || edu_speed_conflict() !== '') {
        return false;
    }
    return $feature === '' || (bool) edu_speed_setting($feature);
}

/**
 * Deactivate Cache Enabler and Flying Scripts, keeping the Flying Scripts settings.
 */
function edu_speed_replace_plugins() {
    $active  = (array) get_option('active_plugins', array());
    $replace = array();
    foreach (edu_speed_replaced_plugins() as $feature => $plugin) {
        if (in_array($plugin, $active, true) && edu_speed_is_active($feature)) {
            $replace[] = $plugin;
        }
    }
    if (!$replace) {
        return;
    }

    if (in_array('flying-scripts/flying-scripts.php', $replace, true) && !get_option('edu_speed_imported')) {
        $settings = array_merge(edu_speed_defaults(), (array) get_option('edu_speed', array()));
        $settings['delay_list'] = array_values(array_unique(array_merge(
            $settings['delay_list'],
            array_filter((array) get_option('flying_scripts_include_list', array()))
        )));
        $settings['delay_skip'] = array_values(array_filter((array) get_option('flying_scripts_disabled_pages', array())));
        $settings['timeout']    = max(1, (int) get_option('flying_scripts_timeout', 5));
        update_option('edu_speed', $settings);
        update_option('edu_speed_imported', 1);
    }

    require_once ABSPATH . 'wp-admin/includes/plugin.php';
    deactivate_plugins($replace);
    update_option('edu_speed_notice', $replace, false);
}

/*--------------------------------------------------------------
# Setup
--------------------------------------------------------------*/

/**
 * Bring the installed files in line with the settings.
 *
 * Runs once after each theme update, settings change, or (de)activation of a
 * conflicting plugin, on whichever request comes first.
 */
function edu_speed_sync() {
    edu_speed_replace_plugins();

    $cache = edu_speed_is_active('page_cache');
    $state = md5(serialize(array(
        wp_get_theme(get_template())->get('Version'),
        __DIR__,
        home_url(),
        $cache,
        edu_speed_is_active(),
    )));
    if (get_option('edu_speed_state') === $state) {
        return;
    }
    update_option('edu_speed_state', $state);

    if ($cache) {
        edu_cache_install();
    } else {
        edu_cache_uninstall();
    }
    edu_cache_write_htaccess(edu_speed_is_active());
    edu_cache_queue_clear();
}
add_action('init', 'edu_speed_sync', 1);

/** Repair the drop-in if something removed it. At most hourly, in case the files aren't writable. */
function edu_speed_repair() {
    if (wp_doing_ajax() || !edu_speed_is_active('page_cache') || get_transient('edu_speed_checked')) {
        return;
    }
    set_transient('edu_speed_checked', 1, HOUR_IN_SECONDS);
    if (!WP_CACHE || edu_cache_dropin_owner() !== 'ours') {
        edu_cache_install();
    }
}
add_action('admin_init', 'edu_speed_repair');

/** Clean up when the site switches to another theme. */
function edu_speed_remove() {
    edu_cache_uninstall();
    edu_cache_write_htaccess(false);
    wp_clear_scheduled_hook('edu_cache_preload');
    delete_option('edu_speed_state');
}
add_action('switch_theme', 'edu_speed_remove');

require_once __DIR__ . '/speed/page-cache.php';
require_once __DIR__ . '/speed/front-end.php';
require_once __DIR__ . '/speed/admin.php';

if (edu_speed_is_active('page_cache')) {
    edu_cache_register_clearing();
    add_filter('nonce_life', 'edu_cache_nonce_life');
    // Does nothing if the drop-in already handled this request.
    Edu_Page_Cache::run(edu_cache_engine_config(), 'late');
}
