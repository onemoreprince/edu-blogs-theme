<?php
/**
 * Page Cache Engine
 *
 * Serves and stores full HTML pages for logged-out visitors.
 *
 * Normally loaded by wp-content/advanced-cache.php, before WordPress, its
 * plugins and the database are loaded, so nothing here may assume a WordPress
 * function exists until the page has been rendered (see can_store()).
 *
 * If that drop-in can't be installed, the theme calls the same engine itself,
 * which still skips the queries and template rendering.
 *
 * Clearing the whole cache touches one marker file: any page whose rendering
 * started at or before that moment is stale. This also covers a page that was
 * being rendered from old content while the cache was cleared.
 */

if (!defined('ABSPATH')) {
    exit;
}

if (!class_exists('Edu_Page_Cache', false)) {

class Edu_Page_Cache {

    /** Pages are rebuilt after this long even if nothing was published. */
    const MAX_AGE = 2592000; // 30 days

    /** How often a cached hit may wake WP-Cron (cached hits never load WordPress). */
    const CRON_INTERVAL = 900;

    /** Query parameters that don't change the page (ad and campaign tracking). */
    const IGNORED_PARAMS = '/^(utm_[a-z_]+|gclid|gclsrc|gbraid|wbraid|gad_source|gad_campaignid|fbclid|msclkid|srsltid|igshid|mc_cid|mc_eid|_ga|_gl)$/';

    private static $config  = null;
    private static $mode    = '';
    private static $started = false;
    private static $html    = '';

    /**
     * Serve the current request from cache, or start recording it.
     *
     * @param array  $config 'dir' (cache directory) and 'host' (site host, lowercase).
     * @param string $mode   'early' from the drop-in, 'late' from the theme.
     */
    public static function run($config, $mode) {
        if (self::$started) {
            return;
        }
        self::$started = true;
        self::$config  = $config;
        self::$mode    = $mode;

        if (!self::is_cacheable_request()) {
            return;
        }

        // Browsers and the CDN must check back, because only the origin copy is cleared on publish.
        header('Cache-Control: max-age=0, must-revalidate');

        $file = self::file_for(self::scheme(), self::$config['host'], self::path());
        if (self::is_fresh($file)) {
            self::deliver($file);
        }

        header('X-Edu-Cache: MISS');

        // Only record clean URLs, so tracking parameters never end up inside a cached page.
        if ($_SERVER['REQUEST_METHOD'] === 'GET' && empty($_GET)) {
            ob_start(array(__CLASS__, 'record'));
        }
    }

    /** Mode the engine ran in for this request: 'early', 'late' or ''. */
    public static function mode() {
        return self::$mode;
    }

    /** Cache file for a URL. Hashed, so a request can never influence the file path. */
    public static function file_for($scheme, $host, $path, $dir = null) {
        $hash = md5($scheme . '://' . $host . $path);
        $dir  = null === $dir ? self::$config['dir'] : $dir;
        return $dir . '/' . substr($hash, 0, 2) . '/' . $hash . '.html';
    }

    /** Whether a cache file exists, is recent, and was rendered after the last clear. */
    public static function is_fresh($file, $dir = null) {
        $dir     = null === $dir ? self::$config['dir'] : $dir;
        $created = @filemtime($file);
        if (!$created || $created < time() - self::MAX_AGE) {
            return false;
        }
        $cleared = @filemtime($dir . '/.cleared');
        return !$cleared || $created > $cleared;
    }

    private static function scheme() {
        $https = (!empty($_SERVER['HTTPS']) && strtolower($_SERVER['HTTPS']) !== 'off')
            || (isset($_SERVER['SERVER_PORT']) && (string) $_SERVER['SERVER_PORT'] === '443')
            || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower($_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https');
        return $https ? 'https' : 'http';
    }

    private static function path() {
        $parts = explode('?', $_SERVER['REQUEST_URI'], 2);
        return $parts[0];
    }

    private static function is_cacheable_request() {
        if (PHP_SAPI === 'cli' || empty($_SERVER['REQUEST_URI']) || empty($_SERVER['HTTP_HOST']) || empty($_SERVER['REQUEST_METHOD'])) {
            return false;
        }
        if (!in_array($_SERVER['REQUEST_METHOD'], array('GET', 'HEAD'), true)) {
            return false;
        }
        // Front-end requests only: not wp-login.php, admin-ajax.php, wp-cron.php, ...
        if (!isset($_SERVER['SCRIPT_NAME']) || basename($_SERVER['SCRIPT_NAME']) !== 'index.php' || strpos($_SERVER['SCRIPT_NAME'], '/wp-admin/') !== false) {
            return false;
        }
        if (strtolower($_SERVER['HTTP_HOST']) !== self::$config['host']) {
            return false;
        }
        if (!empty($_SERVER['HTTP_AUTHORIZATION']) || !empty($_SERVER['PHP_AUTH_USER'])) {
            return false;
        }
        // REST API, feeds, sitemaps, robots.txt, direct file requests.
        if (preg_match('#/wp-json(/|$)|/feed(/|$)|\.[a-z0-9]{2,5}$#i', self::path())) {
            return false;
        }
        foreach (array_keys($_GET) as $param) {
            if (!preg_match(self::IGNORED_PARAMS, (string) $param)) {
                return false;
            }
        }
        // Logged-in users, commenters and visitors who unlocked a protected post.
        foreach (array_keys($_COOKIE) as $name) {
            if (preg_match('/^(wordpress_logged_in|wordpress_sec|wp-postpass|comment_author)_/', (string) $name)) {
                return false;
            }
        }
        return true;
    }

    private static function deliver($file) {
        $html = @file_get_contents($file);
        if (!$html) {
            return; // Removed a moment ago: render normally.
        }
        $created = (int) @filemtime($file);

        header('X-Edu-Cache: HIT-' . strtoupper(self::$mode));
        header('Content-Type: text/html; charset=UTF-8');
        header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $created) . ' GMT');

        $since = isset($_SERVER['HTTP_IF_MODIFIED_SINCE']) ? strtotime($_SERVER['HTTP_IF_MODIFIED_SINCE']) : false;
        if ($created && $since && $since >= $created) {
            http_response_code(304);
        } elseif ($_SERVER['REQUEST_METHOD'] !== 'HEAD') {
            echo $html;
        }

        self::maybe_wake_cron();
        exit;
    }

    /**
     * Cached hits don't load WordPress, so scheduled posts would wait for the
     * next uncached visit. Wake wp-cron.php every few minutes instead.
     * In 'late' mode WordPress is loaded and does this itself.
     */
    private static function maybe_wake_cron() {
        if (self::$mode !== 'early' || (defined('DISABLE_WP_CRON') && DISABLE_WP_CRON)) {
            return;
        }
        $marker = self::$config['dir'] . '/.cron';
        if ((int) @filemtime($marker) > time() - self::CRON_INTERVAL || !@touch($marker)) {
            return;
        }
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request(); // The visitor has the page; don't make them wait.
        }

        $https = self::scheme() === 'https';
        $parts = explode(':', self::$config['host'], 2);
        $port  = isset($parts[1]) ? (int) $parts[1] : ($https ? 443 : 80);
        $conn  = @fsockopen(($https ? 'ssl://' : '') . $parts[0], $port, $errno, $error, 1);
        if ($conn) {
            $base = rtrim(dirname($_SERVER['SCRIPT_NAME']), '/\\');
            fwrite($conn, "GET {$base}/wp-cron.php HTTP/1.1\r\nHost: " . self::$config['host'] . "\r\nConnection: close\r\n\r\n");
            fclose($conn);
        }
    }

    /** Output buffer callback: passes the page through and stores it when complete. */
    public static function record($buffer, $phase) {
        if ($phase & PHP_OUTPUT_HANDLER_CLEAN) {
            self::$html = '';
            return $buffer;
        }
        self::$html .= $buffer;
        if (($phase & PHP_OUTPUT_HANDLER_FINAL) && self::can_store()) {
            self::store();
        }
        return $buffer;
    }

    private static function can_store() {
        if (http_response_code() !== 200 || stripos(self::$html, '</html>') === false) {
            return false;
        }
        if ((defined('DONOTCACHEPAGE') && DONOTCACHEPAGE) || !function_exists('is_user_logged_in') || !did_action('template_redirect')) {
            return false;
        }
        foreach (headers_list() as $header) {
            if (stripos($header, 'Set-Cookie:') === 0) {
                return false;
            }
            if (stripos($header, 'Content-Type:') === 0 && stripos($header, 'text/html') === false) {
                return false;
            }
        }
        if (is_user_logged_in() || is_404() || is_search() || is_feed() || is_preview() || is_customize_preview()) {
            return false;
        }
        // Password-protected posts.
        return !(is_singular() && post_password_required());
    }

    private static function store() {
        $file    = self::file_for(self::scheme(), self::$config['host'], self::path());
        $started = isset($_SERVER['REQUEST_TIME']) ? (int) $_SERVER['REQUEST_TIME'] : time();

        if (!is_dir(dirname($file)) && !@mkdir(dirname($file), 0755, true) && !is_dir(dirname($file))) {
            return;
        }

        // Write aside and rename, so a visitor can never receive half a page.
        $temp = $file . '.' . uniqid('', true) . '.tmp';
        $html = self::$html . "\n<!-- Cached by Edu Blogs Theme @ " . gmdate('Y-m-d H:i:s', $started) . " UTC -->";
        if (@file_put_contents($temp, $html) !== strlen($html) || !@touch($temp, $started) || !@rename($temp, $file)) {
            @unlink($temp);
        }
    }
}

}
