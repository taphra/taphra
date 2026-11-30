<?php
namespace App\Http;

use Taphra\Config;
use Taphra\Http\CorsMiddleware;

/**
 * CORS with the origins listed under cors_origins in app/Config/app.yml.
 */
final class CorsFromConfig
{
    /**
     * A CorsMiddleware for the string entries of app.cors_origins. With none
     * configured, no origin is allowed and responses carry no CORS headers.
     */
    public static function middleware(): CorsMiddleware
    {
        $origins = Config::get('app.cors_origins', []);
        return new CorsMiddleware([
            'origins' => is_array($origins) ? array_values(array_filter($origins, 'is_string')) : [],
            'methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],
            'headers' => ['Content-Type', 'Authorization', 'Accept'],
        ]);
    }
}
