<?php

use PHPUnit\Framework\Attributes\Group;
use Taphra\FrontController;
use Taphra\RestController;
use Taphra\Router;
use Taphra\Testing\HttpTestCase;

/** An HTML controller that sets one header three times, in alternating case. */
class HeaderCaseHtmlController extends \Taphra\Controller
{
    public function probe(): string
    {
        $this->header('X-Probe', 'first');
        $this->header('x-probe', 'second');
        $this->header('X-Probe', 'third');
        return 'html';
    }
}

/** The same with RestController's header(). */
class HeaderCaseApiController extends RestController
{
    public function probe(): string
    {
        $this->header('X-PROBE', 'first');
        $this->header('x-probe', 'second');
        $this->header('X-PROBE', 'third');
        return $this->json(['ok' => true]);
    }
}

/**
 * Regression test: the response header collector (RestController::emitHeader(),
 * used by Controller::header() and RestController::header()) kept one entry
 * per spelling of a name, so header('X-Probe', 'first'), header('x-probe',
 * 'second'), header('X-Probe', 'third') gave the PSR-7 response 'second'.
 * Header names are case-insensitive: the last value set now wins, as with
 * PHP's header().
 */
#[Group('unit')]
class ResponseHeaderCaseFixTest extends HttpTestCase
{
    public static function setUpBeforeClass(): void
    {
        Router::getInstance()->addRoute('GET', '/header-case/html', 'headercasehtml/probe');
        Router::getInstance()->addRoute('GET', '/header-case/api', 'headercaseapi/probe');
    }

    public function testTheLastValueWinsInAnHtmlController(): void
    {
        $response = $this->get('/header-case/html')->assertOk()->assertHeader('X-Probe', 'third');
        $this->assertCount(1, array_filter(array_keys($response->getPsr7Response()->getHeaders()), fn ($n) => strcasecmp($n, 'X-Probe') === 0));
    }

    public function testTheLastValueWinsInARestController(): void
    {
        $this->get('/header-case/api')->assertOk()->assertHeader('X-Probe', 'third');
    }

    public function testTheCollectorKeepsOneEntryOnTheDefaultEntry(): void
    {
        $server = $_SERVER;
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI']    = '/header-case/html';
        $_SERVER['SCRIPT_NAME']    = '/index.php';
        FrontController::$skipAutoDispatch = false;
        RestController::flushPendingHeaders();
        ob_start();
        try {
            new FrontController();
            $this->assertSame(['X-Probe' => 'third'], RestController::flushPendingHeaders());
        } finally {
            ob_end_clean();
            FrontController::$skipAutoDispatch = true;
            $_SERVER = $server;
        }
    }
}
