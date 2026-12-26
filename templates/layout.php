<?php
// Un fichier modifié change d'adresse : aucun cache ne peut servir l'ancien.
$asset = static fn (string $name): string => $e("$base/$name?v=" . filemtime(__DIR__ . "/../public/$name"));
$current = static fn (string $name): string => $nav === $name ? ' aria-current="page"' : '';
$themes = ['light' => 'Jour', 'dark' => 'Nuit', 'system' => 'Système'];
$theme = static function (string $class) use ($themes, $icon): void { ?>
    <fieldset id="theme" class="seg themes <?= $class ?>">
        <legend>Thème</legend>
        <?php foreach ($themes as $value => $label): ?>
            <label title="<?= $label ?>"><input type="radio" name="theme" value="<?= $value ?>" aria-label="<?= $label ?>"><?= $icon($value) ?></label>
        <?php endforeach ?>
    </fieldset>
<?php };
?>
<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title><?= isset($title) ? $e($title) . ' · ' : '' ?>Helium</title>
    <link rel="icon" type="image/svg+xml" href="<?= $asset('logo.svg') ?>">
    <link rel="stylesheet" href="<?= $asset('app.css') ?>">
    <script src="<?= $asset('theme.js') ?>"></script>
    <script defer src="<?= $asset('app.js') ?>"></script>
    <?php if (isset($script)): ?><script defer src="<?= $asset($script) ?>"></script><?php endif ?>
</head>
<body>
<?php if ($isLoggedIn): ?>
<header>
    <a class="brand logo" href="<?= $e($base) ?>/">Helium</a>
    <nav class="menu" aria-label="Principal">
        <a href="<?= $e($base) ?>/"<?= $current('home') ?>>Domaines</a>
        <a href="<?= $e($base) ?>/cascade"<?= $current('cascade') ?>>Cascade</a>
        <a href="<?= $e($base) ?>/admin"<?= $current('admin') ?>>Réglages</a>
    </nav>
    <button type="button" class="round" popovertarget="user" aria-label="Thème et déconnexion"><?= $icon('user') ?></button>
    <div id="user" class="pop end" popover>
        <small>Thème</small>
        <?php $theme('') ?>
        <hr>
        <form method="post" action="<?= $e($base) ?>/logout"><?= $hidden() ?><button><?= $icon('logout') ?>Déconnexion</button></form>
    </div>
</header>
<?php else: $theme('corner'); endif ?>
<?= $content ?>
<?php if ($flash): [$message, $isError, $undo] = $flash + [2 => null] ?>
    <div class="toast<?= $isError ? ' error' : '' ?>" role="<?= $isError ? 'alert' : 'status' ?>">
        <span><?= $e($message) ?></span>
        <?php if ($undo): ?><?= $action($e($base . $undo[0]), 'Annuler', 'text', $undo[1]) ?><?php endif ?>
    </div>
<?php endif ?>
<footer>
    <nav aria-label="Pied de page">
        <a href="<?= $e($base) ?>/a-propos">À propos</a>
        <a href="<?= $e($base) ?>/vie-privee">Vie privée</a>
        <a href="https://github.com/iooner/Helium" rel="noopener">GitHub</a>
    </nav>
    <p lang="en">Crafted with <span role="img" aria-label="love">❤️</span> in <span role="img" aria-label="Belgium">🇧🇪</span> by <a href="https://iooner.io/" rel="noopener">iooner</a></p>
</footer>
</body>
</html>
