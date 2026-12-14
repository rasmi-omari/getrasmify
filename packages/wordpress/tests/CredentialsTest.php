<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Rasmify\WordPress\Plugin;
use Rasmify\WordPress\SettingsPage;

final class CredentialsTest extends PluginTestCase
{
    public function testTheStoredOptionIsEncrypted(): void
    {
        $credentials = (new Plugin())->credentials();
        self::assertNull($credentials->key());
        $credentials->save(self::KEY);
        self::assertStringNotContainsString(self::KEY, Site::$options['rasmify_api_key']);
        self::assertSame(self::KEY, $credentials->key());
    }

    public function testSettingsScreenSurvivesASaltRotationAndAcceptsANewKey(): void
    {
        $plugin = new Plugin();
        $plugin->credentials()->save(self::KEY);
        Site::$salt = 'auth-key-two' . 'auth-salt-two';

        self::assertStringContainsString('security salts of this site changed', $this->renderSettings($plugin));

        $plugin->credentials()->save(self::KEY);
        self::assertSame(self::KEY, $plugin->credentials()->key());
        self::assertStringNotContainsString('salts', $this->renderSettings($plugin));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testTheConstantWinsAndLocksTheField(): void
    {
        $plugin = new Plugin();
        $plugin->credentials()->save('rsm_test_key_saved');
        define('RASMIFY_API_KEY', 'rsm_test_key_constant');

        self::assertSame('rsm_test_key_constant', $plugin->credentials()->key());
        $html = $this->renderSettings($plugin);
        self::assertMatchesRegularExpression('/name="api_key"[^>]*disabled/s', $html);
        self::assertStringNotContainsString('rsm_test_key', $html);

        $before = Site::$options['rasmify_api_key'];
        $_POST = ['api_key' => 'rsm_test_key_posted', 'op' => 'webp', 'quality' => '80'];
        self::halt([new SettingsPage($plugin), 'save']);
        self::assertSame($before, Site::$options['rasmify_api_key']);
        self::assertSame([], Site::$requests);
    }

    private function renderSettings(Plugin $plugin): string
    {
        ob_start();
        (new SettingsPage($plugin))->render();
        return (string) ob_get_clean();
    }
}
