<?php
// Baseline in worker mode: the same plain front controller (index.php), run for each
// request inside FrankenPHP's worker loop. No framework, nothing booted once.
ignore_user_abort(true);
$handler = static function (): void {
    require __DIR__ . '/index.php';
};
while (frankenphp_handle_request($handler)) {
}
