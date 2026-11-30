<?php

use Taphra\Crypt;

/**
 * Tests for Taphra\Crypt (sodium/XSalsa20-Poly1305 implementation).
 *
 * encrypt() uses a random nonce, so output is non-deterministic — we
 * test round-trip integrity rather than a fixed ciphertext value.
 */
class CryptTest extends \PHPUnit\Framework\TestCase
{
    public function testEncryptProducesBase64(): void
    {
        $ct = Crypt::encrypt('hello', 'test-key-0123456789abcdef-0123456');
        $this->assertNotEmpty($ct);
        $this->assertNotFalse(base64_decode($ct, true));
    }

    public function testEncryptProducesUniqueOutputEachCall(): void
    {
        $ct1 = Crypt::encrypt('hello', 'test-key-0123456789abcdef-0123456');
        $ct2 = Crypt::encrypt('hello', 'test-key-0123456789abcdef-0123456');
        $this->assertNotSame($ct1, $ct2, 'Each call must use a fresh random nonce');
    }

    public function testDecryptRoundTrip(): void
    {
        $plain = 'my secret string';
        $key   = 'test-key-0123456789abcdef-0123456';
        $ct    = Crypt::encrypt($plain, $key);
        $this->assertSame($plain, Crypt::decrypt($ct, $key));
    }

    public function testDecryptWithWrongKeyReturnsFalse(): void
    {
        $ct = Crypt::encrypt('data', 'test-key-0123456789abcdef-0123456');
        $this->assertFalse(Crypt::decrypt($ct, 'test-key-0123456789abcdef-6543210'));
    }

    public function testDecryptTamperedCiphertextReturnsFalse(): void
    {
        $ct      = Crypt::encrypt('data', 'test-key-0123456789abcdef-0123456');
        $decoded = base64_decode($ct, true);
        // Flip the last byte to corrupt the ciphertext
        $decoded[strlen($decoded) - 1] = chr(ord($decoded[strlen($decoded) - 1]) ^ 0xFF);
        $this->assertFalse(Crypt::decrypt(base64_encode($decoded), 'test-key-0123456789abcdef-0123456'));
    }

    public function testDecryptTooShortReturnsFalse(): void
    {
        // Valid base64 but shorter than nonce + MAC minimum
        $this->assertFalse(Crypt::decrypt(base64_encode('short'), 'test-key-0123456789abcdef-0123456'));
    }

    public function testEncryptDecryptEmptyString(): void
    {
        $ct = Crypt::encrypt('', 'test-key-0123456789abcdef-0123456');
        $this->assertSame('', Crypt::decrypt($ct, 'test-key-0123456789abcdef-0123456'));
    }

    public function testEncryptDecryptBinaryData(): void
    {
        $binary = random_bytes(256);
        $ct     = Crypt::encrypt($binary, 'test-key-0123456789abcdef-0123456');
        $this->assertSame($binary, Crypt::decrypt($ct, 'test-key-0123456789abcdef-0123456'));
    }
}
