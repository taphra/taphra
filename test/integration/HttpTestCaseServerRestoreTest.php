<?php

use PHPUnit\Framework\Attributes\Group;
use Taphra\Router;
use Taphra\Testing\HttpTestCase;

/** Reads, removes or changes $_SERVER['HTTP_X_WORKSPACE_ID'] as an app's gate might. */
class ServerRestoreProbeController extends \Taphra\Controller
{
    public function read(): string
    {
        return (string) ($_SERVER['HTTP_X_WORKSPACE_ID'] ?? '(none)');
    }

    public function drop(): string
    {
        unset($_SERVER['HTTP_X_WORKSPACE_ID']);
        return 'dropped';
    }

    public function change(): string
    {
        $_SERVER['HTTP_X_WORKSPACE_ID'] = 'chosen-by-the-app';
        return 'changed';
    }
}

/**
 * HttpTestCase puts request headers in $_SERVER while a request runs, and
 * afterwards puts back only the keys that still hold the value it wrote: a
 * key the app removed or changed during the request keeps the app's change,
 * as on 1.0.2, where the headers never reached $_SERVER (an app test may
 * check that its own gate removed a header entry).
 */
#[Group('integration')]
class HttpTestCaseServerRestoreTest extends HttpTestCase
{
    public static function setUpBeforeClass(): void
    {
        $router = Router::getInstance();
        foreach (['read', 'drop', 'change'] as $action) {
            $router->addRoute('GET', '/server-restore/' . $action, 'serverrestoreprobe/' . $action);
        }
    }

    protected function tearDown(): void
    {
        unset($_SERVER['HTTP_X_WORKSPACE_ID']);
        parent::tearDown();
    }

    public function testAKeyTheAppRemovesStaysRemoved(): void
    {
        $_SERVER['HTTP_X_WORKSPACE_ID'] = 'default';
        $this->get('/server-restore/drop', ['X-Workspace-Id' => 'default'])->assertOk();
        $this->assertArrayNotHasKey('HTTP_X_WORKSPACE_ID', $_SERVER);
    }

    public function testAKeyTheAppChangesKeepsTheAppsValue(): void
    {
        $_SERVER['HTTP_X_WORKSPACE_ID'] = 'set-by-the-test';
        $this->get('/server-restore/change', ['X-Workspace-Id' => 'sent'])->assertOk();
        $this->assertSame('chosen-by-the-app', $_SERVER['HTTP_X_WORKSPACE_ID']);
    }

    public function testAKeyTheAppLeavesIsPutBack(): void
    {
        $_SERVER['HTTP_X_WORKSPACE_ID'] = 'set-by-the-test';
        $this->get('/server-restore/read', ['X-Workspace-Id' => 'sent'])->assertBodyEquals('sent');
        $this->assertSame('set-by-the-test', $_SERVER['HTTP_X_WORKSPACE_ID']);

        unset($_SERVER['HTTP_X_WORKSPACE_ID']);
        $this->get('/server-restore/read', ['X-Workspace-Id' => 'sent'])->assertBodyEquals('sent');
        $this->assertArrayNotHasKey('HTTP_X_WORKSPACE_ID', $_SERVER);
        $this->get('/server-restore/read')->assertBodyEquals('(none)');
    }
}
