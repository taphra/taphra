<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<title><?= esc($title) ?></title>
</head>
<body>
<header><h1><?= esc($title) ?></h1></header>
<main>
<?= $this->renderSection('content') ?>
</main>
<footer>Benchmark page</footer>
</body>
</html>
