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

    <?php if ($sites): ?>
        <?php $counters = ['active' => 'En ce moment', 'visitors' => 'Visiteurs aujourd’hui', 'views' => 'Pages vues aujourd’hui'] ?>
        <dl id="totals" class="counters" data-live>
            <?php foreach ($counters as $key => $label): ?>
                <div class="<?= $key ?>"><dt><?= $label ?></dt><dd><?= $number(array_sum(array_column($sites, $key))) ?></dd></div>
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
            <?php foreach ($sites as $site): ?>
                <tr data-id="<?= $e($site['id']) ?>">
                    <th><a href="<?= $e($base) ?>/site/<?= $e(rawurlencode($site['code'])) ?>"><?= $e($site['domain']) ?></a></th>
                    <?php foreach ($counters as $key => $label): ?><td><?= $number($site[$key]) ?></td><?php endforeach ?>
                </tr>
            <?php endforeach ?>
            </tbody>
        </table>
    <?php endif ?>

    <form class="row add" method="post" action="<?= $e($base) ?>/sites">
        <input type="hidden" name="csrf" value="<?= $e($csrf) ?>">
        <label for="domain">Domaine à suivre</label>
        <input id="domain" name="domain" placeholder="exemple.fr" autocapitalize="none" spellcheck="false" required>
        <button>Ajouter</button>
    </form>

    <?php if ($sites): ?>
        <section>
            <h2>Balise</h2>
            <p>La même pour tous vos sites, à coller avant <code>&lt;/head&gt;</code>.</p>
            <div class="snippet">
                <code id="script"><?= $e($script) ?></code>
                <button type="button" data-copy="script">Copier</button>
            </div>
        </section>
    <?php endif ?>
</main>
