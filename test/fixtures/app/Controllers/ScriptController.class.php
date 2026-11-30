<?php

class ScriptController extends TestappController {
  
  public function beforeAction() {
    parent::beforeAction();
    $this->pageTitle = "";
  }


  public function index(mixed $arg1, mixed $arg2): void {
    echo "argument 1 $arg1 \n";
    echo "argument 2 $arg2 \n";
  }
  
}
