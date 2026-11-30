<?php

use PHPUnit\Framework\TestCase;
use Taphra\Crypt;

/**
 * Comprehensive unit tests for Taphra\Crypt (sodium XSalsa20-Poly1305).
 * Tests live here in addition to the legacy CryptTest.php.
 */
class CryptUnitTest extends TestCase
{
    /** 32-byte keys: encrypt() refuses shorter ones. */
    private const KEY   = 'unit-test-key-0123456789abcdef-00';
    private const OTHER = 'unit-test-key-0123456789abcdef-01';

    public function testEncryptReturnsString(): void
    {
        $this->assertIsString(Crypt::encrypt('data', self::KEY));
    }

    public function testEncryptOutputIsValidBase64(): void
    {
        $ct      = Crypt::encrypt('data', self::KEY);
        $decoded = base64_decode($ct, true);
        $this->assertNotFalse($decoded);
    }

    public function testEncryptOutputMinimumLength(): void
    {
        // Output must be at least nonce (24) + MAC (16) = 40 bytes before base64
        $ct      = Crypt::encrypt('', self::KEY);
        $decoded = base64_decode($ct, true);
        $this->assertGreaterThanOrEqual(
            SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES,
            strlen($decoded)
        );
    }

    public function testEncryptIsNonDeterministic(): void
    {
        $ct1 = Crypt::encrypt('same input', self::KEY);
        $ct2 = Crypt::encrypt('same input', self::KEY);
        $this->assertNotSame($ct1, $ct2, 'Random nonce must make ciphertexts unique');
    }

    public function testDecryptRoundTrip(): void
    {
        foreach (['', 'hello', str_repeat('x', 10000)] as $plain) {
            $ct = Crypt::encrypt($plain, self::KEY);
            $this->assertSame($plain, Crypt::decrypt($ct, self::KEY), "Failed for input length ".strlen($plain));
        }
    }

    public function testDecryptWrongKeyReturnsFalse(): void
    {
        $ct = Crypt::encrypt('secret', self::KEY);
        $this->assertFalse(Crypt::decrypt($ct, self::OTHER));
    }

    public function testDecryptTamperedCiphertextReturnsFalse(): void
    {
        $ct      = Crypt::encrypt('data', self::KEY);
        $decoded = base64_decode($ct, true);
        $decoded[strlen($decoded) - 1] = chr(ord($decoded[strlen($decoded) - 1]) ^ 0xFF);
        $this->assertFalse(Crypt::decrypt(base64_encode($decoded), self::KEY));
    }

    public function testDecryptInvalidBase64ReturnsFalse(): void
    {
        $this->assertFalse(Crypt::decrypt('!!!not-base64!!!', self::KEY));
    }

    public function testDecryptTooShortReturnsFalse(): void
    {
        // 10 bytes decoded is shorter than nonce + MAC minimum (40 bytes)
        $this->assertFalse(Crypt::decrypt(base64_encode(str_repeat('x', 10)), self::KEY));
    }

    public function testEncryptDecryptBinaryData(): void
    {
        $binary = random_bytes(512);
        $ct     = Crypt::encrypt($binary, self::KEY);
        $this->assertSame($binary, Crypt::decrypt($ct, self::KEY));
    }

    public function testLongKeysWork(): void
    {
        foreach ([str_repeat('k', 32), str_repeat('k', 1024), random_bytes(32)] as $key) {
            $ct = Crypt::encrypt('test', $key);
            $this->assertSame('test', Crypt::decrypt($ct, $key));
        }
    }

    public function testEncryptRejectsShortOrEmptyKeys(): void
    {
        foreach (['', 'k', 'secret', str_repeat('k', 31)] as $key) {
            try {
                Crypt::encrypt('test', $key);
                $this->fail('encrypt() accepted a ' . strlen($key) . '-byte key');
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('at least 32 bytes', $e->getMessage());
            }
        }
    }

    public function testNewCiphertextsAreSaltedPerMessage(): void
    {
        $decoded = base64_decode(Crypt::encrypt('x', self::KEY), true);
        // marker (4) + salt (16) + nonce (24) + MAC (16) + 1 byte of plaintext
        $this->assertSame(4 + 16 + 24 + 16 + 1, strlen($decoded));
        $this->assertSame("TPC\x02", substr($decoded, 0, 4));
    }

    /**
     * Ciphertexts written by the previous implementation (nonce + secretbox,
     * key = unsalted BLAKE2b of the secret, any key length) still decrypt.
     */
    public function testDecryptsCiphertextsFromThePreviousFormat(): void
    {
        $this->assertSame('legacy secret',
            Crypt::decrypt('Mg7wrJ+Lmh5lWetjpYCz/mOyKZHCHbo6oPgo3BJ7EjGmauhua4UPQCEuddfpXKKl7BXka+4=', 'secret'));
        $this->assertSame('legacy with app key',
            Crypt::decrypt('Y6emU4wNwCPOLJzX3vc/8VZYgdhrt4D6TcaLj/TP7FiCMrhzUe2u3XYaBVm0sAvn2eMaCL0YqBSEPew=', str_repeat('ab', 32)));
        $this->assertSame('empty key data',
            Crypt::decrypt('b18LAiFs8Ooa1YY4oeRP/6Vrh4giqBNSGOxTSUAPqtphRyekXv1dZU1RQrs4a7WRdqNGdSep', ''));
        $this->assertFalse(
            Crypt::decrypt('Mg7wrJ+Lmh5lWetjpYCz/mOyKZHCHbo6oPgo3BJ7EjGmauhua4UPQCEuddfpXKKl7BXka+4=', 'secreT'));
    }

    public function testLegacyCiphertextThatStartsWithTheMarkerStillDecrypts(): void
    {
        // Build an old-format ciphertext whose random nonce begins with the new marker bytes.
        $key   = 'short';
        $nonce = "TPC\x02" . random_bytes(20);
        $ct    = base64_encode($nonce . sodium_crypto_secretbox('a plaintext long enough to reach the new format branch', $nonce,
                     sodium_crypto_generichash($key, '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES)));
        $this->assertSame('a plaintext long enough to reach the new format branch', Crypt::decrypt($ct, $key));
    }

    public function testPassphraseRoundTripAndSeparation(): void
    {
        $ct = Crypt::encryptWithPassphrase('for humans', 'correct horse battery staple');
        $this->assertSame('for humans', Crypt::decryptWithPassphrase($ct, 'correct horse battery staple'));
        $this->assertFalse(Crypt::decryptWithPassphrase($ct, 'wrong horse'));
        // The two APIs never read each other's output.
        $this->assertFalse(Crypt::decrypt($ct, 'correct horse battery staple'));
        $this->assertFalse(Crypt::decryptWithPassphrase(Crypt::encrypt('k', self::KEY), self::KEY));
        $this->assertNotSame($ct, Crypt::encryptWithPassphrase('for humans', 'correct horse battery staple'));
    }

    public function testPassphraseRejectsEmpty(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Crypt::encryptWithPassphrase('x', '');
    }

    public function testPassphraseTamperReturnsFalse(): void
    {
        $decoded = base64_decode(Crypt::encryptWithPassphrase('data', 'pass phrase'), true);
        $decoded[strlen($decoded) - 1] = chr(ord($decoded[strlen($decoded) - 1]) ^ 0x01);
        $this->assertFalse(Crypt::decryptWithPassphrase(base64_encode($decoded), 'pass phrase'));
    }
}
