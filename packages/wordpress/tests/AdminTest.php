<?php

declare(strict_types=1);

use Rasmify\WordPress\MediaActions;
use Rasmify\WordPress\Plugin;
use Rasmify\WordPress\SettingsPage;

final class AdminTest extends PluginTestCase
{
    private Plugin $plugin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->plugin = new Plugin();
        $file = Site::$uploads . '/حذاء رياضي.png';
        file_put_contents($file, self::png());
        Site::$posts[12] = [
            'file' => $file,
            'post_mime_type' => 'image/png',
            'post_title' => 'حذاء رياضي',
            'post_author' => 3,
            'post_parent' => 9,
            'meta' => ['_wp_attachment_image_alt' => 'Red shoe'],
        ];
    }

    private function notices(): string
    {
        ob_start();
        $this->plugin->renderNotices();
        return (string) ob_get_clean();
    }

    public function testSavingRequiresCapabilityAndNonce(): void
    {
        $_POST = ['api_key' => self::KEY, 'op' => 'webp', 'quality' => '82'];
        $page = new SettingsPage($this->plugin);

        Site::$nonceValid = false;
        self::assertStringStartsWith('bad nonce', self::halt([$page, 'save']));
        Site::$nonceValid = true;
        Site::$caps = ['upload_files'];
        self::assertStringStartsWith('wp_die', self::halt([$page, 'save']));
        self::assertSame([], Site::$options);
    }

    public function testARejectedKeyDoesNotReplaceAWorkingOne(): void
    {
        $this->plugin->credentials()->save(self::KEY);
        Site::willReply(401, self::failure(401, 'gr_api', 'Invalid API key'));
        $_POST = ['api_key' => 'rsm_test_key_typo', 'op' => 'webp', 'quality' => '82'];
        self::halt([new SettingsPage($this->plugin), 'save']);
        self::assertSame(self::KEY, $this->plugin->credentials()->key());
        self::assertStringContainsString('rejected that API key', $this->notices());
    }

    public function testOutOfRangeSettingsAreClamped(): void
    {
        $_POST = ['op' => 'nope', 'quality' => '900'];
        self::halt([new SettingsPage($this->plugin), 'save']);
        self::assertSame(['op' => 'webp', 'quality' => 100], $this->plugin->settings());
    }

    public function testRowActionAddsANewAttachment(): void
    {
        $this->plugin->credentials()->save(self::KEY);
        Site::willReply(200, self::processed());
        Site::willReply(200, self::webp());
        $_GET = ['attachment' => '12'];
        self::halt([new MediaActions($this->plugin), 'handleRowAction']);

        $new = Site::$posts[13];
        self::assertSame('حذاء رياضي.webp', basename($new['file']));
        self::assertSame(self::webp(), file_get_contents($new['file']));
        self::assertSame(['image/webp', 9, 3], [$new['post_mime_type'], $new['post_parent'], $new['post_author']]);
        self::assertSame('Red shoe', $new['meta']['_wp_attachment_image_alt']);
        self::assertSame(self::png(), file_get_contents(Site::$posts[12]['file']));
    }

    public function testRowActionChecksNonceAndCapability(): void
    {
        $_GET = ['attachment' => '12'];
        $media = new MediaActions($this->plugin);
        Site::$nonceValid = false;
        self::assertSame('bad nonce: rasmify_process_12', self::halt([$media, 'handleRowAction']));
        Site::$nonceValid = true;
        Site::$caps = ['upload_files'];
        self::assertStringStartsWith('wp_die', self::halt([$media, 'handleRowAction']));
        self::assertSame([], Site::$requests);
    }

    public function testANonImageReplyIsNotSaved(): void
    {
        $this->plugin->credentials()->save(self::KEY);
        Site::willReply(200, self::processed());
        Site::willReply(200, '<?php echo 1;');
        (new MediaActions($this->plugin))->processQueued(12, 1);
        self::assertCount(1, Site::$posts);
        self::assertStringContainsString('not an image', Site::$options['rasmify_last_error']);
    }

    public function testNoticeAppearsOn402AndClearsAfterASuccess(): void
    {
        $this->plugin->credentials()->save(self::KEY);
        $media = new MediaActions($this->plugin);
        Site::willReply(402, self::failure(402, 'gr_credits', 'Payment Required'));
        $media->processQueued(12, 1);

        self::assertStringContainsString('href="' . Plugin::TOP_UP_URL . '"', $this->notices());
        Site::$screen = 'dashboard';
        self::assertSame('', $this->notices());
        Site::$screen = 'upload';

        Site::willReply(200, self::processed());
        Site::willReply(200, self::webp());
        $media->processQueued(12, 1);
        self::assertSame('', $this->notices());
    }

    public function testBulkActionQueuesOnlyEditableFiles(): void
    {
        $media = new MediaActions($this->plugin);
        self::assertSame('back', $media->handleBulkAction('back', 'delete', [12]));
        self::assertSame([], Site::$events);
        $media->handleBulkAction('back', 'rasmify', ['12', '0']);
        self::assertSame([[12, 1]], array_column(Site::$events, 2));
    }

    public function testRateLimitedJobsAreRequeuedAFixedNumberOfTimes(): void
    {
        $this->plugin->credentials()->save(self::KEY);
        $media = new MediaActions($this->plugin);
        Site::willReply(429, '', ['Retry-After' => '120']);
        $media->processQueued(12, 1);
        [$when, $hook, $args] = Site::$events[0];
        self::assertSame([MediaActions::CRON_HOOK, [12, 2]], [$hook, $args]);
        self::assertGreaterThanOrEqual(time() + 119, $when);

        Site::willReply(429, '');
        $media->processQueued(12, 5);
        self::assertCount(1, Site::$events);
        self::assertStringStartsWith('#12:', Site::$options['rasmify_last_error']);
    }

    public function testAFailedDownloadIsNotProcessedAgain(): void
    {
        $this->plugin->credentials()->save(self::KEY);
        Site::willReply(200, self::processed());
        Site::willReply(429, '', ['Retry-After' => '3600']);
        (new MediaActions($this->plugin))->processQueued(12, 1);
        self::assertSame([], Site::$events);
        self::assertStringContainsString(self::DOWNLOAD, Site::$options['rasmify_last_error']);
    }
}
