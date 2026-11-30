<?php

use Taphra\Crypt;

/**
 * Pest-style tests for Taphra\Crypt.
 *
 * Run with: php vendor/bin/pest test/pest --bootstrap test/pest/pest.php --configuration test/phpunit.xml
 */

test('encrypt returns base64 string', function () {
    $ct = Crypt::encrypt('hello', 'test-key-0123456789abcdef-0123456');
    expect($ct)->toBeString()->not->toBeEmpty();
    expect(base64_decode($ct, true))->not->toBeFalse();
});

test('encrypt produces unique output each call', function () {
    $ct1 = Crypt::encrypt('hello', 'test-key-0123456789abcdef-0123456');
    $ct2 = Crypt::encrypt('hello', 'test-key-0123456789abcdef-0123456');
    expect($ct1)->not->toBe($ct2);
});

test('decrypt round-trips correctly', function () {
    $plain = 'the quick brown fox';
    $ct    = Crypt::encrypt($plain, 'test-key-0123456789abcdef-0123456');
    expect(Crypt::decrypt($ct, 'test-key-0123456789abcdef-0123456'))->toBe($plain);
});

test('decrypt with wrong key returns false', function () {
    $ct = Crypt::encrypt('test-key-0123456789abcdef-0123456', 'test-key-0123456789abcdef-0123456');
    expect(Crypt::decrypt($ct, 'test-key-0123456789abcdef-6543210'))->toBeFalse();
});

test('decrypt tampered ciphertext returns false', function () {
    $ct      = Crypt::encrypt('data', 'test-key-0123456789abcdef-0123456');
    $decoded = base64_decode($ct, true);
    $decoded[strlen($decoded) - 1] = chr(ord($decoded[strlen($decoded) - 1]) ^ 0xFF);
    expect(Crypt::decrypt(base64_encode($decoded), 'test-key-0123456789abcdef-0123456'))->toBeFalse();
});

test('decrypt too-short input returns false', function () {
    expect(Crypt::decrypt(base64_encode(str_repeat('x', 10)), 'test-key-0123456789abcdef-0123456'))->toBeFalse();
});

test('encrypt and decrypt empty string', function () {
    $ct = Crypt::encrypt('', 'test-key-0123456789abcdef-0123456');
    expect(Crypt::decrypt($ct, 'test-key-0123456789abcdef-0123456'))->toBe('');
});
