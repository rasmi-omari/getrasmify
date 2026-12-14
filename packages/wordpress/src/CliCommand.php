<?php

declare(strict_types=1);

namespace Rasmify\WordPress;

defined('ABSPATH') || exit;

final class CliCommand
{
    private const MAX_ATTEMPTS = 5;
    private const LONGEST_WAIT = 5 * MINUTE_IN_SECONDS;

    private readonly \Closure $sleep;

    public function __construct(
        private readonly Plugin $plugin,
        private readonly Processor $processor,
        private readonly AsyncQueue $queue,
        ?\Closure $sleep = null,
    ) {
        $this->sleep = $sleep ?? sleep(...);
    }

    /**
     * Runs the operation chosen under Settings > Rasmify. Results are saved as new files.
     *
     * Exits with 0 when every image succeeded and 1 otherwise.
     *
     * ## OPTIONS
     *
     * [<id>...]
     * : Attachment IDs. Without any, every image the operation has not been run on.
     *
     * [--limit=<number>]
     * : Stop after this many images.
     *
     * [--dry-run]
     * : List the images without sending them. Costs nothing.
     *
     * [--queue]
     * : Process in the background instead of waiting.
     *
     * [--yes]
     * : Do not ask before processing the whole library.
     *
     * ## EXAMPLES
     *
     *     wp rasmify process 120 121
     *     wp rasmify process --limit=500 --dry-run
     *     wp rasmify process --queue --yes
     *
     * @param list<string> $args
     * @param array<string, string|bool> $options
     */
    public function process(array $args, array $options): void
    {
        $limit = self::limit($options['limit'] ?? null);
        $ids = self::ids($args);
        $ids = $ids === [] ? $this->processor->pending($limit) : array_slice($ids, 0, $limit === -1 ? null : $limit);
        if ($ids === []) {
            \WP_CLI::success('Nothing to process.');
            return;
        }

        if (!empty($options['dry-run'])) {
            $this->preview($ids);
            return;
        }
        $this->requireKey();
        if ($args === []) {
            $question = sprintf('Run "%s" on %d images? This costs credits.', $this->plugin->settings()['op'], count($ids));
            \WP_CLI::confirm($question, $options);
        }
        if (!empty($options['queue'])) {
            $this->enqueue($ids);
            return;
        }
        $this->runNow($ids);
    }

    /** @param list<int> $ids */
    private function preview(array $ids): void
    {
        $unusable = 0;
        foreach ($ids as $id) {
            try {
                \WP_CLI::log(sprintf('#%d %s', $id, basename($this->processor->source($id)[0])));
            } catch (\RuntimeException $e) {
                $unusable++;
                \WP_CLI::warning(sprintf('#%d: %s', $id, $e->getMessage()));
            }
        }
        self::finish(count($ids) - $unusable, $unusable, 'would be processed');
    }

    /** @param list<int> $ids */
    private function enqueue(array $ids): void
    {
        $new = array_filter($ids, static fn (int $id): bool => !AsyncQueue::isQueued($id));
        $queued = count(array_filter($new, $this->queue->push(...)));
        if (!AsyncQueue::available()) {
            \WP_CLI::warning(AsyncQueue::fallbackNotice());
        }
        if (count($new) < count($ids)) {
            \WP_CLI::log(sprintf('Already queued: %d.', count($ids) - count($new)));
        }
        self::finish($queued, count($new) - $queued, 'queued');
    }

    /** @param list<int> $ids */
    private function runNow(array $ids): void
    {
        $done = 0;
        foreach ($ids as $id) {
            try {
                $new = $this->processOne($id);
                $done++;
                \WP_CLI::log(sprintf('#%d -> #%d %s', $id, $new, basename((string) get_attached_file($new))));
            } catch (\RuntimeException $e) {
                \WP_CLI::warning(sprintf('#%d: %s', $id, $e->getMessage()));
                // The next image would meet the same rejected key, empty balance or busy API.
                if ($e instanceof ApiException && (in_array($e->status, [401, 402], true) || $e->canBeRequeued())) {
                    \WP_CLI::error(sprintf('Stopped after %d of %d images.', $done, count($ids)));
                }
            }
        }
        self::finish($done, count($ids) - $done, 'processed');
    }

    private function processOne(int $id): int
    {
        $key = wp_generate_uuid4();
        for ($attempt = 1; ; $attempt++) {
            try {
                return $this->processor->process($id, $key);
            } catch (ApiException $e) {
                if (!$e->canBeRequeued() || $attempt === self::MAX_ATTEMPTS) {
                    throw $e;
                }
                $wait = max(MINUTE_IN_SECONDS, $e->retryAfter ?? 0);
                if ($wait > self::LONGEST_WAIT) {
                    \WP_CLI::log(sprintf('GetRasmify asked for a wait of %d seconds. Run this again later or use --queue.', $wait));
                    throw $e;
                }
                \WP_CLI::log(sprintf('GetRasmify is busy. Attempt %d of %d in %d seconds.', $attempt + 1, self::MAX_ATTEMPTS, $wait));
                ($this->sleep)($wait);
            }
        }
    }

    private function requireKey(): void
    {
        $problem = 'Add your API key under Settings > Rasmify, or define RASMIFY_API_KEY in wp-config.php.';
        try {
            if ($this->plugin->client() !== null) {
                return;
            }
        } catch (VaultException $e) {
            $problem = $e->getMessage();
        }
        \WP_CLI::error($problem);
    }

    private static function limit(string|bool|null $value): int
    {
        if ($value === null) {
            return -1;
        }
        if (!is_string($value) || !ctype_digit($value) || (int) $value === 0) {
            \WP_CLI::error('--limit must be a positive whole number.');
        }
        return (int) $value;
    }

    /**
     * @param list<string> $args
     * @return list<int>
     */
    private static function ids(array $args): array
    {
        foreach ($args as $arg) {
            if (!ctype_digit($arg) || (int) $arg === 0) {
                \WP_CLI::error(sprintf('"%s" is not an attachment ID.', $arg));
            }
        }
        return array_values(array_unique(array_map(intval(...), $args)));
    }

    private static function finish(int $done, int $failed, string $verb): void
    {
        $summary = sprintf('%d %s %s.', $done, $done === 1 ? 'image' : 'images', $verb);
        if ($failed > 0) {
            \WP_CLI::error(sprintf('%s %d failed.', $summary, $failed));
        }
        \WP_CLI::success($summary);
    }
}
