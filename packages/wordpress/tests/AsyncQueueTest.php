<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Rasmify\WordPress\ApiException;
use Rasmify\WordPress\AsyncQueue;
use Rasmify\WordPress\MediaActions;
use Rasmify\WordPress\Plugin;
use Rasmify\WordPress\Processor;

final class AsyncQueueTest extends PluginTestCase
{
    private Plugin $plugin;
    private Processor $processor;
    private AsyncQueue $queue;

    protected function setUp(): void
    {
        parent::setUp();
        $this->plugin = new Plugin();
        $this->plugin->credentials()->save(self::KEY);
        $this->processor = new Processor($this->plugin);
        $this->queue = new AsyncQueue($this->processor);
        self::addImage(12, 'shoe.png');
    }

    private static function sentKey(int $request): string
    {
        return Site::$requests[$request]['args']['headers']['Idempotency-Key'];
    }

    public function testWithoutActionSchedulerJobsGoToWpCron(): void
    {
        self::assertFalse(AsyncQueue::available());
        self::assertTrue($this->queue->push(12));
        [[, $hook, [$id, $attempt]]] = Site::$events;
        self::assertSame([AsyncQueue::CRON_HOOK, 12, 1], [$hook, $id, $attempt]);
        self::assertSame([], Site::$actions);

        (new MediaActions($this->plugin, $this->processor, $this->queue))->handleBulkAction('back', 'rasmify', [12]);
        self::assertStringContainsString('Action Scheduler is not active', get_transient('rasmify_flash_1')[1]);
    }

    public function testRequeuedJobsKeepTheirIdempotencyKeyAndGiveUpEventually(): void
    {
        Site::willReply(429, '', ['Retry-After' => '120']);
        $this->queue->runFromCron(12, 1, 'job-12');
        [[$when, $hook, $args]] = Site::$events;
        self::assertSame([AsyncQueue::CRON_HOOK, [12, 2, 'job-12']], [$hook, $args]);
        self::assertGreaterThanOrEqual(time() + 119, $when);

        Site::willReply(429, '');
        $this->queue->runFromCron(12, 5, 'job-12');
        self::assertSame(['job-12', 'job-12'], [self::sentKey(0), self::sentKey(1)]);
        self::assertCount(1, Site::$events);
        self::assertStringStartsWith('#12:', Site::$options['rasmify_last_error']);
    }

    private static function ageLock(int $seconds): void
    {
        Site::$posts[12]['meta'][Processor::QUEUED_META] = (string) (time() - $seconds);
    }

    public function testAQueuedImageIsNotQueuedTwiceUntilTheLockExpires(): void
    {
        self::assertTrue($this->queue->push(12));
        self::assertFalse($this->queue->push(12));
        self::ageLock(Processor::QUEUE_LOCK - 5);
        self::assertFalse($this->queue->push(12));
        self::assertSame([], $this->processor->pending());
        self::assertCount(1, Site::$events);

        self::ageLock(Processor::QUEUE_LOCK + 5);
        self::assertSame([12], $this->processor->pending());
        self::assertTrue($this->queue->push(12));
        self::assertCount(2, Site::$events);
    }

    public function testAJobThatCannotBeScheduledLeavesNoLock(): void
    {
        Site::$cronAccepts = false;
        self::assertFalse($this->queue->push(12));
        self::assertArrayNotHasKey(Processor::QUEUED_META, Site::$posts[12]['meta']);
        self::assertSame([12], $this->processor->pending());
    }

    public function testASecondJobForAFinishedImageIsNotCharged(): void
    {
        $this->queue->push(12);
        self::ageLock(Processor::QUEUE_LOCK + 5);
        $this->queue->push(12);
        Site::willReply(200, self::processed());
        Site::willReply(200, self::webp());
        foreach (Site::$events as [, , $args]) {
            $this->queue->runFromCron(...$args);
        }
        self::assertCount(2, Site::$requests);
        self::assertCount(2, Site::$posts);
    }

    public function testAFinishedImageCanBeQueuedAgainOnPurpose(): void
    {
        foreach ([1, 2] as $round) {
            self::assertTrue($this->queue->push(12));
            Site::willReply(200, self::processed());
            Site::willReply(200, self::webp());
            $this->queue->runFromCron(...Site::$events[$round - 1][2]);
        }
        self::assertCount(4, Site::$requests);
    }

    public function testTheLockCoversTheWaitBeforeARetry(): void
    {
        $this->queue->push(12);
        Site::willReply(429, '', ['Retry-After' => '3600']);
        $this->queue->runFromCron(...Site::$events[0][2]);
        self::assertGreaterThanOrEqual(time() + 3599, Site::$posts[12]['meta'][Processor::QUEUED_META]);
        self::assertFalse($this->queue->push(12));
    }

    public function testARetryThatCannotBeScheduledIsReported(): void
    {
        $this->queue->push(12);
        Site::$cronAccepts = false;
        Site::willReply(429, '');
        $this->queue->runFromCron(...Site::$events[0][2]);
        self::assertStringStartsWith('#12:', Site::$options['rasmify_last_error']);
        self::assertFalse(AsyncQueue::isQueued(12));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testActionSchedulerIsUsedWhenPresent(): void
    {
        require __DIR__ . '/action-scheduler.php';
        self::assertTrue(AsyncQueue::available());
        self::assertSame('', AsyncQueue::fallbackNotice());

        self::assertTrue($this->queue->push(12));
        [[$when, $hook, $args, $group]] = Site::$actions;
        self::assertSame([0, AsyncQueue::ACTION_HOOK, 'rasmify'], [$when, $hook, $group]);
        self::assertSame([], Site::$events);

        Site::willReply(429, '', ['Retry-After' => '90']);
        $this->queue->run(...$args);
        [$when, , $retry] = Site::$actions[1];
        self::assertSame([12, 2, $args[2]], $retry);
        self::assertGreaterThanOrEqual(time() + 89, $when);

        Site::willReply(200, self::processed());
        Site::willReply(200, self::webp());
        $this->queue->run(...$retry);
        self::assertSame($args[2], self::sentKey(1));
        self::assertSame(13, Site::$posts[12]['meta']['_rasmify_done_webp']);
        self::assertArrayNotHasKey(Processor::QUEUED_META, Site::$posts[12]['meta']);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testAFinalFailureReachesActionScheduler(): void
    {
        require __DIR__ . '/action-scheduler.php';
        Site::willReply(400, self::failure(400, 'gr_api', 'Image re-encode failed'));
        try {
            $this->queue->run(12, 1, 'job-12');
            self::fail('The failure was swallowed.');
        } catch (ApiException $e) {
            self::assertSame(400, $e->status);
        }
        self::assertSame('#12: Image re-encode failed', Site::$options['rasmify_last_error']);
        self::assertSame([], Site::$actions);
    }
}
