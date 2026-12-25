<main>
    <h1>Admin</h1>
    <?php if ($flash): ?>
        <p class="notice<?= $flash[1] ? ' error' : '' ?>" role="<?= $flash[1] ? 'alert' : 'status' ?>"><?= $e($flash[0]) ?></p>
    <?php endif ?>

    <?php if ($sites): ?>
        <section>
            <h2>Sous-domaines oubliés</h2>
            <p>Cochez un domaine : si la balise est posée sur un de ses sous-domaines que vous n’avez pas ajouté ici, Helium l’ajoute à la première visite et vous prévient en haut de l’accueil.</p>
            <form method="post" action="<?= $e($base) ?>/sites/subdomains">
                <input type="hidden" name="csrf" value="<?= $e($csrf) ?>">
                <?php foreach ($roots as $site): ?>
                    <label class="check"><input type="checkbox" name="sites[]" value="<?= $e($site['id']) ?>"<?= $site['settings']['subdomains'] ?? false ? ' checked' : '' ?>> Tous les sous-domaines de <?= $e($site['domain']) ?></label>
                <?php endforeach ?>
                <button class="quiet">Enregistrer</button>
            </form>
        </section>
    <?php endif ?>

    <section>
        <h2>Compte</h2>
        <form class="account" method="post" action="<?= $e($base) ?>/account">
            <input type="hidden" name="csrf" value="<?= $e($csrf) ?>">
            <label for="email">E-mail de connexion</label>
            <input id="email" name="email" type="email" autocomplete="username" required maxlength="254" value="<?= $e($email) ?>">
            <label for="password">Nouveau mot de passe</label>
            <input id="password" name="password" type="password" autocomplete="new-password"
                   minlength="<?= Helium\Accounts::MIN_PASSWORD ?>" aria-describedby="password-hint">
            <small id="password-hint">Laissez vide pour le garder. <?= Helium\Accounts::MIN_PASSWORD ?> caractères au minimum. Le changer déconnecte vos autres appareils.</small>
            <label for="current">Mot de passe actuel</label>
            <input id="current" name="current" type="password" autocomplete="current-password" required>
            <button>Enregistrer</button>
        </form>
    </section>

    <section>
        <h2>Sauvegarde</h2>
        <p>Un seul fichier avec tous vos sites, leurs réglages et leurs totaux. Il ne contient ni votre compte, ni les visites détaillées.</p>
        <a class="button quiet" href="<?= $e($base) ?>/backup">Télécharger la sauvegarde</a>
        <form class="row restore" method="post" enctype="multipart/form-data" action="<?= $e($base) ?>/restore">
            <input type="hidden" name="csrf" value="<?= $e($csrf) ?>">
            <label for="backup">Restaurer une sauvegarde</label>
            <input id="backup" name="file" type="file" accept=".gz,.jsonl" required>
            <button>Restaurer</button>
        </form>
        <small>Seuls les jours absents de Helium sont ajoutés, et les sites manquants recréés. Rien n’est effacé ni compté deux fois.</small>
    </section>

    <section>
        <h2>Importer depuis Umami</h2>
        <p>Choisissez l’export d’un site (.zip, ou son fichier website_event.csv). Le site est reconnu à son domaine, et ajouté s’il manque.</p>
        <form class="row" method="post" enctype="multipart/form-data" action="<?= $e($base) ?>/import">
            <input type="hidden" name="csrf" value="<?= $e($csrf) ?>">
            <label for="file">Export Umami</label>
            <input id="file" name="file" type="file" accept=".zip,.csv" required>
            <button>Importer</button>
        </form>
        <small>L’import peut prendre une minute. Gardez la page ouverte.</small>
    </section>

    <section>
        <h2>Pays</h2>
        <?php if ($hasCloudflareCountry): ?>
            <p>Cloudflare indique déjà le pays de chaque visite. La base des pays sert pour les appels aux services qui ne passent pas par Cloudflare.</p>
        <?php endif ?>
        <p><?= $hasGeoIp
            ? 'La base des pays est installée. Une nouvelle édition paraît chaque mois : la tâche cron ci-dessous l’installe pour vous.'
            : 'Installez la base des pays pour connaître l’origine des visites et des appels. Ceux déjà reçus resteront sans pays.' ?></p>
        <form method="post" action="<?= $e($base) ?>/geoip">
            <input type="hidden" name="csrf" value="<?= $e($csrf) ?>">
            <button class="quiet"><?= $hasGeoIp ? 'Mettre à jour' : 'Installer' ?></button>
        </form>
        <small><a href="https://db-ip.com" rel="noreferrer">IP Geolocation by DB-IP</a></small>
    </section>

    <section>
        <h2>Tâche cron</h2>
        <p>Facultative. Elle efface les données expirées à l’heure même sans visite, et met la base des pays à jour si elle est installée. Dans cPanel, ouvrez « Tâches Cron », choisissez « Une fois par heure » et collez cette commande :</p>
        <div class="snippet">
            <code id="cron"><?= $e($cron) ?></code>
            <button type="button" data-copy="cron">Copier</button>
        </div>
        <small>Gardez cette adresse pour vous : elle contient un code secret.</small>
    </section>

    <?php if ($sites): ?>
        <section>
            <h2>Supprimer un site</h2>
            <?php foreach ($sites as $site): ?>
                <details>
                    <summary><?= $e($site['domain']) ?></summary>
                    <form method="post" action="<?= $e($base) ?>/sites/delete">
                        <input type="hidden" name="csrf" value="<?= $e($csrf) ?>">
                        <input type="hidden" name="id" value="<?= $e($site['id']) ?>">
                        <p>Toutes les statistiques de ce site seront perdues.</p>
                        <button class="danger">Supprimer définitivement</button>
                    </form>
                </details>
            <?php endforeach ?>
        </section>
    <?php endif ?>
</main>
