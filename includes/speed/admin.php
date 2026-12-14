<?php
/**
 * Settings > Theme Speed, and the "Clear Cache" button in the admin bar
 */

if (!defined('ABSPATH')) {
    exit;
}

/*--------------------------------------------------------------
# Clear Cache
--------------------------------------------------------------*/

function edu_speed_clear_url() {
    return wp_nonce_url(admin_url('admin-post.php?action=edu_speed_clear'), 'edu_speed_clear');
}

function edu_speed_admin_bar($bar) {
    if (current_user_can('manage_options') && edu_speed_is_active('page_cache')) {
        $bar->add_node(array('id' => 'edu-speed-clear', 'title' => 'Clear Cache', 'href' => edu_speed_clear_url()));
    }
}
add_action('admin_bar_menu', 'edu_speed_admin_bar', 90);

function edu_speed_handle_clear() {
    check_admin_referer('edu_speed_clear');
    if (!current_user_can('manage_options')) {
        wp_die('You are not allowed to do this.');
    }
    edu_cache_clear();
    wp_safe_redirect(admin_url('options-general.php?page=edu-speed&cleared=1'));
    exit;
}
add_action('admin_post_edu_speed_clear', 'edu_speed_handle_clear');

/*--------------------------------------------------------------
# Settings page
--------------------------------------------------------------*/

function edu_speed_menu() {
    add_options_page('Theme Speed', 'Theme Speed', 'manage_options', 'edu-speed', 'edu_speed_page');
}
add_action('admin_menu', 'edu_speed_menu');

function edu_speed_register() {
    register_setting('edu_speed', 'edu_speed', array('sanitize_callback' => 'edu_speed_sanitize'));
}
add_action('admin_init', 'edu_speed_register');

/** Accepts both the form (text areas) and code that saves arrays. */
function edu_speed_sanitize($input) {
    $input = (array) $input;
    $lines = function ($value) {
        $value = is_array($value) ? $value : explode("\n", (string) $value);
        return array_values(array_filter(array_map('trim', $value), 'strlen'));
    };
    return array(
        'page_cache' => empty($input['page_cache']) ? 0 : 1,
        'preload'    => empty($input['preload']) ? 0 : 1,
        'delay'      => empty($input['delay']) ? 0 : 1,
        'timeout'    => max(1, (int) (isset($input['timeout']) ? $input['timeout'] : 5)),
        'delay_list' => $lines(isset($input['delay_list']) ? $input['delay_list'] : ''),
        'delay_skip' => $lines(isset($input['delay_skip']) ? $input['delay_skip'] : ''),
    );
}

/** One sentence on what the page cache is actually doing on this site. */
function edu_speed_status() {
    $conflict = edu_speed_conflict();
    if ($conflict !== '') {
        return "Off, because {$conflict} is active. The theme takes over as soon as you deactivate it.";
    }
    if (is_multisite()) {
        return 'Off: not supported on multisite.';
    }
    if (!edu_speed_setting('page_cache')) {
        return 'Off.';
    }
    if (!wp_is_writable(EDU_CACHE_DIR)) {
        return 'Not working: ' . EDU_CACHE_DIR . ' is not writable.';
    }
    if (WP_CACHE && edu_cache_dropin_owner() === 'ours') {
        return 'On, full speed (pages are served before WordPress loads).';
    }
    return "On, but slower than it could be: the theme could not set up wp-content/advanced-cache.php and WP_CACHE. "
        . "Add define('WP_CACHE', true); near the top of wp-config.php and make wp-content writable.";
}

function edu_speed_page() {
    if (!current_user_can('manage_options')) {
        return;
    }
    $fresh = 0;
    foreach ((array) glob(EDU_CACHE_DIR . '/??/*.html') as $file) {
        $fresh += Edu_Page_Cache::is_fresh($file, EDU_CACHE_DIR) ? 1 : 0;
    }
    ?>
    <div class="wrap">
        <h1>Theme Speed</h1>
        <?php if (isset($_GET['cleared'])) : ?>
            <div class="notice notice-success"><p>Cache cleared.</p></div>
        <?php endif; ?>
        <p><strong>Page cache:</strong> <?php echo esc_html(edu_speed_status()); ?></p>
        <p><strong>Cached pages:</strong> <?php echo (int) $fresh; ?>
            <a class="button" style="margin-left:10px" href="<?php echo esc_url(edu_speed_clear_url()); ?>">Clear Cache</a></p>
        <p class="description">The cache clears itself when a post is published, updated or removed, and after menu, template, theme or plugin changes.</p>

        <form action="options.php" method="post">
            <?php settings_fields('edu_speed'); ?>
            <table class="form-table">
                <tr>
                    <th scope="row">Page cache</th>
                    <td>
                        <label><input type="checkbox" name="edu_speed[page_cache]" value="1" <?php checked(edu_speed_setting('page_cache')); ?>> Serve saved copies of pages to logged-out visitors</label><br>
                        <label><input type="checkbox" name="edu_speed[preload]" value="1" <?php checked(edu_speed_setting('preload')); ?>> Rebuild pages in the background after the cache is cleared</label>
                    </td>
                </tr>
                <tr>
                    <th scope="row">Delay scripts</th>
                    <td><label><input type="checkbox" name="edu_speed[delay]" value="1" <?php checked(edu_speed_setting('delay')); ?>> Load the scripts below on the visitor's first interaction</label></td>
                </tr>
                <tr>
                    <th scope="row"><label for="edu-delay-list">Scripts to delay</label></th>
                    <td>
                        <textarea id="edu-delay-list" name="edu_speed[delay_list]" rows="5" class="large-text code"><?php echo esc_textarea(implode("\n", edu_speed_setting('delay_list'))); ?></textarea>
                        <p class="description">One word or part of a script URL per line. Remove <code>adsbygoogle.js</code> to load ads immediately.</p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="edu-timeout">Load anyway after</label></th>
                    <td><input type="number" min="1" id="edu-timeout" name="edu_speed[timeout]" value="<?php echo (int) edu_speed_setting('timeout'); ?>" class="small-text"> seconds without interaction</td>
                </tr>
                <tr>
                    <th scope="row"><label for="edu-delay-skip">Don't delay on</label></th>
                    <td>
                        <textarea id="edu-delay-skip" name="edu_speed[delay_skip]" rows="3" class="large-text code"><?php echo esc_textarea(implode("\n", edu_speed_setting('delay_skip'))); ?></textarea>
                        <p class="description">One part of a page URL per line.</p>
                    </td>
                </tr>
            </table>
            <?php submit_button(); ?>
        </form>
    </div>
    <?php
}

/*--------------------------------------------------------------
# Notice after replacing the plugins
--------------------------------------------------------------*/

function edu_speed_notice() {
    $replaced = get_option('edu_speed_notice');
    if (!$replaced || !current_user_can('manage_options')) {
        return;
    }
    delete_option('edu_speed_notice');
    $names = array(
        'cache-enabler/cache-enabler.php'   => 'Cache Enabler',
        'flying-scripts/flying-scripts.php' => 'Flying Scripts',
    );
    $names = array_intersect_key($names, array_flip((array) $replaced));
    printf(
        '<div class="notice notice-info is-dismissible"><p>%s deactivated: the theme now does this itself. You can delete the plugin files. <a href="%s">Theme Speed settings</a></p></div>',
        esc_html(implode(' and ', $names)),
        esc_url(admin_url('options-general.php?page=edu-speed'))
    );
}
add_action('admin_notices', 'edu_speed_notice');
