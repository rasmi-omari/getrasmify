<?php

declare(strict_types=1);

namespace Rasmify\WordPress;

defined('ABSPATH') || exit;

final class Credentials
{
    private const OPTION = 'rasmify_api_key';

    public function __construct(private readonly KeyVault $vault)
    {
    }

    public function fromConstant(): bool
    {
        return defined('RASMIFY_API_KEY') && trim((string) RASMIFY_API_KEY) !== '';
    }

    /**
     * Null when no key has been saved.
     *
     * @throws VaultException
     */
    public function key(): ?string
    {
        if ($this->fromConstant()) {
            return trim((string) RASMIFY_API_KEY);
        }
        $stored = get_option(self::OPTION, '');
        return is_string($stored) && $stored !== '' ? $this->vault->decrypt($stored) : null;
    }

    public function save(#[\SensitiveParameter] string $key): void
    {
        update_option(self::OPTION, $this->vault->encrypt($key), false);
    }

    public function forget(): void
    {
        delete_option(self::OPTION);
    }
}
