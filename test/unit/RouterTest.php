<?php

use PHPUnit\Framework\TestCase;
use Taphra\Router;

/**
 * Unit tests for Taphra\Router.
 * Uses the live fixture app routes.yml (loaded by bootstrap.php).
 */
class RouterTest extends TestCase
{
    private function freshRouter(): Router
    {
        // Use the singleton — routes loaded from test/fixtures/app/Config/routes.yml
        return Router::getInstance();
    }

    // -----------------------------------------------------------------------
    // Singleton
    // -----------------------------------------------------------------------

    public function testGetInstanceReturnsSameObject(): void
    {
        $r1 = Router::getInstance();
        $r2 = Router::getInstance();
        $this->assertSame($r1, $r2);
    }

    // -----------------------------------------------------------------------
    // addRoute + getRoutes
    // -----------------------------------------------------------------------

    public function testAddRouteRegistersEntry(): void
    {
        $router = $this->freshRouter();
        $before = count($router->getRoutes());
        $router->addRoute('GET', '/unit-test-route', 'test/unit');
        $this->assertGreaterThan($before, count($router->getRoutes()));
    }

    public function testAddRouteReturnsFluentSelf(): void
    {
        $router = $this->freshRouter();
        $result = $router->addRoute('GET', '/fluent-test', 'test/action');
        $this->assertSame($router, $result);
    }

    public function testGetRoutesReturnsArray(): void
    {
        $routes = $this->freshRouter()->getRoutes();
        $this->assertIsArray($routes);
    }

    public function testGetRoutesContainsExpectedKeys(): void
    {
        $routes = $this->freshRouter()->getRoutes();
        if (empty($routes)) {
            $this->markTestSkipped('No routes registered');
        }
        $first = $routes[0];
        $this->assertArrayHasKey('method', $first);
        $this->assertArrayHasKey('pattern', $first);
        $this->assertArrayHasKey('target', $first);
    }

    // -----------------------------------------------------------------------
    // addRouteGroup
    // -----------------------------------------------------------------------

    public function testAddRouteGroupRegistersAllRoutes(): void
    {
        $router = $this->freshRouter();
        $before = count($router->getRoutes());
        $router->addRouteGroup('/unit-group', [
            'GET /a' => 'test/a',
            'POST /b' => 'test/b',
        ]);
        $this->assertGreaterThanOrEqual($before + 2, count($router->getRoutes()));
    }

    // -----------------------------------------------------------------------
    // resolveRoute — basic URL parsing
    // -----------------------------------------------------------------------

    public function testResolveRouteResolvesControllerAction(): void
    {
        $router = $this->freshRouter();
        $GET    = [];
        $result = $router->resolveRoute('test/module', $GET, $controller, $action, $actionArgs);
        $this->assertTrue($result);
        $this->assertSame('test', $controller);
        $this->assertSame('module', $action);
    }

    public function testResolveRouteExtractsActionArgs(): void
    {
        $router = $this->freshRouter();
        $GET    = [];
        $router->resolveRoute('products/detail/42/blue', $GET, $controller, $action, $actionArgs);
        $this->assertSame('products', $controller);
        $this->assertSame('detail', $action);
        $this->assertSame(['42', 'blue'], $actionArgs);
    }

    public function testResolveRouteHandlesSingleSegment(): void
    {
        $router = $this->freshRouter();
        $GET    = [];
        $result = $router->resolveRoute('test', $GET, $controller, $action, $actionArgs);
        $this->assertTrue($result);
        $this->assertSame('test', $controller);
    }

    // -----------------------------------------------------------------------
    // Named parameters: {name}, {name:regex} and :name
    // -----------------------------------------------------------------------

    /** @return array{0: string, 1: string, 2: mixed} controller, action, args */
    private function resolve(string $url, string $method = 'GET'): array
    {
        $get = [];
        $controller = $action = '';
        $args = null;
        $this->freshRouter()->resolveRoute($url, $get, $controller, $action, $args, $method);
        return [$controller, $action, $args];
    }

    public function testColonParamMatchesAndReachesTheAction(): void
    {
        // The form make:crud prints: /users/:id
        $this->freshRouter()->addRoute('GET', '/colon-items/:id', 'colonitems/show');

        $this->assertSame(['colonitems', 'show', ['42']], $this->resolve('/colon-items/42'));
    }

    public function testColonParamsInTheMiddleOfAPath(): void
    {
        $this->freshRouter()->addRoute('POST', '/colon-posts/:id/update', 'colonposts/update');

        $this->assertSame(['colonposts', 'update', ['7']], $this->resolve('/colon-posts/7/update', 'POST'));
        $this->assertNotSame('colonposts', $this->resolve('/colon-posts/7/update', 'GET')[0], 'a POST route must not match GET');
    }

    public function testBraceParamWithoutPlaceholderNowReachesTheAction(): void
    {
        $this->freshRouter()->addRoute('GET', '/brace-items/{id:\d+}', 'braceitems/show');

        $this->assertSame(['braceitems', 'show', ['9']], $this->resolve('/brace-items/9'));
        $this->assertNotSame('braceitems', $this->resolve('/brace-items/abc')[0], 'the \d+ constraint still applies');
    }

    public function testExplicitPlaceholdersAreLeftAlone(): void
    {
        $this->freshRouter()->addRoute('GET', '/swap/:a/:b', 'swap/run/%2/%1');

        $this->assertSame(['swap', 'run', ['y', 'x']], $this->resolve('/swap/x/y'));
    }

    public function testColonParamInYamlRoutes(): void
    {
        // Routes from routes.yml go through sanitizeMap(); its :name handling
        // must match addRoute()'s.
        $router = $this->freshRouter();
        $method = new ReflectionMethod($router, 'sanitizeMap');
        $map    = $method->invoke($router, ['/yaml-items/:slug' => 'yamlitems/show']);

        $this->assertSame(['\/yaml-items\/([^\/]+)' => 'yamlitems/show/%1'], $map);
    }

    public function testNamedRouteUrlWithColonParam(): void
    {
        $this->freshRouter()->addRoute('GET', '/colon-things/:id', 'colonthings/show', 'colon.thing');

        $this->assertSame('/colon-things/5', $this->freshRouter()->route('colon.thing', ['id' => 5]));
    }

    public function testNonCapturingGroupIsNotANamedParam(): void
    {
        $this->freshRouter()->addRoute('GET', '/ncg/(?:a|b)/(\d+)', 'ncg/show/%1');

        $this->assertSame(['ncg', 'show', ['3']], $this->resolve('/ncg/a/3'));
    }

    public function testNamedRouteEncodesParametersThatContainPercentSigns(): void
    {
        // "a b" encodes to "a%20b", which used to be read as an unfilled %20.
        $router = $this->freshRouter();
        $router->addRoute('GET', '/tags/:tag/:page', 'tags/show', 'tag.page');

        $this->assertSame('/tags/a%20b/2', $router->route('tag.page', ['tag' => 'a b', 'page' => 2]));
        $this->assertSame('/tags/100%25/%252', $router->route('tag.page', ['100%', '%2']));
        $this->expectException(\Taphra\TaphraException::class);
        $router->route('tag.page', ['tag' => 'x']);
    }

    public function testPlaceholderTargetsBindTheWholeController(): void
    {
        // A group route "/(\w+): probe/%1" guards every probe action, so the
        // convention URL /probe/ok cannot skip the group middleware.
        $router = clone $this->freshRouter();
        $router->addRouteGroup('/panelx', ['GET /(\w+)' => 'panelprobe/%1'], ['Some\\Middleware']);
        $router->addRoute('POST', '/wild/(\w+)', '%1/save');

        $this->assertSame(['Some\\Middleware'], $router->routeBinding('panelprobe', 'ok')['middleware']);
        $this->assertSame(['GET'], $router->routeBinding('panelprobe', 'anything')['methods']);
        // A placeholder controller carries no method binding to the whole app.
        $this->assertSame([], $router->routeBinding('unrelated', 'page')['methods']);
    }

    public function testResolutionNamesTheMatchedSection(): void
    {
        $router = clone $this->freshRouter();
        $router->addRoute('ALL', '/sect-any', 'sect/any');
        $router->addRoute('POST', '/sect-post', 'sect/post');
        $get = [];
        $router->resolveRoute('/sect-any', $get, $c, $a, $args, 'GET');
        $this->assertSame('ALL', $router->getLastResolution()['section']);
        $router->resolveRoute('/sect-post', $get, $c, $a, $args, 'POST');
        $this->assertSame('POST', $router->getLastResolution()['section']);
    }
}
