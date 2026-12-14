<?php

declare(strict_types=1);

namespace Rasmify\WordPress;

defined('ABSPATH') || exit;

final class VaultException extends \RuntimeException
{
    private function __construct(string $message, public readonly bool $saltsChanged)
    {
        parent::__construct($message);
    }

    public static function saltsChanged(): self
    {
        return new self('The stored key was encrypted with different WordPress salts.', true);
    }

    public static function corrupted(): self
    {
        return new self('The stored key is damaged or was modified.', false);
    }
}
