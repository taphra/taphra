<?php
// One contender in FileCacherFixTest's add() race: waits for the shared start
// time, tries to add the key once, and prints 1 (it stored the value) or 0.
// usage: php file-cacher-add-race.php <cache folder> <key> <start time, unix float>
require dirname(__DIR__, 3) . '/vendor/autoload.php';

define('SEP', DIRECTORY_SEPARATOR);
define('APP_FILECACHE_PATH', $argv[1]);

$start = (float) $argv[3];
while (microtime(true) < $start) {
    usleep(100);
}
echo (new Taphra\Cache\FileCacher())->add($argv[2], getmypid(), 60) ? '1' : '0';
