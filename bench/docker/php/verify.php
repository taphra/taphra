<?php
// Checks that a running app answers every scenario with the agreed output,
// before any load is sent. A framework that fails here is not measured.
//
// Usage: php verify.php [base-url] [scenario ...]
// Prints one JSON object per scenario and exits 1 if any check failed.
declare(strict_types=1);

const ITEM_COUNT = 20;
const PAGE_TITLE = 'Bench & items';

$base = rtrim($argv[1] ?? 'http://127.0.0.1:8080', '/');
$only = array_slice($argv, 2);

/** The raw (unescaped) text of list item $i, as every app must build it. */
function item_text(int $i): string
{
    return "Item {$i}: <b>bold</b> & \"double\" 'single'";
}

function fetch(string $url): array
{
    $ctx = stream_context_create(['http' => ['timeout' => 10, 'ignore_errors' => true, 'header' => "Connection: close\r\n"]]);
    $body = @file_get_contents($url, false, $ctx);
    $headers = $http_response_header ?? [];
    $status = 0;
    $type = '';
    foreach ($headers as $h) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m)) {
            $status = (int) $m[1];
        } elseif (stripos($h, 'content-type:') === 0) {
            $type = strtolower(trim(substr($h, 13)));
        }
    }
    return ['url' => $url, 'status' => $status, 'type' => $type, 'body' => $body === false ? '' : $body, 'headers' => $headers];
}

/** True when $html decodes to $text and leaves no raw special character. */
function escaped_ok(string $html, string $text): bool
{
    return html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8') === $text
        && strpbrk($html, "<>\"'") === false;
}

$db = new PDO('sqlite:/data/bench.sqlite');

$checks = [
    'hello' => ['/hello', function (array $r): array {
        $e = [];
        if (!str_starts_with($r['type'], 'text/plain')) { $e[] = "content-type is '{$r['type']}'"; }
        if ($r['body'] !== 'Hello, World!') { $e[] = 'body is ' . json_encode(substr($r['body'], 0, 200)); }
        return $e;
    }],
    'json' => ['/json/bench', function (array $r): array {
        $e = [];
        if (!str_starts_with($r['type'], 'application/json')) { $e[] = "content-type is '{$r['type']}'"; }
        if (json_decode($r['body'], true) !== ['message' => 'Hello, bench!']) { $e[] = 'body is ' . json_encode(substr($r['body'], 0, 200)); }
        return $e;
    }],
    'db' => ['/db', function (array $r) use ($db): array {
        $e = [];
        if (!str_starts_with($r['type'], 'application/json')) { $e[] = "content-type is '{$r['type']}'"; }
        $row = json_decode($r['body'], true);
        if (!is_array($row) || array_keys($row) !== ['id', 'random_number'] || !is_int($row['id']) || !is_int($row['random_number'])) {
            $e[] = 'body is ' . json_encode(substr($r['body'], 0, 200));
            return $e;
        }
        $st = $db->prepare('SELECT random_number FROM worlds WHERE id = ?');
        $st->execute([$row['id']]);
        $want = $st->fetchColumn();
        if ($want === false || (int) $want !== $row['random_number']) { $e[] = "row {$row['id']} does not match the database"; }
        // The id is random per request: 20 more requests must return more
        // than one distinct row, and every row must match the database.
        $ids = [$row['id'] => true];
        for ($n = 0; $n < 20; $n++) {
            $more = json_decode(fetch($r['url'])['body'], true);
            if (!is_array($more) || !isset($more['id'], $more['random_number'])) { $e[] = 'repeat request returned ' . json_encode($more); break; }
            $st->execute([$more['id']]);
            if ((int) $st->fetchColumn() !== $more['random_number']) { $e[] = "row {$more['id']} does not match the database"; break; }
            $ids[$more['id']] = true;
        }
        if (count($ids) < 2) { $e[] = 'the same row came back 21 times: the id is not random'; }
        return $e;
    }],
    'html' => ['/html', function (array $r): array {
        $e = [];
        if (!str_starts_with($r['type'], 'text/html')) { $e[] = "content-type is '{$r['type']}'"; }
        $b = $r['body'];
        if (stripos(ltrim($b), '<!doctype html>') !== 0) { $e[] = 'no doctype at the start (layout missing?)'; }
        if (!preg_match('#<title>(.*?)</title>#s', $b, $m) || !escaped_ok(trim($m[1]), PAGE_TITLE)) { $e[] = 'title missing or not escaped'; }
        foreach (['<header>', '</header>', '<main>', '</main>', '<footer>', '</footer>', '<ul>', '</ul>'] as $tag) {
            if (substr_count($b, $tag) !== 1) { $e[] = "expected exactly one {$tag}"; }
        }
        preg_match_all('#<li>(.*?)</li>#s', $b, $m);
        if (count($m[1]) !== ITEM_COUNT) {
            $e[] = 'expected ' . ITEM_COUNT . ' list items, got ' . count($m[1]);
        } else {
            foreach ($m[1] as $i => $li) {
                if (!escaped_ok(trim($li), item_text($i + 1))) { $e[] = 'item ' . ($i + 1) . ' wrong or not escaped: ' . $li; break; }
            }
        }
        return $e;
    }],
];

$failed = false;
foreach ($checks as $name => [$path, $check]) {
    if ($only && !in_array($name, $only, true)) {
        continue;
    }
    $r = fetch($base . $path);
    $errors = $r['status'] === 200 ? $check($r) : ["status {$r['status']}: " . substr($r['body'], 0, 300)];
    $failed = $failed || $errors !== [];
    echo json_encode([
        'scenario' => $name,
        'path'     => $path,
        'ok'       => $errors === [],
        'status'   => $r['status'],
        'type'     => $r['type'],
        'bytes'    => strlen($r['body']),
        'errors'   => $errors,
        'headers'  => $r['headers'],
    ], JSON_UNESCAPED_SLASHES), "\n";
}
exit($failed ? 1 : 0);
