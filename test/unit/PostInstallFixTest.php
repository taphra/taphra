<?php

use PHPUnit\Framework\TestCase;
use Taphra\Console\PostInstall;

/**
 * PostInstall, PostInstallScript and setup looked for the text APP_SECRET_KEY
 * anywhere in .env, then replaced only an APP_SECRET_KEY= line. A .env whose
 * comment mentioned the name got no key at all, and success was reported.
 * All three now use PostInstall::withSecretKey(), which checks for a real
 * APP_SECRET_KEY= line.
 */
class PostInstallFixTest extends TestCase
{
    public function testAKeyIsAddedWhenOnlyACommentMentionsIt(): void
    {
        $env = "# APP_SECRET_KEY is generated on install\nAPP_ENV=dev\n";

        $this->assertSame(
            "# APP_SECRET_KEY is generated on install\nAPP_ENV=dev\nAPP_SECRET_KEY=abc123\n",
            PostInstall::withSecretKey($env, 'abc123')
        );
    }

    public function testAnExistingKeyLineGetsTheNewValue(): void
    {
        $this->assertSame(
            "# APP_SECRET_KEY: keep it secret\nAPP_SECRET_KEY=abc123\nAPP_ENV=dev\n",
            PostInstall::withSecretKey("# APP_SECRET_KEY: keep it secret\nAPP_SECRET_KEY=old\nAPP_ENV=dev\n", 'abc123')
        );
    }

    public function testEmptyAndUnterminatedFiles(): void
    {
        $this->assertSame("APP_SECRET_KEY=abc\n", PostInstall::withSecretKey('', 'abc'));
        $this->assertSame("APP_ENV=dev\nAPP_SECRET_KEY=abc\n", PostInstall::withSecretKey('APP_ENV=dev', 'abc'));
    }

    public function testTheKeyIsWrittenAsGiven(): void
    {
        $this->assertSame("APP_SECRET_KEY=\$1\\0\n", PostInstall::withSecretKey("APP_SECRET_KEY=x\n", '$1\\0'));
    }
}
