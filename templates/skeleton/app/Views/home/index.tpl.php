<h1>Welcome to <?= e($appName) ?></h1>
<p>Your Taphra app is running on PHP <?= e($phpVersion) ?>.</p>

<h2>Next steps</h2>
<ul>
    <li>Edit <code>app/Controllers/HomeController.class.php</code> to add actions</li>
    <li>Add routes in <code>app/Config/routes.yml</code></li>
    <li>Create DataStores in <code>app/DataStores/</code></li>
    <li>Try the JSON endpoint at <a href="/health"><code>/health</code></a></li>
    <li>Run <code>php taphra migrate</code> after adding migrations</li>
</ul>
