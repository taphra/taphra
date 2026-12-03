<?php
namespace App\Controllers;

/**
 * An app controller that routes name by its full class name: their methods
 * and middleware must guard its /prGuard/... convention URLs as a short
 * target ('prGuard/destroy') does.
 */
class PrGuardController extends \Taphra\Controller
{
    public function destroy($id = null): string
    {
        return 'destroyed ' . $id;
    }

    public function stats(): string
    {
        return 'guarded stats';
    }

    public function whoAmI(): string
    {
        return $this->name;
    }
}
