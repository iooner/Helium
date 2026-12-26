<?php
$types = ['' => 'Tous', 'site' => 'Sites', 'service' => 'Services'];
$count = static fn (string $key): int => count(array_filter($sites, static fn (array $site): bool => $key === '' || $site[$key]));
$sum = static fn (string $key): string => $number(array_sum(array_column($sites, $key)));
$plural = static fn (int $count, string $word): string => $count . " $word" . ($count > 1 ? 's' : '');
/** Nom du domaine, et ce qui lui manque. */
$name = static function (array $site) use ($e, $siteUrl, $type): void { ?>
    <a href="<?= $siteUrl($site['code'], query: $type === 'service' && $site['site'] ? ['view' => 'calls'] : []) ?>"><?= $e($site['domain']) ?></a><?php
    if ($site['missing'] !== null): ?><small><?= $site['missing'] ?> · <a href="<?= $siteUrl($site['code'], '/install') ?>">Vérifier l’installation</a></small><?php endif;
};
?>
<main class="stack">
    <div class="title">
        <h1>Domaines</h1>
        <div class="acts">
            <?php if (count($sites) > 1): ?><a class="button quiet" href="<?= $e($base) ?>/all">Toutes les stats</a><?php endif ?>
            <a class="button" href="<?= $e($base) ?>/add"><?= $icon('plus') ?>Ajouter un domaine</a>
        </div>
    </div>

    <div id="pending" class="stack" data-live>
        <?php foreach ($pending as $site): ?>
            <div class="notice">
                <p><strong><?= $e($site['domain']) ?></strong> envoie des visites. Que faut-il en faire ?
                    <small>Ignorer : compté à part, hors de vos totaux. Bloquer : ce qui est reçu est effacé, la suite est refusée.</small></p>
                <?= $action($siteUrl($site['domain'], '/list'), 'Ajouter', about: $site['domain']) ?>
                <?= $action($siteUrl($site['domain'], '/ignore'), 'Ignorer', 'quiet', about: $site['domain']) ?>
                <?= $action($siteUrl($site['domain'], '/block'), 'Bloquer', 'danger', about: $site['domain']) ?>
            </div>
        <?php endforeach ?>
    </div>

    <?php if (!$sites): ?>
        <div class="void">
            <h2>Aucun domaine pour l’instant</h2>
            <p>Ajoutez un site ou un service : Helium vous donne ensuite le code à copier.</p>
        </div>
    <?php else: ?>
        <dl id="totals" class="counters" data-live>
            <?php if ($count('site')): ?>
                <div class="active"><dt>En ce moment</dt><dd><?= $sum('active') ?></dd></div>
                <div><dt>Visiteurs aujourd’hui</dt><dd><?= $sum('visitors') ?></dd></div>
                <div><dt>Pages vues aujourd’hui</dt><dd><?= $sum('views') ?></dd></div>
            <?php endif ?>
            <?php if ($count('service')): ?><div><dt>Appels aujourd’hui</dt><dd><?= $sum('calls') ?></dd></div><?php endif ?>
        </dl>

        <div>
            <div class="bar">
                <?php if ($count('site') && $count('service')): ?>
                    <nav class="seg full" aria-label="Domaines affichés">
                        <?php foreach ($types as $key => $label): ?>
                            <a href="<?= $e($base) ?>/<?= $key === '' ? '' : "?type=$key" ?>"<?= $type === $key ? ' aria-current="true"' : '' ?>><?= $label ?> (<?= $count($key) ?>)</a>
                        <?php endforeach ?>
                    </nav>
                <?php endif ?>
                <?php if ($type !== 'service'): ?>
                    <label class="live">Classement en direct <input id="live" class="switch" type="checkbox" role="switch" autocomplete="off" checked></label>
                <?php endif ?>
            </div>
            <?php if ($type === 'service'): ?>
                <table class="list calls">
                    <thead><tr><th scope="col">Domaine</th><th scope="col">Appels</th><th scope="col">Dernier appel</th><th scope="col">Programme principal</th><td></td></tr></thead>
                    <tbody id="rows" data-live>
                    <?php foreach ($shown as $site): ?>
                        <tr>
                            <th scope="row"><?php $name($site) ?></th>
                            <td data-label="Appels"><?= $number($site['calls']) ?></td>
                            <td data-label="Dernier appel"><?= $site['last_call_at'] === null ? 'Aucun' : $e(Helium\Text::moment($site['last_call_at'], time())) ?></td>
                            <td data-label="Programme"><?= $e($site['program'] ?: '–') ?></td>
                            <td><a class="round bare" href="<?= $siteUrl($site['code'], '/settings') ?>" title="Réglages" aria-label="<?= $e("Réglages de $site[domain]") ?>"><?= $icon('settings') ?></a></td>
                        </tr>
                    <?php endforeach ?>
                    </tbody>
                </table>
            <?php else: ?>
                <table id="ranking" class="list">
                    <thead><tr>
                        <?php foreach (['site' => 'Domaine', 'active' => 'En ce moment', 'visitors' => 'Visiteurs', 'views' => 'Pages vues', 'calls' => 'Appels'] as $key => $label): ?>
                            <th scope="col"><button type="button" data-sort="<?= $key ?>"><?= $label ?></button></th>
                        <?php endforeach ?>
                        <td></td>
                    </tr></thead>
                    <tbody id="rows" data-live>
                    <?php foreach ($shown as $site): ?>
                        <tr data-id="<?= $e($site['id']) ?>">
                            <th scope="row"><?php $name($site) ?></th>
                            <?php foreach (['active' => 'En direct', 'visitors' => 'Visiteurs', 'views' => 'Pages vues', 'calls' => 'Appels'] as $key => $label): ?>
                                <td data-label="<?= $label ?>"><?= $site[$key === 'calls' ? 'service' : 'site'] ? $number($site[$key]) : '–' ?></td>
                            <?php endforeach ?>
                            <td><a class="round bare" href="<?= $siteUrl($site['code'], '/settings') ?>" title="Réglages" aria-label="<?= $e("Réglages de $site[domain]") ?>"><?= $icon('settings') ?></a></td>
                        </tr>
                    <?php endforeach ?>
                    </tbody>
                </table>
            <?php endif ?>
        </div>
    <?php endif ?>

    <?php if ($ignored || $blocked): ?>
        <details class="aside">
            <summary><?= implode(', ', array_filter([
                $ignored ? $plural(count($ignored), 'domaine') . (count($ignored) > 1 ? ' ignorés' : ' ignoré') : '',
                $blocked ? ($ignored ? count($blocked) : $plural(count($blocked), 'domaine')) . (count($blocked) > 1 ? ' bloqués' : ' bloqué') : '',
            ])) ?></summary>
            <?php foreach ($ignored as $site): ?>
                <div class="set">
                    <div>
                        <strong><a href="<?= $siteUrl($site['code']) ?>"><?= $e($site['domain']) ?></a></strong>
                        <span class="soft">Ignoré, <?= $plural($site['visitors'], 'visiteur') ?> aujourd’hui</span>
                    </div>
                    <div class="acts">
                        <?= $action($siteUrl($site['code'], '/list'), 'Ajouter', 'quiet', about: $site['domain']) ?>
                        <button type="button" class="danger" popovertarget="block-<?= $site['id'] ?>" aria-label="<?= $e("Bloquer $site[domain]") ?>">Bloquer</button>
                    </div>
                    <div id="block-<?= $site['id'] ?>" class="confirm" popover role="dialog" aria-labelledby="block-title-<?= $site['id'] ?>">
                        <h2 id="block-title-<?= $site['id'] ?>">Bloquer <?= $e($site['domain']) ?> ?</h2>
                        <p>Ses statistiques seront effacées et ses envois refusés.</p>
                        <div class="acts">
                            <?= $action($siteUrl($site['code'], '/block'), 'Effacer et bloquer', 'danger') ?>
                            <button type="button" class="quiet" popovertarget="block-<?= $site['id'] ?>" popovertargetaction="hide" autofocus>Annuler</button>
                        </div>
                    </div>
                </div>
            <?php endforeach ?>
            <?php foreach ($blocked as $domain => $at): ?>
                <div class="set">
                    <div>
                        <strong><?= $e($domain) ?></strong>
                        <span class="soft">Bloqué<?= $at === null ? '' : ' le ' . date('d/m/Y', $at) ?>, aucune donnée gardée</span>
                    </div>
                    <div class="acts">
                        <?= $action($e("$base/unblock"), 'Ajouter', 'quiet', ['domain' => $domain, 'listed' => '1'], $domain) ?>
                        <?= $action($e("$base/unblock"), 'Ignorer', 'quiet', ['domain' => $domain, 'listed' => '0'], $domain) ?>
                    </div>
                </div>
            <?php endforeach ?>
        </details>
    <?php endif ?>
</main>
