<?php
$visits = $uses['site'];
$calls = $uses['service'];
$live = $site['last_call_at'] === null || !$calls ? '' : 'Dernier appel ' . $e(Helium\Text::moment($site['last_call_at'], time()));
$measures = [
    'site' => ['Visites de ses pages', match (true) {
        !$visits => 'Un script à coller dans les pages.',
        $hasVisits => 'Installé, visites reçues.',
        default => 'Aucune visite reçue.' . ($calls ? ' Coupez si ce domaine n’a pas de pages.' : ''),
    }],
    'service' => ['Appels à son serveur', match (true) {
        !$calls => 'Pour une API, un flux ou une tâche planifiée.',
        $site['last_call_at'] === null => 'Aucun appel reçu.',
        default => "$live.",
    }],
];
?>
<main class="stack">
    <?php require __DIR__ . '/domain.php' ?>
    <section class="group">
        <h2>Ce que Helium mesure ici</h2>
        <?php foreach ($measures as $use => [$label, $note]): ?>
            <div class="set">
                <div><label for="use-<?= $use ?>"><?= $label ?></label><span class="soft"><?= $note ?></span></div>
                <?= $switch("use-$use", $siteUrl($site['code'], '/use'), $uses[$use], ['use' => $use], $uses[$use] && !($visits && $calls)) ?>
            </div>
        <?php endforeach ?>
        <small><?= $visits && $calls ? 'Couper une mesure garde ses statistiques.' : 'Il faut au moins une mesure. Pour tout arrêter, supprimez le domaine.' ?></small>
    </section>
    <section class="group">
        <h2>Sous-domaines</h2>
        <div class="set">
            <div><label for="subdomains">Signaler ses sous-domaines inconnus</label><span class="soft">Si le script est posé sur un sous-domaine oublié, l’accueil vous propose de l’ajouter, de l’ignorer ou de le bloquer.</span></div>
            <?= $switch('subdomains', $siteUrl($site['code'], '/subdomains'), $adoptsSubdomains) ?>
        </div>
    </section>
    <section class="group">
        <h2>Données</h2>
        <div class="set">
            <div><strong>Sauvegarder ce domaine</strong><span class="soft">Un fichier avec ses réglages et ses totaux.</span></div>
            <a class="button quiet" href="<?= $siteUrl($site['code'], '/backup') ?>">Télécharger</a>
        </div>
        <div class="set">
            <div><strong>Supprimer ce domaine</strong><span class="soft">Le domaine et toutes ses statistiques. C’est définitif.</span></div>
            <button type="button" class="danger" popovertarget="delete">Supprimer</button>
        </div>
        <div id="delete" class="confirm" popover role="dialog" aria-labelledby="delete-title">
            <h2 id="delete-title">Supprimer <?= $e($site['domain']) ?> ?</h2>
            <p>Tout son historique sera effacé.</p>
            <div class="acts">
                <?= $action($siteUrl($site['code'], '/delete'), 'Supprimer définitivement', 'danger') ?>
                <button type="button" class="quiet" popovertarget="delete" popovertargetaction="hide" autofocus>Annuler</button>
            </div>
        </div>
    </section>
</main>
