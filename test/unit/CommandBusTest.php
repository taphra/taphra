<?php

use PHPUnit\Framework\TestCase;
use Taphra\Bus\CommandBus;
use Taphra\Bus\QueryBus;
use Taphra\Bus\HandlerNotFoundException;

// ── Fixtures ────────────────────────────────────────────────────────────────

class SayHelloCommand
{
    public $name;
    public function __construct(string $name) { $this->name = $name; }
}

class SayHelloHandler
{
    public function handle(SayHelloCommand $cmd): string
    {
        return "Hello, {$cmd->name}!";
    }
}

class AddNumbersCommand
{
    public $a;
    public $b;
    public function __construct(int $a, int $b) { $this->a = $a; $this->b = $b; }
}

class AddNumbersHandler
{
    public function handle(AddNumbersCommand $cmd): int
    {
        return $cmd->a + $cmd->b;
    }
}

class UnhandledCommand {}

class GetItemQuery
{
    public $id;
    public function __construct(int $id) { $this->id = $id; }
}

class GetItemHandler
{
    public function handle(GetItemQuery $q): array
    {
        return ['id' => $q->id, 'name' => 'Widget'];
    }
}

/**
 * Unit tests for CommandBus and QueryBus.
 */
class CommandBusTest extends TestCase
{
    // ── CommandBus — explicit registration ───────────────────────────────────

    public function testDispatchWithExplicitHandlerClass(): void
    {
        $bus = new CommandBus();
        $bus->register(SayHelloCommand::class, SayHelloHandler::class);

        $result = $bus->dispatch(new SayHelloCommand('World'));

        $this->assertSame('Hello, World!', $result);
    }

    public function testDispatchWithExplicitCallable(): void
    {
        $bus = new CommandBus();
        $bus->register(AddNumbersCommand::class, fn($cmd) => $cmd->a + $cmd->b);

        $result = $bus->dispatch(new AddNumbersCommand(3, 4));

        $this->assertSame(7, $result);
    }

    // ── CommandBus — convention-based resolution (opt-in) ────────────────────

    public function testDispatchResolvesHandlerByConventionWhenNamespaceSet(): void
    {
        // Convention only kicks in when explicitly opted in via setHandlerNamespace().
        // Here the fixture classes live in the global namespace, so we pass ''.
        $bus = new CommandBus();
        $bus->setHandlerNamespace('');

        $result = $bus->dispatch(new SayHelloCommand('Convention'));

        $this->assertSame('Hello, Convention!', $result);
    }

    // ── CommandBus — handler not found ───────────────────────────────────────

    public function testDispatchThrowsWithNoRegistrationAndNoNamespace(): void
    {
        // Default bus has no namespace set — must throw, not go hunting.
        $this->expectException(HandlerNotFoundException::class);

        $bus = new CommandBus();
        $bus->dispatch(new SayHelloCommand('nobody'));
    }

    public function testDispatchThrowsWhenNoHandlerFound(): void
    {
        $this->expectException(HandlerNotFoundException::class);

        $bus = new CommandBus();
        $bus->setHandlerNamespace('NoSuchNamespace');
        $bus->dispatch(new UnhandledCommand());
    }

    public function testExceptionMessageContainsCommandClassName(): void
    {
        try {
            $bus = new CommandBus();
            $bus->setHandlerNamespace('NoSuchNamespace');
            $bus->dispatch(new UnhandledCommand());
            $this->fail('Expected HandlerNotFoundException');
        } catch (HandlerNotFoundException $e) {
            $this->assertStringContainsString('UnhandledCommand', $e->getMessage());
        }
    }

    // ── CommandBus — middleware ───────────────────────────────────────────────

    public function testMiddlewareIsInvoked(): void
    {
        $called = [];

        $bus = new CommandBus();
        $bus->register(SayHelloCommand::class, SayHelloHandler::class);
        $bus->addMiddleware(function (object $cmd, callable $next) use (&$called) {
            $called[] = 'middleware';
            return $next($cmd);
        });

        $bus->dispatch(new SayHelloCommand('MW'));

        $this->assertSame(['middleware'], $called);
    }

    public function testMiddlewareCanModifyResult(): void
    {
        $bus = new CommandBus();
        $bus->register(AddNumbersCommand::class, fn($cmd) => $cmd->a + $cmd->b);
        $bus->addMiddleware(function (object $cmd, callable $next) {
            return $next($cmd) * 10; // multiply result
        });

        $result = $bus->dispatch(new AddNumbersCommand(2, 3));

        $this->assertSame(50, $result);
    }

    public function testMultipleMiddlewareRunInOrder(): void
    {
        $order = [];

        $bus = new CommandBus();
        $bus->register(SayHelloCommand::class, function ($cmd) use (&$order): string {
            $order[] = 'handler';
            return 'ok';
        });
        $bus->addMiddleware(function (object $cmd, callable $next) use (&$order) {
            $order[] = 'first';
            $result = $next($cmd);
            $order[] = 'first-after';
            return $result;
        });
        $bus->addMiddleware(function (object $cmd, callable $next) use (&$order) {
            $order[] = 'second';
            $result = $next($cmd);
            $order[] = 'second-after';
            return $result;
        });

        $bus->dispatch(new SayHelloCommand('Order'));

        // last-added runs outermost
        $this->assertSame(['second', 'first', 'handler', 'first-after', 'second-after'], $order);
    }

    public function testMiddlewareCanShortCircuit(): void
    {
        $handlerCalled = false;

        $bus = new CommandBus();
        $bus->register(SayHelloCommand::class, function ($cmd) use (&$handlerCalled): string {
            $handlerCalled = true;
            return 'should not reach';
        });
        $bus->addMiddleware(function (object $cmd, callable $next): string {
            return 'short-circuit'; // never calls $next
        });

        $result = $bus->dispatch(new SayHelloCommand('Test'));

        $this->assertSame('short-circuit', $result);
        $this->assertFalse($handlerCalled);
    }

    // ── CommandBus — container-based handler instantiation ───────────────────

    public function testHandlerIsResolvedFromContainerWhenBound(): void
    {
        $handler   = new SayHelloHandler();
        $container = new class($handler) implements \Psr\Container\ContainerInterface {
            private $h;
            public function __construct(object $h) { $this->h = $h; }
            public function get(string $id): mixed { return $this->h; }
            public function has(string $id): bool  { return $id === SayHelloHandler::class; }
        };

        $bus = new CommandBus($container);
        $bus->register(SayHelloCommand::class, SayHelloHandler::class);

        $result = $bus->dispatch(new SayHelloCommand('Container'));

        $this->assertSame('Hello, Container!', $result);
    }

    // ── QueryBus ─────────────────────────────────────────────────────────────

    public function testQueryBusQueryMethod(): void
    {
        $bus = new QueryBus();
        $bus->register(GetItemQuery::class, GetItemHandler::class);

        $result = $bus->query(new GetItemQuery(42));

        $this->assertSame(['id' => 42, 'name' => 'Widget'], $result);
    }

    public function testQueryBusDispatchAlsoWorks(): void
    {
        $bus = new QueryBus();
        $bus->register(GetItemQuery::class, GetItemHandler::class);

        $result = $bus->dispatch(new GetItemQuery(7));

        $this->assertSame(['id' => 7, 'name' => 'Widget'], $result);
    }

    public function testQueryBusThrowsWhenNoHandlerFound(): void
    {
        $this->expectException(HandlerNotFoundException::class);

        $bus = new QueryBus();
        $bus->setHandlerNamespace('NoSuchNs');
        $bus->query(new UnhandledCommand());
    }

    // ── CommandBus — real-world patterns ─────────────────────────────────────

    public function testTransactionMiddlewarePattern(): void
    {
        $log = [];

        $bus = new CommandBus();
        $bus->register(AddNumbersCommand::class, function ($cmd) use (&$log): int {
            $log[] = 'handler';
            return $cmd->a + $cmd->b;
        });

        // Simulate a transaction-wrapping middleware
        $bus->addMiddleware(function (object $cmd, callable $next) use (&$log) {
            $log[] = 'begin_transaction';
            try {
                $result = $next($cmd);
                $log[] = 'commit';
                return $result;
            } catch (\Throwable $e) {
                $log[] = 'rollback';
                throw $e;
            }
        });

        $result = $bus->dispatch(new AddNumbersCommand(10, 5));

        $this->assertSame(15, $result);
        $this->assertSame(['begin_transaction', 'handler', 'commit'], $log);
    }

    public function testLoggingMiddlewarePattern(): void
    {
        $logged = [];

        $bus = new CommandBus();
        $bus->register(SayHelloCommand::class, SayHelloHandler::class);
        $bus->addMiddleware(function (object $cmd, callable $next) use (&$logged) {
            $logged[] = 'dispatching ' . get_class($cmd);
            $result   = $next($cmd);
            $logged[] = 'completed';
            return $result;
        });

        $bus->dispatch(new SayHelloCommand('Logs'));

        $this->assertSame(['dispatching SayHelloCommand', 'completed'], $logged);
    }
}
