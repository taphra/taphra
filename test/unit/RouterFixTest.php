<?php

use PHPUnit\Framework\TestCase;
use Taphra\Router;

/**
 * Regression tests for Router:
 *
 * - sanitizePattern('') read $pattern[0] of an empty string: a warning for an
 *   empty route key ('' in routes.yml, or addRoute('GET', '', ...)).
 * - A route group's "GET /" entry registered "<prefix>/", which no request
 *   path matches (they never end with a slash), so /inbox fell through to the
 *   /controller/action convention (#4). Group routes now drop the trailing
 *   slash.
 */
class RouterFixTest extends TestCase
{
    public function testAnEmptyPatternBecomesTheRootWithoutAWarning(): void
    {
        $router   = Router::getInstance();
        $warnings = [];
        set_error_handler(function (int $no, string $message) use (&$warnings): bool {
            $warnings[] = $message;
            return true;
        });
        try {
            $pattern = (new ReflectionMethod(Router::class, 'sanitizePattern'))->invoke($router, '');
            $map     = (new ReflectionMethod(Router::class, 'sanitizeMap'))->invoke($router, ['' => 'home/index']);
        } finally {
            restore_error_handler();
        }

        $this->assertSame([], $warnings);
        $this->assertSame('\\/', $pattern);
        $this->assertSame(['\\/' => 'home/index'], $map);
    }

    public function testAGroupsRootEntryIsTheGroupsOwnPage(): void
    {
        $router = Router::getInstance();
        $router->addRouteGroup('/rfix-inbox', [
            'GET /'        => 'rfixinbox/index',
            'GET /drafts/' => 'rfixinbox/drafts',
            'POST /'       => 'rfixinbox/create',
        ], ['RfixInboxMiddleware']);

        $this->assertSame(['rfixinbox', 'index', 'RfixInboxMiddleware'], $this->resolve('/rfix-inbox', 'GET'));
        $this->assertSame(['rfixinbox', 'drafts', 'RfixInboxMiddleware'], $this->resolve('/rfix-inbox/drafts', 'GET'));
        $this->assertSame(['rfixinbox', 'create', 'RfixInboxMiddleware'], $this->resolve('/rfix-inbox', 'POST'));
    }

    public function testTheRootEntryWorksInThePerMethodFormAndWithATrailingSlashPrefix(): void
    {
        $router = Router::getInstance();
        $router->addRouteGroup('/rfix-outbox/', ['GET' => ['/' => 'rfixoutbox/index']], ['RfixOutboxMiddleware']);

        $this->assertSame(['rfixoutbox', 'index', 'RfixOutboxMiddleware'], $this->resolve('/rfix-outbox', 'GET'));
    }

    public function testAGroupRoutePathKeepsAnEscapedSlashAndTheRoot(): void
    {
        $path = new ReflectionMethod(Router::class, 'groupRoutePath');

        $this->assertSame('/inbox', $path->invoke(null, '/inbox', '/'));
        $this->assertSame('/inbox', $path->invoke(null, '/inbox/', '//'));
        $this->assertSame('/inbox/(\\d+)', $path->invoke(null, '/inbox', '/(\\d+)/'));
        $this->assertSame('/inbox/a\\/', $path->invoke(null, '/inbox', '/a\\/'));
        $this->assertSame('/', $path->invoke(null, '/', '/'));
        $this->assertSame('/', $path->invoke(null, '', ''));
    }

    /**
     * Resolve $url for $method on the router.
     *
     * @return array{0: string, 1: string, 2: string}  Controller, action, and the matched middleware joined by commas.
     */
    private function resolve(string $url, string $method): array
    {
        $router = Router::getInstance();
        $get    = [];
        $controller = $action = '';
        $args   = [];
        $router->resolveRoute($url, $get, $controller, $action, $args, $method);
        $this->assertTrue($router->getLastResolution()['matched'], "$method $url must match a declared route");
        return [(string) $controller, (string) $action, implode(',', $router->getLastMatchedMiddleware())];
    }
}
