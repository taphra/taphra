<?php
namespace App\Controllers;

use Taphra\Config;

/**
 * GET /  renders Views/home/index.tpl.php inside Layouts/default.lyt.php.
 */
class HomeController extends AppController
{
    /**
     * GET / (the default home/index action): sets the page title and the
     * values the view prints. Each public property set here becomes a
     * variable in the template ($appName, $phpVersion).
     */
    public function index(): void
    {
        $this->viewTitle  = 'Welcome';
        $this->appName    = Config::get('app.app_name');
        $this->phpVersion = PHP_VERSION;
        $this->autoRender = true;
    }
}
