<?php

use PHPUnit\Framework\Attributes\Group;
use Taphra\ErrorController;
use Taphra\FrontController;
use Taphra\Testing\HttpTestCase;

/** An error controller that keeps ErrorController::onError() as it is. */
class ErrorFixPlainErrorController extends ErrorController
{
}

/** An ordinary controller with an action that happens to be called onError. */
class ErrorFixFormController extends \Taphra\Controller
{
    /** An action named like the error hook. */
    public function onError(): string
    {
        return 'form error page';
    }
}

/**
 * Regression tests for #13: ErrorController::onError() could be called by
 * URL (GET /appError/onError), which ran it without its argument and logged
 * a 500. The base-class methods that are never actions now include
 * ErrorController's for error controllers, as routing.md says.
 */
#[Group('unit')]
class ErrorControllerFixTest extends HttpTestCase
{
    public function testOnErrorIsNotAnActionOfAnErrorController(): void
    {
        $this->assertFalse(FrontController::isDispatchableAction(new ErrorFixPlainErrorController(), 'onError'));
        $this->assertFalse(FrontController::isDispatchableAction(new TestappErrorController(), 'onError'), 'not even when overridden');
        $this->assertFalse(FrontController::isDispatchableAction(new TestappErrorController(), 'ONERROR'));
    }

    public function testOnErrorByUrlIsNotFound(): void
    {
        $this->get('/testappError/onError')->assertNotFound()->assertDontSee('TypeError');
        $this->get('/errorFixPlainError/onError')->assertNotFound();
    }

    public function testAnotherControllerMayStillHaveAnActionNamedOnError(): void
    {
        $this->assertTrue(FrontController::isDispatchableAction(new ErrorFixFormController(), 'onError'));
        $this->get('/errorFixForm/onError')->assertOk()->assertSee('form error page');
    }
}
