<?php
namespace Taphra;

/**
 * URL router.
 *
 * Routes are defined in app/Config/routes.yml. The file supports HTTP-method
 * sections, an `all:` fallback, and a `names:` section for URL generation:
 *
 *   GET:
 *     /users:          users/index
 *     /users/{id:\d+}: users/show    # named-param syntax (alternative to %1)
 *     /posts/:slug:    posts/show    # :name is the same as {name}
 *     /users/(\\d+):   users/show/%1 # legacy positional syntax still works
 *   POST:
 *     /users:          users/create
 *
 *   names:
 *     user.index:  /users
 *     user.show:   /users/{id:\d+}
 *     user.create: /users
 *
 * Named parameters ({name}, {name:regex}, :name) are passed to the action in
 * order when the target has no %N placeholders of its own.
 *
 * ## Named routes & URL generation
 *
 *   $url = $router->route('user.show', ['id' => 42]); // → /users/42
 *   $url = $router->route('user.index');               // → /users
 *
 * ## Runtime registration
 *
 *   $router->addRoute('GET', '/users/{id:\d+}', 'users/show', 'user.show');
 *
 *   $router->addRouteGroup('/api/v1', [
 *       'GET /users'          => 'users/index',
 *       'GET /users/{id:\d+}' => 'users/show',
 *   ], [AuthMiddleware::class, RateLimitMiddleware::class]);
 *
 * Method-specific entries take precedence over `all:` entries.
 *
 * ## Routes from packages
 *
 * A Composer package registers its routes and its controller namespace from
 * its service provider; they are matched only when no app route matches:
 *
 *   $router->addPackageRoutes('Acme\Blog\Controllers', ['GET /blog/{id:\d+}' => 'post/show']);
 *
 * A route target may also name a controller by its full class name
 * ('Acme\Blog\Controllers\PostController/show'), in routes.yml as well.
 */
class Router extends TaphraObject
{
    private static $instance   = null;
    private $urlMap            = null; // all: entries (raw, kept for addRoute compat)
    private $methodMap         = [];   // ['GET' => [...], 'POST' => [...], ...]
    private $actionPrefix      = null;

    /**
     * Pre-split route maps: static routes in a plain hash, regex routes in an
     * ordered list. Built once in __construct() so resolveRoute() pays zero
     * regex-construction overhead on the hot path.
     *
     * Shape: ['static' => [url => target], 'regex' => [[anchored_pattern, target], ...]]
     */
    private $compiledAll    = ['static' => [], 'regex' => []];
    private $compiledMethod = [];

    /**
     * Named routes for URL generation.
     * name => ['template' => '/users/%1', 'param_names' => ['id' => 1]]
     *
     * @var array<string, array{template: string, param_names: array<string, int>}>
     */
    private $namedRoutes = [];

    /**
     * Per-route middleware, keyed by the anchored regex expression (or 'static:path').
     * Populated when routes are added via addRouteGroup() or addRoute() with middleware.
     *
     * @var array<string, string[]>
     */
    private $routeMiddleware = [];

    /**
     * Middleware matched by the most recent resolveRoute() call.
     * Read via getLastMatchedMiddleware() in ActionDispatcherMiddleware.
     *
     * @var string[]
     */
    private $lastMatchedMiddleware = [];

    /** @var array{matched: bool, allowed: list<string>, section: string, package: bool} see getLastResolution() */
    private $lastResolution = ['matched' => false, 'allowed' => [], 'section' => '', 'package' => false];

    /** @var array<string, array{methods?: array<string, true>, middleware?: array<string, mixed>}>|null see routeBinding() */
    private $bindings = null;

    /** @var array<int, array{prefix: string, middleware: string[], routes: array}> */
    private $groups = [];

    /**
     * Routes that packages registered with addPackageRoutes(), per method
     * section ('ALL' for any method): sanitized pattern => target, the target
     * naming the controller by its full class name. Matched only when no app
     * route matches the request, and never written to the frozen route file.
     *
     * @var array<string, array<string, string>>
     */
    private $packageMap = [];

    /** @var array<string, array{static: array<string, mixed>, regex: list<array{0: string, 1: mixed}>}> $packageMap compiled like $compiledMethod */
    private $compiledPackage = [];

    /** @var array<string, array<string, string[]>> middleware of the package routes, per method section, keyed like $routeMiddleware */
    private $packageMiddleware = [];

    /**
     * Route names the packages added, shaped like $namedRoutes. route()
     * uses them only for a name the app does not use.
     *
     * @var array<string, array{template: string, param_names: array<string, int>}>
     */
    private $packageNamedRoutes = [];

    /**
     * Build the route tables: restore them from tphr_frozen.php when the app is
     * optimized, otherwise read routes.yml (per-method sections, ALL, NAMES
     * and GROUPS) and compile them. Private: use getInstance().
     */
    private function __construct()
    {
        // ── TPHR_OPTIMIZED fast path ────────────────────────────────────────────
        // When `php taphra optimize` has been run, tphr_frozen.php contains the
        // pre-compiled route tables. Restoring them here skips all Config reads,
        // sanitizeMap(), and compileMap() — the entire compilation pass.
        if (defined('TPHR_OPTIMIZED') && !empty($GLOBALS['__tphr_frozen']['compiled_routes'])) {
            $r = $GLOBALS['__tphr_frozen']['compiled_routes'];
            $this->actionPrefix    = (string) ($r['action_prefix'] ?? '');
            $this->urlMap          = $r['url_map']    ?? [];
            $this->methodMap       = $r['method_map'] ?? [];
            $this->compiledAll     = $r['all']        ?? ['static' => [], 'regex' => []];
            $this->compiledMethod  = $r['method']     ?? [];
            $this->namedRoutes     = $r['named']      ?? [];
            $this->routeMiddleware = $r['middleware']  ?? [];
            return;
        }

        $this->actionPrefix = Config::get('app.action_prefix');
        $raw = Config::getRawMap('routes');
        $raw = $raw['routes'] ?? $raw;

        $this->urlMap    = [];
        $this->methodMap = [];

        $httpMethods = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS', 'HEAD'];

        foreach ($raw as $section => $entries) {
            if (!is_array($entries)) {
                continue;
            }
            $upper = strtoupper((string) $section);
            if (in_array($upper, $httpMethods, true)) {
                $this->methodMap[$upper] = $this->sanitizeMap($entries);
            } elseif ($upper === 'ALL') {
                $this->urlMap = $this->sanitizeMap($entries);
            } elseif ($upper === 'NAMES') {
                foreach ($entries as $routeName => $pattern) {
                    $this->registerNamedRoute((string) $routeName, (string) $pattern);
                }
            } elseif ($upper === 'GROUPS') {
                // groups:
                //   api_v1:
                //     prefix: /api/v1
                //     middleware: [Taphra\Http\AuthMiddleware]
                //     routes:
                //       GET /users:           ApiUserController/index
                //       GET /users/{id:\d+}:  ApiUserController/show
                //       POST /users:          ApiUserController/create
                foreach ($entries as $groupName => $groupDef) {
                    if (!is_array($groupDef)) continue;
                    $prefix     = (string) ($groupDef['prefix'] ?? '');
                    $middleware = isset($groupDef['middleware']) ? (array) $groupDef['middleware'] : [];
                    $routes     = isset($groupDef['routes']) && is_array($groupDef['routes'])
                        ? $groupDef['routes']
                        : [];
                    if ($prefix !== '' && !empty($routes)) {
                        $this->addRouteGroup($prefix, $routes, $middleware);
                    }
                }
            }
            // environment sections (dev/stg/prod) — ignored for routing purposes
        }

        $this->compiledAll = $this->compileMap($this->urlMap);
        foreach ($this->methodMap as $method => $map) {
            $this->compiledMethod[$method] = $this->compileMap($map);
        }
    }

    // -------------------------------------------------------------------------
    // Singleton
    // -------------------------------------------------------------------------

    public static function &getInstance(): self
    {
        if (!self::$instance) {
            self::$instance = new Router();
        }
        return self::$instance;
    }

    /**
     * The app.action_prefix config value that is prepended to action method
     * names (empty string when actions are called by their plain name).
     */
    public function getActionPrefix(): string
    {
        return (string) $this->actionPrefix;
    }

    /**
     * Compile routes directly from YAML, bypassing any TPHR_OPTIMIZED frozen state.
     *
     * Used by OptimizeCommand::generateFrozenBootstrap() to produce a fresh
     * compiled state even when a previous tphr_frozen.php already exists.
     * Returns the same shape as getCompiledState().
     *
     * @return array
     */
    public static function buildFreshCompiledState(): array
    {
        // Temporarily hide frozen routes so the constructor falls through to YAML
        $savedRoutes = null;
        if (defined('TPHR_OPTIMIZED') && isset($GLOBALS['__tphr_frozen']['compiled_routes'])) {
            $savedRoutes = $GLOBALS['__tphr_frozen']['compiled_routes'];
            unset($GLOBALS['__tphr_frozen']['compiled_routes']);
        }

        $fresh = new self();
        $state = $fresh->getCompiledState();

        if ($savedRoutes !== null) {
            $GLOBALS['__tphr_frozen']['compiled_routes'] = $savedRoutes;
        }

        return $state;
    }

    /**
     * Returns the fully compiled route state for serialisation by OptimizeCommand.
     * This is what gets stored in tphr_frozen.php so the next request can skip the
     * entire Config read + sanitizeMap + compileMap pass.
     */
    public function getCompiledState(): array
    {
        return [
            'action_prefix'  => (string) $this->actionPrefix,
            'url_map'        => $this->urlMap,
            'method_map'     => $this->methodMap,
            'all'            => $this->compiledAll,
            'method'         => $this->compiledMethod,
            'named'          => $this->namedRoutes,
            'middleware'     => $this->routeMiddleware,
        ];
    }

    // -------------------------------------------------------------------------
    // Runtime route registration
    // -------------------------------------------------------------------------

    /**
     * Add a single route at runtime.
     *
     * @param  string   $method      HTTP method ('GET', 'POST', etc.) or 'ALL'
     * @param  string   $pattern     URL pattern — supports both {name:\d+} and (regex)/%1 syntax
     * @param  string   $target      Controller/action target, e.g. 'users/show/%1'
     * @param  string   $name        Optional route name for URL generation via route()
     * @param  string[] $middleware  Fully-qualified middleware class names to run before dispatch
     * @return $this
     */
    public function addRoute(
        string $method,
        string $pattern,
        string $target,
        string $name = '',
        array  $middleware = []
    ): self {
        $this->bindings = null;
        $upper = strtoupper($method);
        [$expanded, $paramNames] = $this->expandNamedParams($pattern);
        $sanitized = $this->sanitizePattern($expanded);
        $target    = $this->appendParamPlaceholders($target, count($paramNames));

        if ($upper === 'ALL') {
            $this->urlMap[$sanitized] = $target;
            $this->compiledAll = $this->compileMap($this->urlMap);
        } else {
            if (!isset($this->methodMap[$upper])) {
                $this->methodMap[$upper] = [];
            }
            $this->methodMap[$upper][$sanitized] = $target;
            $this->compiledMethod[$upper] = $this->compileMap($this->methodMap[$upper]);
        }

        if ($name !== '') {
            $template = $this->deriveTemplate($pattern, $paramNames);
            $this->namedRoutes[$name] = ['template' => $template, 'param_names' => $paramNames];
        }

        if (!empty($middleware)) {
            $anchored = '/^' . $sanitized . '$/i';
            $this->routeMiddleware[$anchored] = $middleware;
            // Also key static routes by their plain path
            if (!preg_match('/[\\(\\)\\[\\]\\+\\*\\?\\^\\$\\\\{]/', $sanitized)) {
                $plain = '/' . ltrim(str_replace('\\/', '/', $sanitized), '/');
                $this->routeMiddleware['static:' . $plain] = $middleware;
            }
        }

        return $this;
    }

    /**
     * Add a group of routes sharing a URI prefix and middleware.
     *
     * All routes in the group have $prefix prepended and the group's middleware
     * applied before dispatch by ActionDispatcherMiddleware. A trailing slash
     * is dropped from the result, so 'GET /' is the group's own page ($prefix).
     *
     * @param  string   $prefix      URI prefix, e.g. '/api/v1'
     * @param  array    $routes      ['METHOD /path' => 'controller/action', ...]
     *                               or ['METHOD' => ['/path' => 'controller/action'], ...]
     * @param  string[] $middleware  Fully-qualified middleware class names
     * @return $this
     */
    public function addRouteGroup(string $prefix, array $routes, array $middleware = []): self
    {
        $flat = [];
        foreach ($routes as $key => $value) {
            if (is_array($value)) {
                $method = strtoupper($key);
                foreach ($value as $path => $target) {
                    $flat[$method . ' ' . $path] = $target;
                }
            } else {
                $flat[$key] = $value;
            }
        }

        $this->groups[] = [
            'prefix'     => rtrim($prefix, '/'),
            'middleware' => $middleware,
            'routes'     => $flat,
        ];

        foreach ($flat as $methodAndPath => $target) {
            [$method, $path] = explode(' ', $methodAndPath, 2) + [1 => '/'];
            $this->addRoute($method, self::groupRoutePath($prefix, $path), $target, '', $middleware);
        }

        return $this;
    }

    /**
     * The pattern of a group route: $prefix followed by $path, without a
     * trailing slash. Request paths never end with one (RoutePath), so
     * '/inbox' + '/' becomes '/inbox', which a request for /inbox matches. An
     * escaped slash (\/) at the end of a pattern is kept.
     *
     * @param  string $prefix  The group's prefix, e.g. '/inbox'.
     * @param  string $path    The route's path in the group, e.g. '/' or '/drafts'.
     * @return string          The full pattern; '/' when nothing is left.
     */
    private static function groupRoutePath(string $prefix, string $path): string
    {
        $full = $prefix . $path;
        while (strlen($full) > 1 && str_ends_with($full, '/') && !str_ends_with($full, '\\/')) {
            $full = substr($full, 0, -1);
        }
        return $full === '' ? '/' : $full;
    }

    // -------------------------------------------------------------------------
    // Routes from packages
    // -------------------------------------------------------------------------

    /** The method sections a route can be declared in. */
    private const ROUTE_SECTIONS = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS', 'HEAD', 'ALL'];

    /** A PHP namespace or class name, without a leading backslash. */
    private const CLASS_NAME = '/^[A-Za-z_][A-Za-z0-9_]*(?:\\\\[A-Za-z_][A-Za-z0-9_]*)*$/';

    /**
     * Register the routes of a Composer package (a module) whose controllers
     * live in the package's own namespace. Call it from the package's
     * service provider, so the routes exist in every process that serves
     * requests or runs `php taphra route:list`:
     *
     *   Router::getInstance()->addPackageRoutes('Acme\Blog\Controllers', [
     *       'GET /blog'          => 'post/index',      // Acme\Blog\Controllers\PostController::index()
     *       'GET /blog/{id:\d+}' => 'post/show',
     *       'POST /blog'         => 'post/store',
     *       'names'              => ['blog.show' => '/blog/{id:\d+}'],
     *   ], [RequireLogin::class]);
     *
     * A target names a controller of $controllerNamespace the way an app's
     * target names one of App\Controllers ('post/show' is PostController's
     * show()), or a class of that namespace by its full name, a sub-namespace
     * included ('Acme\Blog\Controllers\Admin\PageController/edit'). A
     * package route only reaches the package's own controllers: a target
     * outside the namespace (an app controller, another namespace, a global
     * class) is refused when the routes are added, and so is the app's own
     * controller namespace (APP_NAMESPACE\Controllers). The target is stored
     * with the full class name, which `route:list` shows. Request paths never
     * hold a backslash, so the /controller/action convention cannot reach a
     * package controller.
     *
     * The app keeps priority, whatever order the routes were added in:
     *   - a path that a route of the app (routes.yml, addRoute(),
     *     addRouteGroup()) declares, for any method, is the app's: a package
     *     route never answers it, and a method the app does not serve there
     *     gets the app's 405 (HEAD included);
     *   - the home page "/" stays the app's app.default_controller when one is set;
     *   - a route name the app uses keeps the app's path;
     *   - the app's controllers are reached only by the app's own routes and
     *     convention URLs, with their guards, as before any package.
     * Between packages the route added first wins, for the same method and
     * path, and a HEAD request is answered by a package's GET route when no
     * package declares HEAD for the path. Like any declared route, a package
     * route comes before the /controller/action convention, so a package
     * should keep its paths under a prefix of its own (/blog). Otherwise the
     * routes work like the app's: named parameters, a 405 with Allow for a
     * wrong method, the middleware on both entries, and the action checks of
     * FrontController::isDispatchableAction().
     *
     * Declared without a native return type, so that a subclass's own
     * method of the same name stays compatible.
     *
     * Package routes live in memory only: `php taphra optimize` freezes the
     * app's routes, and the provider adds these again at boot, so they are
     * served from a frozen app as well, and once per worker in FrankenPHP
     * worker mode.
     *
     * @param  string   $controllerNamespace  Namespace of the package's controllers, e.g. 'Acme\Blog\Controllers'.
     * @param  array    $routes               ['METHOD /path' => 'controller/action', ...] or
     *                                        ['METHOD' => ['/path' => 'controller/action'], ...], where
     *                                        METHOD is GET, POST, PUT, PATCH, DELETE, OPTIONS, HEAD or ALL
     *                                        (any method); a 'names' entry maps route names to paths, as
     *                                        in routes.yml.
     * @param  string[] $middleware           PSR-15 middleware class names run before each of these routes.
     * @return $this
     * @throws \InvalidArgumentException  When the namespace is not a namespace or is the app's controller
     *                                    namespace, an entry is not a route, or a target does not name a
     *                                    controller of the namespace (a %1 placeholder cannot choose one);
     *                                    the message names the route. Nothing is added then.
     */
    public function addPackageRoutes(string $controllerNamespace, array $routes, array $middleware = [])
    {
        $namespace = ltrim($controllerNamespace, '\\');
        if (preg_match(self::CLASS_NAME, $namespace) !== 1) {
            throw new \InvalidArgumentException(
                "addPackageRoutes(): '{$controllerNamespace}' is not a namespace, such as 'Acme\\Blog\\Controllers'."
            );
        }
        $appControllers = defined('APP_NAMESPACE') && trim((string) APP_NAMESPACE, '\\') !== ''
            ? trim((string) APP_NAMESPACE, '\\') . '\\Controllers'
            : '';
        if ($appControllers !== '' && self::inNamespace($namespace, $appControllers, true)) {
            throw new \InvalidArgumentException(
                "addPackageRoutes(): '{$namespace}' is the app's controller namespace; declare the app's routes in "
                . 'routes.yml or with addRoute(), where its route guards apply.'
            );
        }

        $entries = [];
        $names   = [];
        foreach ($routes as $key => $value) {
            $key   = (string) $key;
            $upper = strtoupper($key);
            if ($upper === 'NAMES' && is_array($value)) {
                $names += $value;
            } elseif (is_array($value) && in_array($upper, self::ROUTE_SECTIONS, true)) {
                foreach ($value as $path => $target) {
                    $entries[] = [$upper, (string) $path, $target];
                }
            } elseif (preg_match('/^([A-Za-z]+)\s+(\S.*)$/', $key, $m) === 1 && in_array(strtoupper($m[1]), self::ROUTE_SECTIONS, true)) {
                $entries[] = [strtoupper($m[1]), $m[2], $value];
            } else {
                throw new \InvalidArgumentException(
                    "addPackageRoutes(): '{$key}' is not a route. Use 'METHOD /path' => 'controller/action', "
                    . "'METHOD' => ['/path' => 'controller/action'] or 'names' => ['name' => '/path']."
                );
            }
        }

        // Check every target before adding any, so a mistake adds nothing.
        $targets = [];
        foreach ($entries as $i => [$section, $path, $target]) {
            $targets[$i] = self::packageTarget($target, $namespace, $section . ' ' . $path);
        }

        $this->bindings = null;
        $touched        = [];
        foreach ($entries as $i => [$section, $path, ]) {
            [$expanded, $paramNames] = $this->expandNamedParams($path);
            $sanitized = $this->sanitizePattern($expanded);
            if (isset($this->packageMap[$section][$sanitized])) {
                continue;   // another package (or an earlier call) has this route: the first one wins
            }
            $this->packageMap[$section][$sanitized] = $this->appendParamPlaceholders($targets[$i], count($paramNames));
            $touched[$section] = true;
            if ($middleware !== []) {
                $this->packageMiddleware[$section]['/^' . $sanitized . '$/i'] = $middleware;
                if (!preg_match('/[\\(\\)\\[\\]\\+\\*\\?\\^\\$\\\\{]/', $sanitized)) {
                    $this->packageMiddleware[$section]['static:/' . ltrim(str_replace('\\/', '/', $sanitized), '/')] = $middleware;
                }
            }
        }
        foreach (array_keys($touched) as $section) {
            $this->compiledPackage[$section] = $this->compileMap($this->packageMap[$section]);
        }

        foreach ($names as $name => $pattern) {
            // The first package to use a name keeps it; route() looks at the app's names first.
            if (!isset($this->packageNamedRoutes[(string) $name])) {
                [, $paramNames] = $this->expandNamedParams((string) $pattern);
                $this->packageNamedRoutes[(string) $name] = [
                    'template'    => $this->deriveTemplate((string) $pattern, $paramNames),
                    'param_names' => $paramNames,
                ];
            }
        }

        return $this;
    }

    /**
     * The stored form of a package route target: the controller segment
     * becomes a full class name ('post/show' in Acme\Blog\Controllers is
     * 'Acme\Blog\Controllers\PostController/show'). A segment that is
     * already a class name (it has a backslash) is kept, without a leading
     * backslash, when it is inside the package's namespace (a sub-namespace
     * such as Acme\Blog\Controllers\Admin\PageController included). The
     * action, arguments and query string are kept as given.
     *
     * A package route only reaches the package's own controllers: a class
     * outside the namespace (an app controller, another package's, a global
     * class) is refused, so a package can never route around the guards of
     * the app's routes.
     *
     * @param  mixed  $target     The target as the package wrote it.
     * @param  string $namespace  The package's controller namespace.
     * @param  string $route      The route, 'METHOD /path', for the messages.
     * @return string
     * @throws \InvalidArgumentException  When the target is not a string naming a controller of the namespace.
     */
    private static function packageTarget(mixed $target, string $namespace, string $route): string
    {
        if (!is_string($target)) {
            throw new \InvalidArgumentException("addPackageRoutes(): the target of '{$route}' must be a string such as 'post/show'.");
        }
        $parts      = explode('?', $target, 2);
        $segments   = explode('/', ltrim($parts[0], '/'), 2);
        $controller = ltrim($segments[0], '\\');
        if (str_contains($segments[0], '\\')) {
            $class = $controller;
        } elseif (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $controller) === 1) {
            $class = $namespace . '\\' . ucfirst($controller) . 'Controller';
        } else {
            $class = '';
        }
        if (preg_match(self::CLASS_NAME, $class) !== 1) {
            throw new \InvalidArgumentException(
                "addPackageRoutes(): the target '{$target}' of '{$route}' must start with its controller, such as "
                . "'post/show' or a full class name; a placeholder such as %1 cannot choose a package's controller."
            );
        }
        if (!self::inNamespace($class, $namespace, false)) {
            throw new \InvalidArgumentException(
                "addPackageRoutes(): the route '{$route}' targets {$class}, which is not a controller of {$namespace}. "
                . 'A package route can only target the controllers of the namespace it is added with; the app '
                . 'routes to other controllers in routes.yml or with addRoute().'
            );
        }
        $stored = $class . (isset($segments[1]) ? '/' . $segments[1] : '');
        return isset($parts[1]) ? $stored . '?' . $parts[1] : $stored;
    }

    /**
     * Whether $name is inside the namespace $namespace (compared without
     * regard to letter case, as PHP compares class names): a class or
     * namespace below it, or, with $orEqual, the namespace itself.
     */
    private static function inNamespace(string $name, string $namespace, bool $orEqual): bool
    {
        $prefix = strtolower(rtrim($namespace, '\\')) . '\\';
        $lower  = strtolower(ltrim($name, '\\'));
        return str_starts_with($lower, $prefix) || ($orEqual && $lower . '\\' === $prefix);
    }

    /**
     * Generate a URL for a named route.
     *
     * Params can be supplied as a positional list (0-indexed) or as an
     * associative array keyed by the parameter name from the {name:regex} syntax:
     *
     *   $router->route('user.show', ['id' => 42]);  // /users/42
     *   $router->route('user.show', [42]);           // /users/42
     *
     * Values are URL-encoded automatically.
     *
     * @param  string  $name    Route name as registered in names: or addRoute(..., $name)
     * @param  array   $params  Named or positional parameter values
     * @return string
     * @throws TaphraException  When the name is not registered or params are missing
     */
    public function route(string $name, array $params = []): string
    {
        $info = $this->namedRoutes[$name] ?? $this->packageNamedRoutes[$name] ?? null;
        if ($info === null) {
            throw new TaphraException("No route named '{$name}' is registered.");
        }

        $template   = $info['template'];
        $paramNames = $info['param_names'];

        // Map named keys to their 1-indexed positions
        $positional = [];
        foreach ($params as $key => $value) {
            if (is_string($key)) {
                if (!isset($paramNames[$key])) {
                    throw new TaphraException(
                        "Route '{$name}' has no parameter named '{$key}'. " .
                        "Available: " . implode(', ', array_keys($paramNames))
                    );
                }
                $positional[$paramNames[$key]] = $value;
            } else {
                // 0-indexed numeric key → 1-indexed position
                $positional[$key + 1] = $value;
            }
        }

        // One pass over the template: an encoded value ("a b" -> "a%20b")
        // is never read again as a %N placeholder.
        $missing = [];
        $url = preg_replace_callback('/%(\d+)/', static function (array $m) use ($positional, &$missing): string {
            $pos = (int) $m[1];
            if (!array_key_exists($pos, $positional)) {
                $missing[] = $m[0];
                return $m[0];
            }
            return rawurlencode((string) $positional[$pos]);
        }, $template);

        if ($missing !== []) {
            throw new TaphraException(
                "Route '{$name}' is missing parameters. Unresolved template: {$template}"
            );
        }

        return (string) $url;
    }

    /**
     * What the most recent resolveRoute() call found.
     *
     * 'matched' is true when a declared route (routes.yml or addRoute()) matched
     * for the request method; false means the /controller/action convention was
     * used. 'section' is the matched route's method section ('ALL' for all:).
     * 'allowed' lists the methods of declared routes that match the URL
     * for other methods only (the request should get a 405 with these).
     * 'package' is true when the route that matched is a package's
     * (addPackageRoutes()).
     *
     * @return array{matched: bool, allowed: list<string>, section: string, package: bool}
     */
    public function getLastResolution(): array
    {
        return $this->lastResolution;
    }

    /**
     * How the declared routes bind a controller action: the methods whose routes
     * target it ('ALL' for the all: section) and the middleware those routes
     * carry. A target with a placeholder for the action (probe/%1) binds every
     * action of that controller; one with a placeholder for the controller
     * (%1/%2) carries its middleware to every action (its methods bind nothing,
     * they would cover the whole app).
     *
     * @return array{methods: list<string>, middleware: list<string>}
     */
    public function routeBinding(string $controller, string $action): array
    {
        $ctrl  = self::bindingController($controller);
        $exact = $this->bindingFor($ctrl . '/' . strtolower($action));
        $any   = $this->bindingFor($ctrl . '/*');
        $all   = $this->bindingFor('*/*');
        return [
            'methods'    => array_values(array_unique(array_merge($exact['methods'], $any['methods']))),
            'middleware' => array_values(array_unique(array_merge($exact['middleware'], $any['middleware'], $all['middleware']), SORT_REGULAR)),
        ];
    }

    /**
     * The binding of one "controller/action" key (see bindingKey()), built
     * once from the app's routes and the package routes.
     *
     * @return array{methods: list<string>, middleware: list<string>}
     */
    private function bindingFor(string $key): array
    {
        if ($this->bindings === null) {
            $this->bindings = [];
            $sections = ['ALL' => $this->urlMap ?? []] + $this->methodMap;
            foreach ($sections as $method => $map) {
                foreach ((array) $map as $pattern => $target) {
                    $plain = '/' . ltrim(str_replace('\\/', '/', (string) $pattern), '/');
                    $mw    = $this->routeMiddleware['/^' . $pattern . '$/i'] ?? ($this->routeMiddleware['static:' . $plain] ?? []);
                    $this->addBinding((string) $method, $target, $mw);
                }
            }
            foreach ($this->packageMap as $method => $map) {
                $byPattern = $this->packageMiddleware[$method] ?? [];
                foreach ($map as $pattern => $target) {
                    $plain = '/' . ltrim(str_replace('\\/', '/', (string) $pattern), '/');
                    $this->addBinding((string) $method, $target, $byPattern['/^' . $pattern . '$/i'] ?? ($byPattern['static:' . $plain] ?? []));
                }
            }
        }
        $found = $this->bindings[$key] ?? [];
        return [
            'methods'    => array_keys($found['methods'] ?? []),
            'middleware' => array_values($found['middleware'] ?? []),
        ];
    }

    /**
     * Record that a route of $method targets $target with $middleware, for
     * bindingFor(). A target that names no controller is skipped.
     *
     * @param string   $method      The route's method section ('ALL' for any method).
     * @param mixed    $target      The route target.
     * @param string[] $middleware  The route's middleware.
     */
    private function addBinding(string $method, mixed $target, array $middleware): void
    {
        $bindKey = $this->bindingKey(is_string($target) ? $target : '');
        if ($bindKey === null) {
            return;
        }
        $this->bindings[$bindKey]['methods'][$method] = true;
        foreach ($middleware as $m) {
            $this->bindings[$bindKey]['middleware'][$m] = $m;
        }
    }

    /**
     * "controller/action" (lower case) a route target names: "controller/*"
     * when the action is a placeholder, "*\/*" when the controller is; null
     * for an empty target.
     */
    private function bindingKey(string $target): ?string
    {
        $path     = (string) parse_url($target, PHP_URL_PATH);
        $segments = explode('/', trim($path, '/'));
        $ctrl     = $segments[0];
        $act      = $segments[1] ?? (string) Config::get('app.default_action');
        if ($ctrl === '' || $act === '') {
            return null;
        }
        if (str_contains($ctrl, '%')) {
            return '*/*';
        }
        return self::bindingController($ctrl) . '/' . (str_contains($act, '%') ? '*' : strtolower($act));
    }

    /**
     * A controller as the bindings name it, in lower case. An app controller
     * written by its full class name (APP_NAMESPACE\Controllers\PostController,
     * or a global \PostController) is its short name, 'post', the name the
     * /controller/action convention uses: so the methods and middleware of a
     * route that names the class in full also guard the convention URL into
     * that action. Other names (a package's class, 'post') are kept.
     *
     * @param  string $controller  The controller of a route target or a request.
     * @return string
     */
    private static function bindingController(string $controller): string
    {
        $ctrl = strtolower($controller);
        if (!str_contains($ctrl, '\\')) {
            return $ctrl;
        }
        $short = FrontController::appControllerName(ltrim($ctrl, '\\'));
        return $short !== null ? strtolower($short) : ltrim($ctrl, '\\');
    }

    /**
     * The first route of $candidates that matches $rawUrl: a static route
     * of a section first, then its regex routes in order, then the next
     * section. The %1, %2... of a regex route's target are replaced by its
     * captures.
     *
     * @param  list<array{0: string, 1: array{static: array<string, mixed>, regex: list<array{0: string, 1: mixed}>}}> $candidates
     *         [section, compiled routes] in the order to try them.
     * @param  string $rawUrl  The request path, with a leading slash.
     * @return array{0: mixed, 1: string, 2: string}|null  [target, section, middleware key ('static:<path>'
     *                                                     or the anchored pattern)], or null when none matches.
     */
    private static function firstMatch(array $candidates, string $rawUrl): ?array
    {
        foreach ($candidates as [$section, $compiled]) {
            if (isset($compiled['static'][$rawUrl])) {
                return [$compiled['static'][$rawUrl], $section, 'static:' . $rawUrl];
            }
            foreach ($compiled['regex'] as [$expr, $translation]) {
                if (preg_match($expr, $rawUrl, $params)) {
                    $translated = $translation;
                    $c = count($params);
                    for ($i = 1; $i < $c; $i++) {
                        $translated = str_replace("%$i", $params[$i], $translated);
                    }
                    return [$translated, $section, $expr];
                }
            }
        }
        return null;
    }

    /** @param array{static: array<string, mixed>, regex: list<array{0: string, 1: mixed}>} $compiled */
    private static function matchesCompiled(array $compiled, string $rawUrl): bool
    {
        if (isset($compiled['static'][$rawUrl])) {
            return true;
        }
        foreach ($compiled['regex'] as [$expr]) {
            if (preg_match($expr, $rawUrl) === 1) {
                return true;
            }
        }
        return false;
    }

    /**
     * Return the middleware list matched by the most recent resolveRoute() call.
     * Empty array if the matched route carries no middleware.
     *
     * @return string[]
     */
    public function getLastMatchedMiddleware(): array
    {
        return $this->lastMatchedMiddleware;
    }

    /**
     * Return all registered routes, as the router stores them (#21).
     *
     * One entry per route: the `all:` routes first (method 'ALL'), then each
     * HTTP method's routes in the order they were added. 'pattern' is the
     * regular expression the router matches against the request path, not
     * the path as written in routes.yml: every slash is escaped (`\/`) and a
     * named parameter is replaced by its expression, so `/posts/{id:\d+}` is
     * `\/posts\/(\d+)` and `/p/{project}/connectors` (or `/p/:project/connectors`)
     * is `\/p\/([^\/]+)\/connectors`. `str_replace('\/', '/', $pattern)` gives
     * the form `php taphra route:list` prints (`/p/([^/]+)/connectors`).
     * 'target' is the controller/action, with a `/%1`, `/%2`... placeholder
     * appended for each named parameter when the route did not place them.
     *
     * The routes packages added with addPackageRoutes() come last, in the
     * same shape plus 'package' => true; their target names the controller
     * by its full class name.
     *
     * @return array<int, array{method: string, pattern: string, target: mixed, package?: true}>
     *               [ ['method' => 'GET', 'pattern' => '\/users\/([^\/]+)', 'target' => 'users/show/%1'], ... ]
     */
    public function getRoutes(): array
    {
        $list = [];

        foreach ($this->urlMap as $pattern => $target) {
            $list[] = ['method' => 'ALL', 'pattern' => $pattern, 'target' => $target];
        }

        foreach ($this->methodMap as $method => $map) {
            foreach ($map as $pattern => $target) {
                $list[] = ['method' => $method, 'pattern' => $pattern, 'target' => $target];
            }
        }

        foreach ($this->packageMap as $method => $map) {
            foreach ($map as $pattern => $target) {
                $list[] = ['method' => $method, 'pattern' => $pattern, 'target' => $target, 'package' => true];
            }
        }

        return $list;
    }

    /**
     * Return all named routes (for route:list CLI command): the app's, then
     * the names packages added that the app does not use.
     *
     * @return array  [ ['name' => 'user.show', 'template' => '/users/%1'], ... ]
     */
    public function getNamedRoutes(): array
    {
        $list = [];
        foreach ($this->namedRoutes as $name => $info) {
            $list[] = ['name' => $name, 'template' => $info['template']];
        }
        foreach ($this->packageNamedRoutes as $name => $info) {
            if (!isset($this->namedRoutes[$name])) {
                $list[] = ['name' => $name, 'template' => $info['template']];
            }
        }
        return $list;
    }

    // -------------------------------------------------------------------------
    // Core routing
    // -------------------------------------------------------------------------

    /**
     * Parses the URL and turns it into controller, action, params.
     */
    protected function mapToAction(string $rawUrl, mixed &$controller, mixed &$action, mixed &$actionArgs): bool
    {
        $actionArgs    = null;
        $urlComponents = explode('/', trim($rawUrl, '/'));
        $nbComponents  = count($urlComponents);

        if ($nbComponents === 1) {
            $controller = $urlComponents[0];
            $action     = $this->actionPrefix
                ? ($this->actionPrefix . ucfirst(Config::get('app.default_action')))
                : Config::get('app.default_action');
        } elseif ($nbComponents === 2) {
            $controller = $urlComponents[0];
            $action     = $urlComponents[1];
        } elseif ($nbComponents > 2) {
            $controller = $urlComponents[0];
            $action     = $urlComponents[1];
            $actionArgs = array_slice($urlComponents, 2);
        } else {
            $action = $controller = '';
            return false;
        }
        return true;
    }

    /**
     * Resolve a raw URL (and HTTP method) to controller/action/params.
     *
     * Also sets the matched route's middleware — read via getLastMatchedMiddleware()
     * immediately after this call.
     *
     * Method-specific routes take precedence over `all:` routes.
     *
     * @param  string $rawUrl
     * @param  array  $GET         $_GET array, may be augmented with embedded query string
     * @param  string $controller  (out)
     * @param  string $action      (out)
     * @param  array  $actionArgs  (out)
     * @param  string $httpMethod  HTTP verb (default: reads $_SERVER['REQUEST_METHOD'])
     */
    public function resolveRoute(
        string $rawUrl,
        &$GET,
        &$controller,
        &$action,
        &$actionArgs,
        string $httpMethod = ''
    ): bool {
        $rawUrl     = $rawUrl[0] !== '/' ? "/{$rawUrl}" : $rawUrl;
        $httpMethod = $httpMethod !== '' ? strtoupper($httpMethod) : strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

        $this->lastMatchedMiddleware = [];
        $this->lastResolution        = ['matched' => false, 'allowed' => [], 'section' => '', 'package' => false];

        // HEAD is answered like GET when no HEAD routes are declared.
        $section = $httpMethod === 'HEAD' && !isset($this->compiledMethod['HEAD']) ? 'GET' : $httpMethod;

        $candidates = [];
        if (isset($this->compiledMethod[$section])) {
            $candidates[] = [$section, $this->compiledMethod[$section]];
        }
        if (!empty($this->compiledAll['static']) || !empty($this->compiledAll['regex'])) {
            $candidates[] = ['ALL', $this->compiledAll];
        }

        $translated     = '';
        $matchedSection = '';
        // A HEAD request tries the packages' HEAD routes, then their GET
        // routes: one package's HEAD route must not hide another's GET route.
        $packageSections = $httpMethod === 'HEAD' ? ['HEAD', 'GET', 'ALL'] : [$httpMethod, 'ALL'];
        // The app's home page (app.default_controller) is the app's too: a
        // package route for "/" is used only when the app sets none.
        $packagesApply  = $this->compiledPackage !== []
            && ($rawUrl !== '/' || (string) Config::get('app.default_controller') === '');

        $match = self::firstMatch($candidates, $rawUrl);
        if ($match !== null) {
            [$translated, $matchedSection, $key] = $match;
            $this->lastMatchedMiddleware = $this->routeMiddleware[$key] ?? [];
        } else {
            // Declared by the app for other methods only: the caller answers 405.
            foreach ($this->compiledMethod as $method => $compiled) {
                if ($method !== $section && self::matchesCompiled($compiled, $rawUrl)) {
                    $this->lastResolution['allowed'][] = $method;
                }
            }
        }
        // A path an app route declares, for any method, is the app's: a
        // package route never answers it (a HEAD the app refuses, a GET to a
        // path the app serves by POST only, and so on).
        if ($match === null && $packagesApply && $this->lastResolution['allowed'] === []) {
            // No app route for this path: the routes packages added come next.
            $packageCandidates = [];
            foreach ($packageSections as $candidateSection) {
                if (isset($this->compiledPackage[$candidateSection])) {
                    $packageCandidates[] = [$candidateSection, $this->compiledPackage[$candidateSection]];
                }
            }
            $match = self::firstMatch($packageCandidates, $rawUrl);
            if ($match !== null) {
                [$translated, $matchedSection, $key] = $match;
                $this->lastMatchedMiddleware = $this->packageMiddleware[$matchedSection][$key] ?? [];
                $this->lastResolution['package'] = true;
            } else {
                // Declared by packages for other methods only: 405 too.
                foreach ($this->compiledPackage as $method => $compiled) {
                    if (!in_array($method, $packageSections, true) && self::matchesCompiled($compiled, $rawUrl)) {
                        $this->lastResolution['allowed'][] = $method;
                    }
                }
            }
        }
        $matched = $match !== null;

        if ($matched) {
            $this->lastResolution['matched'] = true;
            $this->lastResolution['section'] = $matchedSection;
        }

        if ($translated !== '') {
            $parsed = parse_url($translated);
            if (isset($parsed['query']) && $parsed['query'] !== '') {
                parse_str($parsed['query'], $translatedQS);
                $GET        = is_array($GET) ? array_merge($GET, $translatedQS) : $translatedQS;
                $translated = $parsed['path'];
            }
        }

        return $this->mapToAction($translated !== '' ? $translated : $rawUrl, $controller, $action, $actionArgs);
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    /**
     * Expand {name} or {name:regex} placeholders to regex capture groups.
     * Returns the expanded pattern and a map of param name → capture position (1-indexed).
     *
     * @param  string $pattern  Raw pattern, may contain {name} or {name:regex}
     * @return array            [$expandedPattern, ['name' => position, ...]]
     */
    protected function expandNamedParams(string $pattern): array
    {
        $paramNames = [];
        $pos        = 0;
        $expanded   = preg_replace_callback(
            self::NAMED_PARAM,
            function (array $m) use (&$pos, &$paramNames): string {
                $pos++;
                $name = ($m[1] ?? '') !== '' ? $m[1] : $m[3];
                $paramNames[$name] = $pos;
                $constraint = isset($m[2]) && $m[2] !== '' ? $m[2] : '[^\/]+';
                return '(' . $constraint . ')';
            },
            $pattern
        );
        return [$expanded, $paramNames];
    }

    /**
     * A named parameter: {name}, {name:regex}, or :name at the start of a
     * path segment (the form make:crud prints and the docs use).
     */
    private const NAMED_PARAM = '/\{(\w+)(?::([^}]+))?\}|(?<=\/|^):([A-Za-z_]\w*)/';

    /**
     * Pass a route's named parameters to the action: a target without %N
     * placeholders gets /%1/%2... appended (before any query string), so
     * `/users/{id}: users/show` calls show($id) like `users/show/%1` would.
     */
    protected function appendParamPlaceholders(string $target, int $count): string
    {
        if ($count === 0 || preg_match('/%\d/', $target) === 1) {
            return $target;
        }
        [$path, $query] = array_pad(explode('?', $target, 2), 2, null);
        $path = rtrim($path, '/');
        for ($i = 1; $i <= $count; $i++) {
            $path .= '/%' . $i;
        }
        return $query === null ? $path : $path . '?' . $query;
    }

    /**
     * Derive a URL template from a raw pattern for use in route() URL generation.
     *
     * {name:\d+} placeholders become %N; bare (regex) groups also become %N.
     * The template uses unescaped forward slashes and has a leading /.
     *
     * @param  string               $rawPattern  Original pattern before sanitization
     * @param  array<string, int>   $paramNames  Name → position map from expandNamedParams()
     * @return string
     */
    protected function deriveTemplate(string $rawPattern, array $paramNames = []): string
    {
        $pos = 0;

        // Replace {name:regex}, {name} or :name with %N
        $template = preg_replace_callback(
            self::NAMED_PARAM,
            function () use (&$pos): string { return '%' . (++$pos); },
            $rawPattern
        );

        // Replace bare (regex) groups with %N (for legacy positional syntax)
        if (empty($paramNames)) {
            $template = preg_replace_callback(
                '/\(([^)]+)\)/',
                function () use (&$pos): string { return '%' . (++$pos); },
                $template
            );
        }

        // Unescape slashes and ensure leading /
        $template = str_replace('\\/', '/', $template);
        if ($template !== '' && $template[0] !== '/') {
            $template = '/' . $template;
        }

        return $template;
    }

    /**
     * Register a named route from a raw pattern string (used for YAML names: section).
     */
    protected function registerNamedRoute(string $name, string $rawPattern): void
    {
        [, $paramNames] = $this->expandNamedParams($rawPattern);
        $template = $this->deriveTemplate($rawPattern, $paramNames);
        $this->namedRoutes[$name] = ['template' => $template, 'param_names' => $paramNames];
    }

    /**
     * Normalise a raw pattern => target map from routes.yml: named parameters
     * become regex groups, slashes are escaped, and string targets get %N
     * placeholders for each named parameter. Non-string targets pass through.
     *
     * @param  array<string|int, mixed> $map
     * @return array<string, mixed>
     */
    protected function sanitizeMap(array $map): array
    {
        $out = [];
        foreach ($map as $pattern => $translation) {
            [$expanded, $paramNames] = $this->expandNamedParams((string) $pattern);
            $out[$this->sanitizePattern($expanded)] = is_string($translation)
                ? $this->appendParamPlaceholders($translation, count($paramNames))
                : $translation;
        }
        return $out;
    }

    /**
     * Give a pattern a leading slash (an empty one becomes "/") and escape
     * every slash (\/) so it can be placed inside a /.../ regex delimiter.
     * Already escaped slashes are kept.
     */
    protected function sanitizePattern(string $pattern): string
    {
        $pattern = str_replace('\\/', '/', $pattern);
        $pattern = ($pattern === '' || $pattern[0] !== '/') ? "/{$pattern}" : $pattern;
        return str_replace('/', '\\/', $pattern);
    }

    /**
     * Split a raw route map into static (hash) and regex (ordered list) parts.
     */
    private function compileMap(array $map): array
    {
        $static = [];
        $regex  = [];
        foreach ($map as $pattern => $target) {
            if (!preg_match('/[\\(\\)\\[\\]\\+\\*\\?\\^\\$\\\\{]/', $pattern)) {
                $static['/' . ltrim(str_replace('\\/', '/', $pattern), '/')] = $target;
            } else {
                $regex[] = ['/^' . $pattern . '$/i', $target];
            }
        }
        return ['static' => $static, 'regex' => $regex];
    }
}
