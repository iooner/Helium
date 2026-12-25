<?php
// Un fichier modifié change d'adresse : aucun cache ne peut servir l'ancien.
$asset = static fn (string $name): string => $e("$base/$name?v=" . filemtime(__DIR__ . "/../public/$name"));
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
<header<?= $isLoggedIn ? '' : ' class="corner"' ?>>
    <?php if ($isLoggedIn): ?>
        <a class="brand logo" href="<?= $e($base) ?>/">Helium</a>
        <a class="button quiet" href="<?= $e($base) ?>/admin">Admin</a>
        <a class="button quiet icon" href="<?= $e($base) ?>/cascade" title="Cascade" aria-label="Cascade"<?= isset($script) ? ' aria-current="page"' : '' ?>><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M2 4h8a6 6 0 0 1 6 6v5M2 9.5h6a2.5 2.5 0 0 1 2.5 2.5v3M3 20c2-2 4-2 6 0s4 2 6 0 4-2 6 0"/></svg></a>
    <?php endif ?>
    <fieldset id="theme" class="themes">
        <legend>Thème</legend>
        <label title="Jour"><input type="radio" name="theme" value="light" aria-label="Jour"><svg viewBox="0 0 24 24" aria-hidden="true"><circle class="fill" cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M2 12h2M20 12h2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4"/></svg></label>
        <label title="Nuit"><input type="radio" name="theme" value="dark" aria-label="Nuit"><svg viewBox="0 0 24 24" aria-hidden="true"><path class="fill" d="M20 14.5A8.5 8.5 0 0 1 9.5 4a8.5 8.5 0 1 0 10.5 10.5z"/></svg></label>
        <label title="Système"><input type="radio" name="theme" value="system" aria-label="Système"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 4h18v12H3zM9 20h6M12 16v4"/></svg></label>
    </fieldset>
    <?php if ($isLoggedIn): ?>
        <form method="post" action="<?= $e($base) ?>/logout">
            <input type="hidden" name="csrf" value="<?= $e($csrf) ?>">
            <button class="quiet icon" title="Déconnexion" aria-label="Déconnexion"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M10 4H5v16h5M15 8l4 4-4 4M19 12H9"/></svg></button>
        </form>
    <?php endif ?>
</header>
<?= $content ?>
<footer>
    <nav>
        <a href="<?= $e($base) ?>/a-propos">À propos</a>
        <a href="<?= $e($base) ?>/vie-privee">Vie privée</a>
        <a href="https://github.com/iooner/Helium" rel="noopener">GitHub</a>
    </nav>
    <p lang="en">Crafted with <span role="img" aria-label="love">❤️</span> in <span role="img" aria-label="Belgium">🇧🇪</span> by <a href="https://iooner.io/" rel="noopener">iooner</a></p>
</footer>
</body>
</html>
