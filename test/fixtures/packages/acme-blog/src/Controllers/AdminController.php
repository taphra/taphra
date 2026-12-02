<?php
namespace Acme\Blog\Controllers;

/**
 * A second controller of the fixture package, for a route group with
 * middleware.
 */
class AdminController extends \Taphra\Controller
{
    /** GET /blog-admin/stats, behind the package's middleware. */
    public function stats(): string
    {
        return 'blog admin stats';
    }
}
