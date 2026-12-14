<?php
/**
 * Ads and Frontend Scripts
 * 
 * Handles Google AdSense, Instant Page preloading, and menu functionality.
 * 
 */

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

// Default AdSense code (used when no custom value is saved)
define('EDU_BLOG_DEFAULT_ADSENSE', '<script async src="https://pagead2.googlesyndication.com/pagead/js/adsbygoogle.js?client=ca-pub-7772226184406759" crossorigin="anonymous"></script>');

/**
 * Check if current user should see ads
 * 
 * Excludes administrators and subscribers from seeing AdSense ads.
 * 
 * @return bool True if ads should be shown, false otherwise
 */
function should_show_ads() {
    // Don't show ads if user is logged in and has admin or subscriber role
    if (is_user_logged_in()) {
        $user = wp_get_current_user();
        $excluded_roles = array('administrator', 'subscriber');
        
        // Check if user has any of the excluded roles
        if (array_intersect($excluded_roles, (array) $user->roles)) {
            return false;
        }
    }
    
    return true;
}

/**
 * Add Google AdSense, Instant Page, and Menu Collapse scripts to head
 * 
 * - Google AdSense: Only loads for non-admin/subscriber users
 * - Instant Page: Preloads pages on hover in browsers without speculation rules
 * - Menu Collapse: Handles submenu toggle functionality
 * @return void
 */
function add_frontend_scripts() {
    ?>
    <?php if (should_show_ads()) :
        echo get_option('edu_blog_adsense_code', EDU_BLOG_DEFAULT_ADSENSE);
    endif; ?>
    
    <!-- Prefetch on hover: WordPress speculation rules do this; Instant Page only where the browser lacks them -->
    <script data-edu-now>
    if (!(HTMLScriptElement.supports && HTMLScriptElement.supports('speculationrules'))) {
        const instantPage = document.createElement('script');
        instantPage.src = 'https://instant.page/5.2.0';
        instantPage.type = 'module';
        instantPage.integrity = 'sha384-jnZyxPjiipYXnSU0ygqeac2q7CVYMbh84q0uHVRRxEtvFPiQYbXWUorga2aqZJ0z';
        instantPage.crossOrigin = 'anonymous';
        document.head.appendChild(instantPage);
    }
    </script>

    <!-- Submenu Toggle Handler. Must not be delayed: data-edu-now -->
    <script data-edu-now><?php echo file_get_contents(get_theme_file_path('assets/js/submenu-toggle.js')); ?></script>
    <?php
}
add_action('wp_head', 'add_frontend_scripts');

/*--------------------------------------------------------------
# Theme Ads Settings Page
--------------------------------------------------------------*/

function edu_blog_ads_settings_page() {
    add_options_page(
        'Theme Ads Settings',
        'Theme Ads',
        'manage_options',
        'edu-blog-ads',
        'edu_blog_ads_settings_page_html'
    );
}
add_action('admin_menu', 'edu_blog_ads_settings_page');

function edu_blog_ads_settings_init() {
    register_setting('edu_blog_ads', 'edu_blog_adsense_code', array(
        'type'              => 'string',
        'default'           => EDU_BLOG_DEFAULT_ADSENSE,
        'sanitize_callback' => 'edu_blog_sanitize_adsense_code',
    ));
}
add_action('admin_init', 'edu_blog_ads_settings_init');

function edu_blog_sanitize_adsense_code($input) {
    if (!current_user_can('unfiltered_html')) {
        return get_option('edu_blog_adsense_code', EDU_BLOG_DEFAULT_ADSENSE);
    }
    return $input;
}

function edu_blog_ads_settings_page_html() {
    if (!current_user_can('manage_options')) {
        return;
    }
    $adsense_code = get_option('edu_blog_adsense_code', EDU_BLOG_DEFAULT_ADSENSE);
    ?>
    <div class="wrap">
        <h1>Theme Ads Settings</h1>
        <form action="options.php" method="post">
            <?php settings_fields('edu_blog_ads'); ?>
            <table class="form-table">
                <tr>
                    <th scope="row"><label for="edu_blog_adsense_code">AdSense Code</label></th>
                    <td>
                        <textarea name="edu_blog_adsense_code" id="edu_blog_adsense_code" rows="5" cols="80" class="large-text code"><?php echo esc_textarea($adsense_code); ?></textarea>
                        <p class="description">Paste your Google AdSense script tag here. This is output in the &lt;head&gt; for non-admin users.</p>
                    </td>
                </tr>
            </table>
            <?php submit_button(); ?>
        </form>
    </div>
    <?php
}