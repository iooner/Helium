<?php $tabs = ['mesure' => 'Mesure', 'donnees' => 'Données', 'cron' => 'Tâche cron', 'compte' => 'Compte'] ?>
<main class="stack">
    <div class="group">
        <h1>Réglages</h1>
        <nav class="tabs" aria-label="Réglages">
            <?php foreach ($tabs as $key => $label): ?>
                <a href="<?= $e($base) ?>/admin<?= $key === 'mesure' ? '' : "/$key" ?>"<?= $tab === $key ? ' aria-current="page"' : '' ?>><?= $label ?></a>
            <?php endforeach ?>
        </nav>
    </div>

    <?php if ($tab === 'mesure'): ?>
    <div class="sets">
        <div class="set">
            <div><label for="errors">Ignorer les pages en erreur</label><span class="soft">Les adresses introuvables ne comptent plus dans les totaux. Elles restent visibles dans « Contenu », onglet « En erreur ».</span></div>
            <?= $switch('errors', $e("$base/admin/errors"), $ignoresErrors) ?>
        </div>
        <div class="set">
            <div>
                <strong>Base des pays</strong>
                <span class="soft"><?= $hasGeoIp
                    ? 'Installée. La tâche cron la met à jour chaque mois.'
                    : 'À installer pour connaître l’origine des visites et des appels. Ceux déjà reçus resteront sans pays.' ?><?= $hasCloudflareCountry
                    ? ' Cloudflare donne déjà le pays des visites : elle sert pour les appels aux services qui n’y passent pas.' : '' ?></span>
                <small><a href="https://db-ip.com" rel="noreferrer">IP Geolocation by DB-IP</a></small>
            </div>
            <?= $action($e("$base/geoip"), $hasGeoIp ? 'Mettre à jour' : 'Installer', 'quiet') ?>
        </div>
    </div>

    <?php elseif ($tab === 'donnees'): ?>
    <div class="sets">
        <div class="set">
            <div><strong>Sauvegarder</strong><span class="soft">Tous vos domaines, leurs réglages et leurs totaux, dans un seul fichier. Sans votre compte ni les visites détaillées.</span></div>
            <a class="button quiet" href="<?= $e($base) ?>/backup">Télécharger</a>
        </div>
        <?php foreach ([
            'restore' => ['Restaurer une sauvegarde', 'Ajoute les jours et les domaines manquants. Rien n’est effacé ni compté deux fois.', '.gz,.jsonl', 'Restaurer'],
            'import' => ['Importer depuis Umami', 'L’export .zip d’un site, ou son fichier website_event.csv. Le domaine est ajouté s’il manque. Une minute peut être nécessaire : gardez la page ouverte.', '.zip,.csv', 'Importer'],
        ] as $name => [$label, $help, $accept, $button]): ?>
            <form class="set" method="post" enctype="multipart/form-data" action="<?= $e("$base/$name") ?>">
                <?= $hidden() ?>
                <div><strong><?= $label ?></strong><span class="soft"><?= $help ?></span></div>
                <label class="button quiet file"><span>Choisir un fichier</span><input name="file" type="file" accept="<?= $accept ?>" aria-label="<?= $label ?>" required data-submit></label>
                <noscript><button><?= $button ?></button></noscript>
            </form>
        <?php endforeach ?>
    </div>

    <?php elseif ($tab === 'cron'): ?>
        <p>Facultative. Elle efface les données expirées à l’heure même sans visite, et met la base des pays à jour si elle est installée.</p>
        <p>Dans cPanel, ouvrez « Tâches Cron », choisissez « Une fois par heure » et collez cette commande :</p>
        <?= $snippet('cron', $cron) ?>
        <small>Gardez cette adresse pour vous : elle contient un code secret.</small>

    <?php else: ?>
        <form class="form" method="post" action="<?= $e($base) ?>/account">
            <?= $hidden() ?>
            <label class="field">E-mail de connexion
                <input name="email" type="email" autocomplete="username" required maxlength="254" value="<?= $e($email) ?>"></label>
            <label class="field">Nouveau mot de passe
                <input name="password" type="password" autocomplete="new-password" minlength="<?= Helium\Accounts::MIN_PASSWORD ?>" aria-describedby="password-hint">
                <small id="password-hint">Laissez vide pour le garder. <?= Helium\Accounts::MIN_PASSWORD ?> caractères au minimum. Le changer déconnecte vos autres appareils.</small></label>
            <label class="field">Mot de passe actuel
                <input name="current" type="password" autocomplete="current-password" required></label>
            <button>Enregistrer</button>
        </form>
    <?php endif ?>
</main>
