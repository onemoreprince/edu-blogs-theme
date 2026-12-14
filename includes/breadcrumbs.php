<?php
/**
 * Breadcrumbs on Single Posts
 *
 * - Visible trail: the category line above the post title becomes
 *   "Home › Category". The title itself is left out, as the H1 sits right
 *   below. This is done when the Category block renders, so it also works on
 *   sites whose single template was customized in the Site Editor.
 * - Schema: a BreadcrumbList (Home, category, post) inside Rank Math's JSON-LD,
 *   or in its own script tag when Rank Math prints none.
 */

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

/**
 * The category a post belongs under: the same one its URL uses
 *
 * WordPress puts the lowest-ID category in the permalink; Rank Math's "primary
 * category" changes that through the same filter.
 *
 * @param WP_Post $post
 * @return WP_Term|null
 */
function edu_breadcrumb_category($post) {
    $categories = get_the_category($post->ID);
    if (empty($categories)) {
        return null;
    }

    $categories = wp_list_sort($categories, array('term_id' => 'ASC'));
    $category   = apply_filters('post_link_category', $categories[0], $categories, $post);
    $category   = $category ? get_term($category, 'category') : null;

    return $category instanceof WP_Term ? $category : $categories[0];
}

/**
 * Trail for a post, without the post itself: Home, parent categories, category
 *
 * @param WP_Post $post
 * @return array<int, array{name: string, url: string}> Names are plain text
 */
function edu_breadcrumb_trail($post) {
    $trail    = array(array('name' => __('Home', 'education-blogs'), 'url' => home_url('/')));
    $category = edu_breadcrumb_category($post);

    if (!$category) {
        return $trail;
    }

    $term_ids   = array_reverse(get_ancestors($category->term_id, 'category', 'taxonomy'));
    $term_ids[] = $category->term_id;

    foreach ($term_ids as $term_id) {
        $term = get_term($term_id, 'category');
        $url  = $term instanceof WP_Term ? get_term_link($term) : '';
        if ($url && !is_wp_error($url)) {
            $trail[] = array('name' => edu_breadcrumb_text($term->name), 'url' => $url);
        }
    }

    return $trail;
}

/** Plain text of a title or term name, which WordPress stores with entities. */
function edu_breadcrumb_text($text) {
    return trim(html_entity_decode(wp_strip_all_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
}

/*--------------------------------------------------------------
# Visible Breadcrumb
--------------------------------------------------------------*/

/**
 * Show the trail in place of the viewed post's category links
 *
 * @param string   $content  Rendered Category block
 * @param array    $block    Parsed block
 * @param WP_Block $instance Block instance
 * @return string
 */
function edu_breadcrumb_render($content, $block, $instance) {
    if (($block['attrs']['term'] ?? '') !== 'category' || !is_singular('post')) {
        return $content;
    }

    // Leave the category links of other posts (post grids, related posts) alone.
    $post = get_queried_object();
    if (!$post instanceof WP_Post || (int) ($instance->context['postId'] ?? 0) !== $post->ID) {
        return $content;
    }

    $items = '';
    foreach (edu_breadcrumb_trail($post) as $crumb) {
        $items .= sprintf('<li><a href="%s">%s</a></li>', esc_url($crumb['url']), esc_html($crumb['name']));
    }

    // Keep the block's own wrapper, so styles set in the editor still apply.
    $wrapper = preg_match('/^\s*<div\b[^>]*>/', $content, $match) ? $match[0] : '<div class="wp-block-post-terms">';

    return $wrapper . '<nav class="edu-breadcrumbs" aria-label="' . esc_attr__('Breadcrumb', 'education-blogs') . '"><ol>' . $items . '</ol></nav></div>';
}
add_filter('render_block_core/post-terms', 'edu_breadcrumb_render', 10, 3);

/*--------------------------------------------------------------
# BreadcrumbList Schema
--------------------------------------------------------------*/

/**
 * BreadcrumbList for the post being viewed
 *
 * @return array Empty when not on a single post
 */
function edu_breadcrumb_schema() {
    $post = is_singular('post') ? get_queried_object() : null;
    if (!$post instanceof WP_Post) {
        return array();
    }

    $trail   = edu_breadcrumb_trail($post);
    $trail[] = array('name' => edu_breadcrumb_text(get_the_title($post)), 'url' => get_permalink($post));

    $items = array();
    foreach ($trail as $index => $crumb) {
        $items[] = array(
            '@type'    => 'ListItem',
            'position' => $index + 1,
            'name'     => $crumb['name'],
            'item'     => $crumb['url'],
        );
    }

    return array(
        '@type'           => 'BreadcrumbList',
        '@id'             => get_permalink($post) . '#breadcrumb',
        'itemListElement' => $items,
    );
}

/**
 * Add the list to Rank Math's schema and link it from the WebPage
 *
 * Uses Rank Math's own key, so turning on its breadcrumbs never prints two lists.
 *
 * @param array $data Schema entities
 * @return array
 */
function edu_breadcrumb_rank_math($data) {
    $schema = edu_breadcrumb_schema();
    if (!$schema || !is_array($data)) {
        return $data;
    }

    $data['BreadcrumbList'] = $schema;
    if (isset($data['WebPage']) && is_array($data['WebPage'])) {
        $data['WebPage']['breadcrumb'] = array('@id' => $schema['@id']);
    }

    return $data;
}
add_filter('rank_math/json_ld', 'edu_breadcrumb_rank_math', 100);

/**
 * Print the list on its own when Rank Math is inactive or its schema is off
 *
 * @return void
 */
function edu_breadcrumb_print_schema() {
    $schema = did_filter('rank_math/json_ld') ? array() : edu_breadcrumb_schema();
    if ($schema) {
        $schema = array('@context' => 'https://schema.org') + $schema;
        echo '<script type="application/ld+json">' . wp_json_encode($schema, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) . "</script>\n";
    }
}
add_action('wp_footer', 'edu_breadcrumb_print_schema');
