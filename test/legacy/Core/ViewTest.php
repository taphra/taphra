<?php

use Taphra\Controller;
use Taphra\View;
use Taphra\Cache\CacheRules;

class ViewTestController extends Controller{
  public $myName = 'Jingleheimer';
}

class ViewTest extends \PHPUnit_Framework_TestCase {
  public function testCanParseElement() {
  	$tc = new ViewTestController;
    $view = new View('ViewTestController', 'index');
    $view->controllerObj = $tc;
    
    $expectedOutput = 'Hello world! I\'m a test element.<br>
Hello, my name is Jingleheimer';
    
    $this->assertSame($expectedOutput, $view->element('file', array(), null, true));
  }
  
  public function testCanRenderOutput() {
    $view = new View;
    
    $expectedOutput = 'I\'m a test file doing what I can, gonna eat all the roast beef as fast as I can!';
    
    $output = $view->render(APP_VIEW_PATH . DIRECTORY_SEPARATOR . 'testview.tpl.php', array('food' => 'roast beef'), true);
    $this->assertSame($expectedOutput, $output);
  }
  
  public function testCanGetViewVars() {
    $view = new View;
    $view->render(APP_VIEW_PATH . DIRECTORY_SEPARATOR . 'testview.tpl.php', array(
        'food' => 'roast beef',
        'charSet' => true,
    ), true);
    
    $expectedOutput = array('_view__charSet' => true);
    $this->assertSame($expectedOutput, $view->getViewVars());
  }
  
  public function testCanuseHelpers() {
    $view = new View;
    
    $helpers = array(
        'Bart', 'Homer', 'Maggey', 'Lisa', 'Marge', 'SantasLittleHelper', 'Snowball'
    );
    
    $view->useHelpers($helpers);
    
    $expectedOutput = array(
        'BartHelper', 'HomerHelper', 'MaggeyHelper', 'LisaHelper',
        'MargeHelper', 'SantasLittleHelper', 'SnowballHelper'
    );
    
    $this->assertSame($expectedOutput, $view->getHelpers());
  }
  
  public function testTitleIsChangeable() {
    $view = new View;
    $view->setTitle('testTitle');
    $this->assertSame('testTitle', $view->getTitle());
  }
  
  public function testDoctypeIsChangeable() {
    $view = new View;
    $view->setDocType('testDocType');
    $this->assertSame('testDocType', $view->getDocType());
  }
  
  public function testLangIsChangeable() {
    $view = new View;
    $view->setLang('testLang');
    $this->assertSame('testLang', $view->getLang());
  }
  
  public function testCharsetIsChangeable() {
    $view = new View;
    $view->setCharset('testCharset');
    $this->assertSame('testCharset', $view->getCharset());
  }
  
  public function testCanAddCssData() {
    $view = new View;
    $view->addCss('testCss1', true);
    $view->addCss('testCss2', false);
    
    $cssArray = array(
        
        array(
            
          'css'     => 'testCss1',
          'inline'  => true,
          
        ),
        
        array(
        
          'css'     => 'testCss2',
          'inline'  => false,
        
        ),
        
    );
    
    $this->assertSame($cssArray, $view->getCss());
  }
  
  public function testCanAddJsData() {
    $view = new View;
    $view->addJs('testJs1', true);
    $view->addJs('testJs2', false);
    
    $jsArray = array(
    
        array(
    
            'js'     => 'testJs1',
            'inline'  => true,
    
        ),
    
        array(
    
            'js'     => 'testJs2',
            'inline'  => false,
    
        ),
    
    );
    
    $this->assertSame($jsArray, $view->getJs());
  }
  
  public function testCanSetCssArray() {
    $view = new View;
    
    $cssFiles = array(
        
        'file1.css',
        'file2.css',
        
    );
    
    $view->setCss($cssFiles, true);
    
    $cssArray1 = array(
    
        array(
    
            'css'     => 'file1.css',
            'inline'  => true,
    
        ),
    
        array(
    
            'css'     => 'file2.css',
            'inline'  => true,
    
        ),
    
    );
    
    $this->assertSame($cssArray1, $view->getCss());
    
    $view->setCss($cssFiles, false);
    
    $cssArray2 = array(
    
        array(
    
            'css'     => 'file1.css',
            'inline'  => false,
    
        ),
    
        array(
    
            'css'     => 'file2.css',
            'inline'  => false,
    
        ),
    
    );
    
    $this->assertSame($cssArray2, $view->getCss());
  }
  
  public function testCanSetJsArray() {
    $view = new View;
    
    $jsFiles = array(
        
        'file1.js',
        'file2.js',
        
    );
    
    $view->setJs($jsFiles, true);
    
    $jsArray1 = array(
    
        array(
    
            'js'     => 'file1.js',
            'inline'  => true,
    
        ),
    
        array(
    
            'js'     => 'file2.js',
            'inline'  => true,
    
        ),
    
    );
    
    $this->assertSame($jsArray1, $view->getJs());
    
    $view->setJs($jsFiles, false);
    
    $jsArray2 = array(
    
        array(
    
            'js'     => 'file1.js',
            'inline'  => false,
    
        ),
    
        array(
    
            'js'     => 'file2.js',
            'inline'  => false,
    
        ),
    
    );
    
    $this->assertSame($jsArray2, $view->getJs());
  }
  
  public function testCanGetInlineCssCode() {
    $view = new View;
    
    $cssItems = array(
    
        '.test {background-color: #000;}',
        '.test2 {background-color: #fff;}',
    
    );
    
    $view->setCss($cssItems, true);
    
    $expectedOutput = '<style type="text/css">.test {background-color: #000;}</style>
<style type="text/css">.test2 {background-color: #fff;}</style>';
    
    $this->assertSame($expectedOutput, $view->getStyleSheetHtml());
  }
  
  public function testCanGetCssHeaderCode() {
    $view = new View;
    
    $cssFiles = array(
    
        'file1.css',
        'file2.css',
    
    );
    
    $view->setCss($cssFiles, false);
    
    $expectedOutput = '<link href="file1.css" rel="stylesheet" type="text/css" />
<link href="file2.css" rel="stylesheet" type="text/css" />';
    
    $this->assertSame($expectedOutput, $view->getStyleSheetHtml());
  }
  
  public function testCanGetInlineJsCode() {
    $view = new View('ViewTestController');
    $view->controllerObj = new ViewTestController;
    
    $jsCode = array(
    
        'code1',
        'code2',
    
    );
    
    $view->setJs($jsCode, true);
    
    $expectedOutput = '<script type="text/javascript">code1</script>
<script type="text/javascript">code2</script>';
    
    $this->assertSame($expectedOutput, $view->getScriptHtml());
  }
  
  public function testCanGetJsFileCode() {
    $view = new View;
    
    $jsFiles = array(
    
        'file1.js',
        'file2.js',
    
    );
    
    $view->setJs($jsFiles, false);
    
    $expectedOutput = '<script src="file1.js" type="text/javascript"></script>
<script src="file2.js" type="text/javascript"></script>';
    
    $this->assertSame($expectedOutput, $view->getScriptHtml());
  }
  
  public function testCanCreateCodeBlock() {
    $view = new View;
    
    echo 'Previous text';
    
    $view->startBlock('dummy block');
    echo 'dummy text';
    $view->endBlock('dummy block');
    
    $this->assertSame('dummy text', $view->block('dummy block', true));
  }
  
  public function testCanCreateMultipleUnnestedCodeBlocks() {
    /**
     * Note: PHPUnit reports this test as "risky" as it produces output.
     */
    $view = new View;
    
    echo 'Previous text';
    
    $view->startBlock('dummy block1');
    echo 'dummy block 1 text';
    $view->endBlock('dummy block1');
    
    $view->startBlock('dummy block2');
    echo 'dummy block 2 text';
    $view->endBlock('dummy block2');
    
    $this->assertSame('dummy block 1 text', $view->block('dummy block1', true));
    $this->assertSame('dummy block 2 text', $view->block('dummy block2', true));
  }
  
  public function testCanCreateMultipleNestedCodeBlocks() {
    /**
     * @TODO Multiple nested code blocks do not function correctly.
     */
    
    $view = new View;
    
    echo 'Previous text';
    
    $view->startBlock('dummy block1');
    echo 'dummy block 1 text';
    $view->startBlock('dummy block2');
    echo 'dummy block 2 text';
    $view->endBlock('dummy block2');
    $view->endBlock('dummy block1');
    
    $this->assertSame('dummy block 1 text', $view->block('dummy block1', true));
    $this->assertSame('dummy block 2 text', $view->block('dummy block2', true));
  }
  
  public function testCanCacheABlock() {
    $view = new View('ViewTestController', 'index');
    
    echo 'Previous text';
    
    $view->startCachedBlock('dummy block', new CacheRules(array(), 5));
    echo 'dummy text';
    $view->endCachedBlock('dummy block');
    
    $this->assertSame('dummy text', $view->cachedBlock('dummy block', true));
  }
  
  public function testCanGetPreviouslyCachedBlock() {
    $view = new View('ViewTestController', 'index');
    $this->assertSame('dummy text', $view->cachedBlock('dummy block', true));
  }
  
  public function testCanCreateMultipleUnnestedCachedCodeBlocks() {
    $view = new View('ViewTestController', 'index');
    
    echo 'Previous text';
    
    $view->startCachedBlock('dummy block1', new CacheRules(array(), 5));
    echo 'dummy text1';
    $view->endCachedBlock('dummy block1');
    
    $view->startCachedBlock('dummy block2', new CacheRules(array(), 5));
    echo 'dummy text2';
    $view->endCachedBlock('dummy block2');
    
    $this->assertSame('dummy text1', $view->cachedBlock('dummy block1', true));
    $this->assertSame('dummy text2', $view->cachedBlock('dummy block2', true));
  }
  
  public function testCanCreateMultipleNestedCachedCodeBlocks() {
    $view = new View('ViewTestController', 'index');
    
    echo 'Previous text';
    
    $view->startCachedBlock('dummy block3', new CacheRules(array(), 5));
    echo 'dummy text3';
    $view->startCachedBlock('dummy block4', new CacheRules(array(), 5));
    echo 'dummy text4';
    $view->endCachedBlock('dummy block4');
    $view->endCachedBlock('dummy block3');
    
    $this->assertSame('dummy text3', $view->cachedBlock('dummy block3', true));
    $this->assertSame('dummy text4', $view->cachedBlock('dummy block4', true));
  }
}
