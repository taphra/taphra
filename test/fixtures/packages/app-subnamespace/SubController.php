<?php
namespace App\Controllers\Pr;

/**
 * An app controller in a sub-namespace of App\Controllers, which a route
 * target with a backslash ('pr\sub/index') has named since 1.0: the full
 * class name targets of 1.1 must not change how such a target resolves.
 */
class SubController extends \Taphra\Controller
{
    public function index(): string
    {
        return 'app sub-namespace controller';
    }
}
