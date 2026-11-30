<?php

use PHPUnit\Framework\TestCase;
use Taphra\HtmlElement;
use Taphra\HtmlHelper;
use Taphra\SafeString;
use Taphra\View;

/**
 * Escaping in HtmlElement, HtmlHelper, e() and View: escape by default,
 * SafeString to opt out, never escape a view variable twice, never emit an
 * unclosed tag.
 */
class HtmlEscapingTest extends TestCase
{
    private function helper(): HtmlHelper
    {
        $view = new View('test', 'index');
        return new HtmlHelper($view);
    }

    private function renderFixture(string $file, array $vars, array $helpers = ['html']): string
    {
        $view = new View('test', 'index', $helpers);
        return $view->render(__DIR__ . '/fixtures/views/' . $file, $vars, true);
    }

    // HtmlElement ------------------------------------------------------------

    public function testElementAttributesEscapeDoubleQuotes(): void
    {
        $el = new HtmlElement('input');
        $el->set('value', 'x" onfocus="alert(1)');
        $this->assertSame('<input value="x&quot; onfocus=&quot;alert(1)" />', $el->build());
    }

    public function testElementAttributesEscapeSingleQuotes(): void
    {
        $el = new HtmlElement('a');
        $el->set('title', "it's");
        $this->assertStringContainsString('title="it&apos;s"', $el->build());
    }

    public function testElementTextIsEscapedUnlessSafeString(): void
    {
        $el = new HtmlElement('a');
        $el->set(['href' => '/x', 'text' => '<img src=x onerror=alert(1)>']);
        $this->assertSame('<a href="/x">&lt;img src=x onerror=alert(1)&gt;</a>', $el->build());

        $el->set('text', new SafeString('<i class="icon"></i> Home'));
        $this->assertSame('<a href="/x"><i class="icon"></i> Home</a>', $el->build());
    }

    public function testElementWithoutTextIsClosed(): void
    {
        $el = new HtmlElement('a');
        $el->set('href', '/x');
        $this->assertSame('<a href="/x"></a>', $el->build());

        $html4 = new HtmlElement('div', \Taphra\Html::DOCTYPE_HTML_4_01_STRICT);
        $this->assertSame('<div></div>', $html4->build());
    }

    public function testInnerElementsStayMarkupAndTextIsEscaped(): void
    {
        $opt = new HtmlElement('option');
        $opt->set(['value' => 'a', 'text' => '<b>A</b>']);
        $sel = new HtmlElement('select');
        $sel->set('text', '<x>');
        $sel->inner($opt);
        $this->assertSame('<select>&lt;x&gt;<option value="a">&lt;b&gt;A&lt;/b&gt;</option></select>', $sel->build());
    }

    public function testElementRejectsBadNames(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $el = new HtmlElement('a');
        $el->set('onclick="x" data-a', 'v');
        $el->build();
    }

    public function testElementRejectsBadTagName(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new HtmlElement('a onclick=alert(1)');
    }

    // HtmlHelper ---------------------------------------------------------------

    public function testSelectOptionLabelsAndValuesAreEscaped(): void
    {
        $out = $this->helper()->select(['name' => 'role'], [
            'a"b' => '</option><script>alert(1)</script>',
            'ok'  => new SafeString('<b>Bold</b>'),
        ]);
        $this->assertStringNotContainsString('<script>', $out);
        $this->assertStringContainsString('&lt;/option&gt;&lt;script&gt;', $out);
        $this->assertStringContainsString('value="a&quot;b"', $out);
        $this->assertStringContainsString('<option value="ok"><b>Bold</b></option>', $out);
        $this->assertStringEndsWith('</select>', $out);
    }

    public function testAnchorTextIsEscapedAndAlwaysClosed(): void
    {
        $h = $this->helper();
        $this->assertSame('<a href="/u">&lt;script&gt;</a>', $h->anchor(['href' => '/u', 'text' => '<script>']));
        $this->assertSame('<a href="/u"></a>', $h->anchor(['href' => '/u']));
        $this->assertSame('<a href="/u"><i>x</i></a>', $h->anchor(['href' => '/u', 'text' => new SafeString('<i>x</i>')]));
    }

    public function testBreadcrumbHandlesMissingKeysAndStringKeys(): void
    {
        $out = $this->helper()->breadcrumb(['home' => ['href' => '/'], 'x' => ['text' => '<b>Now</b>']]);
        $this->assertSame(
            '<ol><li><a href="/"></a></li><li aria-current="page">&lt;b&gt;Now&lt;/b&gt;</li></ol>',
            $out
        );
    }

    public function testTagNeverEmitsAnUnclosedNonVoidElement(): void
    {
        $h = $this->helper();
        $this->assertSame('<span class="x"></span>', $h->tag('span', null, ['class' => 'x']));
        $this->assertSame('<br />', $h->tag('br'));
    }

    public function testTagRejectsBadAttributeNames(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->helper()->tag('div', '', ['x" onmouseover="alert(1)' => 'y']);
    }

    public function testInlineScriptAndStyleAreNotEscaped(): void
    {
        $h = new class extends HtmlHelper {
            public function __construct() { $this->view = new View('t', 'i'); }
        };
        $this->assertStringContainsString('>if (a < b && c) {}</script>', $h->script('if (a < b && c) {}', true));
        $this->assertStringContainsString('>a > b {}</style>', $h->css('a > b {}', true));
    }

    // e() and View ---------------------------------------------------------------

    public function testEReturnsSafeStringUnchanged(): void
    {
        $this->assertSame('<b>x</b>', e(new SafeString('<b>x</b>')));
        $this->assertSame('&lt;b&gt;', e('<b>'));
    }

    public function testViewEscapesTopLevelStringsOnceEverywhere(): void
    {
        $out = $this->renderFixture('escaping.tpl.php', [
            'title' => 'Tom & "Jerry" <b>',
            'post'  => ['title' => '<i>raw</i>'],
            'safe'  => new SafeString('<em>ok</em>'),
            'url'   => '/a?x=1&y=2',
            'empty' => '',
        ]);

        $once = 'Tom &amp; &quot;Jerry&quot; &lt;b&gt;';
        $this->assertStringContainsString('title=' . $once . '|', $out);
        $this->assertStringContainsString('|e=' . $once . '|', $out);
        $this->assertStringContainsString('|nested=<i>raw</i>|', $out);
        $this->assertStringContainsString('|nested_e=&lt;i&gt;raw&lt;/i&gt;|', $out);
        $this->assertStringContainsString('|safe=<em>ok</em>|', $out);
        $this->assertStringContainsString('value="' . $once . '"', $out);
        $this->assertStringContainsString('<a href="/a?x=1&amp;y=2">' . $once . '</a>', $out);
        $this->assertStringContainsString('|empty=yes', $out);
        $this->assertStringNotContainsString('&amp;amp;', $out);
    }

    public function testEStillEscapesRawStringsThatContainMarkup(): void
    {
        $this->renderFixture('escaping.tpl.php', [
            'title' => '<b>', 'post' => ['title' => ''], 'safe' => '', 'url' => '', 'empty' => '',
        ]);
        // '<b>' was escaped by the view, but a raw '<b>' is never in the
        // remembered set (escaped strings contain no '<').
        $this->assertSame('&lt;b&gt;', e('<b>'));
    }

    public function testHelpersAreInjectedIntoTemplates(): void
    {
        $this->assertSame("Taphra\\HtmlHelper", $this->renderFixture('helpers.tpl.php', []));
    }

    public function testHelperVariableNames(): void
    {
        $this->assertSame('html', View::helperVariableName('HtmlHelper'));
        $this->assertSame('html', View::helperVariableName('html'));
        $this->assertSame('formBuilder', View::helperVariableName('FormBuilderHelper'));
        $this->assertSame('ui', View::helperVariableName('App\\Helpers\\UiHelper'));
    }
}
