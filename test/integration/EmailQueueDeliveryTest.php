<?php

use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Taphra\Config;
use Taphra\Console\Commands\QueueWorkCommand;
use Taphra\Email;
use Taphra\Queue\JobInterface;
use Taphra\Queue\Queue;
use Taphra\TaphraException;

/** Ends the queue:work loop under test once the jobs before it ran. */
final class EmailQueueStopJob implements JobInterface
{
    public static ?QueueWorkCommand $worker = null;

    public static function stop(): bool
    {
        (new ReflectionProperty(QueueWorkCommand::class, 'shouldStop'))->setValue(self::$worker, true);
        return true;
    }
}

/**
 * A queued email is delivered: Email::queue() pushes it to a queue.yml
 * connection (a database queue on SQLite here), `queue:work` runs
 * Email::processQueue() and the message reaches the transport. The transport
 * is a stand-in sendmail program that writes the message to a file.
 */
#[\PHPUnit\Framework\Attributes\Group('integration')]
#[\PHPUnit\Framework\Attributes\RequiresPhpExtension('pdo_sqlite')]
#[\PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily('Linux')]
class EmailQueueDeliveryTest extends TestCase
{
    public const CONN    = 'email_queue_sqlite';
    public const QUEUE   = 'email_queue_test';
    public const CHANNEL = 'emails_test';

    private static string $dbFile;
    private static string $dir;

    /** @var array{0: mixed, 1: array} app.yml config as it was before the test */
    private array $savedConfig = [];

    public static function setUpBeforeClass(): void
    {
        self::$dbFile = tempnam(sys_get_temp_dir(), 'taphra_emailq_');
        foreach ([
            'type' => 'sqlite', 'name' => self::$dbFile, 'host' => '', 'port' => '',
            'user' => '', 'password' => '', 'extra' => [], 'persistent' => false, 'charset' => 'utf8',
        ] as $k => $v) {
            Config::set('databases.' . self::CONN . '.' . $k, $v);
        }
        Config::set('queue.' . self::QUEUE . '.type', 'database');
        Config::set('queue.' . self::QUEUE . '.connection', self::CONN);

        // Inside the default attachments folder (app/tmp/attachments).
        self::$dir = APP_PATH . '/tmp/attachments/email-queue-delivery-test';
        if (!is_dir(self::$dir)) {
            mkdir(self::$dir, 0777, true);
        }
        file_put_contents(self::$dir . '/invoice.txt', "invoice 42\n");
        // Stand-in sendmail programs: one keeps the message, one fails.
        file_put_contents(self::$dir . '/sendmail.sh', "#!/bin/sh\ncat > '" . self::$dir . "/sent.eml'\n");
        file_put_contents(self::$dir . '/sendmail-fails.sh', "#!/bin/sh\ncat > /dev/null\nexit 1\n");
        chmod(self::$dir . '/sendmail.sh', 0755);
        chmod(self::$dir . '/sendmail-fails.sh', 0755);
    }

    public static function tearDownAfterClass(): void
    {
        foreach (['invoice.txt', 'sendmail.sh', 'sendmail-fails.sh', 'sent.eml'] as $f) {
            if (is_file(self::$dir . '/' . $f)) {
                unlink(self::$dir . '/' . $f);
            }
        }
        if (is_dir(self::$dir)) {
            rmdir(self::$dir);
        }
        @rmdir(dirname(self::$dir));   // when no other test uses it
        if (isset(self::$dbFile) && file_exists(self::$dbFile)) {
            @unlink(self::$dbFile);
        }
    }

    protected function setUp(): void
    {
        // Config::set() of an app.email key changes what Config::get('app.email')
        // returns for later tests: keep the whole app.yml state and put it back.
        $app = \Taphra\Framework::getInstance()->getConfigManager('App');
        $this->savedConfig = [
            (new ReflectionProperty(\Taphra\ConfigManager::class, 'configMap'))->getValue($app),
            (new ReflectionProperty(\Taphra\ConfigManager::class, 'rawMap'))->getValue($app),
        ];
        $this->useSendmail('sendmail.sh');
        // queue() signs with the app key; the worker refuses unsigned jobs.
        Config::set('app.key', str_repeat('k', 64));
        \Taphra\DataStore::flushConnections();
        Queue::connection(self::QUEUE)->clear(self::CHANNEL);
        if (is_file(self::$dir . '/sent.eml')) {
            unlink(self::$dir . '/sent.eml');
        }
    }

    protected function tearDown(): void
    {
        $app = \Taphra\Framework::getInstance()->getConfigManager('App');
        (new ReflectionProperty(\Taphra\ConfigManager::class, 'configMap'))->setValue($app, $this->savedConfig[0]);
        (new ReflectionProperty(\Taphra\ConfigManager::class, 'rawMap'))->setValue($app, $this->savedConfig[1]);
        Config::set('app.key', '');
        EmailQueueStopJob::$worker = null;
    }

    /** @return array{0: string, 1: string} the payload as JSON and the signature queue() would add */
    private function signed(array $payload): array
    {
        $json = json_encode($payload);
        return [$json, (new ReflectionMethod(Email::class, 'signQueuePayload'))->invoke(null, $json)];
    }

    private function useSendmail(string $program): void
    {
        Config::set('app.email.transport', 'sendmail');
        Config::set('app.email.sendmail', self::$dir . '/' . $program);
    }

    private function email(): Email
    {
        return (new Email())
            ->to('ann@example.com', 'Ann')
            ->from('billing@example.com', 'Billing')
            ->subject('Invoice 42')
            ->html('<p>Hello {{ name }}</p>', ['name' => 'Ann & Co'])
            ->header('X-Invoice', '42')
            ->attach(self::$dir . '/invoice.txt', 'invoice.txt');
    }

    private function runWorker(): string
    {
        Queue::connection(self::QUEUE)->push(self::CHANNEL, json_encode([
            'type' => 'job', 'class' => EmailQueueStopJob::class, 'method' => 'stop',
        ]));
        $cmd = new QueueWorkCommand();
        EmailQueueStopJob::$worker = $cmd;
        $tester = new CommandTester($cmd);
        $tester->execute(['queue' => self::CHANNEL, '--connection' => self::QUEUE, '--sleep' => '1', '--tries' => '1']);
        return $tester->getDisplay();
    }

    public function testQueueWorkSendsAQueuedEmail(): void
    {
        // The connection and channel come from app.yml and queue.yml.
        Config::set('app.email.queueConnection', self::QUEUE);
        Config::set('app.email.queueName', self::CHANNEL);
        $this->email()->queue();

        $output = $this->runWorker();

        $this->assertFileExists(self::$dir . '/sent.eml', $output);
        $mime = (string) file_get_contents(self::$dir . '/sent.eml');
        $this->assertStringContainsString('To: Ann <ann@example.com>', $mime);
        $this->assertStringContainsString('From: Billing <billing@example.com>', $mime);
        $this->assertStringContainsString('Subject: Invoice 42', $mime);
        $this->assertStringContainsString('X-Invoice: 42', $mime);
        $this->assertStringContainsString('<p>Hello Ann &amp; Co</p>', $mime);
        $this->assertStringContainsString('filename=invoice.txt', $mime);
        $this->assertStringContainsString(base64_encode("invoice 42\n"), $mime);
        $this->assertStringNotContainsString('Permanently failed', $output);
    }

    public function testTheQueuedJobIsPlainJson(): void
    {
        $this->email()->queue(self::CHANNEL, self::QUEUE);

        $job = Queue::connection(self::QUEUE)->pull(self::CHANNEL, 0);
        $msg = json_decode($job->getData(), true);

        $this->assertSame(Email::class, $msg['class']);
        $this->assertSame('processQueue', $msg['method']);
        $this->assertIsString($msg['params'][0], 'the data travels as JSON text, with its signature next to it');
        $this->assertSame('Invoice 42', json_decode($msg['params'][0], true)['subject']);
        $this->assertCount(2, $msg['params']);
        $this->assertStringNotContainsString('PHPMailer', $job->getData());
        $this->assertSame([Email::class, 'processQueue'], Queue::resolveJobCallable($msg));
    }

    public function testProcessQueueReportsAFailedSend(): void
    {
        $payload = $this->email()->toQueuePayload();
        $this->useSendmail('sendmail-fails.sh');

        $this->expectException(TaphraException::class);
        $this->expectExceptionMessage('could not be sent');
        Email::processQueue(...$this->signed($payload));
    }

    public function testARefusedPayloadIsNotSent(): void
    {
        $payload = $this->email()->toQueuePayload();
        $payload['attachments'] = [['path' => '/etc/passwd', 'name' => 'passwd']];

        try {
            Email::processQueue(...$this->signed($payload));
            $this->fail('the payload should be refused');
        } catch (TaphraException $e) {
            $this->assertStringContainsString('not inside the attachments folder', $e->getMessage());
        }
        $this->assertFileDoesNotExist(self::$dir . '/sent.eml');
    }
}
