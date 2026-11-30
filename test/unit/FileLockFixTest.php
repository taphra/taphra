<?php

use PHPUnit\Framework\TestCase;
use Taphra\Lock\FileLock;

/**
 * FileLock::releaseLock() on a handle that never took the lock called
 * flock(null) and threw a TypeError. It now returns false.
 */
class FileLockFixTest extends TestCase
{
    public function testReleasingALockThatWasNotTakenReturnsFalse(): void
    {
        $this->assertFalse((new FileLock('file-lock-fix-' . bin2hex(random_bytes(4))))->releaseLock());
    }

    public function testATakenLockIsStillReleased(): void
    {
        $lock = new FileLock('file-lock-fix-' . bin2hex(random_bytes(4)));

        $this->assertTrue($lock->getLock());
        $this->assertTrue($lock->releaseLock());
    }
}
