<?php

declare(strict_types=1);

use Rasmify\WordPress\ApiClient;

final class PackagingTest extends PluginTestCase
{
    private const ROOT = __DIR__ . '/..';

    public function testTheZippedPluginBootsWithoutComposer(): void
    {
        $zipPath = Site::$uploads . '/plugin.zip';
        exec('sh ' . escapeshellarg(self::ROOT . '/scripts/package.sh') . ' ' . escapeshellarg($zipPath) . ' 2>&1', $log, $status);
        self::assertSame(0, $status, implode("\n", $log));

        $zip = new ZipArchive();
        self::assertTrue($zip->open($zipPath, ZipArchive::CHECKCONS));
        $names = array_map($zip->getNameIndex(...), range(0, $zip->numFiles - 1));
        self::assertContains('rasmify-for-wordpress/rasmify-for-wordpress.php', $names);
        self::assertContains('rasmify-for-wordpress/uninstall.php', $names);
        self::assertSame([], preg_grep('#/(vendor|tests|scripts|composer|phpstan|phpunit)#', $names));

        $target = sys_get_temp_dir() . '/rasmify-boot-' . bin2hex(random_bytes(6));
        $zip->extractTo($target);
        $script = sprintf(
            'require %s; require %s; echo count(Site::$hooks), class_exists("Rasmify\\\\WordPress\\\\KeyVault") ? " ok" : " missing";',
            var_export(__DIR__ . '/wp-shim.php', true),
            var_export($target . '/rasmify-for-wordpress/rasmify-for-wordpress.php', true)
        );
        $output = exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=1 -r ' . escapeshellarg($script));
        exec('rm -rf ' . escapeshellarg($target));
        self::assertSame('8 ok', $output);
    }

    public function testVersionsAgree(): void
    {
        $header = (string) file_get_contents(self::ROOT . '/rasmify-for-wordpress.php');
        self::assertMatchesRegularExpression('/^ \* Version:\s+' . preg_quote(ApiClient::VERSION, '/') . '$/m', $header);
    }

    public function testUninstallRemovesEverythingItStored(): void
    {
        Site::$options = [
            'rasmify_api_key' => 'x',
            'rasmify_settings' => [],
            'rasmify_out_of_credits' => 1,
            'rasmify_last_error' => 'x',
            'blogname' => 'Shop',
        ];
        Site::$events = [[time(), 'rasmify_process_attachment', [12, 1]], [time(), 'wp_version_check', []]];
        if (!defined('WP_UNINSTALL_PLUGIN')) {
            define('WP_UNINSTALL_PLUGIN', 'rasmify-for-wordpress/rasmify-for-wordpress.php');
        }
        require self::ROOT . '/uninstall.php';
        self::assertSame(['blogname' => 'Shop'], Site::$options);
        self::assertCount(1, Site::$events);
    }
}
