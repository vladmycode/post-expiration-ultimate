<?php
/**
 * Plugin Name: Post Expiration Ultimate
 * Description: Set expiration (REST/Manual), view in Dashboard, and auto-trash expired posts.
 * Version:     3.0.2
 * Author:      Vlad
 * Text Domain: post-expiration-ultimate
 */

namespace PostExpiration;

use DateTime;
use WP_Error;
use WP_Query;

if (!defined('ABSPATH')) {
    exit;
}

// --- CONSTANTS ---
const DATE_FORMAT = 'Y-m-d H:i:s';
const META_KEY    = 'expiration_date';
const DATE_PATTERN = '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/';

/**
 * 1. CORE LOGIC & REGISTRATION
 */
add_action('init', function () {
    register_post_meta('post', META_KEY, [
        'show_in_rest'      => true,
        'single'            => true,
        'type'              => 'string',
        'sanitize_callback' => __NAMESPACE__ . '\\sanitizeExpirationDate',
        'auth_callback'     => fn() => current_user_can('edit_posts'),
    ]);
    
    register_rest_field('post', 'is_expired', [
        'get_callback' => __NAMESPACE__ . '\\getIsExpiredRest',
        'schema'       => ['type' => 'boolean', 'context' => ['view', 'edit']],
    ]);
});

function sanitizeExpirationDate($value) {
    $sanitized = sanitize_text_field($value);
    if (!empty($sanitized) && preg_match(DATE_PATTERN, $sanitized)) {
        try {
            $date = new DateTime($sanitized, wp_timezone());
            return ($date->format(DATE_FORMAT) === $sanitized) ? $sanitized : '';
        } catch (\Exception $e) {
            // Error handling for invalid date objects
            return '';
        }
    }
    return '';
}

function checkIfExpired($dateString) {
    try {
        $tz = wp_timezone();
        return new DateTime($dateString, $tz) < new DateTime('now', $tz);
    } catch (\Exception $e) {
        return false;
    }
}

function getIsExpiredRest($object) {
    $date = get_post_meta($object['id'], META_KEY, true);
    return !empty($date) && checkIfExpired($date);
}

/**
 * 2. LOGGING SYSTEM
 */
function peuLog($msg) {
    $logDir = WP_CONTENT_DIR . '/peu-logs';
    if (!file_exists($logDir)) {
        mkdir($logDir, 0755, true);
        file_put_contents($logDir . '/.htaccess', 'deny from all');
    }
    file_put_contents($logDir . '/peu.log', '[' . date('Y-m-d H:i:s') . '] ' . $msg . "\n", FILE_APPEND);
}

/**
 * 3. ADMIN UI & SETTINGS
 */
if (is_admin()) {
    // Add Meta Box
    add_action('add_meta_boxes', function () {
        add_meta_box('peu_box', 'Post Expiration', __NAMESPACE__ . '\\renderMetaBox', 'post', 'side');
    });

    // Save Meta Box
    add_action('save_post', function ($postId) {
        if (!isset($_POST['peu_nonce']) || !wp_verify_nonce($_POST['peu_nonce'], 'peu_save')) {
            return;
        }
        if (!current_user_can('edit_post', $postId) || (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE)) {
            return;
        }

        $value = sanitizeExpirationDate($_POST['peu_expiration_date'] ?? '');
        if ($value) {
            update_post_meta($postId, META_KEY, $value);
        } else {
            delete_post_meta($postId, META_KEY);
        }
    });

    // Dashboard Columns
    add_filter('manage_post_posts_columns', function ($columns) {
        $columns['expiration_date_col'] = 'Expiration Date';
        return $columns;
    });

    add_action('manage_post_posts_custom_column', function ($column, $postId) {
        if ($column === 'expiration_date_col') {
            $date = get_post_meta($postId, META_KEY, true);
            if (!$date) {
                echo '<span style="color: #999;">—</span>';
                return;
            }
            $isExpired = checkIfExpired($date);
            $style = $isExpired ? 'color: #dc3232; font-weight: bold;' : 'color: #46b450;';
            echo '<span style="' . esc_attr($style) . '">' . esc_html($date) . ($isExpired ? ' (Expired)' : '') . '</span>';
        }
    }, 10, 2);

    // Sorting
    add_filter('manage_edit-post_sortable_columns', function ($columns) {
        $columns['expiration_date_col'] = META_KEY;
        return $columns;
    });

    // Settings Page
    add_action('admin_menu', function() {
        add_options_page('Post Expiration Settings', 'Post Expiration', 'manage_options', 'peu-settings', __NAMESPACE__ . '\\renderSettingsPage');
    });

    add_action('admin_init', function() {
        register_setting('peu_settings_group', 'peu_interval_min', ['sanitize_callback' => 'absint', 'default' => 1]);
        add_settings_section('peu_main_section', 'Automation Settings', null, 'peu-settings');
        add_settings_field('peu_interval_field', 'Check Interval (Minutes)', __NAMESPACE__ . '\\peuFieldHtml', 'peu-settings', 'peu_main_section');
    });
}

function renderMetaBox($post) {
    wp_nonce_field('peu_save', 'peu_nonce');
    $value = get_post_meta($post->ID, META_KEY, true);
    $isExpired = !empty($value) && checkIfExpired($value);
    ?>
    <p>
        <label for="peu_expiration_date">Date (YYYY-MM-DD HH:MM:SS):</label>
        <input type="text" id="peu_expiration_date" name="peu_expiration_date" value="<?php echo esc_attr($value); ?>" class="widefat" placeholder="2026-01-21 12:00:00">
    </p>
    <?php if ($isExpired) {
        echo '<p style="color:#dc3232; font-weight:bold;">⚠️ Expired</p>';
    } elseif ($value) {
        echo '<p style="color:#46b450;">✓ Active</p>';
    }
}

function peuFieldHtml() {
    $val = get_option('peu_interval_min', 1);
    echo "<input type='number' name='peu_interval_min' value='" . esc_attr($val) . "' min='1' />";
}

function renderSettingsPage() {
    ?>
    <div class="wrap">
        <h1>Post Expiration Ultimate Settings</h1>
        <form action="options.php" method="POST">
            <?php settings_fields('peu_settings_group'); do_settings_sections('peu-settings'); submit_button(); ?>
        </form>
    </div>
    <?php
}

/**
 * 4. CRON LOGIC & CLEANUP
 */
add_filter('cron_schedules', function($schedules) {
    $min = (int)get_option('peu_interval_min', 1);
    $schedules['peu_custom_interval'] = ['interval' => $min * 60, 'display' => "Every $min Minutes"];
    return $schedules;
});

add_action('update_option_peu_interval_min', function() {
    wp_clear_scheduled_hook('check_post_expiration_event');
    wp_schedule_event(time(), 'peu_custom_interval', 'check_post_expiration_event');
});

register_activation_hook(__FILE__, function() {
    if (!wp_next_scheduled('check_post_expiration_event')) {
        wp_schedule_event(time(), 'peu_custom_interval', 'check_post_expiration_event');
    }
});

register_deactivation_hook(__FILE__, function() {
    wp_clear_scheduled_hook('check_post_expiration_event');
});

add_action('check_post_expiration_event', function () {
    $query = new WP_Query([
        'post_type'      => 'post',
        'post_status'    => 'publish',
        'posts_per_page' => 30,
        'meta_query'     => [['key' => META_KEY, 'value' => current_time('mysql'), 'compare' => '<=', 'type' => 'DATETIME']],
        'fields'         => 'ids',
        'no_found_rows'  => true,
    ]);

    if (empty($query->posts)) {
        return;
    }

    foreach ($query->posts as $pid) {
        wp_trash_post($pid);
        peuLog("Trashed post ID: $pid");
        // Purge caches
        if (has_action('litespeed_purge_post')) {
            do_action('litespeed_purge_post', $pid);
        }
        if (function_exists('wpfc_clear_post_cache_by_id')) {
            wpfc_clear_post_cache_by_id($pid);
        }
    }
});

/**
 * 5. ATTACHMENT CLEANUP
 */
add_action('before_delete_post', function($postId) {
    $post = get_post($postId);
    if (!$post || $post->post_type !== 'post') {
        return;
    }

    $attachments = get_children(['post_parent' => $postId, 'post_type' => 'attachment', 'fields' => 'ids']);
    if ($attachments) {
        foreach ($attachments as $attId) {
            wp_delete_attachment($attId, true);
            peuLog("Deleted attachment $attId for post $postId");
        }
    }
});
