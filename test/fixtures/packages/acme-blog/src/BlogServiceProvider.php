<?php
namespace Acme\Blog;

use Taphra\Migration;
use Taphra\Router;
use Taphra\ServiceProvider;

/**
 * The service provider of the fixture package acme/blog, listed in an app's
 * app.providers: it registers the package's routes and controller namespace,
 * and its folder of migrations.
 */
class BlogServiceProvider extends ServiceProvider
{
    /** Nothing to bind. */
    public function register(): void
    {
    }

    /** Add the package's routes (the app's own routes keep priority) and migrations. */
    public function boot(): void
    {
        Migration::addPath('acme_blog', dirname(__DIR__) . '/migrations');

        Router::getInstance()->addPackageRoutes('Acme\\Blog\\Controllers', [
            'GET /blog'          => 'post/index',
            'GET /blog/{id:\d+}' => 'post/show',
            'POST /blog'         => 'post/store',
            // The action comes from the URL: the usual action checks apply.
            'GET /blog/do/(\w+)' => 'post/%1',
            // The app's home page wins over this one.
            'GET /'              => 'post/index',
            'names'              => ['blog.show' => '/blog/{id:\d+}'],
        ]);
    }
}
