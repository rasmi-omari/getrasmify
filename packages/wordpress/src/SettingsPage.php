<?php

declare(strict_types=1);

namespace Rasmify\WordPress;

defined('ABSPATH') || exit;

final class SettingsPage
{
    public const SCREEN_ID = 'settings_page_rasmify';

    public function __construct(private readonly Plugin $plugin)
    {
    }

    public function addPage(): void
    {
        add_options_page('Rasmify', 'Rasmify', 'manage_options', 'rasmify', [$this, 'render']);
    }

    public function save(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You are not allowed to change these settings.', 'rasmify-for-wordpress'), '', 403);
        }
        check_admin_referer('rasmify_save');

        update_option('rasmify_settings', [
            'op' => sanitize_key(self::field('op')),
            'quality' => max(1, min(100, absint(self::field('quality')))),
        ], false);

        [$type, $message] = $this->saveKey();
        $this->plugin->flash($type, $message);
        wp_safe_redirect(admin_url('options-general.php?page=rasmify'));
        exit;
    }

    /** @return array{string, string} */
    private function saveKey(): array
    {
        $credentials = $this->plugin->credentials();
        $saved = ['success', __('Settings saved.', 'rasmify-for-wordpress')];

        if ($credentials->fromConstant()) {
            return $saved;
        }
        if (self::field('forget_key') !== '') {
            $credentials->forget();
            return ['success', __('API key removed.', 'rasmify-for-wordpress')];
        }
        $key = sanitize_text_field(self::field('api_key'));
        if ($key === '') {
            return $saved;
        }

        try {
            $account = $this->plugin->client($key)?->verifyKey();
        } catch (ApiException $e) {
            if ($e->status === 401) {
                return ['error', __('GetRasmify rejected that API key. Nothing was changed.', 'rasmify-for-wordpress')];
            }
            $credentials->save($key);
            /* translators: %s: error message */
            return ['warning', sprintf(__('Key saved but not verified: %s', 'rasmify-for-wordpress'), $e->getMessage())];
        }

        $credentials->save($key);
        $credits = $account['credits_remaining'] ?? 0.0;
        if ($credits > 0) {
            delete_option('rasmify_out_of_credits');
        }
        /* translators: %s: number of credits */
        return ['success', sprintf(__('Connected. %s credits remaining.', 'rasmify-for-wordpress'), number_format_i18n($credits, 2))];
    }

    public function render(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }
        $settings = $this->plugin->settings();
        $credentials = $this->plugin->credentials();
        $locked = $credentials->fromConstant();
        $problem = '';
        $hasKey = false;
        try {
            $hasKey = $credentials->key() !== null;
        } catch (VaultException $e) {
            $problem = $e->saltsChanged
                ? __('The security salts of this site changed, so the saved key can no longer be read. Enter it again.', 'rasmify-for-wordpress')
                : __('The saved key is damaged. Enter it again.', 'rasmify-for-wordpress');
        }
        $labels = [
            'webp' => __('Convert to WebP', 'rasmify-for-wordpress'),
            'compress' => __('Compress to JPEG', 'rasmify-for-wordpress'),
            'clean' => __('Strip metadata', 'rasmify-for-wordpress'),
            'bg' => __('Replace background with white', 'rasmify-for-wordpress'),
        ];
        $lastError = get_option('rasmify_last_error', '');
        ?>
        <div class="wrap">
            <h1>Rasmify</h1>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="rasmify_save">
                <?php wp_nonce_field('rasmify_save'); ?>
                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row"><label for="rasmify-key"><?php esc_html_e('API key', 'rasmify-for-wordpress'); ?></label></th>
                        <td>
                            <input id="rasmify-key" class="regular-text" type="password" name="api_key" autocomplete="off"
                                placeholder="<?php echo $locked || $hasKey ? '••••••••••••' : ''; ?>" <?php disabled($locked); ?>>
                            <p class="description">
                                <?php if ($locked) : ?>
                                    <?php esc_html_e('Set by RASMIFY_API_KEY in wp-config.php.', 'rasmify-for-wordpress'); ?>
                                <?php else : ?>
                                    <a href="<?php echo esc_url(Plugin::KEYS_URL); ?>" target="_blank" rel="noopener"><?php esc_html_e('Create a key on getrasmify.com', 'rasmify-for-wordpress'); ?></a>
                                <?php endif; ?>
                            </p>
                            <?php if ($problem !== '') : ?>
                                <p class="notice notice-error inline"><?php echo esc_html($problem); ?></p>
                            <?php endif; ?>
                            <?php if ($hasKey && !$locked) : ?>
                                <label><input type="checkbox" name="forget_key" value="1"> <?php esc_html_e('Remove the saved key', 'rasmify-for-wordpress'); ?></label>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="rasmify-op"><?php esc_html_e('Media Library action', 'rasmify-for-wordpress'); ?></label></th>
                        <td>
                            <select id="rasmify-op" name="op">
                                <?php foreach ($labels as $op => $label) : ?>
                                    <option value="<?php echo esc_attr($op); ?>" <?php selected($settings['op'], $op); ?>><?php echo esc_html($label); ?></option>
                                <?php endforeach; ?>
                            </select>
                            <p class="description"><?php esc_html_e('Results are added as new files. Originals are never changed.', 'rasmify-for-wordpress'); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="rasmify-quality"><?php esc_html_e('Quality', 'rasmify-for-wordpress'); ?></label></th>
                        <td><input id="rasmify-quality" class="small-text" type="number" name="quality" min="1" max="100" value="<?php echo esc_attr((string) $settings['quality']); ?>"></td>
                    </tr>
                </table>
                <?php submit_button(); ?>
            </form>
            <?php if (is_string($lastError) && $lastError !== '') : ?>
                <p><?php esc_html_e('Last background error:', 'rasmify-for-wordpress'); ?> <code><?php echo esc_html($lastError); ?></code></p>
            <?php endif; ?>
        </div>
        <?php
    }

    private static function field(string $name): string
    {
        // save() has already checked the nonce.
        $value = wp_unslash($_POST[$name] ?? ''); // phpcs:ignore WordPress.Security.NonceVerification.Missing
        return is_string($value) ? $value : '';
    }
}
