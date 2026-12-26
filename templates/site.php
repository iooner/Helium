<?php
$filter = $stats->filter;
$pathId = $filter['id'] ?? null;
$kind = Helium\PathKind::from($filter['is_event'] ?? 0);
if ($filter) {
    $isCalls = $kind === Helium\PathKind::Call;
}
/** Paramètres d'adresse qui gardent la mesure et la page affichées. */
$kept = ($isBoth ? ['view' => $isCalls ? 'calls' : 'visits'] : []) + ($pathId ? ['path' => $pathId] : []);
$url = static fn (array $query): string => $e('?' . http_build_query($query));
$isEmpty = $site !== null && !$filter && ($isCalls ? $site['last_call_at'] === null : !$hasVisits);
$live = match (true) {
    !$isCalls => $active === 0 ? 'Personne en ce moment' : $number($active) . ' en ce moment',
    $site === null => '',
    $site['last_call_at'] === null => 'Aucun appel',
    default => 'Dernier appel ' . $e(Helium\Text::moment($site['last_call_at'], time())),
};

$metrics = $isCalls ? ['calls' => 'Appels'] : ['visitors' => 'Visiteurs', 'views' => match ($kind) {
    Helium\PathKind::Page => 'Pages vues',
    Helium\PathKind::Event => 'Événements',
    default => 'Clics',
}];
$totals = $isCalls ? ['calls' => $stats->calls()] : $stats->totals();
$previous = $isCalls ? ['calls' => $stats->calls(previous: true)] : $stats->totals(previous: true);
$series = $stats->series();
$chart = new Helium\Chart($series, array_keys($metrics));

$averages = [];
$variants = [];
if ($isCalls) {
    $cards = [
        'Adresses appelées' => $filter ? [] : ['Adresses' => $stats->events(Helium\PathKind::Call)],
        'Appelants' => ['Programmes' => $stats->callers('programs'), 'Pays' => $stats->callers('countries')],
    ];
} else {
    $contents = [];
    if (!$filter) {
        $pages = $stats->pages();
        $variants = $stats->variants(array_column($pages, 'id'));
        if ($site === null) {
            // Deux sites peuvent avoir la même page : son domaine les distingue.
            $pages = array_map(static fn (array $row): array => ['label' => $row['domain'] . $row['label']] + $row, $pages);
        }
        $contents = ($site === null ? ['Domaines' => $sites] : []) + [
            'Pages' => $pages,
            'En erreur' => $stats->errors(),
            'Liens' => $stats->events(Helium\PathKind::Link),
            'Fichiers' => $stats->events(Helium\PathKind::Download),
            'Événements' => $stats->events(),
        ];
        // Moyennes par visite : elles n'ont de sens que pour tout le site.
        $averages = [
            'Pages par visite' => [$stats->pagesPerVisit(), $stats->pagesPerVisit(previous: true), ''],
            'Taux de rebond' => [$stats->bounceRate(), $stats->bounceRate(previous: true), "\u{A0}%"],
        ];
    } elseif (!$filter['is_event'] && $filter['base_id'] === null) {
        $contents = ['Variantes' => $stats->variants([$pathId])[$pathId] ?? []];
    }
    $cards = [
        'Contenu' => $contents,
        'Provenance' => ['Référents' => $stats->top('refs'), 'Campagnes' => $stats->top('campaigns')],
        'Public' => ['Pays' => $stats->top('countries'), 'Langues' => $stats->top('languages')],
        'Appareils' => ['Navigateurs' => $stats->top('browsers'), 'Systèmes' => $stats->top('systems'), 'Écrans' => $stats->top('sizes')],
    ];
}
/** Listes montrées seulement quand elles contiennent quelque chose. */
$optional = ['En erreur', 'Liens', 'Fichiers', 'Événements', 'Variantes', 'Campagnes'];
$cards = array_filter(array_map(
    static fn (array $lists): array => array_filter($lists, static fn (array $rows, string $name): bool => $rows !== [] || !in_array($name, $optional, true), ARRAY_FILTER_USE_BOTH),
    $cards,
));
[$path, $variant] = $filter && !$filter['is_event'] ? Helium\Text::split($filter['path']) : [$filter['path'] ?? '', ''];

/** Ligne d'adresse : code HTTP s'il sort de l'ordinaire, puis chemin ou variante lisible. */
$address = static function (array $row, bool $isVariant) use ($siteUrl, $e, $site, $period, $number): void { ?>
    <a href="<?= $siteUrl($row['code'], query: $period->query() + ['path' => $row['id']]) ?>" title="<?= $e($isVariant ? $row['label'] : $row['title']) ?>"><?php
        if (!in_array($row['status'], [0, 200, 304], true)): ?><span class="status<?= $row['status'] >= 400 ? ' failed' : '' ?>"><?= $row['status'] ?></span> <?php endif;
        echo $e($isVariant ? Helium\Text::describe(Helium\Text::split($row['label'])[1]) : $row['label']) ?><?php if ($site === null && !$isVariant && !str_starts_with($row['label'], $row['domain'])): ?> <small><?= $e($row['domain']) ?></small><?php endif ?></a>
    <strong><?= $number($row['count']) ?></strong>
<?php };

/** Une liste, avec ses barres. */
$list = static function (string $name, array $rows) use ($address, $e, $isCalls, $number, $period, $siteUrl, $variants): void {
    if ($rows === []) {
        echo '<p class="soft">Aucune donnée sur cette période.</p>';
    }
    $highest = max([1, ...array_column($rows, 'count')]);
    foreach (array_chunk($rows, 8) as $i => $chunk):
        if ($i === 1): ?><details><summary>Voir plus</summary><?php endif ?>
        <ul class="rows">
            <?php foreach ($chunk as $row): ?>
                <li>
                    <svg aria-hidden="true"><rect width="<?= round($row['count'] * 100 / $highest, 1) ?>%" height="100%" rx="4"/></svg>
                    <?php if (isset($row['id'])): ?>
                        <?php $address($row, $name === 'Variantes') ?>
                    <?php elseif (isset($row['code'])): ?>
                        <a href="<?= $siteUrl($row['code'], query: $period->query()) ?>"><?= $e($row['label']) ?></a>
                        <strong><?= $number($row['count']) ?></strong>
                    <?php else: ?>
                        <span title="<?= $e($row['label']) ?>"><?= $e($row['label']) ?></span>
                        <strong><?= $number($row['count']) ?></strong>
                    <?php endif ?>
                </li>
                <?php if ($name === 'Pages' && isset($variants[$row['id']])): $items = $variants[$row['id']]; ?>
                    <li class="variants">
                        <details<?= count($rows) <= 3 ? ' open' : '' ?>>
                            <summary><?= count($items) === 1 ? '1 variante' : $number(count($items)) . ' variantes' ?></summary>
                            <ul class="rows">
                                <?php foreach (array_slice($items, 0, 10) as $item): ?><li><?php $address($item, true) ?></li><?php endforeach ?>
                            </ul>
                            <?php if (count($items) > 10): ?><small><a href="<?= $siteUrl($row['code'], query: $period->query() + ['path' => $row['id']]) ?>">Voir toutes les variantes</a></small><?php endif ?>
                        </details>
                    </li>
                <?php endif ?>
            <?php endforeach ?>
        </ul>
    <?php endforeach;
    if (count($rows) > 8): ?></details><?php endif;
    if ($name === 'Pays'): ?><small><a href="https://db-ip.com" rel="noreferrer">IP Geolocation by DB-IP</a></small><?php endif;
};
$periods = Helium\Period::LABELS + ($period->key === 'custom' ? ['custom' => 'Dates'] : []);
$periodUrl = static fn (string $key): string => $url(($key === 'custom' ? $period->query() : ['period' => $key]) + $kept);
?>
<main class="stack">
    <?php require __DIR__ . '/domain.php' ?>

    <div class="bar">
        <?php if ($isBoth && !$filter): ?>
            <nav class="seg full" aria-label="Mesure affichée">
                <?php foreach (['visits' => 'Visites', 'calls' => 'Appels'] as $key => $label): ?>
                    <a href="<?= $url($period->query() + ['view' => $key]) ?>"<?= $isCalls === ($key === 'calls') ? ' aria-current="true"' : '' ?>><?= $label ?></a>
                <?php endforeach ?>
            </nav>
        <?php endif ?>
        <nav class="seg wide" aria-label="Période">
            <?php foreach ($periods as $key => $label): ?>
                <a href="<?= $periodUrl($key) ?>"<?= $key === $period->key ? ' aria-current="true"' : '' ?>><?= $e($label) ?></a>
            <?php endforeach ?>
        </nav>
        <form class="narrow">
            <?php foreach ($kept as $name => $value): ?><input type="hidden" name="<?= $name ?>" value="<?= $e($value) ?>"><?php endforeach ?>
            <?php foreach ($period->key === 'custom' ? $period->days() : [] as $name => $value): ?><input type="hidden" name="<?= $name ?>" value="<?= $value ?>"><?php endforeach ?>
            <select name="period" aria-label="Période" autocomplete="off" data-submit>
                <?php foreach ($periods as $key => $label): ?><option value="<?= $key ?>"<?= $key === $period->key ? ' selected' : '' ?>><?= $e($label) ?></option><?php endforeach ?>
            </select>
            <noscript><button class="quiet">Afficher</button></noscript>
        </form>
        <button type="button" class="quiet push" popovertarget="options">Options<?= $icon('down') ?></button>
        <div id="options" class="pop end" popover>
            <form class="dates">
                <small>Dates au choix</small>
                <input type="hidden" name="period" value="custom">
                <?php foreach ($kept as $name => $value): ?><input type="hidden" name="<?= $name ?>" value="<?= $e($value) ?>"><?php endforeach ?>
                <?php foreach (['from' => 'Du', 'to' => 'Au'] as $name => $label): ?>
                    <label><?= $label ?><input type="date" name="<?= $name ?>" value="<?= max($first, $period->days()[$name]) ?>" min="<?= $first ?>" max="<?= date('Y-m-d') ?>" required></label>
                <?php endforeach ?>
                <button>Afficher</button>
            </form>
            <?php if ($site !== null): ?>
                <hr>
                <small>Exporter en CSV</small>
                <?php if ($period->key !== 'all'): ?><a href="<?= $siteUrl($site['code'], '/export', $period->query()) ?>">Cette période</a><?php endif ?>
                <a href="<?= $siteUrl($site['code'], '/export', ['period' => 'all']) ?>">Tout l’historique</a>
            <?php endif ?>
        </div>
    </div>

    <?php if ($isEmpty): ?>
        <div class="void">
            <h2><?= $isCalls ? 'Aucun appel reçu' : 'Aucune visite reçue' ?></h2>
            <p><?= $isCalls
                ? 'Le code n’est pas encore posé sur le serveur, ou rien ne l’a encore appelé.'
                : 'Le script n’est pas encore posé, ou ce domaine n’a pas de pages à visiter.' ?></p>
            <?php if ($site['is_listed']): ?>
                <div class="acts">
                    <a class="button" href="<?= $siteUrl($site['code'], '/install') ?>">Voir l’installation</a>
                    <?php if ($isBoth): ?><?= $action(
                        $siteUrl($site['code'], '/use'),
                        $isCalls ? 'Ne plus mesurer les appels' : 'Ne plus mesurer les visites',
                        'quiet',
                        ['use' => $isCalls ? 'service' : 'site', 'on' => '0', 'from' => 'stats'],
                    ) ?><?php endif ?>
                </div>
            <?php endif ?>
        </div>
    <?php else: ?>
    <?php if ($filter): ?>
        <div class="notice filter">
            <p><?= $kind->label() ?> <strong><?= $e($path) ?></strong><?= $variant === '' ? '' : ' ' . $e(Helium\Text::describe($variant)) ?><?php if ($filter['status']): ?> <small>Dernier code HTTP : <?= $filter['status'] ?></small><?php endif ?></p>
            <?php if (!$filter['is_event']): ?>
                <a class="button" href="<?= $e(Helium\Text::url($site['domain'], $filter['path'])) ?>" target="_blank" rel="noopener">Ouvrir la page ↗</a>
            <?php endif ?>
            <?php if ($filter['base_id'] !== null): ?>
                <a class="button quiet" href="<?= $url($period->query() + ['path' => $filter['base_id']]) ?>">Toutes les variantes</a>
            <?php endif ?>
            <a class="button quiet" href="<?= $url($period->query() + array_diff_key($kept, ['path' => true])) ?>">Tout le domaine</a>
        </div>
    <?php endif ?>

    <dl class="tiles">
        <?php foreach ($metrics as $metric => $label): ?>
            <div class="<?= $metric ?>">
                <dt><?= $e($label) ?></dt>
                <dd><?= $number($totals[$metric]) ?></dd>
                <dd class="change"><?php if ($previous[$metric] > 0):
                    $change = (int) round(($totals[$metric] / $previous[$metric] - 1) * 100);
                    echo $change > 0 ? '+' : '', $number($change), ' %, ', $number($previous[$metric]), ' avant';
                else: ?>Rien à comparer avant<?php endif ?></dd>
            </div>
        <?php endforeach ?>
        <?php foreach ($averages as $label => [$value, $before, $unit]): $decimals = $unit === '' ? 1 : 0 ?>
            <div>
                <dt><?= $label ?></dt>
                <dd><?= $value === null ? '–' : number_format($value, $decimals, ',') . $unit ?></dd>
                <dd class="change"><?= $value === null || $before === null ? 'Rien à comparer avant' : number_format($before, $decimals, ',') . $unit . ' avant' ?></dd>
            </div>
        <?php endforeach ?>
    </dl>

    <figure class="chart">
        <div class="plot" tabindex="0" role="img" data-chart="series"
             aria-label="<?= $e(implode(' et ', $metrics)) ?> dans le temps. Valeurs dans le tableau ci-dessous.">
            <span class="scale"><?= $number($chart->max) ?></span>
            <span class="scale middle"><?= $number(intdiv($chart->max, 2)) ?></span>
            <svg viewBox="0 0 1000 100" preserveAspectRatio="none" aria-hidden="true">
                <path class="grid" d="M0 0H1000M0 50H1000M0 100H1000"/>
                <?php foreach (array_reverse(array_keys($metrics)) as $metric): ?><path class="<?= $metric ?>" d="<?= $chart->path($metric) ?>"/><?php endforeach ?>
            </svg>
            <div class="cursor" hidden></div>
            <output class="tooltip" hidden></output>
        </div>
        <div class="axis"><?php foreach ($chart->labels() as $label): ?><span><?= $e($label) ?></span><?php endforeach ?></div>
        <details>
            <summary>Voir le tableau</summary>
            <table id="series" class="small">
                <thead><tr><th scope="col">Date</th><?php foreach ($metrics as $label): ?><th scope="col"><?= $e($label) ?></th><?php endforeach ?></tr></thead>
                <tbody>
                <?php foreach ($series as $point): ?>
                    <tr><th scope="row"><?= $e($point['label']) ?></th><?php foreach ($metrics as $metric => $label): ?><td><?= $number($point[$metric]) ?></td><?php endforeach ?></tr>
                <?php endforeach ?>
                </tbody>
            </table>
        </details>
    </figure>

    <div class="cards">
        <?php foreach ($cards as $card => $lists): ?>
            <section class="card swap">
                <div class="head"><h2><?= $card ?></h2><small><?= $isCalls ? 'Appels' : 'Visiteurs' ?></small></div>
                <?php if (count($lists) > 1): ?>
                    <fieldset class="picks tabs">
                        <legend><?= $card ?></legend>
                        <?php foreach (array_keys($lists) as $i => $name): ?>
                            <label><input type="radio" name="<?= $e($card) ?>" autocomplete="off"<?= $i === 0 ? ' checked' : '' ?>><?= $name ?></label>
                        <?php endforeach ?>
                    </fieldset>
                    <div class="panes"><?php foreach ($lists as $name => $rows): ?><div><?php $list($name, $rows) ?></div><?php endforeach ?></div>
                <?php else: foreach ($lists as $name => $rows): ?>
                    <?php if ($name !== 'Adresses'): ?><small><?= $name ?></small><?php endif ?>
                    <?php $list($name, $rows);
                endforeach; endif ?>
            </section>
        <?php endforeach ?>
    </div>

    <details>
        <summary>Comment ces chiffres sont comptés</summary>
        <?php if ($isCalls): ?>
            <p class="soft">Chaque appel est compté. Helium garde le nom et la version majeure du programme, et le pays, jamais l’adresse IP.</p>
        <?php else: ?>
            <?php if ($ignoresErrors): ?><p class="soft">Les pages en erreur ne sont pas comptées, sauf dans leur propre liste. Un visiteur arrivé sur l’une d’elles ne l’est donc pas non plus, même s’il a ensuite vu une autre page. Les pages par visite et le taux de rebond portent, eux, sur toutes les pages.</p><?php endif ?>
            <p class="soft">Le taux de rebond est la part des visiteurs qui n’ont vu qu’une page. Un visiteur qui revient un autre jour, ou après 8 h sans activité, est compté à nouveau : Helium ne le reconnaît pas, c’est voulu.<?= $site === null ? ' Pour la même raison, une personne qui visite deux de vos sites compte deux fois.' : '' ?></p>
        <?php endif ?>
    </details>
    <?php endif ?>
</main>
