<main class="prose">
    <?php if (!$isLoggedIn): ?><a class="brand logo" href="<?= $e($base) ?>/">Helium</a><?php endif ?>
    <h1>À propos de Helium</h1>
    <p><strong>Helium mesure la fréquentation des sites web, sans pister leurs visiteurs.</strong></p>
    <p>Il répond à des questions simples : combien de visites, quelles pages, d’où viennent les gens. Rien de plus que ce qu’il faut pour comprendre et améliorer un site.</p>

    <h2>Le respect de la vie privée d’abord</h2>
    <p>Helium n’utilise aucun cookie sur les sites mesurés, ne suit personne d’un jour ou d’un site à l’autre, et ne revend rien. Le détail est dans la <a href="<?= $e($base) ?>/vie-privee">politique de vie privée</a>.</p>
    <p>Le principe est de compter des visites, pas de pister ses visiteurs. Helium va à l’essentiel pour vous aider à améliorer un site : des statistiques utiles pour vous, la tranquillité pour ceux qui le visitent.</p>

    <h2>Léger, comme son nom</h2>
    <p>L’hélium est un gaz léger et discret. Le script ajouté aux pages pèse à peine plus d’un kilo-octet, et Helium s’installe sur un simple hébergement mutualisé.</p>

    <h2>Libre et indépendant</h2>
    <p>Helium est développé en Belgique par <a href="https://iooner.io/" rel="noopener">iooner</a>, d’abord pour ses propres sites. Il s’inspire d’<a href="https://github.com/umami-software/umami" rel="noopener">Umami</a> et de <a href="https://www.goatcounter.com/" rel="noopener">GoatCounter</a>.</p>
    <p>GoatCounter est un super outil, et Helium partage sa vision de la vie privée. Mais c’est un programme qui doit tourner en permanence sur un serveur, ce qui le rend difficile à déployer sur un hébergement mutualisé classique. Helium est pensé pour ce cas : du PHP et une base de données, sans programme à laisser tourner.</p>
    <p>Son code est open source, sur <a href="https://github.com/iooner/Helium" rel="noopener">GitHub</a>.</p>

    <h2>Comment ça marche</h2>
    <ol>
        <li><strong>Une balise sur le site.</strong> À chaque page vue, un petit script envoie à Helium l’adresse de la page, son titre, sa provenance, la langue et la largeur d’écran. Il en retire d’abord les mots de passe, jetons et e-mails reconnaissables. Une image de secours, facultative, compte aussi les visiteurs sans JavaScript, avec moins de détails.</li>
        <li><strong>Un tri à l’arrivée.</strong> Helium vérifie que le site est déclaré et écarte les robots. Il déduit le pays, le navigateur et le système, puis oublie l’adresse IP.</li>
        <li><strong>Un comptage sans identité.</strong> Une empreinte évite de compter deux fois un visiteur qui change de page. Elle dépend d’une clé secrète effacée chaque nuit à minuit : le lendemain, personne n’est reconnu.</li>
        <li><strong>Des totaux, puis l’oubli.</strong> Les visites sont additionnées par heure et par jour. Leur détail est effacé après 30 jours par défaut, seuls les totaux restent.</li>
    </ol>

    <h2>Les technologies utilisées</h2>
    <ul>
        <li><strong>PHP 8.3 ou plus</strong>, sans framework ni dépendance à installer.</li>
        <li><strong>SQLite ou PostgreSQL</strong> pour la base de données.</li>
        <li><strong>JavaScript</strong> pour le script de mesure : moins de 1,2 Ko compressé, et la même balise pour tous les sites.</li>
        <li><strong>Licence AGPL-3.0</strong> ou ultérieure.</li>
    </ul>
</main>
