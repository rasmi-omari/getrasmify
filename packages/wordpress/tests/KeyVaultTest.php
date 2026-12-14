<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use Rasmify\WordPress\KeyVault;
use Rasmify\WordPress\VaultException;

final class KeyVaultTest extends PluginTestCase
{
    /** @return iterable<string, array{bool}> */
    public static function ciphers(): iterable
    {
        yield 'sodium' => [true];
        yield 'openssl' => [false];
    }

    #[DataProvider('ciphers')]
    public function testRoundTrip(bool $sodium): void
    {
        $vault = new KeyVault('salt', $sodium);
        $first = $vault->encrypt(self::KEY);
        self::assertStringNotContainsString(self::KEY, (string) base64_decode(explode(':', $first)[2]));
        self::assertNotSame($first, $vault->encrypt(self::KEY));
        self::assertSame(self::KEY, $vault->decrypt($first));
    }

    public function testValuesStayReadableWhenTheAvailableCipherChanges(): void
    {
        $stored = (new KeyVault('salt', false))->encrypt(self::KEY);
        self::assertSame(self::KEY, (new KeyVault('salt', true))->decrypt($stored));
    }

    #[DataProvider('ciphers')]
    public function testEveryFlippedByteIsDetected(bool $sodium): void
    {
        $vault = new KeyVault('salt', $sodium);
        [$scheme, $fingerprint, $payload] = explode(':', $vault->encrypt(self::KEY));
        $raw = (string) base64_decode($payload);

        for ($i = 0; $i < strlen($raw); $i++) {
            $tampered = $raw;
            $tampered[$i] = chr(ord($tampered[$i]) ^ 1);
            try {
                $vault->decrypt("$scheme:$fingerprint:" . base64_encode($tampered));
                self::fail("Byte $i was changed without being noticed.");
            } catch (VaultException $e) {
                self::assertFalse($e->saltsChanged);
            }
        }
    }

    #[DataProvider('ciphers')]
    public function testTruncatedPayloads(bool $sodium): void
    {
        $vault = new KeyVault('salt', $sodium);
        // An empty plaintext leaves only nonce and tag, so cutting bytes shortens the tag itself.
        [$scheme, $fingerprint, $payload] = explode(':', $vault->encrypt(''));
        $this->expectException(VaultException::class);
        $vault->decrypt("$scheme:$fingerprint:" . base64_encode(substr((string) base64_decode($payload), 0, -8)));
    }

    public function testUnrecognisedValues(): void
    {
        $vault = new KeyVault('salt');
        foreach (['', 'plain-text-key', 'a:b:c:d', 'xc20p:abc:***'] as $value) {
            try {
                $vault->decrypt($value);
                self::fail("Accepted '$value'");
            } catch (VaultException $e) {
                self::assertFalse($e->saltsChanged);
            }
        }
    }

    public function testRotatedSaltsAreReportedAsSuch(): void
    {
        $stored = (new KeyVault('old'))->encrypt(self::KEY);
        try {
            (new KeyVault('new'))->decrypt($stored);
            self::fail('Decrypted with the wrong salts.');
        } catch (VaultException $e) {
            self::assertTrue($e->saltsChanged);
        }
    }
}
