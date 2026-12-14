<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use Rasmify\WordPress\ApiClient;
use Rasmify\WordPress\ApiException;

final class ApiClientTest extends PluginTestCase
{
    private const HTML_502 = '<!DOCTYPE html><title>getrasmify.com | 502: Bad gateway</title>';

    /** @var list<int> */
    private array $waits = [];

    private function client(string $baseUrl = ApiClient::BASE_URL): ApiClient
    {
        return new ApiClient(self::KEY, $baseUrl, function (int $seconds): void {
            $this->waits[] = $seconds;
        });
    }

    private function failureOf(callable $call): ApiException
    {
        try {
            $call();
        } catch (ApiException $e) {
            return $e;
        }
        self::fail('Expected an ApiException.');
    }

    public function testProcessRequest(): void
    {
        Site::willReply(200, self::processed());
        $result = $this->client()->process(self::png(), 'image/png', 'webp', 70);

        ['url' => $url, 'args' => $args] = Site::$requests[0];
        self::assertSame(ApiClient::BASE_URL . '/process-image', $url);
        self::assertSame('Bearer ' . self::KEY, $args['headers']['Authorization']);
        self::assertSame('rasmify-wp/' . ApiClient::VERSION, $args['user-agent']);
        $sent = json_decode($args['body'], true);
        self::assertSame(self::png(), base64_decode(substr($sent['image'], strlen('data:image/png;base64,'))));
        self::assertSame(70, $sent['quality']);
        self::assertSame(0.5, $result['credits_charged']);
    }

    public function testVerifyKeySendsAnObjectNotAList(): void
    {
        Site::willReply(200, '{"ok":true,"plan":"business","credits_remaining":12}');
        self::assertSame(12.0, $this->client()->verifyKey()['credits_remaining']);
        self::assertSame('{}', Site::$requests[0]['args']['body']);
    }

    public function testHtml502OnABillableCall(): void
    {
        Site::willReply(502, self::HTML_502, ['cf-ray' => '8f0-AMS']);
        $e = $this->failureOf(fn () => $this->client()->process(self::png(), 'image/png', 'webp', 82));
        self::assertSame(502, $e->status);
        self::assertSame('8f0-AMS', $e->requestId);
        self::assertStringNotContainsString('<', $e->getMessage());
        self::assertFalse($e->canBeRequeued());
        self::assertCount(1, Site::$requests);
    }

    public function testHtml502OnAKeyCheckIsRetried(): void
    {
        Site::willReply(502, self::HTML_502);
        Site::willReply(200, '{"ok":true,"plan":"business","credits_remaining":3}');
        self::assertSame(3.0, $this->client()->verifyKey()['credits_remaining']);
        self::assertSame([1], $this->waits);
    }

    public function test503ReplaysTheSameImage(): void
    {
        Site::willReply(503, '<h1>Service Unavailable</h1>');
        Site::willReply(200, self::processed());
        $this->client()->process(self::webp(), 'image/webp', 'compress', 82);
        self::assertSame(Site::$requests[0], Site::$requests[1]);
    }

    /** @return list<?string> */
    private static function sentKeys(): array
    {
        return array_map(static fn (array $r) => $r['args']['headers']['Idempotency-Key'] ?? null, Site::$requests);
    }

    public function testRetriesRepeatTheGeneratedIdempotencyKey(): void
    {
        Site::willReply(503, '');
        Site::willReply(429, '', ['Retry-After' => '1']);
        Site::willReply(200, self::processed());
        $this->client()->process(self::png(), 'image/png', 'webp', 82);
        $keys = self::sentKeys();
        self::assertCount(3, $keys);
        self::assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $keys[0]);
        self::assertCount(1, array_unique($keys));
    }

    public function testACallersIdempotencyKeyIsSentVerbatim(): void
    {
        Site::willReply(503, '');
        Site::willReply(200, self::processed());
        $this->client()->process(self::png(), 'image/png', 'webp', 82, 'Order-1042/Shoe.PNG');
        self::assertSame(['Order-1042/Shoe.PNG', 'Order-1042/Shoe.PNG'], self::sentKeys());
    }

    public function testEachOperationGetsItsOwnKeyAndKeyChecksGetNone(): void
    {
        Site::willReply(200, self::processed());
        Site::willReply(200, self::processed());
        Site::willReply(200, '{"ok":true}');
        $this->client()->process(self::png(), 'image/png', 'webp', 82);
        $this->client()->process(self::png(), 'image/png', 'webp', 82);
        $this->client()->verifyKey();
        [$one, $two, $check] = self::sentKeys();
        self::assertNotSame($one, $two);
        self::assertNull($check);
    }

    public function testUnusableIdempotencyKeysAreRefused(): void
    {
        foreach (['', 'a b', "a\r\nX-Other: 1", "a\n", 'مفتاح', str_repeat('k', 256)] as $key) {
            try {
                $this->client()->process(self::png(), 'image/png', 'webp', 82, $key);
                self::fail('Accepted ' . json_encode($key));
            } catch (InvalidArgumentException) {
                self::assertSame([], Site::$requests);
            }
        }
    }

    /** @return iterable<string, array{string, array{int, int}}> */
    public static function shortWaits(): iterable
    {
        yield 'seconds' => ['7', [7, 7]];
        yield 'http-date' => [gmdate('D, d M Y H:i:s \G\M\T', time() + 8), [0, 8]];
    }

    /** @param array{int, int} $range */
    #[DataProvider('shortWaits')]
    public function testShortRetryAfterIsFollowed(string $header, array $range): void
    {
        Site::willReply(429, self::failure(429, 'gr_rate', 'Too many requests'), ['RETRY-AFTER' => $header]);
        Site::willReply(200, self::processed());
        $this->client()->process(self::png(), 'image/png', 'webp', 82);
        self::assertGreaterThanOrEqual($range[0], $this->waits[0]);
        self::assertLessThanOrEqual($range[1], $this->waits[0]);
    }

    public function testLongRetryAfterDoesNotBlockTheRequest(): void
    {
        Site::willReply(429, '', ['Retry-After' => '3600']);
        $e = $this->failureOf(fn () => $this->client()->process(self::png(), 'image/png', 'webp', 82));
        self::assertSame(3600, $e->retryAfter);
        self::assertTrue($e->canBeRequeued());
        self::assertSame([], $this->waits);
    }

    public function testRetryAfterParsing(): void
    {
        $now = gmmktime(7, 28, 0, 10, 21, 2026);
        self::assertSame(0, ApiClient::retryAfter('0', $now));
        self::assertSame(30, ApiClient::retryAfter('Wed, 21 Oct 2026 07:28:30 GMT', $now));
        self::assertSame(0, ApiClient::retryAfter('Wed, 21 Oct 2026 07:00:00 GMT', $now));
        foreach (['', '-5', '1.5', 'tomorrow'] as $junk) {
            self::assertNull(ApiClient::retryAfter($junk, $now), $junk);
        }
    }

    /** @return iterable<string, array{int, string}> */
    public static function rejections(): iterable
    {
        yield 'bad key' => [401, 'gr_api'];
        yield 'no credits' => [402, 'gr_credits'];
        yield 'bad image' => [400, 'gr_api'];
        yield 'unprocessable' => [422, 'gr_api'];
    }

    #[DataProvider('rejections')]
    public function testClientErrorsAreNotRetried(int $status, string $code): void
    {
        Site::willReply($status, self::failure($status, $code, 'Nope'));
        $e = $this->failureOf(fn () => $this->client()->process(self::png(), 'image/png', 'bg', 82));
        self::assertSame([$status, $code, 'Nope'], [$e->status, $e->errorCode, $e->getMessage()]);
        self::assertSame($status === 402, $e->outOfCredits());
        self::assertCount(1, Site::$requests);
    }

    public function testTimeoutOnABillableCallIsFinal(): void
    {
        Site::$replies[] = new WP_Error('http_request_failed', 'cURL error 28: Operation timed out after 90001 ms');
        $e = $this->failureOf(fn () => $this->client()->process(self::png(), 'image/png', 'bg', 82));
        self::assertSame('timeout', $e->errorCode);
        self::assertFalse($e->canBeRequeued());
        self::assertCount(1, Site::$requests);
    }

    public function testApiRedirectsAreNotFollowed(): void
    {
        Site::willReply(307, '', ['location' => 'https://elsewhere.example/']);
        $e = $this->failureOf(fn () => $this->client()->process(self::png(), 'image/png', 'webp', 82));
        self::assertSame(307, $e->status);
        self::assertSame(0, Site::$requests[0]['args']['redirection']);
        self::assertCount(1, Site::$requests);
    }

    public function testDownloadsCarryNoKey(): void
    {
        Site::willReply(200, self::webp());
        self::assertSame(self::webp(), $this->client()->download(self::DOWNLOAD));
        self::assertStringNotContainsString(self::KEY, serialize(Site::$requests[0]));
    }

    public function testInsecureUrlsAreRefused(): void
    {
        $this->client('http://localhost:8080');
        foreach (['http://getrasmify.com', 'http://127.0.0.1.example.com', 'ftp://localhost', 'getrasmify.com'] as $url) {
            try {
                $this->client($url);
                self::fail("Accepted $url");
            } catch (InvalidArgumentException) {
                self::assertSame([], Site::$requests);
            }
        }
    }
}
