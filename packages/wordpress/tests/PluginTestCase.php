<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

abstract class PluginTestCase extends TestCase
{
    protected const KEY = 'rsm_test_key';
    protected const DOWNLOAD = 'https://getrasmify.com/?gr_dl=1&u=7&f=gr-a.webp&t=abc';

    protected function setUp(): void
    {
        Site::reset();
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), glob(Site::$uploads . '/*') ?: []);
        rmdir(Site::$uploads);
    }

    protected static function addImage(int $id, string $name, string $mime = 'image/png'): void
    {
        $file = Site::$uploads . '/' . $name;
        file_put_contents($file, self::png());
        Site::$posts[$id] = ['file' => $file, 'post_mime_type' => $mime, 'post_title' => $name, 'meta' => []];
    }

    protected static function png(): string
    {
        return (string) file_get_contents(__DIR__ . '/fixtures/pixel.png');
    }

    protected static function webp(): string
    {
        return (string) file_get_contents(__DIR__ . '/fixtures/pixel.webp');
    }

    protected static function processed(): string
    {
        return (string) json_encode([
            'ok' => true,
            'output_url' => self::DOWNLOAD,
            'format' => 'webp',
            'credits_charged' => 0.5,
            'credits_remaining' => 41.5,
        ]);
    }

    protected static function failure(int $status, string $code, string $message): string
    {
        return (string) json_encode(['code' => $code, 'message' => $message, 'data' => ['status' => $status]]);
    }

    /** Runs a handler that ends in a redirect, wp_die() or a failed nonce check. */
    protected static function halt(callable $handler): string
    {
        try {
            $handler();
        } catch (Halted $e) {
            return $e->getMessage();
        }
        self::fail('The handler returned instead of redirecting or dying.');
    }
}
