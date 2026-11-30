<?php

// Runs on every request and every `php taphra` command, after the framework
// has loaded.

// Variables from the .env file at the project root (composer create-project
// writes APP_SECRET_KEY there). One KEY=value per line; a variable that is
// already set (not empty) in the environment keeps its value.
if (is_readable(ROOT_PATH . SEP . '.env')) {
    foreach (file(ROOT_PATH . SEP . '.env', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $_line) {
        if (!preg_match('/^\s*(?:export\s+)?([A-Za-z_][A-Za-z0-9_]*)\s*=\s*(.*?)\s*$/', $_line, $_m) || (string) getenv($_m[1]) !== '') {
            continue;
        }
        $_value = $_m[2];
        if (strlen($_value) >= 2 && ($_value[0] === '"' || $_value[0] === "'") && $_value[-1] === $_value[0]) {
            $_value = substr($_value, 1, -1);
        }
        putenv($_m[1] . '=' . $_value);
        $_ENV[$_m[1]] = $_value;
    }
    unset($_line, $_m, $_value);
}

// Mode from APP_ENV: dev / development / local, stg / staging, else production.
// An unset or unknown APP_ENV means production (no debug pages); `php taphra
// serve` sets APP_ENV=dev for its server.
$GLOBALS['APP_MODE'] = modeFromEnvironment(getenv('APP_ENV'));
