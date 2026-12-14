<?php

declare(strict_types=1);

namespace Rasmify\WordPress;

defined('ABSPATH') || exit;

/** Background jobs. Uses Action Scheduler when a plugin such as WooCommerce provides it, WP-Cron otherwise. */
final class AsyncQueue
{
    public const ACTION_HOOK = 'rasmify_process_attachment_async';
    public const CRON_HOOK = 'rasmify_process_attachment';

    private const GROUP = 'rasmify';
    private const MAX_ATTEMPTS = 5;

    public function __construct(private readonly Processor $processor)
    {
    }

    public static function available(): bool
    {
        return function_exists('as_enqueue_async_action');
    }

    public static function fallbackNotice(): string
    {
        return self::available()
            ? ''
            : __('Action Scheduler is not active, so WP-Cron will run them. Large batches take longer that way.', 'rasmify-for-wordpress');
    }

    public function push(int $id): bool
    {
        $queued = $this->schedule(0, [$id, 1, wp_generate_uuid4()]);
        if ($queued) {
            update_post_meta($id, Processor::QUEUED_META, time());
        }
        return $queued;
    }

    /**
     * Throws on a final failure, which is what marks an Action Scheduler job as failed.
     *
     * @throws \RuntimeException
     */
    public function run(int $id, int $attempt, string $idempotencyKey): void
    {
        try {
            $this->processor->process($id, $idempotencyKey);
        } catch (\RuntimeException $e) {
            if ($e instanceof ApiException && $e->canBeRequeued() && $attempt < self::MAX_ATTEMPTS) {
                $delay = max(MINUTE_IN_SECONDS, $e->retryAfter ?? 0);
                $this->schedule($delay, [$id, $attempt + 1, $idempotencyKey]);
                return;
            }
            update_option('rasmify_last_error', sprintf('#%d: %s', $id, $e->getMessage()), false);
            delete_post_meta($id, Processor::QUEUED_META);
            throw $e;
        }
        delete_post_meta($id, Processor::QUEUED_META);
    }

    /** An exception here would stop every other cron event that is due. */
    public function runFromCron(int $id, int $attempt, string $idempotencyKey): void
    {
        try {
            $this->run($id, $attempt, $idempotencyKey);
        } catch (\RuntimeException) {
            return;
        }
    }

    /** @param array{int, int, string} $args */
    private function schedule(int $delay, array $args): bool
    {
        if (!self::available()) {
            return wp_schedule_single_event(time() + $delay, self::CRON_HOOK, $args) === true;
        }
        $action = $delay === 0
            ? as_enqueue_async_action(self::ACTION_HOOK, $args, self::GROUP)
            : as_schedule_single_action(time() + $delay, self::ACTION_HOOK, $args, self::GROUP);
        return $action > 0;
    }
}
