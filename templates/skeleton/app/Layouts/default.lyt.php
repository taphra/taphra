<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e($this->viewTitle ?: \Taphra\Config::get('app.app_name')) ?></title>
    <style>
        body { font-family: system-ui, -apple-system, sans-serif; max-width: 960px; margin: 2rem auto; padding: 0 1rem; color: #333; }
        header { border-bottom: 1px solid #eee; padding-bottom: 1rem; margin-bottom: 2rem; }
        header a { text-decoration: none; color: inherit; font-weight: 600; }
        footer { border-top: 1px solid #eee; padding-top: 1rem; margin-top: 2rem; font-size: .875rem; color: #888; }
    </style>
    <?php echo $this->viewStyleSheets; ?>
    <?php echo $this->viewScripts; ?>
</head>
<body>
    <header>
        <a href="/"><?= e(\Taphra\Config::get('app.app_name')) ?></a>
    </header>
    <main>
        <?php echo $this->viewContent; ?>
    </main>
    <footer>
        Powered by <a href="https://github.com/taphra/taphra">Taphra</a>
    </footer>
</body>
</html>
