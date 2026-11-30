<?php
namespace App\Controllers;

use Taphra\RestController;

/**
 * GET /health  answers with JSON, for load balancers and container health checks.
 * A starting point for JSON endpoints: return $this->json([...]) from any action.
 */
class HealthController extends RestController
{
    /**
     * GET /health (routes.yml): answers 200 with {"status": "ok", "php": ..., "time": ...},
     * the time in UTC (ISO 8601). Touches no database, so it only shows that PHP serves requests.
     */
    public function index(): string
    {
        return $this->json([
            'status' => 'ok',
            'php'    => PHP_VERSION,
            'time'   => gmdate('c'),
        ]);
    }
}
