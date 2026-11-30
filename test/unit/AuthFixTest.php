<?php

use PHPUnit\Framework\TestCase;
use Taphra\Auth;
use Taphra\Auth\UnusablePasswordException;

/**
 * Review F07: passwords were hashed with bcrypt, which reads only the first
 * 72 bytes, so a long password and another that only shared its first 72
 * bytes both logged in; and a NUL byte made password_hash() throw (a 500).
 * Auth::hashPassword() now uses Argon2id where PHP has it, and with bcrypt
 * refuses what bcrypt would cut; a NUL byte is refused with a clear
 * exception.
 */
class AuthFixTest extends TestCase
{
    protected function tearDown(): void
    {
        Auth::setPasswordAlgorithm(null);
    }

    private function requireArgon2id(): void
    {
        if (!in_array('argon2id', password_algos(), true)) {
            $this->markTestSkipped('This PHP build has no Argon2id.');
        }
    }

    public function testArgon2idIsUsedAndReadsTheWholePassword(): void
    {
        $this->requireArgon2id();
        $this->assertSame('argon2id', Auth::passwordAlgorithm());
        $hash = Auth::hashPassword(str_repeat('x', 72) . 'SECRET-SUFFIX');
        $this->assertSame('argon2id', password_get_info($hash)['algoName']);
        $this->assertTrue(Auth::verifyPassword(str_repeat('x', 72) . 'SECRET-SUFFIX', $hash));
        $this->assertFalse(Auth::verifyPassword(str_repeat('x', 72) . 'WRONG-SUFFIX', $hash));
    }

    public function testANulByteIsRefusedWithEitherAlgorithm(): void
    {
        foreach (array_filter([PASSWORD_BCRYPT, in_array('argon2id', password_algos(), true) ? 'argon2id' : null]) as $algorithm) {
            Auth::setPasswordAlgorithm($algorithm);
            try {
                Auth::hashPassword("valid-long\0password");
                $this->fail("$algorithm hashed a password with a NUL byte");
            } catch (UnusablePasswordException $e) {
                $this->assertStringContainsString('NUL', $e->getMessage());
            }
        }
    }

    public function testBcryptRefusesWhatItWouldCutCountingBytes(): void
    {
        Auth::setPasswordAlgorithm(PASSWORD_BCRYPT);
        $this->assertSame(PASSWORD_BCRYPT, password_get_info(Auth::hashPassword(str_repeat('x', 72)))['algo']);
        $this->assertNotEmpty(Auth::hashPassword(str_repeat('é', 36)), '36 two-byte characters are 72 bytes');

        foreach ([str_repeat('x', 73), str_repeat('é', 37), str_repeat('x', 72) . 'SECRET-SUFFIX'] as $tooLong) {
            try {
                Auth::hashPassword($tooLong);
                $this->fail(strlen($tooLong) . ' bytes were hashed with bcrypt');
            } catch (UnusablePasswordException $e) {
                $this->assertStringContainsString('72 bytes', $e->getMessage());
            }
        }
    }

    public function testNeedsRehashUpgradesBcryptHashesWhenArgon2idIsAvailable(): void
    {
        $this->requireArgon2id();
        $bcrypt = password_hash('correct horse', PASSWORD_BCRYPT);
        $this->assertTrue(Auth::needsRehash($bcrypt));
        $this->assertTrue(Auth::verifyPassword('correct horse', $bcrypt), 'existing bcrypt hashes still verify');
        $this->assertFalse(Auth::needsRehash(Auth::hashPassword('correct horse')));

        Auth::setPasswordAlgorithm(PASSWORD_BCRYPT);
        $this->assertFalse(Auth::needsRehash($bcrypt), 'bcrypt at the default cost is current when bcrypt is chosen');
    }

    public function testTheUnknownAccountCheckUsesTheCurrentAlgorithm(): void
    {
        $dummy = new ReflectionMethod(Auth::class, 'dummyHash');
        foreach (array_filter([PASSWORD_BCRYPT, in_array('argon2id', password_algos(), true) ? 'argon2id' : null]) as $algorithm) {
            Auth::setPasswordAlgorithm($algorithm);
            $real = password_get_info(Auth::hashPassword('correct horse'));
            $fake = password_get_info($dummy->invoke(null));
            $this->assertSame($real['algo'], $fake['algo'], $algorithm);
            $this->assertSame($real['options'], $fake['options'], $algorithm);
            $this->assertFalse(Auth::verifyPassword('correct horse', null));
        }
    }

    public function testAnUnavailableAlgorithmIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Auth::setPasswordAlgorithm('md5');
    }
}
