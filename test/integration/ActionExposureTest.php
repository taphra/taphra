<?php

use Taphra\Testing\HttpTestCase;

/**
 * End to end: the base controller's helpers must not be reachable from a URL.
 */
class ActionExposureTest extends HttpTestCase
{
    public function testSseHelperCannotRunPhpinfo(): void
    {
        $response = $this->get('/index/sse/phpinfo');
        $response->assertNotFound();
        $response->assertDontSee('PHP Version');
        $response->assertDontSee('phpinfo()');
    }

    public function testSseHelperCannotDumpTheEnvironment(): void
    {
        putenv('TAPHRA_EXPOSURE_CANARY=do-not-leak');
        try {
            $response = $this->get('/index/sse/getenv');
            $response->assertNotFound();
            $response->assertDontSee('do-not-leak');
        } finally {
            putenv('TAPHRA_EXPOSURE_CANARY');
        }
    }

    public function testRedirectHelperIsNotAnOpenRedirect(): void
    {
        $response = $this->get('/index/redirect/%5C%5Cevil.example');
        $response->assertNotFound();
        $response->assertHeaderMissing('Location');
    }

    public function testRenderHelpersAreNotUrlActions(): void
    {
        $this->get('/index/fileDirectRender/x')->assertNotFound();
        $this->get('/index/render/index')->assertNotFound();
        $this->get('/index/beforeAction')->assertNotFound();
    }
}
