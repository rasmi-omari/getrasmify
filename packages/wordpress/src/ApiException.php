<?php

declare(strict_types=1);

namespace Rasmify\WordPress;

defined('ABSPATH') || exit;

final class ApiException extends \RuntimeException
{
    /** $status is 0 when no HTTP response arrived. */
    public function __construct(
        string $message,
        public readonly int $status,
        public readonly string $errorCode,
        public readonly string $requestId = '',
        public readonly ?int $retryAfter = null,
    ) {
        parent::__construct($message, $status);
    }

    public function outOfCredits(): bool
    {
        return $this->status === 402;
    }

    /** True only for replies that mean the image was never processed, so a later attempt cannot double-charge. */
    public function canBeRequeued(): bool
    {
        return $this->status === 429 || $this->status === 503;
    }
}
