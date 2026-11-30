<?php

use Taphra\Controller;

class ControllerTest extends PHPUnit_Framework_TestCase {

  public function testRender() {
    $controller = new Controller();
    $view = $controller->render('error404', null, false);
    
    $this->assertInternalType('integer', strpos($view, '404 error'));
  }

  public function testFileDirectRender() {
    $controller = new Controller();
    $view = $controller->fileDirectRender(APP_VIEW_PATH . SEP . 'error404.tpl.php', null, false);
    
    $this->assertInternalType('integer', strpos($view, '404 error'));
  }

  public function testDirectRender() {
    $controller = new Controller();
    $view = $controller->directRender('error404', null, false);
    
    $this->assertInternalType('integer', strpos($view, '404 error'));
  }

  public function testEmailRender() {
    $controller = new Controller();
    $params['customerName'] = 'My customer name';
    $view = $controller->emailRender('welcome', null, $params, false);
    
    $this->assertInternalType('integer', strpos($view, 'My customer name'));
  }

  public function testRenderElement() {
    $controller = new Controller();
    $controller->myName = 'Slim Shady';
    $view = $controller->renderElement('file', array(), false);
    
    $this->assertInternalType('integer', strpos($view, 'Slim Shady'));
  }

  public function testGetNormalizedThemeName() {
    $controller = new Controller();
    $controller->theme = 'test';
    $this->assertSame('test', $controller->getNormalizedThemeName());
  }
}
