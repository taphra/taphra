<?php

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Taphra\SafeString;
use Taphra\View;

/**
 * Regression tests for #5: a view variable passed on to an element was
 * HTML-escaped a second time. The view had already escaped the string once,
 * and View::render() escaped it again for the element, so the page showed
 * `O&#039;Brien &amp; Co` as text. A string the enclosing render already
 * escaped is now handed to the element as it is; every other string is still
 * escaped once, so no path prints raw user text.
 *
 * The templates are in test/unit/fixtures/views/element-*.tpl.php and
 * test/fixtures/app/Elements/escape-once/.
 */
#[Group('unit')]
class ViewElementEscapingFixTest extends TestCase
{
    /** Every character htmlspecialchars() changes, plus text around them. */
    private const SPECIAL      = "O'Brien & Co <b> \"x\"";
    private const SPECIAL_ONCE = 'O&#039;Brien &amp; Co &lt;b&gt; &quot;x&quot;';

    /**
     * Render a fixture view the way a controller does: a new top-level render
     * of a view whose element() calls need a controller object.
     *
     * @param array<string, mixed> $vars The view's variables (the controller's properties).
     */
    private function render(string $file, array $vars): string
    {
        $view = new View('test', 'index');
        $view->controllerObj = new \stdClass();
        return $view->render(__DIR__ . '/fixtures/views/' . $file, $vars, true);
    }

    public function testAViewVariablePassedToAnElementIsEscapedOnce(): void
    {
        $out = $this->render('element-escaping.tpl.php', ['name' => self::SPECIAL]);

        $once = self::SPECIAL_ONCE;
        $this->assertSame(
            "view=$once|[name=$once|e=$once]|returned=[name=$once|e=$once]",
            $out
        );
    }

    public function testTheIssueExampleShowsTheNameOnce(): void
    {
        $out = $this->render('element-escaping.tpl.php', ['name' => "O'Brien & Co"]);

        $this->assertStringContainsString('[name=O&#039;Brien &amp; Co|e=O&#039;Brien &amp; Co]', $out);
        $this->assertStringNotContainsString('&amp;#039;', $out);
        $this->assertStringNotContainsString('&amp;amp;', $out);
    }

    public function testNestedElementsEscapeOnce(): void
    {
        $out  = $this->render('element-nested.tpl.php', ['name' => self::SPECIAL]);
        $once = self::SPECIAL_ONCE;

        $this->assertSame("[outer=$once|[name=$once|e=$once]]", $out);
    }

    public function testASafeStringStaysRawAndArraysAndObjectsAreNotEscapedForYou(): void
    {
        $author       = new \stdClass();
        $author->name = '<i>Ann & Bo</i>';
        $out = $this->render('element-values.tpl.php', [
            'safe'   => new SafeString('<em>trusted</em>'),
            'post'   => ['title' => '<i>T & "U"</i>'],
            'author' => $author,
        ]);

        // A SafeString is printed as it is, with or without e().
        $this->assertStringContainsString('[safe=<em>trusted</em>|safe_e=<em>trusted</em>|', $out);
        // Strings inside arrays and objects are not escaped for you (docs/views.md):
        // printed raw they are raw, through e() they are escaped once.
        $this->assertStringContainsString('|arr=<i>T & "U"</i>|arr_e=&lt;i&gt;T &amp; &quot;U&quot;&lt;/i&gt;|', $out);
        $this->assertStringContainsString('|obj=<i>Ann & Bo</i>|obj_e=&lt;i&gt;Ann &amp; Bo&lt;/i&gt;|', $out);
        // A string taken out of an array and passed as an element variable is
        // a top-level string of the element: escaped once.
        $this->assertStringContainsString('|title=&lt;i&gt;T &amp; &quot;U&quot;&lt;/i&gt;]', $out);
    }

    public function testNoPathPrintsRawUserText(): void
    {
        $attack = '<script>alert(1)</script>"\'><img src=x onerror=alert(2)>&';
        $out = $this->render('element-xss.tpl.php', [
            'name'      => $attack,
            // Raw strings inside an array, passed on to elements.
            'rows'      => [$attack, '"><svg onload=alert(3)>'],
            // A string that looks like an escaped value: the view escapes it again.
            'bait'      => '&lt;b&gt;',
            // Raw user text equal to the escaped form of another variable ('<b>'
            // escapes to '&lt;b&gt;'). Passed on as it is, it is still inert.
            'lookalike' => ['text' => '&lt;b&gt;'],
            'other'     => '<b>',
        ]);

        // The fixture templates print no markup of their own, so the output
        // must hold no character that could open a tag or leave an attribute.
        $this->assertNotEmpty($out);
        $this->assertFalse(strpbrk($out, "<>\"'"), "raw markup in: $out");
        $this->assertStringContainsString('bait=&amp;lt;b&amp;gt;|', $out);
        $once = '&lt;script&gt;alert(1)&lt;/script&gt;&quot;&#039;&gt;&lt;img src=x onerror=alert(2)&gt;&amp;';
        $this->assertSame(11, substr_count($out, $once), 'the attack string is printed escaped once on every path');
    }

    public function testAnElementRenderedOutsideATemplateEscapesEveryString(): void
    {
        // Controller::renderElement() and a direct element() call start a new
        // render: no string is taken as already escaped, even one that looks it.
        $view = new View('test', 'index');
        $view->controllerObj = new \stdClass();

        $this->render('element-escaping.tpl.php', ['name' => '<b>']);   // remembers '&lt;b&gt;'
        $out = $view->element('escape-once/name', ['name' => '&lt;b&gt;'], null, true);

        $this->assertSame('[name=&amp;lt;b&amp;gt;|e=&amp;lt;b&amp;gt;]', $out);
    }

    public function testATopLevelStringThatLooksEscapedIsEscapedAgain(): void
    {
        // In one top-level render, a controller value equal to the escaped form
        // of another value is still escaped: only strings handed on from a
        // template are taken as already escaped.
        $out = $this->render('element-escaping.tpl.php', ['first' => '<b>', 'name' => '&lt;b&gt;']);

        $this->assertStringStartsWith('view=&amp;lt;b&amp;gt;|', $out);
    }
}
