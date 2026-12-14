<?php

declare(strict_types=1);

namespace Rasmify\WordPress;

defined('ABSPATH') || exit;

/** Runs the configured operation on one attachment and saves the result as a new attachment. */
final class Processor
{
    public const INPUT_TYPES = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];

    // Followed by the operation. Holds the ID of the attachment that operation produced.
    public const DONE_META = '_rasmify_done_';
    public const SOURCE_META = '_rasmify_source';
    public const QUEUED_META = '_rasmify_queued';

    // After this long without a result, a queued image may be queued again.
    public const QUEUE_LOCK = 15 * MINUTE_IN_SECONDS;

    private const EXTENSIONS = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

    public function __construct(private readonly Plugin $plugin)
    {
    }

    /**
     * Returns the ID of the new attachment.
     *
     * @throws \RuntimeException
     */
    public function process(int $id, ?string $idempotencyKey = null): int
    {
        $client = $this->plugin->client()
            ?? throw new \RuntimeException(__('Add your API key under Settings > Rasmify first.', 'rasmify-for-wordpress'));

        [$path, $type] = $this->source($id);
        $settings = $this->plugin->settings();
        try {
            $result = $client->process((string) file_get_contents($path), $type, $settings['op'], $settings['quality'], $idempotencyKey);
        } catch (ApiException $e) {
            if ($e->outOfCredits()) {
                update_option('rasmify_out_of_credits', 1, false);
            }
            throw $e;
        }
        delete_option('rasmify_out_of_credits');

        $new = $this->attach($id, $path, $this->fetch($client, $result['url']));
        update_post_meta($id, self::DONE_META . $settings['op'], $new);
        update_post_meta($new, self::SOURCE_META, $id);
        return $new;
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
        try {
            wp_update_attachment_metadata($id, wp_generate_attachment_metadata($id, $upload['file']));
        } catch (\Throwable $e) {
            // The image is paid for and saved. Failing here would get it processed and charged again.
            /* translators: 1: attachment ID, 2: error message */
            $message = __('#%1$d was saved without thumbnails: %2$s', 'rasmify-for-wordpress');
            update_option('rasmify_last_error', sprintf($message, $id, $e->getMessage()), false);
        }
        $alt = get_post_meta($sourceId, '_wp_attachment_image_alt', true);
        if (is_string($alt) && $alt !== '') {
            update_post_meta($id, '_wp_attachment_image_alt', wp_slash($alt));
        }
        return $id;
    }

    public function isDone(int $id): bool
    {
        return get_post_meta($id, self::DONE_META . $this->plugin->settings()['op'], true) !== '';
    }

    /**
     * Images the configured operation has not been run on. Leaves out files this plugin
     * created and anything still inside QUEUE_LOCK.
     *
     * @return list<int>
     */
    public function pending(int $limit = -1): array
    {
        $op = $this->plugin->settings()['op'];
        $types = $op === 'webp' ? array_diff(self::INPUT_TYPES, ['image/webp']) : self::INPUT_TYPES;
        return get_posts([
            'post_type' => 'attachment',
            'post_status' => 'inherit',
            'post_mime_type' => implode(',', $types),
            'posts_per_page' => $limit,
            'fields' => 'ids',
            'orderby' => 'ID',
            'order' => 'ASC',
            'meta_query' => [
                ['key' => self::DONE_META . $op, 'compare' => 'NOT EXISTS'],
                ['key' => self::SOURCE_META, 'compare' => 'NOT EXISTS'],
                [
                    'relation' => 'OR',
                    ['key' => self::QUEUED_META, 'compare' => 'NOT EXISTS'],
                    ['key' => self::QUEUED_META, 'compare' => '<', 'value' => time() - self::QUEUE_LOCK, 'type' => 'NUMERIC'],
                ],
            ],
        ]);
    }

    /**
     * @return array{string, string} Path and MIME type.
     * @throws \RuntimeException
     */
    public function source(int $id): array
    {
        $path = get_attached_file($id);
        $type = (string) get_post_mime_type($id);
        if (!is_string($path) || !is_readable($path) || !in_array($type, self::INPUT_TYPES, true)) {
            throw new \RuntimeException(__('That file is missing or is not a JPEG, PNG, WebP or GIF image.', 'rasmify-for-wordpress'));
        }
        $size = (int) filesize($path);
        if ($size === 0) {
            throw new \RuntimeException(__('That file is empty.', 'rasmify-for-wordpress'));
        }
        if ($size > ApiClient::MAX_IMAGE_BYTES) {
            throw new \RuntimeException(__('That image is larger than the 20 MB API limit.', 'rasmify-for-wordpress'));
        }
        return [$path, $type];
    }
}
