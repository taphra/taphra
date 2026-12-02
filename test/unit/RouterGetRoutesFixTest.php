<?php

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Taphra\Console\Commands\RouteListCommand;
use Taphra\Router;

/**
 * Tests for #21: Router::getRoutes() returns the patterns the router matches
 * (regular expressions with escaped slashes and expanded named parameters),
 * not the paths as written, while route:list prints them unescaped. The
 * behaviour is unchanged; the docblock and docs/routing.md now describe it,
 * and these tests hold the documented examples to the code.
 */
#[Group('unit')]
class RouterGetRoutesFixTest extends TestCase
{
    /** Register the probe routes once on the shared router. */
    public static function setUpBeforeClass(): void
    {
        $router = Router::getInstance();
        $router->addRoute('GET', '/rgfix/posts/{id:\d+}', 'post/show');
        $router->addRoute('GET', '/rgfix/tags/{slug}', 'tag/show');
        $router->addRoute('POST', '/rgfix/p/:project/connectors', 'connector/create');
        $router->addRoute('GET', '/rgfix/archive/{year}/{month}', 'post/archive/%2/%1');
        $router->addRoute('ALL', '/rgfix/about', 'page/about');
    }

    /**
     * The probe routes, keyed by method and pattern.
     *
     * @return array<string, mixed> "METHOD pattern" => target
     */
    private function probeRoutes(): array
    {
        $out = [];
        foreach (Router::getInstance()->getRoutes() as $route) {
            if (str_contains((string) $route['pattern'], 'rgfix')) {
                $out[$route['method'] . ' ' . $route['pattern']] = $route['target'];
            }
        }
        return $out;
    }

    public function testPatternsAreTheEscapedRegularExpressions(): void
    {
        $expected = [
            'ALL \/rgfix\/about'                        => 'page/about',
            'GET \/rgfix\/posts\/(\d+)'                 => 'post/show/%1',
            'GET \/rgfix\/tags\/([^\/]+)'               => 'tag/show/%1',
            'GET \/rgfix\/archive\/([^\/]+)\/([^\/]+)'  => 'post/archive/%2/%1',
            'POST \/rgfix\/p\/([^\/]+)\/connectors'     => 'connector/create/%1',
        ];
        $actual = $this->probeRoutes();
        ksort($expected);
        ksort($actual);
        $this->assertSame($expected, $actual);
    }

    public function testUnescapingSlashesGivesWhatRouteListPrints(): void
    {
        $printed = [];
        foreach (RouteListCommand::routeRows(Router::getInstance()) as [$method, $pattern]) {
            $printed[] = "$method $pattern";
        }

        foreach (array_keys($this->probeRoutes()) as $key) {
            $this->assertContains(str_replace('\/', '/', $key), $printed);
        }
        $this->assertContains('POST /rgfix/p/([^/]+)/connectors', $printed);
    }

    public function testEachPatternMatchesThePathItWasWrittenFor(): void
    {
        $paths = [
            '\/rgfix\/about'                       => '/rgfix/about',
            '\/rgfix\/posts\/(\d+)'                => '/rgfix/posts/7',
            '\/rgfix\/tags\/([^\/]+)'              => '/rgfix/tags/php',
            '\/rgfix\/archive\/([^\/]+)\/([^\/]+)' => '/rgfix/archive/2026/11',
            '\/rgfix\/p\/([^\/]+)\/connectors'    => '/rgfix/p/acme/connectors',
        ];
        $patterns = array_map(fn (string $k) => substr($k, strpos($k, ' ') + 1), array_keys($this->probeRoutes()));
        $this->assertEqualsCanonicalizing(array_keys($paths), $patterns);

        foreach ($paths as $pattern => $path) {
            // The router wraps a pattern as /^...$/i to match a request path.
            $this->assertSame(1, preg_match('/^' . $pattern . '$/i', $path), "$pattern matches $path");
        }
    }
}
