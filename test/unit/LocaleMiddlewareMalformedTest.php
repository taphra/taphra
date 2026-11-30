<?php

use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Taphra\Http\LocaleMiddleware;
use Taphra\L10n;

/**
 * A malformed locale from the query string, the cookie or Accept-Language must be ignored, never passed to
 * L10n::setLocale() (which rejects it with an exception, turning the request into a 500).
 */
class LocaleMiddlewareMalformedTest extends TestCase
{
    private function handler(): RequestHandlerInterface
    {
        return new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return (new Psr17Factory())->createResponse(200);
            }
        };
    }

    /** @return array<string, array{0: array<string, string>, 1: array<string, string>, 2: string}> */
    public static function malformed(): array
    {
        return [
            'query traversal'  => [['lang' => '../../etc/passwd'], [], ''],
            'query php'        => [['lang' => 'x.php'], [], ''],
            'cookie traversal' => [[], [LocaleMiddleware::COOKIE_NAME => '../x'], ''],
            'header junk'      => [[], [], '../../x;q=1.0'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('malformed')]
    public function testMalformedLocalesAreIgnored(array $query, array $cookies, string $acceptLanguage): void
    {
        $before = L10n::locale();
        $request = (new Psr17Factory())->createServerRequest('GET', '/')->withQueryParams($query)->withCookieParams($cookies);
        if ($acceptLanguage !== '') {
            $request = $request->withHeader('Accept-Language', $acceptLanguage);
        }
        $response = (new LocaleMiddleware([], false))->process($request, $this->handler());
        $this->assertSame(200, $response->getStatusCode());
        $this->assertTrue(L10n::isValidLocale(L10n::locale()), 'the active locale stays well formed');
        $this->assertSame($before, L10n::locale());
    }
}
