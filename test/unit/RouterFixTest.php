<?php

use PHPUnit\Framework\TestCase;
use Taphra\Router;

/**
 * sanitizePattern('') read $pattern[0] of an empty string: a warning for an
 * empty route key ('' in routes.yml, or addRoute('GET', '', ...)).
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
}
