<?php
$websites = array_filter($sites, static fn (array $site): bool => !isset($services[$site['id']]));
?>
<main>
    <h1>Mes sites</h1>
    <?php if ($flash): ?>
        <p class="notice<?= $flash[1] ? ' error' : '' ?>" role="<?= $flash[1] ? 'alert' : 'status' ?>"><?= $e($flash[0]) ?></p>
    <?php endif ?>

    <div id="pending" data-live>
        <?php foreach ($pending as $site): ?>
            <div class="notice pending">
                <p><strong><?= $e($site['domain']) ?></strong> a été ajouté automatiquement.</p>
                <form method="post" action="<?= $e($base) ?>/sites/keep">
                    <input type="hidden" name="csrf" value="<?= $e($csrf) ?>">
                    <input type="hidden" name="id" value="<?= $e($site['id']) ?>">
                    <button>Garder</button>
                </form>
                <form method="post" action="<?= $e($base) ?>/sites/delete">
                    <input type="hidden" name="from" value="home">
                    <input type="hidden" name="csrf" value="<?= $e($csrf) ?>">
                    <input type="hidden" name="id" value="<?= $e($site['id']) ?>">
                    <button class="danger">Supprimer</button>
                </form>
            </div>
        <?php endforeach ?>
    </div>

    <?php if ($websites): ?>
        <?php $counters = ['active' => 'En ce moment', 'visitors' => 'Visiteurs aujourd’hui', 'views' => 'Pages vues aujourd’hui'] ?>
        <dl id="totals" class="counters" data-live>
            <?php foreach ($counters as $key => $label): ?>
                <div class="<?= $key ?>"><dt><?= $label ?></dt><dd><?= $number(array_sum(array_column($websites, $key))) ?></dd></div>
            <?php endforeach ?>
        </dl>

        <?php if (count($sites) > 1): ?>
            <p class="all"><a class="button quiet" href="<?= $e($base) ?>/all">Stats de tous les sites</a></p>
        <?php endif ?>
        <div class="options">
            <label class="check switch"><input id="live" type="checkbox" role="switch" checked> Classement en direct</label>
            <?php require __DIR__ . '/errors.php' ?>
        </div>
        <table id="ranking" class="sites">
            <thead>
                <tr>
                    <?php foreach (['site' => 'Site', 'active' => 'En ce moment', 'visitors' => 'Visiteurs', 'views' => 'Pages vues'] as $key => $label): ?>
                        <th><button type="button" data-sort="<?= $key ?>"><?= $label ?></button></th>
                    <?php endforeach ?>
                </tr>
            </thead>
            <tbody id="rows" data-live>
            <?php foreach ($websites as $site): ?>
                <tr data-id="<?= $e($site['id']) ?>">
                    <th><a href="<?= $e($base) ?>/site/<?= $e(rawurlencode($site['code'])) ?>"><?= $e($site['domain']) ?></a><?php if ($site['calls'] > 0): ?> <small><?= $number($site['calls']) ?> appel<?= $site['calls'] > 1 ? 's' : '' ?></small><?php endif ?></th>
                    <?php foreach ($counters as $key => $label): ?><td><?= $number($site[$key]) ?></td><?php endforeach ?>
                </tr>
            <?php endforeach ?>
            </tbody>
        </table>
    <?php endif ?>

    <div id="services" data-live>
        <?php if ($services): ?>
            <section>
                <h2>Services</h2>
                <table class="sites">
                    <thead><tr><th>Service</th><th>Appels aujourd’hui</th><th>Dernier appel</th><th>Programme principal</th></tr></thead>
                    <tbody>
                    <?php foreach ($sites as $site): if (!isset($services[$site['id']])) { continue; } ?>
                        <tr>
                            <th><a href="<?= $e($base) ?>/site/<?= $e(rawurlencode($site['code'])) ?>"><?= $e($site['domain']) ?></a></th>
                            <td><?= $number($site['calls']) ?></td>
                            <td><?= $site['last_call_at'] === null ? 'Aucun' : $e(Helium\Text::moment($site['last_call_at'], time())) ?></td>
                            <td><?= $e($services[$site['id']] ?: '–') ?></td>
                        </tr>
                    <?php endforeach ?>
                    </tbody>
                </table>
            </section>
        <?php endif ?>
    </div>

    <form class="row add" method="post" action="<?= $e($base) ?>/sites">
        <input type="hidden" name="csrf" value="<?= $e($csrf) ?>">
        <label for="domain">Domaine à suivre</label>
        <input id="domain" name="domain" placeholder="exemple.fr" autocapitalize="none" spellcheck="false" required>
        <button>Ajouter un site</button>
        <button class="link" name="service" value="1">Ajouter un service, sans page HTML</button>
    </form>

    <?php if ($sites): ?>
        <section>
            <h2>Intégration</h2>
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
            <h3>Service</h3>
            <p>Pour une API, un flux, un script ou une tâche planifiée, sans page HTML. Helium y compte des appels, pas des visiteurs. Exemples en PHP et en curl, avec une clé propre à chaque domaine.</p>
            <form class="row" action="<?= $e($base) ?>/integration">
                <label for="site">Domaine</label>
                <select id="site" name="site">
                    <?php foreach ($sites as $site): ?><option value="<?= $e($site['code']) ?>"><?= $e($site['domain']) ?></option><?php endforeach ?>
                </select>
                <button>Voir le code</button>
            </form>
        </section>
    <?php endif ?>
</main>
