<?php
/**
 * Web entry: every request goes through the PSR-15 pipeline below, outermost
 * first, and ends at the controller action.
 */

require_once __DIR__ . '/indexcommon.php';

use App\Http\CorsFromConfig;
use App\Http\ProblemJsonMiddleware;
use Taphra\Config;
use Taphra\FrontController;
use Taphra\Http\ActionDispatcherMiddleware;
use Taphra\Http\JsonBodyMiddleware;
use Taphra\Http\MiddlewarePipeline;
use Taphra\Http\RateLimitMiddleware;
use Taphra\Http\RequestLogMiddleware;
use Taphra\Http\SecurityHeadersMiddleware;
use Taphra\Http\ServerRequestFactory;
use Taphra\RateLimiter;

FrontController::$skipAutoDispatch = true;

$pipeline = new MiddlewarePipeline();
if (getMode() !== TPHR_PRODUCTION && Config::get('app.logging.log_requests', false)) {
    $pipeline->pipe(new RequestLogMiddleware());
}
$pipeline
    ->pipe(new ProblemJsonMiddleware())                // error bodies as RFC 7807 JSON
    ->pipe(CorsFromConfig::middleware())               // app.yml cors_origins
    ->pipe(new SecurityHeadersMiddleware())
    ->pipe(new RateLimitMiddleware(RateLimiter::cacher(), (int) Config::get('app.rate_limit_per_minute', 60), 60))
    ->pipe(new JsonBodyMiddleware())                   // JSON bodies readable as $_POST
    ->pipe(new ActionDispatcherMiddleware());          // routes.yml -> controller action

$response = $pipeline->handle(ServerRequestFactory::fromGlobals());

http_response_code($response->getStatusCode());
foreach ($response->getHeaders() as $name => $values) {
    header($name . ': ' . implode(', ', $values));
}
echo $response->getBody();
