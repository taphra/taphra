<?php

use PHPUnit\Framework\TestCase;
use Taphra\Console\Commands\MakeHelperCommand;

/**
 * make:helper named the app's base helper ucfirst(strtolower(APP_HANDLE)) .
 * 'Helper', so an app in a folder named my-app got "My-appHelper", which is
 * not a class name. The name is now made StudlyCase from the handle.
 */
class MakeHelperCommandFixTest extends TestCase
{
    public function testHandlesBecomeValidClassNames(): void
    {
        $this->assertSame('MyAppHelper', MakeHelperCommand::baseHelperClass('my-app'));
        $this->assertSame('MyShopV2Helper', MakeHelperCommand::baseHelperClass('my_shop.v2'));
    }

    public function testSimpleHandlesKeepTheNameTheyHad(): void
    {
        $this->assertSame('AppHelper', MakeHelperCommand::baseHelperClass('app'));
        $this->assertSame('MyshopHelper', MakeHelperCommand::baseHelperClass('MyShop'));
    }

    public function testAHandleWithoutAUsableNameFallsBackToAppHelper(): void
    {
        $this->assertSame('AppHelper', MakeHelperCommand::baseHelperClass(''));
        $this->assertSame('AppHelper', MakeHelperCommand::baseHelperClass('2024'));
        $this->assertSame('AppHelper', MakeHelperCommand::baseHelperClass('---'));
    }
}
