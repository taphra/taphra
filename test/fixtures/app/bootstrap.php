<?php
/*

Taphra (https://github.com/taphra/taphra)
Copyright 2019-2026, Prodacity LLC.

*/

$envMap = ['dev' => TPHR_DEVELOPMENT, 'staging' => TPHR_STAGING, 'prod' => TPHR_PRODUCTION];
$env    = getenv('APP_ENV') ?: 'dev';

$GLOBALS['APP_MODE'] = $envMap[$env] ?? TPHR_DEVELOPMENT;
