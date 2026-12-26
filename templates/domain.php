<?php
/** Titre d'un domaine, avec le menu pour en changer, et ses onglets. Reçoit $live, son activité du moment. */
$pages = ['site' => '', 'integration' => '/install', 'settings' => '/settings'];
$isListed = $site === null || $site['is_listed'];
?>
<div class="group">
    <div class="title">
        <h1><button type="button" class="pick" popovertarget="domains" title="Changer de domaine"><?= $e($title) ?><?= $icon('down') ?></button></h1>
        <nav id="domains" class="pop" popover aria-label="Changer de domaine">
            <a href="<?= $e($base) ?>/all"<?= $site === null ? ' aria-current="page"' : '' ?>>Tous les domaines</a>
            <?php foreach ($domains as $other): ?>
                <a href="<?= $siteUrl($other['code'], $pages[$tab]) ?>"<?= $other['id'] === ($site['id'] ?? null) ? ' aria-current="page"' : '' ?>><?= $e($other['domain']) ?></a>
            <?php endforeach ?>
        </nav>
        <span class="soft"><?= $live ?></span>
    </div>
    <?php if ($site !== null && $isListed): ?>
        <nav class="tabs" aria-label="Pages du domaine">
            <?php foreach (['site' => 'Statistiques', 'integration' => 'Installation', 'settings' => 'Réglages'] as $target => $label): ?>
                <a href="<?= $siteUrl($site['code'], $pages[$target]) ?>"<?= $tab === $target ? ' aria-current="page"' : '' ?>><?= $label ?></a>
            <?php endforeach ?>
        </nav>
    <?php endif ?>
</div>
<?php if (!$isListed): ?>
    <div class="notice">
        <p>Ce domaine n’est pas dans votre liste : il est compté à part, hors de vos totaux.</p>
        <?= $action($siteUrl($site['code'], '/list'), 'Ajouter') ?>
    </div>
<?php endif ?>
