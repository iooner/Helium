<?php
$url = static fn (array $query): string => $e('?' . http_build_query($query));
$siteUrl = static fn (string $code, array $query): string => $e("$base/site/" . rawurlencode($code) . '?' . http_build_query($query));
$filter = $stats->filter;
$pathId = $filter['id'] ?? null;
$totals = $stats->totals();
$previous = $stats->totals(previous: true);
$series = $stats->series();
$kind = Helium\PathKind::from($filter['is_event'] ?? 0);
$metrics = ['visitors' => 'Visiteurs', 'views' => match ($kind) {
    Helium\PathKind::Page => 'Pages vues',
    Helium\PathKind::Event => 'Événements',
    default => 'Clics',
}];
$calls = ['calls' => $stats->calls()];
$callsBefore = ['calls' => $stats->calls(previous: true)];
// Un service n'a ni visiteurs ni pages vues : seuls ses appels sont montrés, sauf si la période contient d'anciennes visites.
$isService = $kind === Helium\PathKind::Call
    || !$filter && ($isService ?? $calls['calls'] + $callsBefore['calls'] > 0) && array_sum($totals) + array_sum($previous) === 0;
$metrics = $isService ? ['calls' => 'Appels'] : $metrics;
$chart = new Helium\Chart($series, array_keys($metrics));
$tiles = $calls['calls'] > 0 ? $metrics + ['calls' => 'Appels'] : $metrics;
$totals += $calls;
$previous += $callsBefore;
$panels = [
    'Référents' => $stats->top('refs'),
    'Pays' => $stats->top('countries'),
    'Navigateurs' => $stats->top('browsers'),
    'Systèmes' => $stats->top('systems'),
    'Écrans' => $stats->top('sizes'),
    'Langues' => $stats->top('languages'),
    'Campagnes' => $stats->top('campaigns'),
];
$callers = [
    'Programmes appelants' => $stats->callers('programs'),
    'Pays appelants' => $stats->callers('countries'),
];
if ($isService) {
    $panels = ($filter ? [] : ['Appels' => $stats->events(Helium\PathKind::Call)]) + $callers;
} elseif (!$filter) {
    $pages = $stats->pages();
    $variants = $stats->variants(array_column($pages, 'id'));
    if ($site === null) {
        // Deux sites peuvent avoir la même page : son domaine les distingue.
        $pages = array_map(static fn (array $row): array => ['label' => $row['domain'] . $row['label']] + $row, $pages);
    }
    $panels = ($site === null ? ['Sites' => $sites] : []) + ['Pages' => $pages, 'Pages en erreur' => $stats->errors()] + $panels + [
        'Liens sortants' => $stats->events(Helium\PathKind::Link),
        'Téléchargements' => $stats->events(Helium\PathKind::Download),
        'Événements' => $stats->events(),
        'Appels' => $stats->events(Helium\PathKind::Call),
    ] + $callers;
    // Moyennes par visite : elles n'ont de sens que pour tout le site.
    $averages = [
        'Pages par visite' => [$stats->pagesPerVisit(), $stats->pagesPerVisit(previous: true), ''],
        'Taux de rebond' => [$stats->bounceRate(), $stats->bounceRate(previous: true), "\u{A0}%"],
    ];
} elseif (!$filter['is_event'] && $filter['base_id'] === null) {
    $panels = ['Variantes' => $stats->variants([$pathId])[$pathId] ?? []] + $panels;
}
[$path, $variant] = $filter && !$filter['is_event'] ? Helium\Text::split($filter['path']) : [$filter['path'] ?? '', ''];

$clicked = ['Liens sortants', 'Téléchargements', 'Événements'];
$called = ['Appels', ...array_keys($callers)];

/** Ligne d'adresse : code HTTP s'il sort de l'ordinaire, puis chemin ou variante lisible. */
$address = static function (array $row, bool $isVariant) use ($e, $siteUrl, $site, $period, $number): void { ?>
    <a href="<?= $siteUrl($row['code'], $period->query() + ['path' => $row['id']]) ?>" title="<?= $e($isVariant ? $row['label'] : $row['title']) ?>"><?php
        if (!in_array($row['status'], [0, 200, 304], true)): ?><span class="status<?= $row['status'] >= 400 ? ' failed' : '' ?>"><?= $row['status'] ?></span> <?php endif;
        echo $e($isVariant ? Helium\Text::describe(Helium\Text::split($row['label'])[1]) : $row['label']) ?><?php if ($site === null && !$isVariant && !str_starts_with($row['label'], $row['domain'])): ?> <small><?= $e($row['domain']) ?></small><?php endif ?></a>
    <strong><?= $number($row['count']) ?></strong>
<?php };
?>
<main class="wide">
    <div class="heading">
        <h1><?= $e($title) ?></h1>
        <?php if (!$isService): ?>
            <span class="live"><?= $active === 0 ? 'Personne en ce moment' : $number($active) . ' en ce moment' ?></span>
        <?php elseif ($site !== null): ?>
            <span class="live">Service, <?= $site['last_call_at'] === null ? 'aucun appel' : 'dernier appel ' . $e(Helium\Text::moment($site['last_call_at'], time())) ?></span>
        <?php endif ?>
    </div>

    <nav class="periods" aria-label="Période">
        <?php foreach (Helium\Period::LABELS as $key => $label): ?>
            <a href="<?= $url(['period' => $key] + ($pathId ? ['path' => $pathId] : [])) ?>"<?= $key === $period->key ? ' aria-current="true"' : '' ?>><?= $e($label) ?></a>
        <?php endforeach ?>
    </nav>
    <form class="dates">
        <input type="hidden" name="period" value="custom">
        <?php if ($pathId): ?><input type="hidden" name="path" value="<?= $pathId ?>"><?php endif ?>
        <?php foreach (['from' => 'Du', 'to' => 'au'] as $name => $label): ?>
            <label><?= $label ?> <input type="date" name="<?= $name ?>" value="<?= max($first, $period->days()[$name]) ?>" min="<?= $first ?>" max="<?= date('Y-m-d') ?>" required></label>
        <?php endforeach ?>
        <button<?= $period->key === 'custom' ? '' : ' class="quiet"' ?>>Afficher</button>
    </form>
    <?php require __DIR__ . '/errors.php' ?>

    <?php if ($filter): ?>
        <div class="filter">
            <span><?= $kind->label() ?> <strong><?= $e($path) ?></strong><?= $variant === '' ? '' : ' ' . $e(Helium\Text::describe($variant)) ?><?php if ($filter['status']): ?> <small>Dernier code HTTP : <?= $filter['status'] ?></small><?php endif ?></span>
            <?php if (!$filter['is_event']): ?>
                <a class="button" href="<?= $e(Helium\Text::url($site['domain'], $filter['path'])) ?>" target="_blank" rel="noopener">Ouvrir la page ↗</a>
            <?php endif ?>
            <?php if ($filter['base_id'] !== null): ?>
                <a class="button quiet" href="<?= $url($period->query() + ['path' => $filter['base_id']]) ?>">Toutes les variantes</a>
            <?php endif ?>
            <a class="button quiet" href="<?= $url($period->query()) ?>">Tout le site</a>
        </div>
    <?php endif ?>

    <dl class="tiles">
        <?php foreach ($tiles as $metric => $label): ?>
            <div<?= isset($metrics[$metric]) ? " class=\"$metric\"" : '' ?>>
                <dt><?= $e($label) ?></dt>
                <dd><?= $number($totals[$metric]) ?></dd>
                <dd class="change"><?php if ($previous[$metric] > 0):
                    $change = (int) round(($totals[$metric] / $previous[$metric] - 1) * 100);
                    echo $change > 0 ? '+' : '', $number($change), ' % par rapport à la période précédente';
                else: ?>Pas de période précédente à comparer<?php endif ?></dd>
            </div>
        <?php endforeach ?>
        <?php foreach ($averages ?? [] as $label => [$value, $before, $unit]): $decimals = $unit === '' ? 1 : 0 ?>
            <div>
                <dt><?= $label ?></dt>
                <dd><?= $value === null ? '–' : number_format($value, $decimals, ',') . $unit ?></dd>
                <dd class="change"><?= $value === null || $before === null
                    ? 'Pas de période précédente à comparer'
                    : number_format($before, $decimals, ',') . $unit . ' à la période précédente' ?></dd>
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
            <table id="series">
                <thead><tr><th>Date</th><?php foreach ($metrics as $label): ?><th><?= $e($label) ?></th><?php endforeach ?></tr></thead>
                <tbody>
                <?php foreach ($series as $point): ?>
                    <tr><th><?= $e($point['label']) ?></th><?php foreach ($metrics as $metric => $label): ?><td><?= $number($point[$metric]) ?></td><?php endforeach ?></tr>
                <?php endforeach ?>
                </tbody>
            </table>
        </details>
    </figure>

    <div class="panels">
        <?php foreach ($panels as $name => $rows): ?>
            <?php if ($rows === [] && in_array($name, ['Pages en erreur', 'Variantes', 'Campagnes', ...$clicked, ...$called], true)) { continue; } ?>
            <section>
                <h2><?= $e($name) ?> <small><?= match (true) { in_array($name, $called, true) => 'Appels', in_array($name, $clicked, true) => 'Visiteurs concernés', default => 'Visiteurs' } ?></small></h2>
                <?php if ($rows === []): ?><p class="empty">Aucune donnée sur cette période.</p><?php endif ?>
                <?php
                $highest = max([1, ...array_column($rows, 'count')]);
                foreach (array_chunk($rows, 8) as $i => $chunk):
                    if ($i === 1): ?><details><summary>Voir plus</summary><?php endif ?>
                    <ul>
                        <?php foreach ($chunk as $row): ?>
                            <li>
                                <svg aria-hidden="true"><rect width="<?= round($row['count'] * 100 / $highest, 1) ?>%" height="100%" rx="4"/></svg>
                                <?php if (isset($row['id'])): ?>
                                    <?php $address($row, $name === 'Variantes') ?>
                                <?php elseif (isset($row['code'])): ?>
                                    <a href="<?= $siteUrl($row['code'], $period->query()) ?>"><?= $e($row['label']) ?></a>
                                    <strong><?= $number($row['count']) ?></strong>
                                <?php else: ?>
                                    <span title="<?= $e($row['label']) ?>"><?= $e($row['label']) ?></span>
                                    <strong><?= $number($row['count']) ?></strong>
                                <?php endif ?>
                            </li>
                            <?php if ($name === 'Pages' && isset($variants[$row['id']])): $list = $variants[$row['id']]; ?>
                                <li class="variants">
                                    <details<?= count($rows) <= 3 ? ' open' : '' ?>>
                                        <summary><?= count($list) === 1 ? '1 variante' : $number(count($list)) . ' variantes' ?></summary>
                                        <ul>
                                            <?php foreach (array_slice($list, 0, 10) as $item): ?><li><?php $address($item, true) ?></li><?php endforeach ?>
                                        </ul>
                                        <?php if (count($list) > 10): ?><small><a href="<?= $siteUrl($row['code'], $period->query() + ['path' => $row['id']]) ?>">Voir toutes les variantes</a></small><?php endif ?>
                                    </details>
                                </li>
                            <?php endif ?>
                        <?php endforeach ?>
                    </ul>
                <?php endforeach ?>
                <?php if (count($rows) > 8): ?></details><?php endif ?>
                <?php if (in_array($name, ['Pays', 'Pays appelants'], true)): ?><small><a href="https://db-ip.com" rel="noreferrer">IP Geolocation by DB-IP</a></small><?php endif ?>
            </section>
        <?php endforeach ?>
    </div>
    <?php if ($site !== null): ?>
    <p class="export">
        <?php if ($period->key !== 'all'): ?><a class="button quiet" href="<?= $e("$base/site/" . rawurlencode($site['code']) . "/export?" . http_build_query($period->query())) ?>">Exporter cette période (CSV)</a><?php endif ?>
        <a class="button quiet" href="<?= $e("$base/site/" . rawurlencode($site['code']) . '/export?period=all') ?>">Exporter tout l’historique (CSV)</a>
        <a class="button quiet" href="<?= $e("$base/site/" . rawurlencode($site['code']) . '/backup') ?>">Sauvegarder ce site</a>
        <a class="button quiet" href="<?= $e("$base/integration?" . http_build_query(['site' => $site['code']])) ?>">Intégration</a>
    </p>
    <?php endif ?>
    <?php if ($ignoresErrors): ?><p class="note">Les pages en erreur ne sont pas comptées, sauf dans leur propre liste. Un visiteur arrivé sur l’une d’elles ne l’est donc pas non plus, même s’il a ensuite vu une autre page. Les pages par visite et le taux de rebond portent, eux, sur toutes les pages.</p><?php endif ?>
    <?php if (!$isService): ?><p class="note">Le taux de rebond est la part des visiteurs qui n’ont vu qu’une page. Un visiteur qui revient un autre jour, ou après 8 h sans activité, est compté à nouveau : Helium ne le reconnaît pas, c’est voulu.<?= $site === null ? ' Pour la même raison, une personne qui visite deux de vos sites compte deux fois.' : '' ?></p><?php endif ?>
</main>
