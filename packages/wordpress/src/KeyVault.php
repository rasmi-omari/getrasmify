<?php

declare(strict_types=1);

namespace Rasmify\WordPress;

defined('ABSPATH') || exit;

/**
 * Stored format: scheme:fingerprint:base64(nonce . ciphertext).
 *
 * The fingerprint identifies the salts in use, which lets decrypt() tell a routine salt
 * rotation apart from tampering. Both look the same to the cipher.
 */
final class KeyVault
{
    private const CONTEXT = 'rasmify-api-key';
    private const GCM_NONCE = 12;
    private const GCM_TAG = 16;

    private readonly string $key;
    private readonly string $fingerprint;
    private readonly bool $useSodium;

    public function __construct(string $salt, ?bool $useSodium = null)
    {
        $this->key = hash_hkdf('sha256', $salt, 32, self::CONTEXT);
        $this->fingerprint = substr(hash_hmac('sha256', 'fingerprint', $this->key), 0, 12);
        $this->useSodium = $useSodium ?? function_exists('sodium_crypto_aead_xchacha20poly1305_ietf_encrypt');
    }

    public function encrypt(#[\SensitiveParameter] string $plaintext): string
    {
        if ($this->useSodium) {
            $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
            $sealed = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($plaintext, self::CONTEXT, $nonce, $this->key);
            return $this->pack('xc20p', $nonce . $sealed);
        }

        $nonce = random_bytes(self::GCM_NONCE);
        $tag = '';
        $sealed = openssl_encrypt(
            $plaintext,
            'aes-256-gcm',
            $this->key,
            OPENSSL_RAW_DATA,
            $nonce,
            $tag,
            self::CONTEXT,
            self::GCM_TAG
        );
        if ($sealed === false) {
            throw new \RuntimeException('Neither sodium nor OpenSSL AES-256-GCM is usable on this server.');
        }
        return $this->pack('a256gcm', $nonce . $tag . $sealed);
    }

    /** @throws VaultException */
    public function decrypt(string $stored): string
    {
        $parts = explode(':', $stored);
        $raw = count($parts) === 3 ? base64_decode($parts[2], true) : false;
        if ($raw === false) {
            throw VaultException::corrupted();
        }
        if (!hash_equals($this->fingerprint, $parts[1])) {
            throw VaultException::saltsChanged();
        }

        $plaintext = match ($parts[0]) {
            'xc20p' => $this->openSodium($raw),
            'a256gcm' => $this->openGcm($raw),
            default => false,
        };
        return $plaintext === false ? throw VaultException::corrupted() : $plaintext;
    }

    private function pack(string $scheme, string $raw): string
    {
        return $scheme . ':' . $this->fingerprint . ':' . base64_encode($raw);
    }

    private function openSodium(string $raw): string|false
    {
        $length = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
        if (strlen($raw) < $length + SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_ABYTES) {
            return false;
        }
        return sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(
            substr($raw, $length),
            self::CONTEXT,
            substr($raw, 0, $length),
            $this->key
        );
    }

    private function openGcm(string $raw): string|false
    {
        // OpenSSL accepts truncated GCM tags, so the length has to be checked here.
        if (strlen($raw) < self::GCM_NONCE + self::GCM_TAG) {
            return false;
        }
        return openssl_decrypt(
            substr($raw, self::GCM_NONCE + self::GCM_TAG),
            'aes-256-gcm',
            $this->key,
            OPENSSL_RAW_DATA,
            substr($raw, 0, self::GCM_NONCE),
            substr($raw, self::GCM_NONCE, self::GCM_TAG),
            self::CONTEXT
        );
    }
}
