<?php /* Script et image de secours, communs à l'accueil et à la page Intégration. */ ?>
<?php $snippets = [
    'script' => ['Script', 'Le moyen habituel, le même pour tous vos sites. À coller avant <code>&lt;/head&gt;</code>.', "<script defer src=\"$url/s.js\"></script>"],
    'pixel' => ['Image de secours', 'Facultative, en plus du script. À coller avant <code>&lt;/body&gt;</code> pour compter aussi les visiteurs sans JavaScript.',
        "<noscript><img src=\"$url/c\" referrerpolicy=\"no-referrer-when-downgrade\" alt=\"\"></noscript>"],
] ?>
<?php foreach ($snippets as $id => [$name, $help, $code]): ?>
    <h3><?= $name ?></h3>
    <p><?= $help ?></p>
    <div class="snippet">
        <code id="<?= $id ?>"><?= $e($code) ?></code>
        <button type="button" data-copy="<?= $id ?>">Copier</button>
    </div>
<?php endforeach ?>
