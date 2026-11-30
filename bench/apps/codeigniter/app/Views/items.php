<?= $this->extend('layout') ?>

<?= $this->section('content') ?>
<ul>
<?php foreach ($items as $item): ?>
<li><?= esc($item) ?></li>
<?php endforeach ?>
</ul>
<?= $this->endSection() ?>
