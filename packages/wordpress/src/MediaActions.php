<?php

declare(strict_types=1);

namespace Rasmify\WordPress;

defined('ABSPATH') || exit;

final class MediaActions
{
    public function __construct(
        private readonly Plugin $plugin,
        private readonly Processor $processor,
        private readonly AsyncQueue $queue,
    ) {
    }

    /**
     * @param array<string, string> $actions
     * @return array<string, string>
     */
    public function addRowAction(array $actions, \WP_Post $post): array
    {
        if (in_array($post->post_mime_type, Processor::INPUT_TYPES, true) && self::allowed($post->ID)) {
            $url = wp_nonce_url(
                admin_url('admin-post.php?action=rasmify_process&attachment=' . $post->ID),
                'rasmify_process_' . $post->ID
            );
            $actions['rasmify'] = sprintf(
                '<a href="%s">%s</a>',
                esc_url($url),
                esc_html__('Process with Rasmify', 'rasmify-for-wordpress')
            );
        }
        return $actions;
    }

    /**
     * @param array<string, string> $actions
     * @return array<string, string>
     */
    public function addBulkAction(array $actions): array
    {
        $actions['rasmify'] = __('Process with Rasmify', 'rasmify-for-wordpress');
        return $actions;
    }

    public function handleRowAction(): void
    {
        $id = absint($_GET['attachment'] ?? 0);
        check_admin_referer('rasmify_process_' . $id);
        if (!self::allowed($id)) {
            wp_die(esc_html__('You are not allowed to process this file.', 'rasmify-for-wordpress'), '', 403);
        }

        try {
            $new = $this->processor->process($id);
            /* translators: %s: file name */
            $message = sprintf(__('Created %s.', 'rasmify-for-wordpress'), basename((string) get_attached_file($new)));
            $this->plugin->flash('success', $message);
        } catch (\RuntimeException $e) {
            $this->plugin->flash('error', $e->getMessage());
        }
        wp_safe_redirect(admin_url('upload.php'));
        exit;
    }

    /**
     * Core verifies the bulk-media nonce before this filter runs.
     *
     * @param list<int|string> $ids
     */
    public function handleBulkAction(string $redirect, string $action, array $ids): string
    {
        if ($action !== 'rasmify') {
            return $redirect;
        }
        $queued = 0;
        foreach (array_map('absint', $ids) as $id) {
            if (self::allowed($id) && $this->queue->push($id)) {
                $queued++;
            }
        }
        /* translators: %d: number of images */
        $message = _n('%d image queued.', '%d images queued.', $queued, 'rasmify-for-wordpress');
        $this->plugin->flash('info', trim(sprintf($message, $queued) . ' ' . AsyncQueue::fallbackNotice()));
        return $redirect;
    }

    private static function allowed(int $id): bool
    {
        return $id > 0 && current_user_can('upload_files') && current_user_can('edit_post', $id);
    }
}
