<?php
namespace Acme\Blog\Controllers;

use Taphra\Ai\Mcp\McpTool;

/**
 * The controller of a fixture Composer package (acme/blog): its routes come
 * from Acme\Blog\BlogServiceProvider through Router::addPackageRoutes().
 * Besides its actions it has the kinds of methods a URL must never run.
 */
class PostController extends \Taphra\Controller
{
    /** GET /blog */
    public function index(): string
    {
        return 'blog index';
    }

    /** GET /blog/{id}: a typed route parameter. */
    public function show(int $id): string
    {
        return 'blog post ' . $id;
    }

    /** POST /blog */
    public function store(): string
    {
        return 'blog stored';
    }

    /** Public, but the underscore keeps it from being an action. */
    public function _hidden(): string
    {
        return 'hidden';
    }

    /** Public and static: not an action. */
    public static function listAll(): string
    {
        return 'static method';
    }

    /** Reached through the MCP server only, never through a URL. */
    #[McpTool(name: 'blog_count', description: 'Count the posts')]
    public function countPosts(): string
    {
        return 'mcp tool';
    }

    /** A public override of a base helper is still not an action. */
    public function beforeRender(): void
    {
    }
}
