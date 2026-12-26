<main class="prose">
    <?php if (!$isLoggedIn): ?><a class="brand logo" href="<?= $e($base) ?>/">Helium</a><?php endif ?>
    <nav class="tabs" aria-label="Pages publiques">
        <a href="<?= $e($base) ?>/a-propos">À propos</a>
        <a href="<?= $e($base) ?>/vie-privee" aria-current="page">Vie privée</a>
    </nav>
    <h1>Politique de vie privée</h1>
    <p>Cette page concerne les visiteurs des sites mesurés par Helium.</p>

    <ul class="brief">
        <li><?= $icon('check') ?><span><strong>Aucun cookie</strong> sur les sites mesurés.</span></li>
        <li><?= $icon('check') ?><span><strong>Aucune adresse IP</strong> enregistrée dans les statistiques.</span></li>
        <li><?= $icon('check') ?><span><strong>Personne n’est reconnu</strong> le lendemain, ni d’un site à l’autre.</span></li>
        <li><?= $icon('check') ?><span><strong>Rien n’est vendu</strong> ni utilisé pour de la publicité.</span></li>
    </ul>

    <h2>Ce qui est enregistré</h2>
    <ul>
        <li>la page vue, avec son titre, ses paramètres, son code de réponse et l’heure de la visite ;</li>
        <li>le site ou la campagne d’où vient la visite ;</li>
        <li>le navigateur, le système, la langue et la largeur de l’écran ;</li>
        <li>le pays ;</li>
        <li>les liens sortants, les téléchargements et certaines actions sur la page.</li>
    </ul>
    <p>Si une adresse contient une recherche, celle-ci peut être enregistrée. Les mots de passe, jetons et e-mails reconnaissables en sont retirés avant l’envoi, mais ce tri n’est pas infaillible.</p>

    <p>Pour les appels à un service, comme une API ou un flux, seuls des totaux sont enregistrés : l’adresse demandée et l’heure, puis par jour le nom et la version majeure du programme utilisé, et le pays. L’heure du dernier appel est aussi gardée. Pendant que l’administrateur regarde les passages en direct, le détail de chaque appel est noté, sans adresse IP, puis effacé après 15 minutes.</p>

    <h2>Comment les visiteurs sont comptés</h2>
    <p>Votre adresse IP et votre navigateur servent à calculer une empreinte, avec une clé secrète effacée chaque nuit à minuit. Helium ne peut donc pas vous reconnaître le lendemain, ni d’un site à l’autre.</p>

    <h2>Durée de conservation</h2>
    <ul>
        <li>Clé secrète : jusqu’à minuit.</li>
        <li>Empreinte : 8 heures après votre dernière activité.</li>
        <li>Détail des visites : 30 jours.</li>
        <li>Totaux, par page ou par pays par exemple : sans limite.</li>
    </ul>
    <p>Les données arrivées à échéance sont effacées automatiquement, toutes les heures.</p>

    <h2>Hébergement</h2>
    <p><?= $e($hosting ?? 'Comme tout hébergeur, celui de Helium traite votre adresse IP pour acheminer et sécuriser les connexions, et peut la garder un temps dans ses journaux techniques.') ?></p>

    <h2>Refuser d’être compté</h2>
    <p>Bloquez le domaine <code><?= $e($host) ?></code> avec un bloqueur de contenu : les sites fonctionneront normalement. Les signaux « Do Not Track » et « Global Privacy Control » ne suffisent pas : ces visites sont comptées comme les autres.</p>

    <h2>Vos droits</h2>
    <p>Ces mesures servent à comprendre l’usage des sites et à les améliorer (intérêt légitime). Vous pouvez vous y opposer, et demander l’accès à vos données, leur rectification, leur effacement ou la limitation de leur usage. Comme Helium n’enregistre ni nom ni adresse IP, il est en général impossible de retrouver vos visites parmi les autres.</p>
    <?php if ($contact !== null): ?>
        <p>Écrivez à <a href="mailto:<?= $e($contact) ?>"><?= $e($contact) ?></a>.</p>
    <?php else: ?>
        <p>Adressez-vous au responsable du site que vous avez visité.</p>
    <?php endif ?>
    <p class="soft">Vous pouvez aussi vous adresser à l’<a href="https://www.autoriteprotectiondonnees.be" rel="noopener">Autorité de protection des données</a>.</p>
</main>
