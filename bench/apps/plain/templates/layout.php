<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<title><?= htmlspecialchars($title) ?></title>
</head>
<body>
<header><h1><?= htmlspecialchars($title) ?></h1></header>
<main>
<?= $content ?>
</main>
<footer>Benchmark page</footer>
</body>
</html>
