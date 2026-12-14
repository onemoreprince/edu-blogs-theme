<?php
/**
 * Orphan Post Cleaner
 *
 * The "syllabus" field of each category (managed from the Google Sheet) is
 * the source of truth for which posts should exist. This adds a screen under
 * Posts > Orphan Posts that lists published posts no syllabus links to, and
 * moves the selected ones to the Trash.
 *
 * Posts are matched by slug only, against the syllabus of every category, so
 * a post linked from any syllabus is never listed as an orphan.
 *
 * Unlinked posts are split into three groups:
 * - orphan:      its category has a syllabus, and the post is not in it.
 * - broken_link: same, but the syllabus has a dead link that closely resembles
 *                the post's slug (e.g. "/law/slug: my-post"), so the link is
 *                probably wrong rather than the post.
 * - no_syllabus: none of its categories has a syllabus to check against.
 */

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

/** Posts listed, and so deleted, at a time. Must stay below PHP's max_input_vars (1000). */
define('EDU_ORPHAN_PER_PAGE', 200);

/** How alike (in %) a dead syllabus link and a slug must be to suspect a broken link. */
define('EDU_ORPHAN_SIMILARITY', 85);

/*--------------------------------------------------------------
# Finding orphans
--------------------------------------------------------------*/

/**
 * Slugs linked from a syllabus: the last path segment of every link.
 *
 * @param mixed $html Syllabus field content
 * @return array slug => true
 */
function edu_orphan_syllabus_slugs($html) {
    $slugs = array();
    if (!is_string($html) || !preg_match_all('/\shref\s*=\s*(?|"([^"]*)"|\'([^\']*)\'|([^\s>"\']+))/i', $html, $matches)) {
        return $slugs;
    }

    foreach ($matches[1] as $url) {
        $url  = html_entity_decode($url, ENT_QUOTES, 'UTF-8');
        $path = preg_replace('/[?#].*$/s', '', $url);
        $path = explode('/', rtrim(trim($path), '/'));
        $slug = edu_orphan_normalize_slug(end($path));
        if ($slug !== '') {
            $slugs[$slug] = true;
        }
    }

    return $slugs;
}

/** WordPress stores non-English slugs URL-encoded, while a link may have either form. */
function edu_orphan_normalize_slug($slug) {
    return trim(mb_strtolower(rawurldecode($slug), 'UTF-8'));
}

/**
 * Find the dead link that was most likely meant for this post.
 *
 * @param string $slug       Post slug
 * @param array  $dead_links Slugs linked from the syllabus that match no post
 * @return string Dead link slug, or '' if none is similar enough
 */
function edu_orphan_similar_link($slug, $dead_links) {
    $best       = '';
    $best_score = EDU_ORPHAN_SIMILARITY;

    foreach ($dead_links as $link) {
        similar_text($slug, preg_replace('/[^\p{L}\p{M}\p{N}]+/u', '-', $link), $score);
        if ($score >= $best_score) {
            $best       = $link;
            $best_score = $score;
        }
    }

    return $best;
}

/**
 * Compare every published post with the syllabus fields.
 *
 * @return array {
 *     @type array $groups     Group name => list of posts (id, title, date, categories, link).
 *     @type array $suspicious Names of categories where over half of the posts are orphans.
 * }
 */
function edu_orphan_scan() {
    global $wpdb;

    $result = array(
        'groups'     => array('orphan' => array(), 'broken_link' => array(), 'no_syllabus' => array()),
        'suspicious' => array(),
    );

    $terms = get_terms(array('taxonomy' => 'category', 'hide_empty' => false));
    if (is_wp_error($terms)) {
        return $result;
    }

    $names  = array();
    $linked = array(); // Category ID => slugs in its syllabus. Categories without links are left out.
    $all    = array();
    foreach ($terms as $term) {
        $names[$term->term_id] = $term->name;
        $slugs = edu_orphan_syllabus_slugs(get_term_meta($term->term_id, 'syllabus', true));
        if ($slugs) {
            $linked[$term->term_id] = $slugs;
            $all += $slugs;
        }
    }

    // One light query: loading thousands of full posts would exhaust the memory of shared hosting.
    $rows = $wpdb->get_results(
        "SELECT p.ID, p.post_name, p.post_title, p.post_date, p.post_status, tt.term_id
        FROM {$wpdb->posts} p
        LEFT JOIN (
            {$wpdb->term_relationships} tr
            INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = 'category'
        ) ON tr.object_id = p.ID
        WHERE p.post_type = 'post' AND p.post_status IN ('publish', 'future', 'draft', 'pending', 'private')"
    );

    $posts    = array();
    $existing = array();
    foreach ((array) $rows as $row) {
        $slug = edu_orphan_normalize_slug($row->post_name);
        $existing[$slug] = true;
        // Unpublished posts are never listed: they may still be in preparation.
        if ($row->post_status !== 'publish') {
            continue;
        }
        if (!isset($posts[$row->ID])) {
            $posts[$row->ID] = array(
                'id'         => (int) $row->ID,
                'slug'       => $slug,
                'title'      => $row->post_title,
                'date'       => $row->post_date,
                'categories' => array(),
                'link'       => '',
            );
        }
        if ($row->term_id && isset($names[$row->term_id])) {
            $posts[$row->ID]['categories'][(int) $row->term_id] = $names[$row->term_id];
        }
    }

    $dead = array();
    foreach ($linked as $term_id => $slugs) {
        // PHP turns numeric slugs into integer keys, hence strval.
        $dead[$term_id] = array_map('strval', array_keys(array_diff_key($slugs, $existing)));
    }

    $totals  = array();
    $orphans = array();
    foreach ($posts as $post) {
        $checked = array_intersect_key($post['categories'], $linked);
        foreach ($checked as $term_id => $name) {
            $totals[$term_id] = isset($totals[$term_id]) ? $totals[$term_id] + 1 : 1;
        }

        if (isset($all[$post['slug']])) {
            continue;
        }

        $group = $checked ? 'orphan' : 'no_syllabus';
        foreach ($checked as $term_id => $name) {
            $post['link'] = edu_orphan_similar_link($post['slug'], $dead[$term_id]);
            if ($post['link'] !== '') {
                $group = 'broken_link';
                break;
            }
        }
        if ($group === 'orphan') {
            foreach ($checked as $term_id => $name) {
                $orphans[$term_id] = isset($orphans[$term_id]) ? $orphans[$term_id] + 1 : 1;
            }
        }
        $result['groups'][$group][] = $post;
    }

    foreach ($orphans as $term_id => $count) {
        if ($count > $totals[$term_id] / 2) {
            $result['suspicious'][] = sprintf('%s (%d of %d posts)', $names[$term_id], $count, $totals[$term_id]);
        }
    }

    foreach ($result['groups'] as &$group) {
        usort($group, function ($a, $b) {
            return strnatcasecmp(implode(', ', $a['categories']), implode(', ', $b['categories']))
                ?: strnatcasecmp($a['title'], $b['title']);
        });
    }

    return $result;
}

/*--------------------------------------------------------------
# Admin page
--------------------------------------------------------------*/

function edu_orphan_register_menu() {
    $hook = add_posts_page(
        __('Orphan Posts', 'education-blogs'),
        __('Orphan Posts', 'education-blogs'),
        'delete_others_posts',
        'edu-orphan-posts',
        'edu_orphan_render_page'
    );
    if ($hook) {
        add_action('load-' . $hook, 'edu_orphan_handle_delete');
    }
}
add_action('admin_menu', 'edu_orphan_register_menu');

/** The group named in the request, "orphan" by default. */
function edu_orphan_current_group() {
    $group = isset($_REQUEST['group']) ? sanitize_key($_REQUEST['group']) : '';
    return in_array($group, array('broken_link', 'no_syllabus'), true) ? $group : 'orphan';
}

/**
 * Move the selected posts to the Trash, then reload the screen.
 *
 * The posts are checked again first, because the sheet may have updated a
 * syllabus since the list was opened.
 */
function edu_orphan_handle_delete() {
    if (!isset($_POST['edu_orphan_delete'])) {
        return;
    }
    check_admin_referer('edu_orphan_delete');
    if (!current_user_can('delete_others_posts')) {
        wp_die(esc_html__('You are not allowed to delete these posts.', 'education-blogs'));
    }

    $group    = edu_orphan_current_group();
    $selected = isset($_POST['post_ids']) ? array_unique(array_map('absint', (array) $_POST['post_ids'])) : array();
    $scan     = edu_orphan_scan();
    $allowed  = wp_list_pluck($scan['groups'][$group], 'id');
    $deleted  = 0;
    $started  = time();

    wp_defer_term_counting(true);
    foreach (array_intersect($selected, $allowed) as $post_id) {
        // Stop before shared hosting's usual 30 second limit. What remains stays in the list.
        if (time() - $started >= 20) {
            break;
        }
        if (current_user_can('delete_post', $post_id) && wp_trash_post($post_id)) {
            $deleted++;
        }
    }
    wp_defer_term_counting(false);

    wp_safe_redirect(add_query_arg(array(
        'page'    => 'edu-orphan-posts',
        'group'   => $group,
        'deleted' => $deleted,
        'skipped' => count($selected) - $deleted,
    ), admin_url('edit.php')));
    exit;
}

function edu_orphan_render_page() {
    $scan    = edu_orphan_scan();
    $current = edu_orphan_current_group();
    $posts   = $scan['groups'][$current];
    $total   = count($posts);
    $posts   = array_slice($posts, 0, EDU_ORPHAN_PER_PAGE);
    $url     = admin_url('edit.php?page=edu-orphan-posts');

    $groups = array(
        'orphan' => array(
            'Orphans',
            'These published posts are not linked from any category syllabus.',
        ),
        'broken_link' => array(
            'Broken syllabus links',
            'These posts are probably not orphans. The syllabus has a link that leads nowhere but closely resembles the post. Correct the link in your sheet, and the post will leave this list.',
        ),
        'no_syllabus' => array(
            'No syllabus to check',
            'These posts are not linked from any syllabus, but their own category has no syllabus either (for example Uncategorized). Check them before deleting.',
        ),
    );

    // With the Trash turned off in wp-config.php, WordPress deletes posts permanently.
    $has_trash = (bool) EMPTY_TRASH_DAYS;
    $button    = $has_trash ? 'Move selected to Trash' : 'Delete selected permanently';
    $confirm   = $has_trash
        ? 'Move the selected posts to the Trash?'
        : 'Permanently delete the selected posts? The Trash is turned off on this site, so this cannot be undone.';
    ?>
    <div class="wrap">
        <h1><?php esc_html_e('Orphan Posts', 'education-blogs'); ?></h1>

        <?php if (isset($_GET['deleted'])) :
            $deleted = absint($_GET['deleted']);
            $skipped = isset($_GET['skipped']) ? absint($_GET['skipped']) : 0;
            ?>
            <div class="notice notice-<?php echo $skipped ? 'warning' : 'success'; ?> is-dismissible"><p>
                <?php
                echo esc_html(sprintf($has_trash ? 'Posts moved to the Trash: %d.' : 'Posts deleted: %d.', $deleted));
                if ($skipped) {
                    echo ' ' . esc_html(sprintf('Not deleted: %d. If they are still listed below, try again.', $skipped));
                }
                ?>
                <?php if ($has_trash && $deleted) : ?>
                    <a href="<?php echo esc_url(admin_url('edit.php?post_status=trash&post_type=post')); ?>">View Trash</a>
                <?php endif; ?>
            </p></div>
        <?php endif; ?>

        <?php if ($current === 'orphan' && $scan['suspicious']) : ?>
            <div class="notice notice-warning"><p>
                <strong>Check these syllabuses first.</strong>
                Over half of the posts in these categories are orphans, which can mean the syllabus is incomplete:
                <?php echo esc_html(implode(', ', $scan['suspicious'])); ?>.
            </p></div>
        <?php endif; ?>

        <ul class="subsubsub">
            <?php foreach ($groups as $key => $group) : ?>
                <li>
                    <a href="<?php echo esc_url(add_query_arg('group', $key, $url)); ?>"<?php echo $key === $current ? ' class="current" aria-current="page"' : ''; ?>>
                        <?php echo esc_html($group[0]); ?> <span class="count">(<?php echo count($scan['groups'][$key]); ?>)</span></a><?php echo $key === 'no_syllabus' ? '' : ' |'; ?>
                </li>
            <?php endforeach; ?>
        </ul>
        <p style="clear:both"><?php echo esc_html($groups[$current][1]); ?></p>

        <?php if (!$posts) : ?>
            <p><strong>No posts found.</strong></p>
        <?php else : ?>
            <?php if ($total > count($posts)) : ?>
                <p><?php echo esc_html(sprintf('Showing the first %d of %d. The rest appear as you delete these.', count($posts), $total)); ?></p>
            <?php endif; ?>
            <form method="post" action="<?php echo esc_url($url); ?>" onsubmit="if (!this.querySelector('tbody input:checked')) { alert('Select at least one post.'); return false; } return confirm(<?php echo esc_attr(wp_json_encode($confirm)); ?>);">
                <?php wp_nonce_field('edu_orphan_delete'); ?>
                <input type="hidden" name="group" value="<?php echo esc_attr($current); ?>">
                <p><button type="submit" name="edu_orphan_delete" value="1" class="button button-primary"><?php echo esc_html($button); ?></button></p>
                <table class="wp-list-table widefat fixed striped">
                    <thead>
                        <tr>
                            <td class="manage-column column-cb check-column"><input type="checkbox" aria-label="Select all"></td>
                            <th scope="col">Title</th>
                            <th scope="col">Slug</th>
                            <?php if ($current === 'broken_link') : ?><th scope="col">Link in syllabus</th><?php endif; ?>
                            <th scope="col">Category</th>
                            <th scope="col" style="width:110px">Published</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($posts as $post) :
                            $title = $post['title'] !== '' ? $post['title'] : '(no title)';
                            ?>
                            <tr>
                                <th scope="row" class="check-column"><input type="checkbox" name="post_ids[]" value="<?php echo (int) $post['id']; ?>" aria-label="<?php echo esc_attr('Select ' . $title); ?>"></th>
                                <td>
                                    <strong><a href="<?php echo esc_url(get_permalink($post['id'])); ?>" target="_blank"><?php echo esc_html($title); ?></a></strong>
                                    <div class="row-actions"><a href="<?php echo esc_url((string) get_edit_post_link($post['id'], 'raw')); ?>">Edit</a></div>
                                </td>
                                <td><?php echo esc_html($post['slug']); ?></td>
                                <?php if ($current === 'broken_link') : ?><td><?php echo esc_html($post['link']); ?></td><?php endif; ?>
                                <td><?php echo esc_html(implode(', ', $post['categories'])); ?></td>
                                <td><?php echo esc_html(mysql2date('Y-m-d', $post['date'])); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </form>
        <?php endif; ?>
    </div>
    <?php
}
