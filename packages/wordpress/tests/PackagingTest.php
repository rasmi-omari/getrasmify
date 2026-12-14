<?php

declare(strict_types=1);

use Rasmify\WordPress\ApiClient;
use Rasmify\WordPress\CliCommand;
use Rasmify\WordPress\Plugin;
use Rasmify\WordPress\Processor;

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
        self::assertContains('rasmify-for-wordpress/readme.txt', $names);
        foreach (glob(self::ROOT . '/src/*.php') ?: [] as $file) {
            self::assertContains('rasmify-for-wordpress/src/' . basename($file), $names);
        }
        self::assertSame([], preg_grep('#/(vendor|tests|scripts|composer|phpstan|phpunit)#', $names));

        $target = sys_get_temp_dir() . '/rasmify-boot-' . bin2hex(random_bytes(6));
        $zip->extractTo($target);
        $script = sprintf(
            'require %s; define("WP_CLI", true); require %s;'
                . ' foreach (glob(%s) as $f) { class_exists("Rasmify\\\\WordPress\\\\" . basename($f, ".php")) || exit("missing $f"); }'
                . ' echo count(Site::$hooks), " ", get_class(Site::$commands["rasmify"]);',
            var_export(__DIR__ . '/wp-shim.php', true),
            var_export($target . '/rasmify-for-wordpress/rasmify-for-wordpress.php', true),
            var_export($target . '/rasmify-for-wordpress/src/*.php', true)
        );
        $output = exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=1 -r ' . escapeshellarg($script));
        exec('rm -rf ' . escapeshellarg($target));
        self::assertSame('9 ' . CliCommand::class, $output);
    }

    public function testVersionsAgree(): void
    {
        $header = (string) file_get_contents(self::ROOT . '/rasmify-for-wordpress.php');
        $readme = (string) file_get_contents(self::ROOT . '/readme.txt');
        self::assertMatchesRegularExpression('/^Stable tag: ' . preg_quote(ApiClient::VERSION, '/') . '$/m', $readme);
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
        Site::$events = [[time(), 'rasmify_process_attachment', [12, 1, 'job-12']], [time(), 'wp_version_check', []]];
        $ours = [Processor::SOURCE_META => 1, Processor::QUEUED_META => 1];
        foreach (Plugin::OPERATIONS as $op) {
            $ours[Processor::DONE_META . $op] = 1;
        }
        Site::$posts[12] = ['meta' => $ours + ['_wp_attachment_image_alt' => 'Red shoe']];
        if (!defined('WP_UNINSTALL_PLUGIN')) {
            define('WP_UNINSTALL_PLUGIN', 'rasmify-for-wordpress/rasmify-for-wordpress.php');
        }
        require self::ROOT . '/uninstall.php';
        self::assertSame(['blogname' => 'Shop'], Site::$options);
        self::assertCount(1, Site::$events);
        self::assertSame(['_wp_attachment_image_alt' => 'Red shoe'], Site::$posts[12]['meta']);
    }
}
