<?php

declare(strict_types=1);

namespace Rasmify\WordPress;

defined('ABSPATH') || exit;

final class Plugin
{
    public const OPERATIONS = ['webp', 'compress', 'clean', 'bg'];
    public const TOP_UP_URL = 'https://getrasmify.com/developers/pricing/';
    public const KEYS_URL = 'https://getrasmify.com/account/api-keys/';

    private const DEFAULTS = ['op' => 'webp', 'quality' => 82];

    public function register(): void
    {
        $settings = new SettingsPage($this);
        $processor = new Processor($this);
        $queue = new AsyncQueue($processor);
        $media = new MediaActions($this, $processor, $queue);

        add_action('admin_menu', [$settings, 'addPage']);
        add_action('admin_post_rasmify_save', [$settings, 'save']);
        add_action('admin_notices', [$this, 'renderNotices']);

        add_filter('media_row_actions', [$media, 'addRowAction'], 10, 2);
        add_filter('bulk_actions-upload', [$media, 'addBulkAction']);
        add_filter('handle_bulk_actions-upload', [$media, 'handleBulkAction'], 10, 3);
        add_action('admin_post_rasmify_process', [$media, 'handleRowAction']);
        add_action(AsyncQueue::ACTION_HOOK, [$queue, 'run'], 10, 3);
        add_action(AsyncQueue::CRON_HOOK, [$queue, 'runFromCron'], 10, 3);

        if (defined('WP_CLI') && WP_CLI) {
            \WP_CLI::add_command('rasmify', new CliCommand($this, $processor, $queue));
        }
    }

    public function credentials(): Credentials
    {
        return new Credentials(new KeyVault(wp_salt('auth')));
    }

    /** @throws VaultException */
    public function client(?string $key = null): ?ApiClient
    {
        $key ??= $this->credentials()->key();
        if ($key === null) {
            return null;
        }
        return new ApiClient($key, (string) apply_filters('rasmify_base_url', ApiClient::BASE_URL));
    }

    /** @return array{op: string, quality: int} */
    public function settings(): array
    {
        $saved = get_option('rasmify_settings', []);
        $saved = (is_array($saved) ? $saved : []) + self::DEFAULTS;
        return [
            'op' => in_array($saved['op'], self::OPERATIONS, true) ? $saved['op'] : self::DEFAULTS['op'],
            'quality' => max(1, min(100, (int) $saved['quality'])),
        ];
    }

    public function flash(string $type, string $message): void
    {
        set_transient('rasmify_flash_' . get_current_user_id(), [$type, $message], MINUTE_IN_SECONDS);
    }

    public function renderNotices(): void
    {
        $key = 'rasmify_flash_' . get_current_user_id();
        $flash = get_transient($key);
        if (is_array($flash)) {
            delete_transient($key);
            wp_admin_notice(esc_html($flash[1]), ['type' => $flash[0], 'dismissible' => true]);
        }

        $screen = get_current_screen();
        $relevant = $screen !== null && in_array($screen->id, ['upload', SettingsPage::SCREEN_ID], true);
        if ($relevant && get_option('rasmify_out_of_credits') && current_user_can('upload_files')) {
            $message = sprintf(
                '%s <a href="%s" target="_blank" rel="noopener">%s</a>',
                esc_html__('Your GetRasmify account is out of credits, so images are not being processed.', 'rasmify-for-wordpress'),
                esc_url(self::TOP_UP_URL),
                esc_html__('Add credits', 'rasmify-for-wordpress')
            );
            wp_admin_notice($message, ['type' => 'warning', 'dismissible' => true]);
        }
    }
}
