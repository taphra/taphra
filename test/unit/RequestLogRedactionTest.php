<?php

use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Taphra\Http\RequestLogMiddleware;

/**
 * The request log (logging.log_requests, read by `php taphra debug:request`)
 * never holds credentials: cookies, Authorization, headers named like a
 * token, secret, key or password, and such fields in the query string and
 * the body are written as [redacted].
 */
#[Group('unit')]
class RequestLogRedactionTest extends TestCase
{
    /** Every value the log must not contain. */
    private const SECRETS = ['s3ss10n-id', 'Bearer abc.def.ghi', 'hunter2', 'csrf-value', 'api-key-value', 'client-secret-value', 'reset-token-value', 'set-cookie-value'];

    private string $logFile = '';

    protected function tearDown(): void
    {
        if ($this->logFile !== '' && is_file($this->logFile)) {
            unlink($this->logFile);
        }
    }

    /** @return array<string, mixed> the last entry the middleware wrote */
    private function logged(ServerRequestInterface $request): array
    {
        $this->logFile = APP_TMP_PATH . DIRECTORY_SEPARATOR . 'Log' . DIRECTORY_SEPARATOR . 'request-redaction-test.log';
        @unlink($this->logFile);
        $handler = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return (new Psr17Factory())->createResponse(200);
            }
        };
        (new RequestLogMiddleware($this->logFile))->process($request, $handler);
        $lines = file($this->logFile, FILE_IGNORE_NEW_LINES) ?: [];
        $this->assertNotSame([], $lines);
        $raw = (string) end($lines);
        foreach (self::SECRETS as $secret) {
            $this->assertStringNotContainsString($secret, $raw);
            $this->assertStringNotContainsString(rawurlencode($secret), $raw);
        }
        return json_decode($raw, true);
    }

    public function testCredentialHeadersAndJsonBodyFieldsAreRedacted(): void
    {
        $body = json_encode([
            'email'       => 'ada@example.com',
            'password'    => 'hunter2',
            '_csrf_token' => 'csrf-value',
            'profile'     => ['api_key' => 'api-key-value', 'keyword' => 'shoes'],
            'max_items'   => 3,
        ]);
        $request = new ServerRequest('POST', '/api/login', [
            'Authorization'   => 'Bearer abc.def.ghi',
            'Cookie'          => 'PHPSESSID=s3ss10n-id',
            'X-CSRF-Token'    => 'csrf-value',
            'X-Api-Key'       => 'api-key-value',
            'X-Client-Secret' => 'client-secret-value',
            'Accept'          => 'application/json',
            'Content-Type'    => 'application/json',
        ], $body);

        $entry = $this->logged($request);
        $this->assertSame('[redacted]', $entry['headers']['Authorization']);
        $this->assertSame('[redacted]', $entry['headers']['Cookie']);
        $this->assertSame('[redacted]', $entry['headers']['X-CSRF-Token']);
        $this->assertSame('[redacted]', $entry['headers']['X-Api-Key']);
        $this->assertSame('[redacted]', $entry['headers']['X-Client-Secret']);
        $this->assertSame('application/json', $entry['headers']['Accept'], 'other headers are kept');

        $logged = json_decode($entry['body'], true);
        $this->assertSame('ada@example.com', $logged['email']);
        $this->assertSame('[redacted]', $logged['password']);
        $this->assertSame('[redacted]', $logged['_csrf_token']);
        $this->assertSame('[redacted]', $logged['profile']['api_key']);
        $this->assertSame('shoes', $logged['profile']['keyword'], 'a word that merely contains "key" is kept');
        $this->assertSame(3, $logged['max_items']);
    }

    public function testFormBodyFieldsAreRedacted(): void
    {
        $request = new ServerRequest('POST', '/login', ['Content-Type' => 'application/x-www-form-urlencoded'],
            'email=ada%40example.com&password=hunter2&_csrf_token=csrf-value&user%5Bnew_password%5D=hunter2&remember=1');

        $entry = $this->logged($request);
        $this->assertSame('email=ada%40example.com&password=[redacted]&_csrf_token=[redacted]&user%5Bnew_password%5D=[redacted]&remember=1', $entry['body']);
    }

    public function testABodyWithNoCredentialsIsLoggedAsSent(): void
    {
        $body    = "{\n  \"title\": \"Hello\"\n}";
        $entry   = $this->logged(new ServerRequest('POST', '/api/posts', ['Content-Type' => 'application/json'], $body));
        $this->assertSame($body, $entry['body']);
    }

    public function testEntriesWrittenOutsideThePipelineAreRedactedToo(): void
    {
        // The skeleton's indexcommon.php passes the HTTP_* entries of $_SERVER
        // and REQUEST_URI, query string included.
        $file  = APP_TMP_PATH . DIRECTORY_SEPARATOR . 'Log' . DIRECTORY_SEPARATOR . 'requests.log';
        $saved = is_file($file) ? file_get_contents($file) : null;
        try {
            RequestLogMiddleware::writeEntry('GET', '/password/reset?token=reset-token-value&page=2', 200, 1.5, [
                'HTTP_COOKIE'        => 'PHPSESSID=s3ss10n-id',
                'HTTP_AUTHORIZATION' => 'Bearer abc.def.ghi',
                'HTTP_X_XSRF_TOKEN'  => 'csrf-value',
                'HTTP_SET_COOKIE'    => 'set-cookie-value',
                'HTTP_HOST'          => 'localhost',
            ]);
            $lines = file($file, FILE_IGNORE_NEW_LINES) ?: [];
            $raw   = (string) end($lines);
            foreach (self::SECRETS as $secret) {
                $this->assertStringNotContainsString($secret, $raw);
            }
            $entry = json_decode($raw, true);
            $this->assertSame('/password/reset?token=[redacted]&page=2', $entry['uri']);
            $this->assertSame('[redacted]', $entry['headers']['HTTP_COOKIE']);
            $this->assertSame('[redacted]', $entry['headers']['HTTP_AUTHORIZATION']);
            $this->assertSame('[redacted]', $entry['headers']['HTTP_X_XSRF_TOKEN']);
            $this->assertSame('[redacted]', $entry['headers']['HTTP_SET_COOKIE']);
            $this->assertSame('localhost', $entry['headers']['HTTP_HOST']);
        } finally {
            $saved === null ? @unlink($file) : file_put_contents($file, $saved);
        }
    }

    /**
     * Final review: pass, pw, otp, code, jwt, pin, session ids, a JSON body
     * that does not parse and a token in the path reached the log.
     */
    public function testShortCredentialNamesSessionIdsBadJsonAndPathTokensAreRedacted(): void
    {
        $body = json_encode([
            'email' => 'ada@example.com', 'pass' => 'hunter2', 'otp' => '123456', 'reset_code' => '654321',
            'jwt' => 'eyJ.x.y', 'userPin' => '1234', 'credentials' => ['user' => 'u', 'pw' => 'p'],
            'shipping' => 'express', 'keyword' => 'shoes', 'country' => 'FR',
        ]);
        $logged = json_decode(RequestLogMiddleware::redactBody($body), true);
        foreach (['pass', 'otp', 'reset_code', 'jwt', 'userPin', 'credentials'] as $field) {
            $this->assertSame('[redacted]', $logged[$field], $field);
        }
        $this->assertSame(['ada@example.com', 'express', 'shoes', 'FR'], [$logged['email'], $logged['shipping'], $logged['keyword'], $logged['country']]);

        $this->assertSame('[redacted] (17 bytes, not JSON or form data)', RequestLogMiddleware::redactBody('{"password":"x",}'));
        $this->assertSame('[redacted] (15 bytes, not JSON or form data)', RequestLogMiddleware::redactBody('secret: hunter2'));

        $headers = RequestLogMiddleware::redactHeaders(['Mcp-Session-Id' => 's3ss', 'X-Auth' => 'tok', 'X-Session' => 'x', 'Accept' => 'text/html']);
        $this->assertSame(['Mcp-Session-Id' => '[redacted]', 'X-Auth' => '[redacted]', 'X-Session' => '[redacted]', 'Accept' => 'text/html'], $headers);

        $token = '9f8e7d6c5b4a39281706f5e4d3c2b1a0';
        $this->assertSame('/reset/[redacted]?sid=[redacted]&code=[redacted]&page=2',
            RequestLogMiddleware::redactUri("/reset/$token?sid=abc&code=777&page=2"));
        $this->assertSame('/verify/[redacted]', RequestLogMiddleware::redactUri('/verify/eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOjF9.c2lnbmF0dXJl'));
        foreach (['/blog/2026-11-29-release-notes', '/users/12345678901234567890', '/docs/getting-started-with-taphra'] as $kept) {
            $this->assertSame($kept, RequestLogMiddleware::redactUri($kept));
        }
    }
}
