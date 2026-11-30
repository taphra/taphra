<?php

use PHPUnit\Framework\TestCase;
use Taphra\Billing\BillingException;
use Taphra\Billing\Providers\StripeProvider;

/**
 * Regression tests for StripeProvider: one Content-Type per request, item
 * ids on subscription quantity changes, and payment method pagination.
 */
#[\PHPUnit\Framework\Attributes\Group('unit')]
#[\PHPUnit\Framework\Attributes\Group('billing')]
class StripeProviderFixTest extends TestCase
{
    /** @var list<string> Files and directories to remove after the test. */
    private array $created = [];

    /** @var list<resource> Built-in server processes started by this test. */
    private array $servers = [];

    protected function tearDown(): void
    {
        foreach ($this->servers as $proc) {
            proc_terminate($proc);
            proc_close($proc);
        }
        $this->servers = [];
        foreach (array_reverse($this->created) as $path) {
            is_dir($path) ? @rmdir($path) : @unlink($path);
        }
        $this->created = [];
    }

    // ── One Content-Type per request (real cURL, loopback server) ────────────

    /**
     * Stripe form posts used to carry two Content-Type headers (the JSON
     * default and Stripe's form type), so a server could not tell how to read
     * the body. This sends a real request through cURL to PHP's built-in
     * server on 127.0.0.1 and checks what arrives.
     */
    public function testStripeFormPostSendsOneFormContentType(): void
    {
        $base = $this->startEchoServer();

        $provider = $this->loopbackProvider($base);
        $customer = $provider->createCustomer(['email' => 'alice@example.com']);

        $this->assertSame(['application/x-www-form-urlencoded'], $customer->raw['content_types']);
        $this->assertSame('alice@example.com', $customer->raw['post']['email'] ?? null);
    }

    public function testJsonPostWithoutHeadersSendsOneJsonContentType(): void
    {
        $base = $this->startEchoServer();

        $provider = $this->loopbackProvider($base);
        $echo     = $provider->postJson($base . '/echo', ['a' => 1]);

        $this->assertSame(['application/json'], $echo['content_types']);
        $this->assertSame(['a' => 1], json_decode($echo['body'], true));
    }

    // ── updateSubscription ────────────────────────────────────────────────────

    public function testQuantityChangeAlonePostsTheExistingItemId(): void
    {
        $p = $this->recordingProvider([
            $this->subscription('sub_1', [['id' => 'si_1', 'price' => ['id' => 'price_a']]]),
            $this->subscription('sub_1', [['id' => 'si_1', 'price' => ['id' => 'price_a']]]),
        ]);

        $p->updateSubscription('sub_1', ['quantity' => 3]);

        $post = $p->requests[1];
        $this->assertSame('POST', $post[0]);
        $this->assertSame('si_1', $post[2]['items[0][id]'] ?? null, 'without the id Stripe adds a new item');
        $this->assertSame(3, $post[2]['items[0][quantity]']);
        $this->assertArrayNotHasKey('items[0][price]', $post[2]);
    }

    public function testPlanChangePostsTheItemIdAndPrice(): void
    {
        $p = $this->recordingProvider([
            $this->subscription('sub_1', [['id' => 'si_1', 'price' => ['id' => 'price_a']]]),
            $this->subscription('sub_1', [['id' => 'si_1', 'price' => ['id' => 'price_b']]]),
        ]);

        $result = $p->updateSubscription('sub_1', ['plan_id' => 'price_b']);

        $this->assertSame('si_1', $p->requests[1][2]['items[0][id]']);
        $this->assertSame('price_b', $p->requests[1][2]['items[0][price]']);
        $this->assertSame('price_b', $result->planId);
    }

    public function testPlanChangeOnASubscriptionWithoutItemsThrows(): void
    {
        $p = $this->recordingProvider([$this->subscription('sub_1', [])]);

        try {
            $p->updateSubscription('sub_1', ['plan_id' => 'price_b']);
            $this->fail('a plan change that cannot be applied must not pass silently');
        } catch (BillingException $e) {
            $this->assertSame('subscription_item_not_found', $e->getProviderCode());
        }
        $this->assertCount(1, $p->requests, 'nothing is posted');
    }

    public function testProrationChangeAloneNeedsNoItemLookup(): void
    {
        $p = $this->recordingProvider([$this->subscription('sub_1', [['id' => 'si_1', 'price' => ['id' => 'price_a']]])]);

        $p->updateSubscription('sub_1', ['proration_behavior' => 'none']);

        $this->assertCount(1, $p->requests);
        $this->assertSame(['proration_behavior' => 'none'], $p->requests[0][2]);
    }

    // ── listPaymentMethods ────────────────────────────────────────────────────

    public function testListPaymentMethodsFollowsStripePagination(): void
    {
        $p = $this->recordingProvider([
            ['object' => 'list', 'data' => [$this->card('pm_1')], 'has_more' => true],
            ['object' => 'list', 'data' => [$this->card('pm_2')], 'has_more' => false],
            ['id' => 'cus_1', 'invoice_settings' => ['default_payment_method' => 'pm_2']],
        ]);

        $methods = $p->listPaymentMethods('cus_1');

        $this->assertSame(['pm_1', 'pm_2'], array_map(fn($m) => $m->id, $methods));
        $this->assertFalse($methods[0]->isDefault);
        $this->assertTrue($methods[1]->isDefault);

        parse_str((string) parse_url($p->requests[0][1], PHP_URL_QUERY), $first);
        parse_str((string) parse_url($p->requests[1][1], PHP_URL_QUERY), $second);
        $this->assertSame(['customer' => 'cus_1', 'type' => 'card', 'limit' => '100'], $first);
        $this->assertSame('pm_1', $second['starting_after'] ?? null);
        $this->assertStringContainsString('/customers/cus_1', $p->requests[2][1]);
    }

    public function testListPaymentMethodsStopsAtThePageCap(): void
    {
        $pages = [];
        for ($i = 1; $i <= 11; $i++) {
            $pages[] = ['object' => 'list', 'data' => [$this->card("pm_$i")], 'has_more' => true];
        }
        // Ten pages are read, then the customer: the eleventh page is never asked for.
        $fixtures   = array_slice($pages, 0, 10);
        $fixtures[] = ['id' => 'cus_1', 'invoice_settings' => ['default_payment_method' => null]];
        $p = $this->recordingProvider($fixtures);

        $methods = $p->listPaymentMethods('cus_1');

        $this->assertCount(10, $methods);
        $this->assertCount(11, $p->requests);
        $this->assertStringContainsString('/customers/cus_1', $p->requests[10][1]);
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    /**
     * A StripeProvider whose HTTP calls return the queued fixtures in order and
     * record [method, url, body].
     */
    private function recordingProvider(array $fixtures): StripeProvider
    {
        return new class($fixtures) extends StripeProvider {
            /** @var list<array{0: string, 1: string, 2: array|null}> */
            public array $requests = [];

            public function __construct(private array $queue)
            {
                parent::__construct(['secret_key' => 'sk_test_x']);
            }

            protected function httpGet(string $url, array $headers = []): array
            {
                $this->requests[] = ['GET', $url, null];
                return $this->next();
            }

            protected function httpPostForm(string $url, array $body, array $headers = []): array
            {
                $this->requests[] = ['POST', $url, $body];
                return $this->next();
            }

            protected function httpDelete(string $url, array $headers = []): array
            {
                $this->requests[] = ['DELETE', $url, null];
                return $this->next();
            }

            private function next(): array
            {
                if ($this->queue === []) {
                    throw new \UnderflowException('No more HTTP fixtures queued in test');
                }
                return array_shift($this->queue);
            }
        };
    }

    /** A StripeProvider that sends its real requests to $base instead of api.stripe.com. */
    private function loopbackProvider(string $base): StripeProvider
    {
        return new class($base) extends StripeProvider {
            public function __construct(private string $base)
            {
                parent::__construct(['secret_key' => 'sk_test_x', 'timeout' => 5]);
            }

            protected function httpGet(string $url, array $headers = []): array
            {
                return parent::httpGet($this->local($url), $headers);
            }

            protected function httpPostForm(string $url, array $body, array $headers = []): array
            {
                return parent::httpPostForm($this->local($url), $body, $headers);
            }

            /** A JSON POST through the shared cURL code, without extra headers. */
            public function postJson(string $url, array $body): array
            {
                return $this->httpPost($url, $body);
            }

            private function local(string $url): string
            {
                return str_replace('https://api.stripe.com/v1', $this->base, $url);
            }
        };
    }

    /**
     * Start PHP's built-in server on 127.0.0.1 with a router that answers
     * every request with the Content-Type values it received, the parsed
     * form fields and the raw body. Returns its base URL.
     */
    private function startEchoServer(): string
    {
        if (!function_exists('proc_open') || !function_exists('curl_init')) {
            $this->markTestSkipped('proc_open and curl are needed');
        }

        $dir = sys_get_temp_dir() . '/taphra_stripe_fix_' . bin2hex(random_bytes(4));
        mkdir($dir);
        $this->created[] = $dir;
        $router = $dir . '/router.php';
        $this->created[] = $router;
        file_put_contents($router, '<?php
header("Content-Type: application/json");
$types = array_values(array_filter(array_map("trim", explode(",", $_SERVER["CONTENT_TYPE"] ?? ""))));
echo json_encode(["id" => "cus_echo", "object" => "customer", "email" => $_POST["email"] ?? "",
    "content_types" => $types, "post" => $_POST, "body" => file_get_contents("php://input")]);
');

        $sock = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr(strrchr(stream_socket_get_name($sock, false), ':'), 1);
        fclose($sock);

        $proc = proc_open(
            [PHP_BINARY, '-S', "127.0.0.1:$port", $router],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            $dir
        );
        $this->assertIsResource($proc);
        $this->servers[] = $proc;

        for ($i = 0; $i < 50; $i++) {
            $c = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
            if ($c) {
                fclose($c);
                return "http://127.0.0.1:$port";
            }
            usleep(100_000);
        }
        $this->fail('built-in server did not start');
    }

    private function subscription(string $id, array $items): array
    {
        return [
            'id'       => $id,
            'object'   => 'subscription',
            'customer' => 'cus_1',
            'status'   => 'active',
            'items'    => ['data' => $items],
        ];
    }

    private function card(string $id): array
    {
        return [
            'id'   => $id,
            'type' => 'card',
            'card' => ['last4' => '4242', 'brand' => 'visa', 'exp_month' => 12, 'exp_year' => 2030],
        ];
    }
}
