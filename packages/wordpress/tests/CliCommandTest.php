<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Rasmify\WordPress\AsyncQueue;
use Rasmify\WordPress\CliCommand;
use Rasmify\WordPress\Plugin;
use Rasmify\WordPress\Processor;

final class CliCommandTest extends PluginTestCase
{
    /** @var list<int> */
    private array $waits = [];
    private Plugin $plugin;
    private CliCommand $command;

    protected function setUp(): void
    {
        parent::setUp();
        $this->plugin = new Plugin();
        $this->plugin->credentials()->save(self::KEY);
        $processor = new Processor($this->plugin);
        $sleep = function (int $seconds): void {
            $this->waits[] = $seconds;
        };
        $this->command = new CliCommand($this->plugin, $processor, new AsyncQueue($processor), $sleep);
        self::addImage(12, 'shoe.png');
        self::addImage(14, 'bag.jpg', 'image/jpeg');
        self::addImage(15, 'done.webp', 'image/webp');
    }

    private static function willProcess(int $times = 1): void
    {
        while ($times-- > 0) {
            Site::willReply(200, self::processed());
            Site::willReply(200, self::webp());
        }
    }

    /** @param list<string> $args @param array<string, string|bool> $options */
    private function exitMessage(array $args, array $options = []): string
    {
        return self::halt(fn () => $this->command->process($args, $options));
    }

    public function testGivenIdsAreProcessedInOrder(): void
    {
        self::willProcess(2);
        $this->command->process(['14', '12', '14'], []);
        self::assertSame(
            ['#14 -> #16 bag.webp', '#12 -> #17 shoe.webp', 'Success: 2 images processed.'],
            Site::$output
        );
        self::assertSame(14, Site::$posts[16]['meta'][Processor::SOURCE_META]);
    }

    public function testTheLibraryIsProcessedOnceAndOnlyAfterConfirmation(): void
    {
        self::assertSame('asked: Run "webp" on 2 images? This costs credits.', $this->exitMessage([]));
        self::assertSame([], Site::$requests);

        self::willProcess(2);
        $this->command->process([], ['yes' => true]);
        self::assertCount(4, Site::$requests);

        $this->command->process([], ['yes' => true]);
        self::assertSame('Success: Nothing to process.', end(Site::$output));
        self::assertCount(4, Site::$requests);
    }

    public function testLimitCapsBothForms(): void
    {
        $this->command->process([], ['limit' => '1', 'dry-run' => true]);
        $this->command->process(['14', '12'], ['limit' => '1', 'dry-run' => true]);
        self::assertSame(
            ['#12 shoe.png', 'Success: 1 image would be processed.', '#14 bag.jpg', 'Success: 1 image would be processed.'],
            Site::$output
        );
    }

    public function testDryRunSendsNothingAndNeedsNoKey(): void
    {
        $this->plugin->credentials()->forget();
        self::assertSame('exit 1: 1 image would be processed. 1 failed.', $this->exitMessage(['12', '99'], ['dry-run' => true]));
        self::assertStringStartsWith('Warning: #99:', Site::$output[1]);
        self::assertSame([], Site::$requests);
        self::assertCount(3, Site::$posts);
    }

    /** @return iterable<string, array{list<string>, array<string, string|bool>, string}> */
    public static function badInput(): iterable
    {
        yield 'zero limit' => [[], ['limit' => '0'], '--limit must be'];
        yield 'bare limit' => [[], ['limit' => true], '--limit must be'];
        yield 'negative limit' => [[], ['limit' => '-5'], '--limit must be'];
        yield 'file name' => [['shoe.png'], [], '"shoe.png" is not an attachment ID'];
    }

    /**
     * @param list<string> $args
     * @param array<string, string|bool> $options
     */
    #[DataProvider('badInput')]
    public function testBadInputIsAnError(array $args, array $options, string $message): void
    {
        self::assertStringStartsWith("exit 1: $message", $this->exitMessage($args, $options));
        self::assertSame([], Site::$requests);
    }

    public function testAMissingKeyIsAnError(): void
    {
        $this->plugin->credentials()->forget();
        self::assertStringStartsWith('exit 1: Add your API key', $this->exitMessage(['12']));
    }

    public function testOneFailureDoesNotStopTheRest(): void
    {
        Site::willReply(400, self::failure(400, 'gr_api', 'Image re-encode failed'));
        self::willProcess();
        self::assertSame('exit 1: 1 image processed. 1 failed.', $this->exitMessage(['12', '14']));
        self::assertSame(['Warning: #12: Image re-encode failed', '#14 -> #16 bag.webp'], Site::$output);
    }

    public function testRunningOutOfCreditsStopsTheRun(): void
    {
        Site::willReply(402, self::failure(402, 'gr_credits', 'Payment Required'));
        self::assertSame('exit 1: Stopped after 0 of 2 images.', $this->exitMessage(['12', '14']));
        self::assertCount(1, Site::$requests);
    }

    public function testARateLimitIsWaitedOutWithTheSameKey(): void
    {
        Site::willReply(429, '', ['Retry-After' => '75']);
        self::willProcess();
        $this->command->process(['12'], []);
        self::assertSame([75], $this->waits);
        [$first, $second] = array_map(static fn ($r) => $r['args']['headers']['Idempotency-Key'] ?? '', Site::$requests);
        self::assertSame($first, $second);
    }

    public function testABusyApiStopsTheRunAfterFiveAttempts(): void
    {
        for ($i = 0; $i < 5; $i++) {
            Site::willReply(429, '');
        }
        self::assertSame('exit 1: Stopped after 0 of 2 images.', $this->exitMessage(['12', '14']));
        self::assertSame([60, 60, 60, 60], $this->waits);
        self::assertSame('GetRasmify is busy. Attempt 5 of 5 in 60 seconds.', Site::$output[3]);
    }

    public function testALongRetryAfterIsNotWaitedOut(): void
    {
        Site::willReply(429, '', ['Retry-After' => '3600']);
        self::assertSame('exit 1: Stopped after 0 of 2 images.', $this->exitMessage(['12', '14']));
        self::assertSame([], $this->waits);
        self::assertStringContainsString('3600 seconds', Site::$output[0]);
    }

    public function testQueueingTwiceIsNotAFailure(): void
    {
        $this->command->process(['12'], ['queue' => true]);
        $this->command->process(['12', '14'], ['queue' => true]);
        $this->command->process([], ['queue' => true, 'yes' => true]);
        self::assertSame([12, 14], array_column(array_column(Site::$events, 2), 0));
        self::assertSame(
            ['Already queued: 1.', 'Success: 1 image queued.', 'Success: Nothing to process.'],
            array_slice(Site::$output, -3)
        );
    }

    public function testAnImageThatCannotBeScheduledIsAFailure(): void
    {
        Site::$cronAccepts = false;
        self::assertSame('exit 1: 0 images queued. 1 failed.', $this->exitMessage(['12'], ['queue' => true]));
    }

    public function testQueueHandsImagesToTheBackground(): void
    {
        $this->command->process(['12', '14'], ['queue' => true]);
        self::assertSame([12, 14], array_column(array_column(Site::$events, 2), 0));
        self::assertStringStartsWith('Warning: Action Scheduler is not active', Site::$output[0]);
        self::assertSame('Success: 2 images queued.', Site::$output[1]);
        self::assertSame([], Site::$requests);
    }

    public function testNoCommandIsRegisteredOutsideWpCli(): void
    {
        $this->plugin->register();
        self::assertSame([], Site::$commands);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testTheCommandIsRegisteredUnderWpCli(): void
    {
        define('WP_CLI', true);
        $this->plugin->register();
        self::assertInstanceOf(CliCommand::class, Site::$commands['rasmify']);
    }
}
