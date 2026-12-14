<?php

declare(strict_types=1);

defined('WP_UNINSTALL_PLUGIN') || exit;

$rasmify_cleanup = static function (): void {
    foreach (['rasmify_api_key', 'rasmify_settings', 'rasmify_out_of_credits', 'rasmify_last_error'] as $option) {
        delete_option($option);
    }
    wp_unschedule_hook('rasmify_process_attachment');
    if (function_exists('as_unschedule_all_actions')) {
        as_unschedule_all_actions('rasmify_process_attachment_async');
    }
    foreach (['source', 'queued', 'done_webp', 'done_compress', 'done_clean', 'done_bg'] as $meta) {
        delete_post_meta_by_key('_rasmify_' . $meta);
    }
};

if (is_multisite()) {
    foreach (get_sites(['fields' => 'ids', 'number' => 0]) as $rasmify_site) {
        switch_to_blog($rasmify_site);
        $rasmify_cleanup();
        restore_current_blog();
    }
} else {
    $rasmify_cleanup();
}
