<?php

use CodeIgniter\Router\RouteCollection;

/** @var RouteCollection $routes */
$routes->get('/', 'Home::index');

// Benchmark pages.
$routes->get('hello', 'Bench::hello');
$routes->get('json/(:segment)', 'Bench::message/$1');
$routes->get('db', 'Bench::db');
$routes->get('html', 'Bench::html');
