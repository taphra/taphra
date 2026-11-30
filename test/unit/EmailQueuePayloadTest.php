<?php

use PHPUnit\Framework\TestCase;
use Taphra\Email;
use Taphra\SafeString;
use Taphra\TaphraException;

/**
 * Email::queue() pushes the message as plain data and the worker rebuilds
 * it with Email::fromQueuePayload() (Email::processQueue() then sends it).
 * The worker does not trust that data: names that leave the email folder,
 * header line breaks, attachments outside the attachments folder and
 * malformed payloads are refused, and the payload must carry queue()'s
 * signature (without an app key nothing is queued or sent).
 */
class EmailQueuePayloadTest extends TestCase
{
    private static string $dir;

    public static function setUpBeforeClass(): void
    {
        // Inside the default attachments folder (app/tmp/attachments).
        self::$dir = APP_PATH . '/tmp/attachments/email-queue-payload-test';
        if (!is_dir(self::$dir)) {
            mkdir(self::$dir, 0777, true);
        }
        file_put_contents(self::$dir . '/report.txt', "quarterly report\n");
    }

    public static function tearDownAfterClass(): void
    {
        foreach (['report.txt', 'escape.txt', '.env'] as $f) {
            if (is_link(self::$dir . '/' . $f) || is_file(self::$dir . '/' . $f)) {
                unlink(self::$dir . '/' . $f);
            }
        }
        if (is_dir(self::$dir)) {
            rmdir(self::$dir);
        }
        @rmdir(dirname(self::$dir));   // when no other test uses it
    }

    /** @var array{0: mixed, 1: mixed}|null app.yml state before a test that sets app.email keys */
    private ?array $savedApp = null;

    /** Config::set() of an app.email key changes later reads of app.email: keep the state. */
    private function saveAppConfig(): void
    {
        $app = \Taphra\Framework::getInstance()->getConfigManager('App');
        $this->savedApp = [
            (new ReflectionProperty(\Taphra\ConfigManager::class, 'configMap'))->getValue($app),
            (new ReflectionProperty(\Taphra\ConfigManager::class, 'rawMap'))->getValue($app),
        ];
    }

    protected function tearDown(): void
    {
        if ($this->savedApp !== null) {
            $app = \Taphra\Framework::getInstance()->getConfigManager('App');
            (new ReflectionProperty(\Taphra\ConfigManager::class, 'configMap'))->setValue($app, $this->savedApp[0]);
            (new ReflectionProperty(\Taphra\ConfigManager::class, 'rawMap'))->setValue($app, $this->savedApp[1]);
            $this->savedApp = null;
        }
        \Taphra\Config::set('app.key', '');
    }

    private function email(): Email
    {
        return new Email(['transport' => 'mail']);
    }

    private function contentEmail(): Email
    {
        return $this->email()
            ->to('ann@example.com', 'Ann')
            ->to('bob@example.com')
            ->cc('cc@example.com', 'Cee')
            ->bcc('bcc@example.com')
            ->replyTo('help@example.com', 'Help')
            ->from('app@example.com', 'The App')
            ->subject('Your report')
            ->html('<p>Hi {{ name }} {{ raw }}</p>', ['name' => '<Ann & Co>', 'raw' => new SafeString('<b>ok</b>')])
            ->text('Hi {{ name }}', ['name' => 'Ann & Co'])
            ->header('X-Campaign', 'spring')
            ->attach(self::$dir . '/report.txt', 'report.txt');
    }

    /** The MIME message PHPMailer would hand to the transport (nothing is sent). */
    private function mime(Email $email): string
    {
        $m = new ReflectionMethod(Email::class, 'prepareForSend');
        $m->invoke($email);
        $this->assertTrue($email->getMailer()->preSend(), $email->getMailer()->ErrorInfo);
        return $email->getMailer()->getSentMIMEMessage();
    }

    public function testThePayloadIsPlainData(): void
    {
        $payload = $this->contentEmail()->toQueuePayload();

        $this->assertSame([
            'version'     => Email::QUEUE_PAYLOAD_VERSION,
            'from'        => ['email' => 'app@example.com', 'name' => 'The App'],
            'to'          => [['email' => 'ann@example.com', 'name' => 'Ann'], ['email' => 'bob@example.com', 'name' => '']],
            'cc'          => [['email' => 'cc@example.com', 'name' => 'Cee']],
            'bcc'         => [['email' => 'bcc@example.com', 'name' => '']],
            'replyTo'     => [['email' => 'help@example.com', 'name' => 'Help']],
            'subject'     => 'Your report',
            'headers'     => [['name' => 'X-Campaign', 'value' => 'spring']],
            'theme'       => '',
            'attachments' => [['path' => realpath(self::$dir . '/report.txt'), 'name' => 'report.txt']],
            'html'        => '<p>Hi &lt;Ann &amp; Co&gt; <b>ok</b></p>',
            'text'        => 'Hi Ann & Co',
        ], $payload);
        $this->assertSame($payload, json_decode(json_encode($payload), true));
    }

    public function testTheWorkerRebuildsTheSameMessage(): void
    {
        $email = Email::fromQueuePayload(json_encode($this->contentEmail()->toQueuePayload()));

        $this->assertSame([['ann@example.com', 'Ann'], ['bob@example.com', '']], $email->to);
        $this->assertSame([['cc@example.com', 'Cee']], $email->cc);
        $this->assertSame([['bcc@example.com', '']], $email->bcc);
        $this->assertSame([['help@example.com', 'Help']], $email->replyTo);
        $this->assertSame(['report.txt' => realpath(self::$dir . '/report.txt')], $email->attachments);

        $mime = $this->mime($email);
        $this->assertStringContainsString('To: Ann <ann@example.com>, bob@example.com', $mime);
        $this->assertStringContainsString('Cc: Cee <cc@example.com>', $mime);
        $this->assertStringContainsString('Reply-To: Help <help@example.com>', $mime);
        $this->assertStringContainsString('From: The App <app@example.com>', $mime);
        $this->assertStringContainsString('Subject: Your report', $mime);
        $this->assertStringContainsString('X-Campaign: spring', $mime);
        $this->assertStringContainsString('<p>Hi &lt;Ann &amp; Co&gt; <b>ok</b></p>', $mime);
        $this->assertStringContainsString('Hi Ann & Co', $mime);
        $this->assertStringContainsString('filename=report.txt', $mime);
        $this->assertStringContainsString(base64_encode("quarterly report\n"), $mime);
    }

    public function testAnUnnamedAttachmentIsSentUnderItsFileName(): void
    {
        $payload = $this->email()->to('a@example.com')->text('x')->attach(self::$dir . '/report.txt')->toQueuePayload();
        $this->assertSame('report.txt', $payload['attachments'][0]['name']);
    }

    public function testATemplateEmailKeepsItsNamesAndVars(): void
    {
        $payload = $this->email()->to('a@example.com')
            ->htmlTemplate('welcome', ['customerName' => 'Simon'])
            ->textTemplate('welcome', ['customerName' => 'Simon'])
            ->htmlLayout('defaultemail')
            ->theme('spring')
            ->toQueuePayload();

        $this->assertArrayNotHasKey('html', $payload);
        $this->assertSame([
            'html' => ['template' => 'welcome', 'layout' => 'defaultemail', 'vars' => ['customerName' => 'Simon']],
            'text' => ['template' => 'welcome', 'layout' => 'defaultemail', 'vars' => ['customerName' => 'Simon']],
        ], $payload['templates']);
        $this->assertSame('spring', $payload['theme']);

        $email = Email::fromQueuePayload($payload);
        $this->assertSame('template', $email->renderFrom);
        $this->assertSame('both', $email->format);
        $this->assertSame('welcome', $email->template['html']);
        $this->assertSame(['customerName' => 'Simon'], $email->tplVars['text']);
        $this->assertSame('defaultemail', $email->layout['html']);
        $this->assertSame('spring', $email->theme);
        $this->assertStringContainsString('Hello, Simon!', $this->mime($email));
    }

    public function testQueueRefusesAnAttachmentOutsideTheAttachmentsFolderBeforePushing(): void
    {
        \Taphra\Config::set('app.key', str_repeat('k', 64));
        $this->expectException(TaphraException::class);
        $this->expectExceptionMessage('not inside the attachments folder');
        $this->email()->to('a@example.com')->text('x')->attach('/etc/passwd')->queue('emails', 'no_such_connection');
    }

    public function testASymlinkThatLeadsOutsideTheAppIsRefused(): void
    {
        $link = self::$dir . '/escape.txt';
        if (!is_link($link) && !@symlink('/etc/passwd', $link)) {
            $this->markTestSkipped('symlinks are not available here');
        }
        $payload = $this->email()->to('a@example.com')->text('x')->toQueuePayload();
        $payload['attachments'] = [['path' => $link, 'name' => 'x.txt']];

        $this->expectException(TaphraException::class);
        $this->expectExceptionMessage('not inside the attachments folder');
        Email::fromQueuePayload($payload);
    }

    /** @return array<string, array{0: Closure}> */
    public static function refusedPayloads(): array
    {
        $attach = static fn (string $path) => static function (array $p) use ($path): array {
            $p['attachments'] = [['path' => $path, 'name' => 'f.txt']];
            return $p;
        };
        $set = static fn (callable $change) => static function (array $p) use ($change): array {
            $change($p);
            return $p;
        };
        $tpl = static fn (array $html) => static function (array $p) use ($html): array {
            unset($p['html'], $p['text']);
            $p['templates'] = ['html' => $html + ['template' => 'welcome', 'layout' => '', 'vars' => null]];
            return $p;
        };

        return [
            'template leaves the folder' => [$tpl(['template' => '../../Config/app'])],
            'absolute template'          => [$tpl(['template' => '/etc/passwd'])],
            'layout leaves the folder'   => [$tpl(['layout' => '../secret'])],
            'reserved template var'      => [$tpl(['vars' => ['viewFile' => '/etc/passwd']])],
            'vars not an object'         => [$tpl(['vars' => 'x'])],
            'theme leaves the folder'    => [$set(function (&$p) { $p['theme'] = '../t'; })],
            'header with a line break'   => [$set(function (&$p) { $p['headers'] = [['name' => 'X-A', 'value' => "a\r\nBcc: v@example.com"]]; })],
            'bad header name'            => [$set(function (&$p) { $p['headers'] = [['name' => "X-A:\nBcc", 'value' => 'v']]; })],
            'attachment outside the app' => [$attach('/etc/passwd')],
            'app file outside the folder' => [$attach(APP_PATH . '/Config/app.yml')],
            'attachment with ..'         => [$attach(APP_PATH . '/../../../../etc/passwd')],
            'inside path with ..'        => [$attach(APP_PATH . '/Config/../Config/app.yml')],
            'relative attachment'        => [$attach('Config/app.yml')],
            'missing attachment'         => [$attach(APP_PATH . '/no-such-file.txt')],
            'directory attachment'       => [$attach(APP_PATH . '/Config')],
            'stream wrapper attachment'  => [$attach('php://filter/resource=/etc/passwd')],
            'unknown key'                => [$set(function (&$p) { $p['transport'] = 'smtp'; })],
            'missing key'                => [$set(function (&$p) { unset($p['cc']); })],
            'old version'                => [$set(function (&$p) { $p['version'] = 0; })],
            'bodies and templates'       => [$set(function (&$p) { $p['templates'] = ['html' => ['template' => 'x', 'layout' => '', 'vars' => null]]; })],
            'to is not a list'           => [$set(function (&$p) { $p['to'] = 'a@example.com'; })],
            'address not a string'       => [$set(function (&$p) { $p['to'] = [['email' => ['a@example.com'], 'name' => '']]; })],
            'address with a line break'  => [$set(function (&$p) { $p['to'] = [['email' => "a@example.com\r\nBcc: b@example.com", 'name' => '']]; })],
            'empty address'              => [$set(function (&$p) { $p['to'] = [['email' => '', 'name' => '']]; })],
            'recipient with extra key'   => [$set(function (&$p) { $p['to'] = [['email' => 'a@example.com', 'name' => '', 'x' => 1]]; })],
            'subject not a string'       => [$set(function (&$p) { $p['subject'] = ['x']; })],
            'html not a string'          => [$set(function (&$p) { $p['html'] = 1; })],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('refusedPayloads')]
    public function testTheWorkerRefusesAnUntrustedPayload(Closure $change): void
    {
        $payload = $change($this->email()->to('a@example.com')->text('x')->toQueuePayload());

        $this->expectException(TaphraException::class);
        Email::fromQueuePayload($payload);
    }

    /** @return array<string, array{0: string}> */
    public static function malformedJson(): array
    {
        return [
            'not json'              => ['{"version":1'],
            'json string'           => ['"hello"'],
            'json list'             => ['[1,2]'],
            'serialized PHP object' => [serialize(new ArrayObject(['to' => 'a@example.com']))],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('malformedJson')]
    public function testMalformedPayloadsAreRefused(string $payload): void
    {
        $this->expectException(TaphraException::class);
        Email::fromQueuePayload($payload);
    }

    public function testTemplateVarsThatTheRendererReservesAreRefusedWhenQueueing(): void
    {
        $this->expectException(TaphraException::class);
        $this->email()->to('a@example.com')->htmlTemplate('welcome', ['viewFile' => '/etc/passwd'])->toQueuePayload();
    }

    public function testQueuedBodiesAreNeverRunAsPhp(): void
    {
        $GLOBALS['__email_queue_rce'] = false;
        $email = Email::fromQueuePayload(
            $this->email()->to('a@example.com')->html('<p><?php $GLOBALS["__email_queue_rce"] = true; ?> {{ x }}</p>')->toQueuePayload()
        );
        $mime = $this->mime($email);

        $this->assertFalse($GLOBALS['__email_queue_rce']);
        $this->assertStringContainsString('<?php', $mime);
        $this->assertStringContainsString('{{ x }}', $mime);
        unset($GLOBALS['__email_queue_rce']);
    }

    // ── Signature (app key) ───────────────────────────────────────────────────

    public function testWithAnAppKeyTheWorkerRefusesAnUnsignedOrForgedPayload(): void
    {
        putenv('APP_SECRET_KEY=' . str_repeat('k', 64));
        \Taphra\Config::set('app.key', str_repeat('k', 64));
        try {
            $data = json_encode($this->email()->to('a@example.com')->text('x')->toQueuePayload());
            foreach (['', str_repeat('0', 64), hash_hmac('sha256', $data, 'wrong-key')] as $signature) {
                try {
                    Email::processQueue($data, $signature);
                    $this->fail('a payload without a valid signature must be refused');
                } catch (TaphraException $e) {
                    $this->assertStringContainsString('no valid signature', $e->getMessage());
                }
            }
        } finally {
            putenv('APP_SECRET_KEY');
            \Taphra\Config::set('app.key', '');
        }
    }

    public function testQueueSignsThePayloadItPushes(): void
    {
        \Taphra\Config::set('app.key', str_repeat('k', 64));
        try {
            $data = json_encode($this->email()->to('a@example.com')->text('x')->toQueuePayload(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $sign = (new ReflectionMethod(Email::class, 'signQueuePayload'))->invoke(null, $data);

            $this->assertSame(hash_hmac('sha256', $data, 'taphra-email-queue|' . str_repeat('k', 64)), $sign);
            $this->assertInstanceOf(Email::class, Email::fromQueuePayload($data));
        } finally {
            \Taphra\Config::set('app.key', '');
        }
    }

    /**
     * Final review: without an app key the worker took unsigned payloads, and
     * a payload could attach any file under APP_PATH, ROOT_PATH (.env) or the
     * temp folder. Without a key nothing is queued or sent, and an attachment
     * must come from the attachments folder.
     */
    public function testWithoutAnAppKeyNothingIsQueuedOrSent(): void
    {
        \Taphra\Config::set('app.key', '');
        $data = json_encode($this->email()->to('a@example.com')->text('x')->toQueuePayload());
        foreach ([fn () => Email::processQueue($data, ''), fn () => Email::processQueue(json_decode($data, true)),
                  fn () => $this->email()->to('a@example.com')->text('x')->queue('emails', 'no_such_connection')] as $call) {
            try {
                $call();
                $this->fail('refused without an app key');
            } catch (TaphraException $e) {
                $this->assertStringContainsString('no key', $e->getMessage());
                $this->assertStringContainsString('APP_SECRET_KEY', $e->getMessage());
            }
        }
    }

    public function testAFileInTheTempFolderOrAnEnvFileIsNotAttached(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'tphr-att-');
        file_put_contents(self::$dir . '/.env', "APP_SECRET_KEY=x\n");
        try {
            foreach ([$tmp => 'not inside the attachments folder', self::$dir . '/.env' => 'environment file'] as $path => $why) {
                try {
                    $this->email()->to('a@example.com')->text('x')->attach($path, 'export.csv')->toQueuePayload();
                    $this->fail("$path must be refused");
                } catch (TaphraException $e) {
                    $this->assertStringContainsString($why, $e->getMessage());
                }
            }
        } finally {
            unlink($tmp);
            unlink(self::$dir . '/.env');
        }
    }

    public function testTheAttachmentsFolderIsConfigurableAndMustBeInsideTheApp(): void
    {
        $this->saveAppConfig();
        \Taphra\Config::set('app.email.attachments_path', 'tmp/attachments/email-queue-payload-test');
        $this->assertSame(APP_PATH . DIRECTORY_SEPARATOR . 'tmp/attachments/email-queue-payload-test', Email::attachmentsFolder());
        $payload = $this->email()->to('a@example.com')->text('x')->attach(self::$dir . '/report.txt')->toQueuePayload();
        $this->assertSame(realpath(self::$dir . '/report.txt'), $payload['attachments'][0]['path']);

        foreach ([sys_get_temp_dir(), '.', APP_PATH] as $outside) {
            \Taphra\Config::set('app.email.attachments_path', $outside);
            try {
                $this->email()->to('a@example.com')->text('x')->attach(self::$dir . '/report.txt')->toQueuePayload();
                $this->fail("$outside is not a folder inside the app");
            } catch (TaphraException $e) {
                $this->assertStringContainsString('not a folder inside the app', $e->getMessage());
            }
        }
    }
}
