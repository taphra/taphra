<?php
// Baseline: no framework, no Composer. One front controller with the same
// four pages every framework serves. This is the floor, not a target.
declare(strict_types=1);

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);

if ($path === '/hello') {
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Hello, World!';
    return;
}

if (preg_match('#^/json/([^/]+)$#', $path, $m)) {
    header('Content-Type: application/json');
    echo json_encode(['message' => 'Hello, ' . rawurldecode($m[1]) . '!']);
    return;
}

if ($path === '/db') {
    $pdo = new PDO('sqlite:/data/bench.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $st = $pdo->prepare('SELECT id, random_number FROM worlds WHERE id = ?');
    $st->execute([mt_rand(1, 10000)]);
    header('Content-Type: application/json');
    echo json_encode($st->fetch(PDO::FETCH_ASSOC));
    return;
}

if ($path === '/html') {
    $title = 'Bench & items';
    $items = [];
    for ($i = 1; $i <= 20; $i++) {
        $items[] = "Item {$i}: <b>bold</b> & \"double\" 'single'";
    }
    ob_start();
    require __DIR__ . '/../templates/items.php';
    $content = ob_get_clean();
    header('Content-Type: text/html; charset=utf-8');
    require __DIR__ . '/../templates/layout.php';
    return;
}

http_response_code(404);
