<?php
namespace App\Controllers;

use Taphra\Controller;

/**
 * Base class for the app's HTML controllers. Put behaviour shared by every
 * page here (layout, helpers, access checks in beforeAction()).
 */
class AppController extends Controller
{
    public $layout = 'default';

    /**
     * Every request that is not GET, HEAD or OPTIONS must carry the CSRF token:
     * put <?= $this->csrf() ?> in each form (or send an X-CSRF-Token header).
     */
    protected $autoVerifyCsrf = true;
}
