<?php

declare(strict_types=1);

namespace Rasmify\WordPress;

defined('ABSPATH') || exit;

/**
 * @phpstan-type Processed array{url: string, format: string, credits_charged: float, credits_remaining: float}
 * @phpstan-type Response array{status: int, body: string, retry_after: ?int, request_id: string}
 */
final class ApiClient
{
    public const VERSION = '1.1.0';
    public const BASE_URL = 'https://getrasmify.com/wp-json/getrasmify/v1/api/v1';
    public const MAX_IMAGE_BYTES = 20 * 1024 * 1024;

    // Waits happen inside a web or cron request. Anything longer is the caller's to reschedule.
    private const LONGEST_WAIT = 10;
    private const RETRIES = 2;

    private readonly string $baseUrl;

    private readonly \Closure $sleep;

    public function __construct(
        #[\SensitiveParameter] private readonly string $apiKey,
        string $baseUrl = self::BASE_URL,
        ?\Closure $sleep = null,
    ) {
        $this->sleep = $sleep ?? sleep(...);
        $this->baseUrl = rtrim(self::secureUrl($baseUrl), '/');
    }

    /**
     * $idempotencyKey is sent unchanged on every retry. It defaults to a new UUID per call.
     *
     * @return Processed
     */
    public function process(string $bytes, string $mime, string $op, int $quality, ?string $idempotencyKey = null): array
    {
        $idempotencyKey ??= wp_generate_uuid4();
        if (preg_match('/^[\x21-\x7e]{1,255}$/D', $idempotencyKey) !== 1) {
            throw new \InvalidArgumentException('An idempotency key must be 1 to 255 printable ASCII characters without spaces.');
        }
        $reply = $this->call('/process-image', [
            'op' => $op,
            'quality' => $quality,
            'compact' => 1,
            'image' => 'data:' . $mime . ';base64,' . base64_encode($bytes),
        ], $idempotencyKey);

        return [
            'url' => (string) ($reply['output_url'] ?? ''),
            'format' => (string) ($reply['format'] ?? ''),
            'credits_charged' => (float) ($reply['credits_charged'] ?? 0),
            'credits_remaining' => (float) ($reply['credits_remaining'] ?? 0),
        ];
    }

    /** @return array{plan: string, credits_remaining: float} */
    public function verifyKey(): array
    {
        $reply = $this->call('/verify-key', []);
        return [
            'plan' => (string) ($reply['plan'] ?? ''),
            'credits_remaining' => (float) ($reply['credits_remaining'] ?? 0),
        ];
    }

    public function download(string $url): string
    {
        // The link is already signed, so the API key is left out.
        $response = $this->send(self::secureUrl($url), ['method' => 'GET', 'redirection' => 3], false);
        if ($response['status'] !== 200) {
            throw new ApiException(
                'The processed image could not be downloaded (HTTP ' . $response['status'] . ').',
                $response['status'],
                'download_failed',
                $response['request_id']
            );
        }
        return $response['body'];
    }

    /**
     * Calls that cost credits pass an idempotency key.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function call(string $path, array $payload, ?string $idempotencyKey = null): array
    {
        $args = [
            'method' => 'POST',
            // WordPress replays custom headers on redirects to any host, so redirects stay off.
            'redirection' => 0,
            'headers' => [
                'Accept' => 'application/json',
                'Authorization' => 'Bearer ' . $this->apiKey,
                'Content-Type' => 'application/json',
            ],
            'body' => (string) wp_json_encode((object) $payload),
        ];
        if ($idempotencyKey !== null) {
            $args['headers']['Idempotency-Key'] = $idempotencyKey;
        }

        $response = $this->send($this->baseUrl . $path, $args, $idempotencyKey !== null);
        $body = json_decode($response['body'], true);
        $body = is_array($body) ? $body : null;

        if ($response['status'] !== 200 || $body === null || ($body['ok'] ?? true) === false) {
            $fallback = $response['status'] === 200
                ? 'GetRasmify sent a reply that is not valid JSON.'
                : 'GetRasmify answered with HTTP ' . $response['status'] . '.';
            throw new ApiException(
                (string) ($body['message'] ?? $fallback),
                $response['status'],
                (string) ($body['code'] ?? 'http_' . $response['status']),
                $response['request_id'],
                $response['retry_after']
            );
        }
        return $body;
    }

    /**
     * @param array<string, mixed> $args
     * @return Response
     */
    private function send(string $url, array $args, bool $billable): array
    {
        $args += ['timeout' => 90, 'user-agent' => 'rasmify-wp/' . self::VERSION];

        for ($attempt = 0; ; $attempt++) {
            $result = wp_remote_request($url, $args);
            $failed = is_wp_error($result);
            $status = $failed ? 0 : (int) wp_remote_retrieve_response_code($result);
            $retryAfter = $failed ? null : self::retryAfter(self::header($result, 'retry-after'));

            if ($attempt < self::RETRIES && self::worthRetrying($status, $billable)) {
                $wait = $retryAfter ?? ($status === 429 ? null : 2 ** $attempt);
                if ($wait !== null && $wait <= self::LONGEST_WAIT) {
                    ($this->sleep)($wait);
                    continue;
                }
            }

            if ($failed) {
                $message = $result->get_error_message();
                $timedOut = str_contains($message, 'cURL error 28') || stripos($message, 'timed out') !== false;
                throw new ApiException(
                    $timedOut ? 'GetRasmify did not answer in time.' : 'Could not reach GetRasmify: ' . $message,
                    0,
                    $timedOut ? 'timeout' : 'connection_failed'
                );
            }
            return [
                'status' => $status,
                'body' => wp_remote_retrieve_body($result),
                'retry_after' => $retryAfter,
                'request_id' => self::header($result, 'cf-ray'),
            ];
        }
    }

    private static function worthRetrying(int $status, bool $billable): bool
    {
        if ($status === 429 || $status === 503) {
            return true;
        }
        // A lost or broken reply to a billable call may already have been charged,
        // and the API does not deduplicate on Idempotency-Key yet.
        return !$billable && ($status === 0 || $status >= 500);
    }

    public static function retryAfter(string $value, ?int $now = null): ?int
    {
        $value = trim($value);
        if (ctype_digit($value)) {
            return (int) $value;
        }
        $date = \DateTimeImmutable::createFromFormat('!D, d M Y H:i:s \G\M\T', $value, new \DateTimeZone('UTC'));
        return $date === false ? null : max(0, $date->getTimestamp() - ($now ?? time()));
    }

    public static function secureUrl(string $url): string
    {
        $parts = wp_parse_url($url);
        $scheme = is_array($parts) ? strtolower($parts['scheme'] ?? '') : '';
        $host = is_array($parts) ? strtolower($parts['host'] ?? '') : '';
        $loopback = $host === '127.0.0.1' || $host === 'localhost';
        if ($host === '' || !($scheme === 'https' || ($scheme === 'http' && $loopback))) {
            throw new \InvalidArgumentException('Only https URLs are allowed outside localhost.');
        }
        return $url;
    }

    /** @param array<string, mixed> $response */
    private static function header(array $response, string $name): string
    {
        $value = wp_remote_retrieve_header($response, $name);
        return is_array($value) ? (string) end($value) : $value;
    }
}
