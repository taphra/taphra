<?php

use Taphra\ErrorController;

class TestappErrorController extends ErrorController {
  
  /**
   *
   * @param array $errorArr  (keys: errno,errstr,context,trace)
   */
  public function onError(array $errorArr): void {
    parent::onError($errorArr);
  }
  
}
