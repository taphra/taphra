<?php

use PHPUnit\Framework\TestCase;
use Taphra\Email;
use Taphra\SafeString;
use Taphra\TaphraException;

/**
 * Email bodies set with html()/text() are plain content with {{ name }}
 * placeholders: they are never run as PHP. header() adds real headers.
 */
class EmailTest extends TestCase
{
    private function email(): Email
    {
        return new Email(['transport' => 'mail']);
    }

    private function render(Email $email): void
    {
        $m = new ReflectionMethod(Email::class, 'render');
        $m->setAccessible(true);
        $m->invoke($email);
    }

    public function testHtmlBodyWithPhpTagsIsNeverExecuted(): void
    {
        $GLOBALS['__email_rce'] = false;
        $email = $this->email()
            ->to('a@example.com')
            ->html('<p>Hi</p><?php $GLOBALS["__email_rce"] = true; ?>');
        $this->render($email);

        $this->assertFalse($GLOBALS['__email_rce']);
        $this->assertStringContainsString('<?php', $email->html);
        unset($GLOBALS['__email_rce']);
    }

    public function testTextBodyWithPhpTagsIsNeverExecutedEvenWithVars(): void
    {
        $GLOBALS['__email_rce'] = false;
        $email = $this->email()->text('Hello <?php $GLOBALS["__email_rce"] = true; ?> {{ name }}', ['name' => 'Bob']);
        $this->render($email);

        $this->assertFalse($GLOBALS['__email_rce']);
        $this->assertSame('Hello <?php $GLOBALS["__email_rce"] = true; ?> Bob', $email->text);
        unset($GLOBALS['__email_rce']);
    }

    public function testHtmlAndTextBodiesRenderWithoutTypeError(): void
    {
        $email = $this->email()->html('<h1>Hi</h1>')->text('Hi');
        $this->render($email);

        $this->assertSame('both', $email->format);
        $this->assertSame('<h1>Hi</h1>', $email->html);
        $this->assertSame('Hi', $email->text);
    }

    public function testHtmlPlaceholdersAreEscapedAndSafeStringIsNot(): void
    {
        $email = $this->email()->html(
            '<p>{{ name }} {{name}} {{ user.city }} {{ missing }} {{ raw }}</p>',
            ['name' => '<b>"x"</b>', 'user' => ['city' => "O'Hare"], 'raw' => new SafeString('<i>ok</i>')]
        );
        $this->render($email);

        $this->assertSame(
            '<p>&lt;b&gt;&quot;x&quot;&lt;/b&gt; &lt;b&gt;&quot;x&quot;&lt;/b&gt; O&#039;Hare {{ missing }} <i>ok</i></p>',
            $email->html
        );
    }

    public function testValuesAreNotExpandedTwice(): void
    {
        $email = $this->email()->text('{{ a }}', ['a' => '{{ b }}', 'b' => 'SECRET']);
        $this->render($email);

        $this->assertSame('{{ b }}', $email->text);
    }

    public function testTextPlaceholdersAreNotHtmlEscaped(): void
    {
        $email = $this->email()->text('Hi {{ name }}', ['name' => 'Tom & "Jerry"']);
        $this->render($email);

        $this->assertSame('Hi Tom & "Jerry"', $email->text);
    }

    public function testHeaderIsAddedToTheMessage(): void
    {
        $email = $this->email()->to('a@example.com')->from('b@example.com')->html('<p>x</p>')
            ->header('X-Campaign', 'spring');
        $m = new ReflectionMethod(Email::class, 'prepareForSend');
        $m->setAccessible(true);
        $m->invoke($email);

        $this->assertContains(['X-Campaign', 'spring'], $email->getMailer()->getCustomHeaders());
    }

    public function testHeaderRejectsLineBreaks(): void
    {
        $this->expectException(TaphraException::class);
        $this->email()->header('X-Test', "a\r\nBcc: victim@example.com");
    }

    public function testHeaderRejectsBadName(): void
    {
        $this->expectException(TaphraException::class);
        $this->email()->header("X-Test:\nBcc", 'v');
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('badTemplateNames')]
    public function testTemplateNamesCannotLeaveTheEmailFolder(string $method, string $name): void
    {
        $this->expectException(TaphraException::class);
        $this->email()->$method($name);
    }

    public static function badTemplateNames(): array
    {
        return [
            ['htmlTemplate', '../../config/secret'],
            ['textTemplate', 'a/../../b'],
            ['template', '/etc/passwd'],
            ['htmlLayout', '..\\x'],
            ['textLayout', "welcome\0"],
            ['layout', '..'],
            ['theme', '../t'],
        ];
    }

    public function testPlainTemplateNamesAreAccepted(): void
    {
        $email = $this->email()->htmlTemplate('auth/password_reset', ['a' => 1])->textTemplate('welcome_text')
            ->htmlLayout('default-email.v2');
        $this->assertSame('auth/password_reset', $email->template['html']);
        $this->assertSame('both', $email->format);
    }
}
