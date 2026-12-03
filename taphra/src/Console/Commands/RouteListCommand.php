<?php
namespace Taphra\Console\Commands;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Taphra\Router;

/**
 * `php taphra route:list`
 *
 * Prints the routes the Router actually serves: the `all:` section, the
 * method sections (GET:, POST: ...) and route groups from routes.yml, the
 * routes added from PHP and by packages (their service providers run before
 * the command), plus named routes. The environment sections (dev:, stg:,
 * prod:) are not routes, so they are never listed.
 */
#[AsCommand(name: 'route:list')]
class RouteListCommand extends Command
{
    protected static $defaultName = 'route:list';

    /**
     * Set the command description.
     */
    protected function configure(): void
    {
        $this->setDescription('List all registered routes');
    }

    /**
     * Print the routes table and the named routes. Fails when APP_CONFIG_PATH is
     * not defined or the routes cannot be loaded.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!defined('APP_CONFIG_PATH')) {
            $output->writeln('<error>APP_CONFIG_PATH is not defined.</error>');
            return Command::FAILURE;
        }

        try {
            $router = Router::getInstance();
            $rows   = self::routeRows($router);
            $named  = $router->getNamedRoutes();
        } catch (\Throwable $e) {
            $output->writeln('<error>Failed to load routes: ' . $e->getMessage() . '</error>');
            return Command::FAILURE;
        }

        if ($rows === [] && $named === []) {
            $output->writeln('<comment>No routes defined.</comment> URLs like /controller/action still work without one.');
            return Command::SUCCESS;
        }

        if ($rows !== []) {
            $table = new Table($output);
            $table->setHeaders(['Method', 'Pattern', 'Target']);
            $table->setRows($rows);
            $table->render();
        }

        if ($named !== []) {
            $output->writeln('');
            $table = new Table($output);
            $table->setHeaders(['Name', 'URL template']);
            foreach ($named as $route) {
                $table->addRow([$route['name'], $route['template']]);
            }
            $table->render();
        }

        return Command::SUCCESS;
    }

    /**
     * The routes of $router as [method, pattern, target] rows, ready to print.
     * Patterns are shown without the slash escaping the Router stores them with.
     *
     * The routes packages added (Router::addPackageRoutes()) come after the
     * app's, with the controller's full class name in the target. A package
     * route whose path an app route declares is marked: "(the app's route is
     * used)" when an app route answers that method (the same method, HEAD by
     * the app's GET when the app declares no HEAD route, or an app `all:`
     * route), "(the app answers this path with 405)" when the app declares
     * the path for other methods only, and, for a package `all:` route, "(the
     * app answers this path: its route or 405)". A package route for "/" is
     * marked "(the app's home page is used)" while app.default_controller is
     * set. Paths are compared as written, so a regex route of the app that
     * also matches is not detected.
     *
     * @return list<array{0: string, 1: string, 2: string}>
     */
    public static function routeRows(Router $router): array
    {
        $routes     = $router->getRoutes();
        $app        = [];   // "METHOD pattern" of the app's routes
        $appPaths   = [];   // patterns the app declares, for any method
        $appHasHead = false;
        foreach ($routes as $route) {
            if (empty($route['package'])) {
                $app[$route['method'] . ' ' . $route['pattern']] = true;
                $appPaths[(string) $route['pattern']]             = true;
                $appHasHead = $appHasHead || $route['method'] === 'HEAD';
            }
        }

        $homeIsTheApps = (string) \Taphra\Config::get('app.default_controller') !== '';
        $rows = [];
        foreach ($routes as $route) {
            $pattern = str_replace('\\/', '/', (string) $route['pattern']);
            $target  = is_string($route['target']) ? $route['target'] : (string) json_encode($route['target']);
            if (!empty($route['package'])) {
                $target .= self::packageMark((string) $route['method'], (string) $route['pattern'], $app, $appPaths, $appHasHead, $pattern === '/' && $homeIsTheApps);
            }
            $rows[]  = [(string) $route['method'], '/' . ltrim($pattern, '/'), $target];
        }
        return $rows;
    }

    /**
     * The note route:list adds to a package route the app takes over: the
     * router answers a path an app route declares, for any method, with the
     * app's routes (or the app's 405), never with a package's.
     *
     * @param  string              $method      The package route's method section ('ALL' for any).
     * @param  string              $pattern     Its pattern, as the router stores it.
     * @param  array<string, true> $app         "METHOD pattern" of the app's routes.
     * @param  array<string, true> $appPaths    Patterns the app declares, for any method.
     * @param  bool                $appHasHead  Whether the app declares HEAD routes (then HEAD does not use its GET routes).
     * @param  bool                $isAppHome   Whether it is "/" while the app has a default controller.
     * @return string  '' when the package route is the one used.
     */
    private static function packageMark(string $method, string $pattern, array $app, array $appPaths, bool $appHasHead, bool $isAppHome): string
    {
        if ($method === 'ALL') {
            if (isset($app['ALL ' . $pattern])) {
                return " (the app's route is used)";
            }
            return isset($appPaths[$pattern]) ? ' (the app answers this path: its route or 405)' : ($isAppHome ? " (the app's home page is used)" : '');
        }
        $section = $method === 'HEAD' && !$appHasHead ? 'GET' : $method;
        if (isset($app[$section . ' ' . $pattern]) || isset($app['ALL ' . $pattern])) {
            return " (the app's route is used)";
        }
        if (isset($appPaths[$pattern])) {
            return ' (the app answers this path with 405)';
        }
        return $isAppHome ? " (the app's home page is used)" : '';
    }
}
