<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="<?= e(\Taphra\Security::generateCsrfToken()) ?>">
    <title><?= e($this->viewTitle ?: \Taphra\Config::get('app.app_name')) ?></title>
    <style>
        *, *::before, *::after { box-sizing: border-box; }
        body { margin: 0; font-family: system-ui, sans-serif; background: #f4f5f7; color: #1a1a2e; }
        header { background: #1a1a2e; color: #fff; padding: 1rem 2rem; display: flex; align-items: center; justify-content: space-between; gap: 1rem; }
        header h1 { margin: 0; font-size: 1.25rem; }
        header form button { background: transparent; color: #fff; border: 1px solid #fff6; border-radius: 6px; padding: .3rem .8rem; cursor: pointer; }
        main { max-width: 860px; margin: 0 auto; padding: 1.5rem 1rem; }
    </style>
</head>
<body>
    <header>
        <h1><?= e(\Taphra\Config::get('app.app_name')) ?></h1>
        <?php if (\Taphra\Session::get('chat_signed_in') === true): ?>
        <form method="post" action="/logout"><?= $this->csrf() ?><button type="submit">Sign out</button></form>
        <?php endif; ?>
    </header>
    <main>
        <?= $this->viewContent ?>
    </main>
</body>
</html>
