<?php

use PHPUnit\Framework\TestCase;
use Taphra\Auth;

/**
 * Final review: a login for an unknown email skipped the password hash, so
 * it answered much faster than one for a real account and the timing told
 * which emails exist. Auth::verifyPassword($password, null) checks a dummy
 * hash of the same cost and answers false.
 */
class AuthPasswordTest extends TestCase
{
    public function testHashAndVerify(): void
    {
        $hash = Auth::hashPassword('correct horse');
        $this->assertTrue(Auth::verifyPassword('correct horse', $hash));
        $this->assertFalse(Auth::verifyPassword('wrong', $hash));
    }

    public function testNoStoredHashIsFalseAfterAHashOfTheSameCost(): void
    {
        $hash = Auth::hashPassword('correct horse');
        $time = static function (callable $check): float {
            $best = INF;
            for ($i = 0; $i < 3; $i++) {
                $start = hrtime(true);
                $check();
                $best = min($best, (hrtime(true) - $start) / 1e6);
            }
            return $best;
        };

        $known   = $time(fn () => Auth::verifyPassword('wrong', $hash));
        $unknown = $time(fn () => $this->assertFalse(Auth::verifyPassword('wrong', null)));
        $empty   = $time(fn () => $this->assertFalse(Auth::verifyPassword('', '')));

        // bcrypt at the default cost takes tens of milliseconds; skipping it, under one.
        $this->assertGreaterThan($known * 0.5, $unknown, "unknown email: {$unknown} ms, known: {$known} ms");
        $this->assertGreaterThan($known * 0.5, $empty, "empty hash: {$empty} ms, known: {$known} ms");
    }
}
