<?php

declare(strict_types=1);

use DI\ContainerBuilder;
use Slim\Factory\AppFactory;

require __DIR__ . '/../vendor/autoload.php';

// Production setup from the Slim docs: compiled PHP-DI container, FastRoute
// cache file, error details off.
$builder = new ContainerBuilder();
$builder->enableCompilation(__DIR__ . '/../var/cache');
$builder->addDefinitions(__DIR__ . '/../config/container.php');
AppFactory::setContainer($builder->build());

$app = AppFactory::create();
$app->getRouteCollector()->setCacheFile(__DIR__ . '/../var/cache/routes.php');
$app->addRoutingMiddleware();
$app->addErrorMiddleware(false, true, false);

(require __DIR__ . '/../config/routes.php')($app);

$app->run();
