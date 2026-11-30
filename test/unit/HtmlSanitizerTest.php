<?php

use PHPUnit\Framework\TestCase;
use Taphra\HtmlSanitizer;

class HtmlSanitizerTest extends TestCase
{
    #[\PHPUnit\Framework\Attributes\DataProvider('attacks')]
    public function testKnownBypassesOfTheOldBlocklistAreNeutralised(string $input): void
    {
        $out = HtmlSanitizer::clean($input);
        $this->assertDoesNotMatchRegularExpression('/<script|javascript:|onerror|onload|<svg|<iframe|xlink/i', html_entity_decode($out, ENT_QUOTES | ENT_HTML5));
        $this->assertStringNotContainsString('<scr', $out);
    }

    public static function attacks(): array
    {
        return [
            'tab inside scheme (entity)' => ['<a href="jav&#x09;ascript:alert(1)">x</a>'],
            'newline inside scheme'      => ["<a href=\"java\nscript:alert(1)\">x</a>"],
            'nested script'              => ['<scr<script>x</script>ipt>alert(1)</scr<script>x</script>ipt>'],
            'onerror via slash'          => ['<img src=x onerror=alert(1)//>'],
            'svg onload'                 => ['<svg onload=alert(1)><a xlink:href="javascript:alert(1)">x</a></svg>'],
            'iframe srcdoc'              => ['<iframe srcdoc="<script>alert(1)</script>"></iframe>'],
            'data uri image'             => ['<img src="data:text/html;base64,PHNjcmlwdD4=">'],
            'uppercase scheme'           => ['<a href="JaVaScRiPt:alert(1)">x</a>'],
            'style tag'                  => ['<style>@import "javascript:alert(1)"</style><b>t</b>'],
            'event on allowed tag'       => ['<p onclick="alert(1)" onmouseover=alert(1)>t</p>'],
            'colon before slash'         => ['<a href="javascript&colon;alert(1)">x</a>'],
        ];
    }

    public function testEntityEncodedTextStaysText(): void
    {
        $this->assertSame(
            '&lt;svg&gt;&lt;a xlink:href=&quot;x&quot;&gt;',
            HtmlSanitizer::clean('&lt;svg&gt;&lt;a xlink:href=&quot;x&quot;&gt;')
        );
    }

    public function testFormattingIsKept(): void
    {
        $in = '<p>Hello <strong>world</strong> <a href="https://example.com/a?b=1&amp;c=2" title="t">link</a></p><ul><li>one</li></ul><img src="/x.png" alt="pic">';
        $this->assertSame(
            '<p>Hello <strong>world</strong> <a href="https://example.com/a?b=1&amp;c=2" title="t">link</a></p><ul><li>one</li></ul><img src="/x.png" alt="pic">',
            HtmlSanitizer::clean($in)
        );
    }

    public function testUnknownTagsAreUnwrappedAndAttributesDropped(): void
    {
        $this->assertSame('<p>hi there</p>', HtmlSanitizer::clean('<p class="x" style="color:red"><blink>hi</blink> there</p>'));
    }

    public function testTargetGetsNoopener(): void
    {
        $this->assertSame(
            '<a href="/x" target="_blank" rel="noopener noreferrer">x</a>',
            HtmlSanitizer::clean('<a href="/x" target="_blank">x</a>')
        );
    }

    public function testCustomAllowlistCannotEnableEventsOrStyle(): void
    {
        $out = HtmlSanitizer::clean('<b onclick="x()" style="a" class="c">t</b>', ['b' => ['onclick', 'style', 'class']]);
        $this->assertSame('<b class="c">t</b>', $out);
    }

    public function testUtf8AndCommentsAndEmpty(): void
    {
        $this->assertSame('<p>héllo  日本</p>', HtmlSanitizer::clean('<p>héllo <!-- c --> 日本</p>'));
        $this->assertSame('', HtmlSanitizer::clean('   '));
        $this->assertSame('plain &amp; text', HtmlSanitizer::clean('plain & text'));
    }

    public function testMailtoAndRelativeUrlsAreKept(): void
    {
        $this->assertSame('<a href="mailto:a@b.c">m</a>', HtmlSanitizer::clean('<a href="mailto:a@b.c">m</a>'));
        $this->assertSame('<a href="#top">t</a>', HtmlSanitizer::clean('<a href="#top">t</a>'));
        $this->assertSame('<a>t</a>', HtmlSanitizer::clean('<a href="vbscript:x">t</a>'));
    }
}
