<?php
namespace App\Http;

use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Every error response is an RFC 7807 problem document: an error that comes
 * back without a JSON body (an unknown URL, a missing token, an exception)
 * gets {"type","title","status","detail"}. A 401 also gets
 * "WWW-Authenticate: Bearer".
 */
final class ProblemJsonMiddleware implements MiddlewareInterface
{
    private const TITLES = [
        400 => 'Bad Request', 401 => 'Unauthorized', 403 => 'Forbidden', 404 => 'Not Found',
        405 => 'Method Not Allowed', 409 => 'Conflict', 415 => 'Unsupported Media Type',
        422 => 'Unprocessable Entity', 429 => 'Too Many Requests', 500 => 'Internal Server Error',
    ];

    /**
     * Run the request and rewrite any 4xx/5xx response as a problem document.
     * A body that already has status and title is kept (only the Content-Type
     * changes); otherwise its "message" becomes the detail, except for 5xx
     * outside development, where the detail is only the title so no internals leak.
     */
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $response = $handler->handle($request);
        $status   = $response->getStatusCode();
        if ($status < 400) {
            return $response;
        }
        if ($status === 401 && !$response->hasHeader('WWW-Authenticate')) {
            $response = $response->withHeader('WWW-Authenticate', 'Bearer');
        }

        $body = (string) $response->getBody();
        $json = json_decode($body, true);
        if (is_array($json) && isset($json['status'], $json['title'])) {
            return $response->withHeader('Content-Type', 'application/problem+json');
        }

        $title  = self::TITLES[$status] ?? 'Error';
        $detail = is_array($json) && is_string($json['message'] ?? null) ? $json['message'] : '';
        if ($detail === '' || ($status >= 500 && getMode() !== TPHR_DEVELOPMENT)) {
            $detail = $title;
        }
        $problem = ['type' => 'about:blank', 'title' => $title, 'status' => $status, 'detail' => $detail];

        return $response
            ->withHeader('Content-Type', 'application/problem+json')
            ->withBody((new Psr17Factory())->createStream((string) json_encode($problem, JSON_UNESCAPED_SLASHES)));
    }
}
