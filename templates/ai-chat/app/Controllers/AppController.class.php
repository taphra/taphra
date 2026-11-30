<?php
namespace App\Controllers;

use Taphra\Controller;

/**
 * Base class for the app's HTML controllers.
 */
class AppController extends Controller
{
    public $layout = 'default';

    /**
     * Every request that is not GET, HEAD or OPTIONS must carry the CSRF token:
     * <?= $this->csrf() ?> in forms, the X-CSRF-Token header for fetch().
     */
    protected $autoVerifyCsrf = true;

    /** A JSON response from an HTML controller. */
    protected function json(array $data, int $status = 200): string
    {
        $this->autoRender = false;
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        return (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
