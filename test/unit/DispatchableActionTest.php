<?php

use PHPUnit\Framework\TestCase;
use Taphra\Ai\Mcp\McpTool;
use Taphra\Controller;
use Taphra\CrudController;
use Taphra\FrontController;

class DispatchableActionTestController extends Controller
{
    public function index(): string { return 'index'; }
    public function show(int $id): string { return 'show ' . $id; }
    public function beforeAction(): void {}
    public function redirect(string $url): never { exit; }
    public function _internal(): void {}
    protected function helper(): void {}
    public static function factory(): void {}

    #[McpTool(name: 'get_time', description: 'Current time')]
    public function getTime(array $params): string { return 'now'; }
}

#[\Attribute(\Attribute::TARGET_METHOD)]
class DispatchableActionTestAdminTool extends McpTool {}

#[\Attribute(\Attribute::TARGET_METHOD)]
class DispatchableActionTestFeed extends \Taphra\Ai\Mcp\McpResource {}

#[\Attribute(\Attribute::TARGET_METHOD)]
class DispatchableActionTestAsk extends \Taphra\Ai\Mcp\McpPrompt {}

class DispatchableActionTestSubclassController extends Controller
{
    #[DispatchableActionTestAdminTool(name: 'wipe', description: 'admin only')]
    public function wipe(array $params = []): string { return 'WIPED'; }

    #[DispatchableActionTestFeed(uri: 'feed://all', name: 'Feed', description: 'All')]
    public function feed(array $params = []): string { return 'feed'; }

    #[DispatchableActionTestAsk(name: 'ask', description: 'Ask')]
    public function ask(array $params = []): string { return 'ask'; }

    public function plainAction(): string { return 'ok'; }
}

abstract class DispatchableActionTestCrud extends CrudController
{
}

final class DispatchableActionTestCrudController extends DispatchableActionTestCrud
{
    protected function datastoreClass(): string { return 'X'; }
    protected function formRequestClass(): string { return 'X'; }
    protected function resourceClass(): string { return 'X'; }
}

/**
 * A URL may only run the actions an application's controller declares. The base classes' public helpers and hooks
 * (sse, redirect, render, fileDirectRender, csrf, log, ...) were reachable as /<controller>/<method>/<args>, which let
 * anyone call phpinfo or getenv through sse() and send open redirects.
 */
class DispatchableActionTest extends TestCase
{
    private function controller(string $class): object
    {
        return (new ReflectionClass($class))->newInstanceWithoutConstructor();
    }

    public function testDeclaredActionsAreDispatchable(): void
    {
        $c = $this->controller(DispatchableActionTestController::class);
        $this->assertTrue(FrontController::isDispatchableAction($c, 'index'));
        $this->assertTrue(FrontController::isDispatchableAction($c, 'show'));
    }

    public function testBaseHelpersAndHooksAreNotDispatchable(): void
    {
        $c = $this->controller(DispatchableActionTestController::class);
        foreach (['sse', 'redirect', 'render', 'fileDirectRender', 'renderElement', 'renderPartial', 'emailRender',
                  'directRender', 'csrf', 'verifyCsrf', 'beforeAction', 'afterAction', 'beforeRender', 'afterRender',
                  'htmxRedirect', 'log', 'dbg', 'getInstance', 'validateParams', 'SSE', 'Redirect'] as $method) {
            $this->assertFalse(FrontController::isDispatchableAction($c, $method), $method . ' must not be a URL action');
        }
    }

    public function testOverridesOfBaseMethodsAreNotDispatchable(): void
    {
        $c = $this->controller(DispatchableActionTestController::class);
        $this->assertFalse(FrontController::isDispatchableAction($c, 'beforeAction'));
        $this->assertFalse(FrontController::isDispatchableAction($c, 'redirect'));
    }

    public function testPrivateStaticUnderscoreMagicAndMissingMethodsAreNotDispatchable(): void
    {
        $c = $this->controller(DispatchableActionTestController::class);
        foreach (['_internal', 'helper', 'factory', '__construct', 'nope', ''] as $method) {
            $this->assertFalse(FrontController::isDispatchableAction($c, $method), $method);
        }
    }

    public function testMcpToolMethodsAreNotUrlActions(): void
    {
        $c = $this->controller(DispatchableActionTestController::class);
        $this->assertFalse(FrontController::isDispatchableAction($c, 'getTime'));
    }

    public function testMethodsWithSubclassedMcpAttributesAreNotUrlActions(): void
    {
        $c = $this->controller(DispatchableActionTestSubclassController::class);
        $this->assertFalse(FrontController::isDispatchableAction($c, 'wipe'));
        $this->assertFalse(FrontController::isDispatchableAction($c, 'feed'));
        $this->assertFalse(FrontController::isDispatchableAction($c, 'ask'));
        $this->assertTrue(FrontController::isDispatchableAction($c, 'plainAction'));
    }

    public function testCrudActionsStayDispatchableButRestHelpersDoNot(): void
    {
        $c = $this->controller(DispatchableActionTestCrudController::class);
        foreach (['index', 'show', 'store', 'update', 'destroy'] as $method) {
            $this->assertTrue(FrontController::isDispatchableAction($c, $method), $method);
        }
        foreach (['json', 'created', 'noContent', 'apiError', 'resource', 'collection', 'datastoreClass'] as $method) {
            $this->assertFalse(FrontController::isDispatchableAction($c, $method), $method);
        }
    }
}
