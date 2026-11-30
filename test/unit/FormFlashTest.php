<?php

use PHPUnit\Framework\TestCase;
use Taphra\Http\ErrorBag;
use Taphra\Http\FormFlash;
use Taphra\Security;

/**
 * Errors and old input from a failed form submission reach the page that
 * shows the form again, once, and passwords are never kept.
 *
 * Each "request" here is a FormFlash::reset() + ErrorBag::reset(), what
 * RequestState::reset() does between requests in worker mode.
 */
class FormFlashTest extends TestCase
{
    protected function setUp(): void
    {
        $_SESSION = [];
        $_COOKIE  = [];
        self::nextRequest();
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
        self::nextRequest();
    }

    private static function nextRequest(): void
    {
        FormFlash::reset();
        ErrorBag::reset();
    }

    public function testRedirectBackShowsTheDataOnTheNextPageOnly(): void
    {
        // POST: validation failed, redirect back (nothing read in this request)
        FormFlash::put(['email' => ['Email is invalid.']], ['email' => 'bob@', 'name' => 'Bob']);

        // GET the form again: errors and input are there
        self::nextRequest();
        $this->assertSame('Email is invalid.', error('email'));
        $this->assertSame('bob@', old('email'));
        $this->assertSame('Bob', old('name'));

        // Any later page starts clean
        self::nextRequest();
        $this->assertSame('', error('email'));
        $this->assertSame('', old('email'));
        $this->assertArrayNotHasKey('_tphr_old', $_SESSION);
    }

    public function testFormRenderedAgainInPlaceDoesNotLeakIntoTheNextPage(): void
    {
        // withErrors() + render() in the same request: shown now...
        FormFlash::put(['name' => ['Name is required.']], ['name' => '']);
        $this->assertSame('Name is required.', error('name'));

        // ...and not again on the next page.
        self::nextRequest();
        $this->assertSame('', error('name'));
    }

    public function testPasswordLikeFieldsAreNeverKeptAsOldInput(): void
    {
        FormFlash::put(['x' => ['bad']], [
            'email'                 => 'a@b.c',
            'password'              => 'hunter2-secret',
            'password_confirmation' => 'hunter2-secret',
            'current_password'      => 'old-secret',
            '_csrf_token'           => 'abc',
            'api_secret'            => 's',
            'card'                  => ['card_number' => '4111', 'holder' => 'Bob', 'cvc' => '123'],
        ]);

        $old = FormFlash::old();
        $this->assertSame('a@b.c', $old['email']);
        $this->assertSame(['holder' => 'Bob'], $old['card']);
        foreach (['password', 'password_confirmation', 'current_password', '_csrf_token', 'api_secret'] as $key) {
            $this->assertArrayNotHasKey($key, $old);
        }
        $this->assertStringNotContainsString('hunter2', serialize($_SESSION));
        $this->assertSame('', old('password'));
    }

    public function testValuesSetDirectlyInTheSessionStillRead(): void
    {
        $_SESSION['_tphr_old'] = ['name' => '<b>'];
        $this->assertSame('&lt;b&gt;', old('name'));
        self::nextRequest();
        $this->assertSame('&lt;b&gt;', old('name'));
    }

    public function testArrayValuesDoNotBreakFieldHelpers(): void
    {
        FormFlash::put([], ['tags' => ['a', 'b']]);
        $this->assertNull(FormFlash::oldValue('tags'));
        $this->assertSame('', old('tags'));
    }

    public function testPullErrorsReadsThemOnce(): void
    {
        FormFlash::put(['a' => ['A']]);
        self::nextRequest();
        $this->assertSame(['a' => ['A']], FormFlash::pullErrors());
        $this->assertSame([], FormFlash::errors());
    }

    public function testCsrfTokenIsRefusedWithoutASessionCookie(): void
    {
        // No session and no cookie: nothing can hold a token.
        $this->assertFalse(Security::validateCsrfToken(str_repeat('a', 64)));
    }
}
