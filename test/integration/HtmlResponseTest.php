<?php

use PHPUnit\Framework\Attributes\Group;
use Taphra\FrontController;
use Taphra\RestController;
use Taphra\Router;
use Taphra\Testing\HttpTestCase;

/** An HTML controller (not a RestController) with the actions of these tests. */
class HtmlResponseFormController extends \Taphra\Controller
{
    /** @var list<string> the hooks that ran, in order */
    public static array $hooks = [];

    public function store(): string
    {
        return $this->seeOther('/inbox');
    }

    public function page(): string
    {
        $this->header('Cache-Control', 'no-store');
        $this->header('X-Frame-Options', 'DENY');
        return 'a page';
    }

    public function partial(): string
    {
        if ($this->isHtmx()) {
            $this->htmxTriggerEvent('saved')->htmxPushUrl('/items/7')->htmxReswap('outerHTML')->htmxRetarget('#list');
            return 'the partial';
        }
        return 'the full page';
    }

    public function plain(): string
    {
        return 'plain';
    }

    public function headers(): string
    {
        return (string) json_encode(\Taphra\Request::headers()['X-TRACE'] ?? null);
    }

    public function badRedirect(): string
    {
        return $this->seeOther("/inbox\r\nSet-Cookie: x=1");
    }

    public function afterRender(string &$renderedContent): void
    {
        self::$hooks[] = 'afterRender';
    }

    public function afterAction(string &$renderedContent): void
    {
        self::$hooks[] = 'afterAction';
    }
}

/**
 * HTML controllers can answer with a redirect and headers that an
 * in-process test sees (#11): seeOther() returns a 303 with Location instead
 * of ending the process as redirect() does, header() reaches the PSR-7
 * response, and HttpTestCase puts the request headers in $_SERVER (isHtmx())
 * and starts each request at status 200.
 */
#[Group('integration')]
class HtmlResponseTest extends HttpTestCase
{
    public static function setUpBeforeClass(): void
    {
        Router::getInstance()->addRoute('POST', '/html-form/store', 'htmlresponseform/store');
    }

    public function testSeeOtherAnswers303WithLocation(): void
    {
        HtmlResponseFormController::$hooks = [];
        $this->post('/html-form/store', ['title' => 'x'])
            ->assertStatus(303)
            ->assertRedirect('/inbox')
            ->assertBodyEmpty();
        $this->assertSame(['afterRender', 'afterAction'], HtmlResponseFormController::$hooks, 'the request ends normally');
    }

    public function testTheNextRequestStartsAt200(): void
    {
        $this->post('/html-form/store')->assertStatus(303);
        $this->get('/htmlresponseform/plain')->assertOk()->assertBodyEquals('plain')->assertHeaderMissing('Location');
    }

    public function testHeaderReachesTheResponse(): void
    {
        $this->get('/htmlresponseform/page')
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store')
            ->assertHeader('X-Frame-Options', 'DENY');
    }

    public function testRequestHeadersAreInServerWhileTheRequestRuns(): void
    {
        $this->get('/htmlresponseform/partial')->assertBodyEquals('the full page');
        $this->get('/htmlresponseform/partial', ['HX-Request' => 'true'])
            ->assertBodyEquals('the partial')
            ->assertHeader('HX-Trigger', 'saved')
            ->assertHeader('HX-Push-Url', '/items/7')
            ->assertHeader('HX-Reswap', 'outerHTML')
            ->assertHeader('HX-Retarget', '#list');
        $this->assertArrayNotHasKey('HTTP_HX_REQUEST', $_SERVER, '$_SERVER is put back');

        $this->get('/htmlresponseform/headers', ['X-Trace' => 'one'])->assertBodyEquals('"one"');
        $this->get('/htmlresponseform/headers', ['X-Trace' => 'two'])->assertBodyEquals('"two"');
        $this->get('/htmlresponseform/headers')->assertBodyEquals('null');
    }

    public function testALineBreakInTheUrlIsRefused(): void
    {
        $this->get('/htmlresponseform/badRedirect')->assertServerError()->assertHeaderMissing('Location')->assertHeaderMissing('Set-Cookie');
    }

    public function testTheHelpersAreNotActions(): void
    {
        $this->get('/htmlresponseform/seeOther')->assertNotFound();
        $this->get('/htmlresponseform/header')->assertNotFound();
    }

    public function testTheDefaultEntryAnswersTheSame(): void
    {
        $server = $_SERVER;
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI']    = '/html-form/store';
        $_SERVER['SCRIPT_NAME']    = '/index.php';
        FrontController::$skipAutoDispatch = false;
        RestController::flushPendingHeaders();
        ob_start();
        try {
            new FrontController();
            $this->assertSame('', ob_get_contents());
            $this->assertSame(303, http_response_code());
            // header() sends Location with PHP's header() (not visible from the CLI) and keeps it for a PSR-7 response.
            $this->assertSame(['Location' => '/inbox'], RestController::flushPendingHeaders());
        } finally {
            ob_end_clean();
            FrontController::$skipAutoDispatch = true;
            $_SERVER = $server;
            http_response_code(200);
        }
    }
}
