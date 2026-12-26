<main class="prose">
    <?php if (!$isLoggedIn): ?><a class="brand logo" href="<?= $e($base) ?>/">Helium</a><?php endif ?>
    <nav class="tabs" aria-label="Pages publiques">
        <a href="<?= $e($base) ?>/a-propos" aria-current="page">À propos</a>
        <a href="<?= $e($base) ?>/vie-privee">Vie privée</a>
    </nav>
    <h1>À propos de Helium</h1>
    <p><strong>Helium mesure la fréquentation des sites web, sans pister leurs visiteurs.</strong></p>
    <p>Il répond à des questions simples : combien de visites, quelles pages, d’où viennent les gens. Rien de plus que ce qu’il faut pour comprendre et améliorer un site.</p>

    <h2>Comment ça marche</h2>
    <ul class="brief">
        <li><?= $icon('check') ?><span><strong>Un script sur le site</strong> envoie l’adresse de la page, son titre, sa provenance, la langue et la largeur d’écran. Il en retire d’abord les mots de passe, jetons et e-mails reconnaissables.</span></li>
        <li><?= $icon('check') ?><span><strong>Un tri à l’arrivée</strong> écarte les robots, déduit le pays, le navigateur et le système, puis oublie l’adresse IP.</span></li>
        <li><?= $icon('check') ?><span><strong>Un comptage sans identité</strong> : la clé secrète qui évite de compter deux fois un visiteur est effacée chaque nuit à minuit.</span></li>
        <li><?= $icon('check') ?><span><strong>Des totaux, puis l’oubli</strong> : le détail des visites est effacé après 30 jours par défaut, seuls les totaux restent.</span></li>
    </ul>

    <h2>Le respect de la vie privée d’abord</h2>
    <p>Helium n’utilise aucun cookie sur les sites mesurés, ne suit personne d’un jour ou d’un site à l’autre, et ne revend rien. Le détail est dans la <a href="<?= $e($base) ?>/vie-privee">politique de vie privée</a>.</p>

    <h2>Libre et indépendant</h2>
    <p>Helium est développé en Belgique par <a href="https://iooner.io/" rel="noopener">iooner</a>, d’abord pour ses propres sites. Il s’inspire d’<a href="https://github.com/umami-software/umami" rel="noopener">Umami</a> et de <a href="https://www.goatcounter.com/" rel="noopener">GoatCounter</a>.</p>
    <p>GoatCounter est un super outil, et Helium partage sa vision de la vie privée. Mais c’est un programme qui doit tourner en permanence sur un serveur, ce qui le rend difficile à déployer sur un hébergement mutualisé classique. Helium est pensé pour ce cas : du PHP et une base de données, sans programme à laisser tourner.</p>
    <p>Son code est open source, sur <a href="https://github.com/iooner/Helium" rel="noopener">GitHub</a>.</p>

    <details>
        <summary>Les technologies utilisées</summary>
        <ul>
            <li><strong>PHP 8.3 ou plus</strong>, sans framework ni dépendance à installer. Il s’installe sur un simple hébergement mutualisé.</li>
            <li><strong>SQLite ou PostgreSQL</strong> pour la base de données.</li>
            <li><strong>JavaScript</strong> pour le script de mesure : moins de 1,2 Ko compressé, et le même pour tous les sites.</li>
            <li><strong>Licence AGPL-3.0</strong> ou ultérieure.</li>
        </ul>
    </details>
</main>
