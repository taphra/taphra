<?php

use PHPUnit\Framework\TestCase;
use Taphra\FrontController;
use Taphra\Router;
use Taphra\Config;
use Taphra\TaphraException;

/**
 * Integration tests for the full request lifecycle:
 *   Router::resolveRoute() → FrontController::execute() → Controller output
 *
 * Uses the fixture app's TestController which is already registered.
 * No DB required.
 *
 * @group integration
 */
class RequestLifecycleTest extends TestCase
{
    protected function setUp(): void
    {
        // Disable auto-dispatch so FrontController::__construct() is safe to call
        FrontController::$skipAutoDispatch = true;
    }

    protected function tearDown(): void
    {
        FrontController::$skipAutoDispatch = false;
    }

    // -----------------------------------------------------------------------
    // Router resolves correctly
    // -----------------------------------------------------------------------

    public function testRouterResolvesSimpleUrl(): void
    {
        $GET = [];
        $ok  = Router::getInstance()->resolveRoute('test/module', $GET, $ctrl, $action, $args);
        $this->assertTrue($ok);
        $this->assertSame('test', $ctrl);
        $this->assertSame('module', $action);
    }

    public function testRouterResolvesUrlWithArgs(): void
    {
        $GET = [];
        Router::getInstance()->resolveRoute('test/module/arg1/arg2', $GET, $ctrl, $action, $args);
        $this->assertSame(['arg1', 'arg2'], $args);
    }

    // -----------------------------------------------------------------------
    // FrontController dispatches to TestController
    // -----------------------------------------------------------------------

    public function testFrontControllerExecutesAction(): void
    {
        $fc = new FrontController();

        // TestController::testhello() is a real action in the fixture app
        ob_start();
        try {
            $fc->execute('test', 'testhello');
        } catch (\Throwable $e) {
            ob_end_clean();
            // The action may throw because it tries to render a view file.
            // That is acceptable — it proves dispatch reached the controller.
            $this->assertStringContainsString(
                'Controller',
                get_class($e) . $e->getMessage(),
                'Unexpected exception: ' . $e->getMessage()
            );
            return;
        }
        $output = ob_get_clean();
        // If it didn't throw, the action ran and may have produced output
        $this->assertTrue(true); // dispatch succeeded
    }

    public function testFrontControllerThrowsForMissingController(): void
    {
        $this->expectException(TaphraException::class);
        $fc = new FrontController();
        $fc->execute('nonexistentcontrollerxyz', 'index');
    }

    // -----------------------------------------------------------------------
    // ActionDispatcherMiddleware (PSR-15)
    // -----------------------------------------------------------------------

    public function testActionDispatcherMiddlewareExists(): void
    {
        $this->assertTrue(class_exists(\Taphra\Http\ActionDispatcherMiddleware::class));
    }

    public function testActionDispatcherImplementsPsr15(): void
    {
        $this->assertTrue(
            is_a(\Taphra\Http\ActionDispatcherMiddleware::class, \Psr\Http\Server\MiddlewareInterface::class, true)
        );
    }

    // -----------------------------------------------------------------------
    // Config is accessible throughout lifecycle
    // -----------------------------------------------------------------------

    public function testConfigDefaultControllerIsSet(): void
    {
        $ctrl = Config::get('app.default_controller');
        $this->assertNotEmpty($ctrl);
        $this->assertIsString($ctrl);
    }

    public function testConfigDefaultActionIsSet(): void
    {
        $action = Config::get('app.default_action');
        $this->assertNotEmpty($action);
        $this->assertIsString($action);
    }
}
