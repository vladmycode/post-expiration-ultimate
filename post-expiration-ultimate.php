<?php
/**
 * Plugin Name: Post Expiration Ultimate
 * Description: Enterprise-grade post expiration toolkit. Features high-performance
 *              batch processing, intelligent media cleanup, real-time log monitoring,
 *              and granular control over automation schedules.
 * Version:     1.0.1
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

const DATE_FORMAT = 'Y-m-d H:i:s';
const META_KEY    = 'expiration_date';
const DATE_PATTERN = '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/';
const LOG_DIR     = WP_CONTENT_DIR . '/peu-logs';
const LOG_FILE    = LOG_DIR . '/peu.log';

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
        'validate_callback' => __NAMESPACE__ . '\\validateRestExpirationDate',
    ]);
    
    register_rest_field('post', 'is_expired', [
        'get_callback' => __NAMESPACE__ . '\\getIsExpiredRest',
        'schema'       => ['type' => 'boolean', 'context' => ['view', 'edit']],
    ]);
});

function validateRestExpirationDate($value) {
    if (empty($value)) {
        return true;
    }

    $error = null;
    if (!preg_match(DATE_PATTERN, $value)) {
        $error = new WP_Error('rest_invalid_date', 'Format must be YYYY-MM-DD HH:MM:SS', ['status' => 400]);
    } else {
        try {
            $date = new DateTime($value, wp_timezone());
            if ($date->format(DATE_FORMAT) !== $value) {
                $error = new WP_Error('rest_invalid_date', 'Invalid calendar date.', ['status' => 400]);
            }
        } catch (\Exception $e) {
            $error = new WP_Error('rest_invalid_date', 'Invalid date object.', ['status' => 400]);
        }
    }
    return $error ?? true;
}

function sanitizeExpirationDate($value) {
    $sanitized = sanitize_text_field($value);
    if (!empty($sanitized) && preg_match(DATE_PATTERN, $sanitized)) {
        try {
            $date = new DateTime($sanitized, wp_timezone());
            return ($date->format(DATE_FORMAT) === $sanitized) ? $sanitized : '';
        } catch (\Exception $e) {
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
    if (!file_exists(LOG_DIR)) {
        mkdir(LOG_DIR, 0755, true);
        file_put_contents(LOG_DIR . '/.htaccess', 'deny from all');
    }
    file_put_contents(LOG_FILE, '[' . current_time('mysql') . '] ' . $msg . "\n", FILE_APPEND);
}

function getLastLogLines($lines = 20) {
    if (!file_exists(LOG_FILE)) {
        return 'No logs found.';
    }
    $data = file(LOG_FILE);
    $data = array_slice($data, -$lines);
    return implode('', array_map('esc_html', $data));
}

/**
 * 3. PROCESSOR
 */
function processExpiredPosts() {
    $batchSize = (int)get_option('peu_batch_size', 30);
    $count = 0;

    $query = new WP_Query([
        'post_type'      => 'post',
        'post_status'    => 'publish',
        'posts_per_page' => $batchSize,
        'meta_query'     => [['key' => META_KEY, 'value' => current_time('mysql'), 'compare' => '<=', 'type' => 'DATETIME']],
        'fields'         => 'ids',
        'no_found_rows'  => true,
    ]);

    if (!empty($query->posts)) {
        foreach ($query->posts as $pid) {
            // Get title before trashing, limited to 50 chars
            $title = get_the_title($pid);
            $shortTitle = (mb_strlen($title) > 50) ? mb_substr($title, 0, 47) . '...' : $title;
            
            wp_trash_post($pid);
            peuLog("Trashed PID: $pid | Title: \"$shortTitle\"");
            
            if (has_action('litespeed_purge_post')) {
                do_action('litespeed_purge_post', $pid);
            }
            if (function_exists('wpfc_clear_post_cache_by_id')) {
                wpfc_clear_post_cache_by_id($pid);
            }
            
            $count++;
        }
    }
    return $count;
}

/**
 * 4. ADMIN UI & SETTINGS
 */
if (is_admin()) {
    add_action('admin_init', function() {
        if (isset($_POST['peu_clear_logs']) && check_admin_referer('peu_clear_logs_action')) {
            if (file_exists(LOG_FILE)) {
                unlink(LOG_FILE);
            }
            add_settings_error('peu_messages', 'peu_msg', 'Logs cleared.', 'updated');
        }
        
        if (isset($_POST['peu_run_now']) && check_admin_referer('peu_run_now_action')) {
            $processed = processExpiredPosts();
            add_settings_error('peu_messages', 'peu_msg', "Manual run complete. Processed $processed posts.", 'updated');
        }
    });

    add_action('add_meta_boxes', function () {
        add_meta_box('peu_box', 'Post Expiration', __NAMESPACE__ . '\\renderMetaBox', 'post', 'side');
    });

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

    add_action('admin_menu', function() {
        add_options_page('Post Expiration Settings', 'Post Expiration', 'manage_options', 'peu-settings', __NAMESPACE__ . '\\renderSettingsPage');
    });

    add_action('admin_init', function() {
        register_setting('peu_settings_group', 'peu_interval_min', ['sanitize_callback' => 'absint', 'default' => 1]);
        register_setting('peu_settings_group', 'peu_batch_size', ['sanitize_callback' => 'absint', 'default' => 30]);
        add_settings_section('peu_main_section', 'Automation Settings', null, 'peu-settings');
        add_settings_field('peu_interval_field', 'Check Interval (Minutes)', __NAMESPACE__ . '\\peuIntervalHtml', 'peu-settings', 'peu_main_section');
        add_settings_field('peu_batch_field', 'Batch Size', __NAMESPACE__ . '\\peuBatchHtml', 'peu-settings', 'peu_main_section');
    });
}

function renderMetaBox($post) {
    wp_nonce_field('peu_save', 'peu_nonce');
    $value = get_post_meta($post->ID, META_KEY, true);
    $isExpired = !empty($value) && checkIfExpired($value);
    echo '<p><label>Date (YYYY-MM-DD HH:MM:SS):</label><input type="text" name="peu_expiration_date" value="'.esc_attr($value).'" class="widefat"></p>';
    if ($isExpired) {
        echo '<p style="color:#dc3232; font-weight:bold;">⚠️ Expired</p>';
    }
}

function peuIntervalHtml() {
    echo "<input type='number' name='peu_interval_min' value='".esc_attr(get_option('peu_interval_min', 1))."' min='1' />";
}
function peuBatchHtml() {
    echo "<input type='number' name='peu_batch_size' value='".esc_attr(get_option('peu_batch_size', 30))."' min='1' max='500' />";
}

function renderSettingsPage() {
    settings_errors('peu_messages');
    ?>
    <div class="wrap">
        <h1>Post Expiration Ultimate Settings</h1>
        <form action="options.php" method="POST">
            <?php settings_fields('peu_settings_group'); do_settings_sections('peu-settings'); submit_button(); ?>
        </form>

        <hr />
        <h2>Actions</h2>
        <div style="display: flex; gap: 10px; margin-bottom: 20px;">
            <form method="POST">
                <?php wp_nonce_field('peu_run_now_action'); ?>
                <input type="submit" name="peu_run_now" class="button button-primary" value="Run Manual Cleanup Now">
            </form>
            <form method="POST">
                <?php wp_nonce_field('peu_clear_logs_action'); ?>
                <input type="submit" name="peu_clear_logs" class="button button-secondary" value="Clear Log File" onclick="return confirm('Clear logs?');">
            </form>
        </div>

        <h2>Recent Logs (Last 20)</h2>
        <div style="background: #23282d; color: #f0f0f1; padding: 15px; border-radius: 4px; font-family: monospace; max-height: 250px; overflow-y: auto;">
            <pre style="margin: 0; white-space: pre-wrap;"><?php echo getLastLogLines(20); ?></pre>
        </div>
    </div>
    <?php
}

/**
 * 5. CRON
 */
add_filter('cron_schedules', function($schedules) {
    $min = (int)get_option('peu_interval_min', 1);
    $schedules['peu_custom_interval'] = ['interval' => $min * 60, 'display' => "Every $min Min"];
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
    if (get_transient('peu_cron_lock')) {
        return;
    }
    set_transient('peu_cron_lock', true, 55);
    processExpiredPosts();
    delete_transient('peu_cron_lock');
});

/**
 * 6. ATTACHMENT CLEANUP
 */
function getUsedAttachments($attachmentIds, $excludePostId) {
    global $wpdb;
    if (empty($attachmentIds)) {
        return [];
    }
    $placeholders = implode(',', array_fill(0, count($attachmentIds), '%d'));
    $query = $wpdb->prepare("SELECT DISTINCT meta_value FROM $wpdb->postmeta WHERE meta_key = '_thumbnail_id' AND post_id != %d AND meta_value IN ($placeholders)", array_merge([$excludePostId], $attachmentIds));
    return $wpdb->get_col($query);
}

add_action('before_delete_post', function($postId) {
    if (get_post_type($postId) !== 'post') {
        return;
    }
    $attachments = get_children(['post_parent' => $postId, 'post_type' => 'attachment', 'fields' => 'ids']);
    if (!empty($attachments)) {
        $usedIds = getUsedAttachments($attachments, $postId);
        foreach ($attachments as $attId) {
            if (!in_array((string)$attId, $usedIds, true)) {
                wp_delete_attachment($attId, true);
                peuLog("Deleted attachment $attId for post $postId");
            } else {
                peuLog("Skipped attachment $attId - used elsewhere.");
            }
        }
    }
});
