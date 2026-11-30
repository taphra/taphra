<?php
/**
 * Constants an app defines in app/Static/indexcommon.php before it loads the
 * framework. PHPStan reads this file so it knows they exist; the values are
 * placeholders and nothing here runs in an app.
 */

define('SEP', DIRECTORY_SEPARATOR);
// Fixed made-up paths, so the baseline is the same on every machine.
define('ROOT_PATH', '/srv/project');
define('APP_PATH', ROOT_PATH . '/app');
define('APP_HANDLE', 'app');
define('APP_NAMESPACE', 'App');
define('TPHR_PATH', ROOT_PATH . '/vendor/taphra/taphra/taphra');

define('TPHR_PRODUCTION', 'prod');
define('TPHR_STAGING', 'stg');
define('TPHR_DEVELOPMENT', 'dev');
define('DEFAULT_CACHING_METHOD', 'file');
define('DEFAULT_MODE', TPHR_DEVELOPMENT);

define('APP_MDL_PATH', APP_PATH . '/Models');
define('APP_CONFIG_PATH', APP_PATH . '/Config');
define('APP_CTRL_PATH', APP_PATH . '/Controllers');
define('APP_LYT_PATH', APP_PATH . '/Layouts');
define('APP_TR_PATH', APP_PATH . '/Translations');
define('APP_VIEW_PATH', APP_PATH . '/Views');
define('APP_EMAIL_PATH', APP_VIEW_PATH . '/Emails');
define('APP_ELEMENT_PATH', APP_PATH . '/Elements');
define('APP_TMP_PATH', APP_PATH . '/tmp');
define('APP_FILECACHE_PATH', APP_TMP_PATH . '/Filecache');
