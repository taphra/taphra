<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>{{ $title }}</title>
</head>
<body>
<header><h1>{{ $title }}</h1></header>
<main>
@yield('content')
</main>
<footer>Benchmark page</footer>
</body>
</html>
