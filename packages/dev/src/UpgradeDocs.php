<?php
namespace Taphra\Dev;

use Composer\InstalledVersions;

/**
 * Finds the docs/upgrade folder the upgrade:* commands read and write.
 *
 * The folder sits in the root of the project Composer installed (the
 * framework's own repository, or an app that keeps its own notes) or in the
 * installed taphra/taphra package (vendor/taphra/taphra/docs/upgrade). This
 * package's own location says nothing about it: installed through Composer it
 * lives in vendor/taphra/dev.
 */
final class UpgradeDocs
{
    /** The framework package whose upgrade notes upgrade:check shows. */
    public const FRAMEWORK_PACKAGE = 'taphra/taphra';

    /**
     * The folders to look in, in order: the project's docs/upgrade, then (with
     * $withFramework) the installed framework package's.
     *
     * @return list<string>
     */
    public static function candidates(bool $withFramework): array
    {
        $root      = getcwd() ?: '.';
        $framework = null;
        if (class_exists(InstalledVersions::class)) {
            $root = InstalledVersions::getRootPackage()['install_path'];
            if ($withFramework && InstalledVersions::isInstalled(self::FRAMEWORK_PACKAGE)) {
                $framework = InstalledVersions::getInstallPath(self::FRAMEWORK_PACKAGE);
            }
        }
        return self::folders($root, $framework);
    }

    /**
     * The docs/upgrade folders under the given package roots, without
     * duplicates (the framework repository is its own root package).
     *
     * @return list<string>
     */
    public static function folders(?string ...$roots): array
    {
        $folders = [];
        foreach ($roots as $root) {
            if ($root === null || $root === '') {
                continue;
            }
            $real   = realpath($root);
            $folder = rtrim($real !== false ? $real : $root, '/\\') . DIRECTORY_SEPARATOR . 'docs' . DIRECTORY_SEPARATOR . 'upgrade';
            if (!in_array($folder, $folders, true)) {
                $folders[] = $folder;
            }
        }
        return $folders;
    }

    /**
     * The first of $folders that exists, or null when none does.
     *
     * @param list<string> $folders
     */
    public static function find(array $folders): ?string
    {
        foreach ($folders as $folder) {
            if (is_dir($folder)) {
                return $folder;
            }
        }
        return null;
    }

    /**
     * The error line a command prints when find() found nothing.
     *
     * @param list<string> $folders
     */
    public static function notFound(array $folders): string
    {
        return 'No docs/upgrade folder found. Looked in: '
            . ($folders === [] ? '(nowhere: no project root is known)' : implode(', ', $folders)) . '.';
    }
}
