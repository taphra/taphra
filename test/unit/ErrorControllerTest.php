<?php

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Taphra\ErrorController;

/**
 * The error page a web request gets comes from the app's own Views folder.
 */
#[Group('unit')]
class ErrorControllerTest extends TestCase
{
    private array $server;

    protected function setUp(): void
    {
        $this->server = $_SERVER;
        $_SERVER['HTTP_ACCEPT'] = 'text/html';
    }

    /** An ErrorController that answers as for a web request (onError() writes to STDERR in the console). */
    private function web(): ErrorController
    {
        return new class extends ErrorController {
            protected function runsInConsole(): bool { return false; }
        };
    }

    /**
     * Final review: the console was told apart by $_SERVER['argc'], which a
     * web server sets from the query string when register_argc_argv is on
     * (PHP's default without a php.ini, as in the official Docker images):
     * the error then went to STDERR and the visitor got an empty page.
     */
    public function testTheConsoleIsToldApartByThePhpSapi(): void
    {
        $controller = new class extends ErrorController {
            public function console(): bool { return $this->runsInConsole(); }
        };
        $_SERVER['argc'] = 1;   // what a web request with ?x=1 carries
        $this->assertSame(PHP_SAPI === 'cli', $controller->console());
        unset($_SERVER['argc'], $_SERVER['argv']);
        $this->assertSame(PHP_SAPI === 'cli', $controller->console(), 'a console run without argc');
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->server;
        // onError() sets the response status; later in-process requests
        // (HttpTestCase) read it, so put back the default.
        http_response_code(200);
    }

    public function testNotFoundRendersTheAppError404View(): void
    {
        ob_start();
        try {
            $this->web()->onError(['errno' => 0, 'errstr' => 'Page Cannot be Found']);
        } finally {
            $html = (string) ob_get_clean();
        }

        // test/fixtures/app/Views/error404.tpl.php
        $this->assertStringContainsString('404 error', $html);
    }

    public function testMissingTemplateFallsBackToInlineHtml(): void
    {
        $this->assertFileDoesNotExist(APP_VIEW_PATH . '/error500.tpl.php');

        ob_start();
        try {
            $this->web()->onError(['errno' => 0, 'errstr' => 'Something broke']);
        } finally {
            $html = (string) ob_get_clean();
        }

        $this->assertStringContainsString('500', $html);
        $this->assertStringContainsString('Internal Server Error', $html);
    }

    public function testUncaughtHttpExceptionKeepsItsStatus(): void
    {
        $controller = new class extends ErrorController {
            public function code(array $errorArr): int { return $this->resolveHttpCode($errorArr); }
        };

        $this->assertSame(403, $controller->code(['errno' => 403, 'errstr' => 'Exception: Forbidden']));
        $this->assertSame(404, $controller->code(['errno' => 0, 'errstr' => "Exception: Missing controller class 'App\\Controllers\\NopeController' for route 'Nope'."]));
        // 512 is E_USER_WARNING, not an HTTP status.
        $this->assertSame(500, $controller->code(['errno' => E_USER_WARNING, 'errstr' => 'Something odd in x.php on line 3']));
    }

    public function testJsonErrorsHideDetailsInProduction(): void
    {
        $_SERVER['HTTP_ACCEPT'] = 'application/json';
        $mode = $GLOBALS['APP_MODE'] ?? null;
        $GLOBALS['APP_MODE'] = TPHR_PRODUCTION;
        ob_start();
        try {
            $this->web()->onError(['errno' => 0, 'errstr' => 'Exception: SQLSTATE[42S02] in /srv/app/x.php']);
        } finally {
            $json = (string) ob_get_clean();
            $GLOBALS['APP_MODE'] = $mode;
        }

        $this->assertSame(['error' => true, 'message' => 'Internal Server Error', 'code' => 500], json_decode($json, true));
    }

    /** Final review: staging sent the raw exception message; only development shows it. */
    public function testJsonErrorsShowTheMessageInDevelopmentOnly(): void
    {
        $_SERVER['HTTP_ACCEPT'] = 'application/json';
        $mode = $GLOBALS['APP_MODE'] ?? null;
        $error = ['errno' => 0, 'errstr' => 'Exception: SQLSTATE[42S02] in /srv/app/x.php'];
        try {
            foreach ([TPHR_STAGING => 'Internal Server Error', TPHR_PRODUCTION => 'Internal Server Error',
                      TPHR_DEVELOPMENT => $error['errstr']] as $appMode => $message) {
                $GLOBALS['APP_MODE'] = $appMode;
                ob_start();
                try {
                    $this->web()->onError($error);
                } finally {
                    $json = (string) ob_get_clean();
                }
                $this->assertSame(['error' => true, 'message' => $message, 'code' => 500], json_decode($json, true), $appMode);
            }
        } finally {
            $GLOBALS['APP_MODE'] = $mode;
        }
    }

    public function testShutdownHandlerIgnoresAnEarlierWarning(): void
    {
        // error_get_last() still holds this silenced warning when the request
        // ends; it must not be reported again as a fatal error.
        @trigger_error('a silenced warning', E_USER_WARNING);

        ob_start();
        try {
            \Taphra\ErrorHandling::handleShutdown();
        } finally {
            $out = (string) ob_get_clean();
        }

        $this->assertSame('', $out);
        error_clear_last();
    }

    /** @return string output of onError() for an HttpException with $code */
    private function render(int $code, string $message): string
    {
        ob_start();
        try {
            $this->web()->onError(['errno' => $code, 'errstr' => 'Exception: ' . $message]);
        } finally {
            $out = (string) ob_get_clean();
        }
        return $out;
    }

    public function testClientErrorsGetTheirOwnPageNotThe500One(): void
    {
        // 403 and 429 used to render the error500 view.
        $forbidden = $this->render(403, 'Forbidden');
        $this->assertStringContainsString('403', $forbidden);
        $this->assertStringContainsString('Forbidden', $forbidden);
        $this->assertStringNotContainsString('Internal Server Error', $forbidden);

        $this->assertStringContainsString('Too Many Requests', $this->render(429, 'Too Many Requests'));
    }

    public function testAnAppViewForTheStatusIsUsed(): void
    {
        $file = APP_VIEW_PATH . '/error429.tpl.php';
        file_put_contents($file, 'slow down: <?= $httpCode ?> <?= $reasonPhrase ?>');
        try {
            $this->assertStringContainsString('slow down: 429 Too Many Requests', $this->render(429, 'Too Many Requests'));
        } finally {
            unlink($file);
        }
    }

    public function testProductionJsonErrorsUseTheStatusReasonPhrase(): void
    {
        // 401 and 405 used to say "Internal Server Error".
        $_SERVER['HTTP_ACCEPT'] = 'application/json';
        $mode = $GLOBALS['APP_MODE'] ?? null;
        $GLOBALS['APP_MODE'] = TPHR_PRODUCTION;
        try {
            foreach ([401 => 'Unauthorized', 405 => 'Method Not Allowed', 429 => 'Too Many Requests', 503 => 'Service Unavailable'] as $code => $phrase) {
                $json = json_decode($this->render($code, 'detail with /srv/app/secret.php'), true);
                $this->assertSame(['error' => true, 'message' => $phrase, 'code' => $code], $json);
            }
        } finally {
            $GLOBALS['APP_MODE'] = $mode;
        }
    }
}
