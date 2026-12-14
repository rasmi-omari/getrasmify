<?php

declare(strict_types=1);

namespace Rasmify\WordPress;

defined('ABSPATH') || exit;

final class MediaActions
{
    public const CRON_HOOK = 'rasmify_process_attachment';

    private const INPUT_TYPES = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];
    private const EXTENSIONS = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
    private const MAX_ATTEMPTS = 5;

    public function __construct(private readonly Plugin $plugin)
    {
    }

    /**
     * @param array<string, string> $actions
     * @return array<string, string>
     */
    public function addRowAction(array $actions, \WP_Post $post): array
    {
        if (in_array($post->post_mime_type, self::INPUT_TYPES, true) && self::allowed($post->ID)) {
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
            $new = $this->process($id);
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
            if (self::allowed($id) && wp_schedule_single_event(time(), self::CRON_HOOK, [$id, 1])) {
                $queued++;
            }
        }
        /* translators: %d: number of images */
        $message = _n('%d image queued.', '%d images queued.', $queued, 'rasmify-for-wordpress');
        $this->plugin->flash('info', sprintf($message, $queued));
        return $redirect;
    }

    public function processQueued(int $id, int $attempt): void
    {
        try {
            $this->process($id);
        } catch (ApiException $e) {
            if ($e->canBeRequeued() && $attempt < self::MAX_ATTEMPTS) {
                $delay = max(MINUTE_IN_SECONDS, $e->retryAfter ?? 0);
                wp_schedule_single_event(time() + $delay, self::CRON_HOOK, [$id, $attempt + 1]);
                return;
            }
            $this->recordError($id, $e);
        } catch (\RuntimeException $e) {
            $this->recordError($id, $e);
        }
    }

    private function recordError(int $id, \RuntimeException $e): void
    {
        update_option('rasmify_last_error', sprintf('#%d: %s', $id, $e->getMessage()), false);
    }

    /**
     * Returns the ID of the new attachment.
     *
     * @throws \RuntimeException
     */
    private function process(int $id): int
    {
        $client = $this->plugin->client()
            ?? throw new \RuntimeException(__('Add your API key under Settings > Rasmify first.', 'rasmify-for-wordpress'));

        $path = get_attached_file($id);
        $type = (string) get_post_mime_type($id);
        if (!is_string($path) || !is_readable($path) || !in_array($type, self::INPUT_TYPES, true)) {
            throw new \RuntimeException(__('That file is missing or is not a JPEG, PNG, WebP or GIF image.', 'rasmify-for-wordpress'));
        }
        if (filesize($path) > ApiClient::MAX_IMAGE_BYTES) {
            throw new \RuntimeException(__('That image is larger than the 20 MB API limit.', 'rasmify-for-wordpress'));
        }

        $settings = $this->plugin->settings();
        try {
            $result = $client->process((string) file_get_contents($path), $type, $settings['op'], $settings['quality']);
        } catch (ApiException $e) {
            if ($e->outOfCredits()) {
                update_option('rasmify_out_of_credits', 1, false);
            }
            throw $e;
        }
        delete_option('rasmify_out_of_credits');

        return $this->attach($id, $path, $this->fetch($client, $result['url']));
    }

    private function fetch(ApiClient $client, string $url): string
    {
        try {
            return $client->download($url);
        } catch (ApiException $e) {
            // Already charged. Drop the status so the queue does not process the image a second time.
            /* translators: 1: error message, 2: download link */
            $message = __('%1$s The result is kept for 7 days at %2$s', 'rasmify-for-wordpress');
            throw new \RuntimeException(sprintf($message, $e->getMessage(), $url), 0, $e);
        }
    }

    private function attach(int $sourceId, string $sourcePath, string $bytes): int
    {
        $info = @getimagesizefromstring($bytes);
        $extension = self::EXTENSIONS[$info['mime'] ?? ''] ?? null;
        if ($info === false || $extension === null) {
            throw new \RuntimeException(__('GetRasmify returned something that is not an image.', 'rasmify-for-wordpress'));
        }

        $upload = wp_upload_bits(pathinfo($sourcePath, PATHINFO_FILENAME) . '.' . $extension, null, $bytes);
        if ($upload['error'] !== false) {
            throw new \RuntimeException($upload['error']);
        }

        $id = wp_insert_attachment([
            'post_title' => get_the_title($sourceId),
            'post_mime_type' => $info['mime'],
            'post_author' => (int) get_post_field('post_author', $sourceId),
            'post_parent' => (int) wp_get_post_parent_id($sourceId),
        ], $upload['file'], 0, true);
        if (is_wp_error($id)) {
            throw new \RuntimeException($id->get_error_message());
        }

        require_once ABSPATH . 'wp-admin/includes/image.php';
        wp_update_attachment_metadata($id, wp_generate_attachment_metadata($id, $upload['file']));
        $alt = get_post_meta($sourceId, '_wp_attachment_image_alt', true);
        if (is_string($alt) && $alt !== '') {
            update_post_meta($id, '_wp_attachment_image_alt', wp_slash($alt));
        }
        return $id;
    }

    private static function allowed(int $id): bool
    {
        return $id > 0 && current_user_can('upload_files') && current_user_can('edit_post', $id);
    }
}
