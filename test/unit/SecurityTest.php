<?php

use PHPUnit\Framework\TestCase;
use Taphra\Security;

/**
 * Unit tests for Taphra\Security (fully static API).
 * No DB, no session (CSRF token tests use an in-memory session handler).
 */
class SecurityTest extends TestCase
{
    // -----------------------------------------------------------------------
    // sanitize
    // -----------------------------------------------------------------------

    public function testSanitizeEscapesHtml(): void
    {
        $this->assertSame('&lt;script&gt;', Security::sanitize('<script>'));
    }

    public function testSanitizeEscapesQuotes(): void
    {
        $this->assertSame('&quot;hello&quot; &amp; &#039;world&#039;', Security::sanitize('"hello" & \'world\''));
    }

    public function testSanitizeDoesNotDoubleBackslash(): void
    {
        // No magic_quotes-era backslash doubling — raw backslash passes through.
        $this->assertSame('a\\b', Security::sanitize('a\\b'));
    }

    public function testSanitizeHandlesArray(): void
    {
        $result = Security::sanitize(['<b>bold</b>', '"quoted"']);
        $this->assertIsArray($result);
        $this->assertSame('&lt;b&gt;bold&lt;/b&gt;', $result[0]);
        $this->assertSame('&quot;quoted&quot;', $result[1]);
    }

    public function testSanitizeHandlesNestedArray(): void
    {
        $result = Security::sanitize([['<em>x</em>']]);
        $this->assertSame('&lt;em&gt;x&lt;/em&gt;', $result[0][0]);
    }

    public function testSanitizePassesThroughSafeString(): void
    {
        $this->assertSame('hello world 123', Security::sanitize('hello world 123'));
    }

    // -----------------------------------------------------------------------
    // stripTags
    // -----------------------------------------------------------------------

    public function testStripTagsStripsHtml(): void
    {
        $this->assertSame('bold text', Security::stripTags('<b>bold</b> text'));
    }

    public function testStripTagsHandlesArray(): void
    {
        $result = Security::stripTags(['<p>paragraph</p>', '<em>emphasis</em>']);
        $this->assertSame(['paragraph', 'emphasis'], $result);
    }

    public function testStripTagsAllowedTags(): void
    {
        $input  = '<b>bold</b> and <i>italic</i> and <script>evil()</script>';
        $result = Security::stripTags($input, ['<b>', '<i>']);
        $this->assertSame('<b>bold</b> and <i>italic</i> and evil()', $result);
    }

    // -----------------------------------------------------------------------
    // cleanXSS
    // -----------------------------------------------------------------------

    public function testCleanXssStripsScriptTag(): void
    {
        $result = Security::cleanXSS('<script>alert(1)</script>Hello');
        $this->assertStringNotContainsString('<script>', $result);
        $this->assertStringContainsString('Hello', $result);
    }

    public function testCleanXssStripsInlineEventHandlers(): void
    {
        $result = Security::cleanXSS('<a onclick="evil()">click</a>');
        $this->assertStringNotContainsString('onclick', $result);
        $this->assertStringContainsString('click', $result);
    }

    public function testCleanXssStripsJavascriptUri(): void
    {
        $result = Security::cleanXSS('<a href="javascript:alert(1)">x</a>');
        $this->assertStringNotContainsString('javascript:', $result);
    }

    public function testCleanXssStripsIframe(): void
    {
        $result = Security::cleanXSS('<iframe src="evil.html"></iframe>');
        $this->assertStringNotContainsString('<iframe', $result);
    }

    public function testCleanXssStripsDataUri(): void
    {
        $result = Security::cleanXSS('data:text/html,<script>evil()</script>');
        $this->assertStringNotContainsString('data:', $result);
    }

    public function testCleanXssHandlesEncodedPayload(): void
    {
        // Entity-encoded attack vector must be decoded and stripped.
        $result = Security::cleanXSS('&lt;script&gt;alert(1)&lt;/script&gt;');
        $this->assertStringNotContainsString('<script>', $result);
    }

    public function testCleanXssHandlesArray(): void
    {
        $result = Security::cleanXSS(['<script>x</script>', '<b>ok</b>']);
        $this->assertIsArray($result);
        $this->assertStringNotContainsString('<script>', $result[0]);
    }

    public function testCleanXssPassesThroughNonString(): void
    {
        $this->assertSame(42, Security::cleanXSS(42));
        $this->assertNull(Security::cleanXSS(null));
    }

    // -----------------------------------------------------------------------
    // nonce
    // -----------------------------------------------------------------------

    public function testNonceReturnsSameValueWithinRequest(): void
    {
        Security::resetNonce();
        $n1 = Security::nonce();
        $n2 = Security::nonce();
        $this->assertSame($n1, $n2);
    }

    public function testNonceIsBase64(): void
    {
        Security::resetNonce();
        $nonce = Security::nonce();
        $this->assertNotFalse(base64_decode($nonce, true));
    }

    public function testResetNonceGeneratesNewValue(): void
    {
        Security::resetNonce();
        $before = Security::nonce();
        Security::resetNonce();
        $after = Security::nonce();
        // Two independent nonces — statistically cannot be equal.
        $this->assertNotSame($before, $after);
    }

    // -----------------------------------------------------------------------
    // CSRF — generateCsrfToken / validateCsrfToken
    // -----------------------------------------------------------------------

    /** @var array In-memory session store shared across save-handler callbacks */
    private static $memSessions = [];

    private function startTestSession(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }

        $store = &self::$memSessions;
        session_set_save_handler(
            function ($path, $name) { return true; },
            function () { return true; },
            function ($id) use (&$store) { return $store[$id] ?? ''; },
            function ($id, $data) use (&$store) { $store[$id] = $data; return true; },
            function ($id) use (&$store) { unset($store[$id]); return true; },
            function ($max) { return true; }
        );
        session_start();
    }

    public function testGenerateCsrfTokenReturns64HexChars(): void
    {
        $token = Security::generateCsrfToken();
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $token);
    }

    public function testGenerateCsrfTokenStableWithinSession(): void
    {
        // Calling generateCsrfToken() multiple times with the same formId must
        // return the same token. This is required so a layout that embeds the
        // token (e.g. in a meta tag for HTMX) does not overwrite the token
        // already embedded in a form field rendered earlier on the same page.
        $t1 = Security::generateCsrfToken('form1');
        $t2 = Security::generateCsrfToken('form1');
        $this->assertSame($t1, $t2);
    }

    public function testGenerateCsrfTokenDifferentForDifferentFormIds(): void
    {
        // Different formIds should produce independent tokens.
        $t1 = Security::generateCsrfToken('formA');
        $t2 = Security::generateCsrfToken('formB');
        $this->assertNotSame($t1, $t2);
    }

    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    public function testValidateCsrfTokenAcceptsCorrectToken(): void
    {
        $this->startTestSession();
        $token = Security::generateCsrfToken('login');
        $this->assertTrue(Security::validateCsrfToken($token, 'login'));
    }

    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    public function testValidateCsrfTokenRejectsWrongToken(): void
    {
        $this->startTestSession();
        Security::generateCsrfToken('reg');
        $this->assertFalse(Security::validateCsrfToken('deadbeef', 'reg'));
    }

    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    public function testValidateCsrfTokenRejectsNonString(): void
    {
        $this->startTestSession();
        Security::generateCsrfToken('x');
        $this->assertFalse(Security::validateCsrfToken(null, 'x'));
        $this->assertFalse(Security::validateCsrfToken([], 'x'));
        $this->assertFalse(Security::validateCsrfToken(123, 'x'));
    }

    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    public function testCsrfFormIdIsolation(): void
    {
        $this->startTestSession();
        $t1 = Security::generateCsrfToken('formA');
        $t2 = Security::generateCsrfToken('formB');
        $this->assertFalse(Security::validateCsrfToken($t1, 'formB'));
        $this->assertTrue(Security::validateCsrfToken($t2, 'formB'));
    }

    // -----------------------------------------------------------------------
    // HtmlHelper::formOpen() CSRF field name — regression
    // -----------------------------------------------------------------------

    /**
     * formOpen() must emit a hidden field named '_csrf_token' (single underscore).
     * Previously it emitted '__csrf_token' (double underscore), which did not match
     * the name read by Controller::verifyCsrf(), causing every form POST to fail.
     *
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    public function testFormOpenEmitsSingleUnderscoreCsrfFieldName(): void
    {
        $this->startTestSession();
        // HtmlHelper requires a View reference but formOpen() never uses it.
        // Use an anonymous subclass that skips the View-dependent constructor.
        $helper = new class extends \Taphra\HtmlHelper { public function __construct() {} };
        $html   = $helper->formOpen('/login', 'POST');
        $this->assertStringContainsString('name="_csrf_token"', $html,
            'formOpen() must use name="_csrf_token" (single underscore) to match verifyCsrf()');
        $this->assertStringNotContainsString('name="__csrf_token"', $html,
            'formOpen() must NOT use name="__csrf_token" (double underscore)');
    }
}
