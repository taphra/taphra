<?php
// Builds the SQLite file every framework reads in the "db" scenario:
// table worlds(id, random_number), 10,000 rows, fixed seed so every build
// holds the same data.
declare(strict_types=1);

$path = $argv[1] ?? '/data/bench.sqlite';
if (file_exists($path)) {
    fwrite(STDERR, "$path already exists\n");
    exit(1);
}
$pdo = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('CREATE TABLE worlds (id INTEGER PRIMARY KEY, random_number INTEGER NOT NULL)');
mt_srand(20261129);
$pdo->beginTransaction();
$insert = $pdo->prepare('INSERT INTO worlds (id, random_number) VALUES (?, ?)');
for ($id = 1; $id <= 10000; $id++) {
    $insert->execute([$id, mt_rand(1, 10000)]);
}
$pdo->commit();
echo "wrote 10000 rows to $path\n";
