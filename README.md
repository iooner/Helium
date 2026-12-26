<p align="center"><img src="public/logo.svg" width="96" alt=""></p>

<h1 align="center">Helium</h1>

<p align="center"><strong>Helium mesure la fréquentation des sites web, sans pister leurs visiteurs.</strong></p>

Il répond à des questions simples : combien de visites, quelles pages, d'où viennent les gens. Rien de plus que ce qu'il faut pour comprendre et améliorer un site.

Helium n'utilise aucun cookie sur les sites mesurés, ne suit personne d'un jour ou d'un site à l'autre, et ne revend rien. Le détail est dans la section [Vie privée](#vie-privée).

Le principe est de compter des visites, pas de pister ses visiteurs. Helium va à l'essentiel pour vous aider à améliorer un site : des statistiques utiles pour vous, la tranquillité pour ceux qui le visitent.

Helium est développé en Belgique par [iooner](https://iooner.io/), d'abord pour ses propres sites. Il s'inspire d'[Umami](https://github.com/umami-software/umami) et de [GoatCounter](https://www.goatcounter.com/).

GoatCounter est un super outil, et Helium partage sa vision de la vie privée. Mais c'est un programme qui doit tourner en permanence sur un serveur, ce qui le rend difficile à déployer sur un hébergement mutualisé classique. Helium est pensé pour ce cas : du PHP et une base de données, sans programme à laisser tourner.

## En bref

- Visiteurs, pages vues, taux de rebond, visiteurs en ce moment, référents, campagnes, pays, langues, navigateurs, systèmes et écrans.
- Événements, liens sortants, téléchargements et pages en erreur.
- Appels d'une API, d'un flux ou d'une tâche planifiée, comptés à part des visites.
- Passages en direct dans la cascade, et statistiques sur la période de votre choix.
- Plusieurs sites et sous-domaines, séparés ou additionnés. Un sous-domaine oublié est signalé : à ajouter, ignorer ou bloquer.
- Sauvegarde et restauration, export en CSV, import depuis Umami.
- Du PHP sans dépendance, avec SQLite ou PostgreSQL. Il fonctionne sur un hébergement mutualisé et se gère entièrement depuis le navigateur.

## Installation

Il faut PHP 8.3 ou plus avec `mbstring`, `zlib` et `pdo_sqlite` (SQLite 3.24 ou plus) ou `pdo_pgsql` (PostgreSQL 9.5 ou plus).

1. Déposez le dossier du projet sur le serveur, hors de la racine web.
2. Faites pointer le domaine sur le sous-dossier `public/`. Chez un hébergeur cPanel, cela se règle dans « Domaines ».
3. Pour utiliser PostgreSQL, un autre fuseau horaire ou Cloudflare, copiez `config.example.php` vers `config.php` et adaptez-le. Sinon, passez cette étape : la base SQLite se crée dans `data/`.
4. Ouvrez le site et créez votre accès. **Faites-le tout de suite** : la première personne qui ouvre la page devient l'administrateur.
5. Dans « Réglages », installez la base des pays. C'est inutile derrière Cloudflare avec `trust_cloudflare`.
6. Pour la page « Vie privée », indiquez votre `contact` et votre hébergeur (`hosting`) dans `config.php`. Relisez aussi son texte (`templates/privacy.php`) : il suppose une tâche planifiée toutes les heures, et cite l'autorité belge de protection des données.

La page de connexion est sur `/login`. Aucun lien public n'y mène.

### Tâche planifiée

Elle est facultative, mais conseillée : elle efface les données expirées à heure fixe, même sans visite, et tient à jour la base des pays. « Réglages », onglet « Tâche cron », affiche la ligne à copier chez votre hébergeur.

### Mise à jour

Remplacez les fichiers sans toucher à `data/` ni à `config.php`. Helium met la base à jour tout seul. Pensez à inclure `data/` ou votre base PostgreSQL dans vos sauvegardes.

## Suivre un domaine

Choisissez « Ajouter un domaine », puis ce que Helium doit y mesurer : les visites de ses pages, les appels à son serveur, ou les deux. Helium ouvre ensuite son onglet « Installation », avec les codes à copier, et seulement ceux-là.

| Mesure | Code | Pour | Compte |
| --- | --- | --- | --- |
| Visites | Script | Un site web | Visiteurs, pages, événements |
| Visites | Image de secours | Les visiteurs sans JavaScript | Visiteurs, pages |
| Appels | PHP ou curl | Une API, un flux, un script, une tâche planifiée | Appels |

Chaque domaine a trois onglets : « Statistiques », « Installation » et « Réglages ». S'il a les deux mesures, un bouton passe de ses visites à ses appels, sans jamais les mélanger. L'accueil montre tous les domaines, et se filtre par sites ou par services.

### Activer ou couper une mesure

Cela se règle avec deux interrupteurs, dans les réglages du domaine. Une mesure coupée n'est plus comptée, même si son code reste en place, mais ses statistiques sont gardées. Un domaine garde toujours au moins une mesure : pour tout arrêter, supprimez-le.

Un domaine ajouté avec une ancienne version, qui n'enregistrait pas ce choix, accepte les deux. Il est montré comme un service s'il a reçu des appels et jamais de visite, et comme un site sinon.

### Sous-domaines oubliés

Un domaine qui n'est pas déclaré est refusé, et rien n'est enregistré. Dans les réglages d'un domaine, « Signaler ses sous-domaines inconnus » fait une exception pour les siens. Dès qu'un sous-domaine inconnu envoie une visite, il est compté à part et l'accueil vous demande quoi en faire :

- **Ajouter** : il rejoint vos domaines, avec ce qu'il a déjà reçu.
- **Ignorer** : il reste compté, mais à part, hors de vos totaux et de la cascade.
- **Bloquer** : ce qu'il a envoyé est effacé, et la suite est refusée. Seuls son nom et la date du blocage sont gardés.

Les domaines ignorés et bloqués se retrouvent en bas de l'accueil, où vous pouvez changer d'avis. Un domaine débloqué repart de zéro. Un sous-domaine supprimé alors qu'il est signalé d'office est aussi bloqué, sinon il reviendrait. Au-delà de 20 sous-domaines en attente pour un domaine, les suivants sont refusés.

### Script

À coller dans toutes les pages, avant `</head>` :

```html
<script defer src="https://stats.example.com/s.js"></script>
```

La balise est la même pour tous vos sites : chacun est reconnu à son domaine, avec ou sans `www`. Chaque sous-domaine s'ajoute à part.

Les liens sortants, les téléchargements et les changements d'adresse sans rechargement sont suivis d'office. En option :

- Événement : `helium('inscription')`
- Page vue à déclarer soi-même : `helium()`

### Image de secours

À ajouter au script, avant `</body>`, pour compter aussi les visiteurs sans JavaScript :

```html
<noscript><img src="https://stats.example.com/c" referrerpolicy="no-referrer-when-downgrade" alt=""></noscript>
```

### Service

Une API, un flux ou un script n'a pas de page où placer une balise. Il signale alors lui-même chaque appel à Helium. L'onglet « Installation » d'un service donne deux exemples prêts à copier.

- **PHP**, pour un fichier qui répond à des requêtes. L'appel est signalé une fois la réponse envoyée. Demande l'extension `curl`.
- **curl**, pour un script, une tâche planifiée ou un autre langage :

  ```sh
  curl -fsS -o /dev/null --max-time 5 -G 'https://stats.example.com/call' \
    -H 'X-Helium-Key: CLÉ_DU_DOMAINE' \
    -d 'site=api.example.com' \
    -d 'program=cron' \
    -d 'path=/'
  ```

  `program` dit **qui** appelle, par exemple `cron`. `path` dit **ce qui** est appelé. C'est un nom libre, qui apparaît dans la liste des adresses :

  - `path=/` : le service en général
  - `path=/meteo` : une route précise
  - `path=/backup-nuit` : une tâche planifiée

Choisissez PHP ou curl pour un même service : avec les deux, chaque appel compterait double. L'exemple PHP remplit `program` et `path` tout seul.

Helium répond 204 si l'appel est reçu, 403 si le domaine ou la clé est inconnu. Si la mesure des appels est coupée, il répond aussi 204, sans rien compter : votre service ne voit pas d'erreur.

**La clé reste côté serveur** : ne la mettez ni dans une page publique, ni dans un dépôt public. Elle est propre à un domaine et ne permet que d'y ajouter des appels. Pendant l'exécution de curl, les autres comptes d'un serveur partagé peuvent parfois la lire. Elle n'est pas dans les sauvegardes : sur une autre installation, copiez à nouveau le code.

Helium compte des appels, pas des visiteurs. De celui qui appelle, il reçoit seulement, et si le code les transmet :

- **Son programme** (`program`) : nom et version majeure, comme `curl 8` ou `Firefox 140`. L'exemple PHP le déduit du user-agent, dont le reste ne quitte pas votre serveur. L'appelant choisit ce nom, qui peut donc être faux. Au-delà de 200 programmes par domaine, les nouveaux sont réunis sous « Autres ».
- **Son pays** (`country`, comme `BE`) : l'exemple PHP le transmet si votre domaine passe par Cloudflare, qui le fournit. Sinon, il envoie l'adresse IP dans l'en-tête `X-Helium-IP` : Helium y cherche le pays, si la base des pays est installée, puis l'oublie. Sans Cloudflare, un appelant peut aussi inventer son pays.

N'envoyez jamais un user-agent entier : Helium compterait « Inconnu », mais il resterait dans les journaux du serveur.

Le filtre « Services » de l'accueil montre les appels du jour, le dernier appel et le programme principal des 30 derniers jours.

### Si rien ne remonte

Certains CMS et applications n'acceptent que les domaines autorisés par leur politique de sécurité (CSP). La console du navigateur indique alors que `s.js` est bloqué. Ajoutez votre domaine Helium à ces directives :

```
script-src https://stats.example.com;
connect-src https://stats.example.com;
```

`script-src` permet de charger le script et `connect-src` d'envoyer les visites. Pour l'image destinée aux visiteurs sans JavaScript, ajoutez-le aussi à `img-src`.

Dans Rocket.Chat, il suffit d'ajouter `https://stats.example.com` au réglage « Extra CSP domains », dans les paramètres généraux de l'administration.

## Comment ça marche

1. **Le script** envoie l'adresse de la page, son titre, sa provenance, la langue et la largeur d'écran. Il retire d'abord de l'adresse les jetons, mots de passe et e-mails reconnaissables.
2. **La collecte** vérifie que le site est déclaré et écarte les robots. Elle déduit le pays, le navigateur et le système, puis oublie l'adresse IP et le user-agent.
3. **Le comptage** reconnaît un visiteur à une empreinte, calculée avec un sel effacé chaque nuit à minuit.
4. **Les totaux** sont calculés par heure et par jour. Les statistiques lisent ces totaux, et restent donc rapides.
5. **L'entretien** efface les visites détaillées après 30 jours. Seuls les totaux restent.

À partir de deux domaines, « Toutes les stats » additionne leurs statistiques. Une personne qui visite deux sites y compte deux fois : Helium ne la reconnaît pas d'un site à l'autre.

| Dossier | Contenu |
| --- | --- |
| `public/` | Seul dossier servi : point d'entrée, script de suivi, styles |
| `src/` | Code de l'application |
| `templates/` | Pages HTML |
| `migrations/` | Schéma de la base, appliqué à la première visite puis à chaque mise à jour |
| `data/` | Base SQLite |
| `bin/helium` | Mêmes opérations en ligne de commande, facultatif |

## Cascade

La page « Cascade » montre les passages du jour en direct : page, pays, provenance et programme. Une page en erreur porte son dernier code HTTP connu, comme 404. Elle se filtre par visites ou par appels, et chaque domaine se coche ou se décoche. Le choix est gardé dans le navigateur.

Ni adresse IP, ni identifiant de visiteur, et l'heure s'arrête à la minute. Les visites sont celles déjà enregistrées. Le détail des appels aux services n'est noté que pendant que la page est ouverte, puis effacé après 15 minutes, dès la requête suivante. Il n'est jamais dans les sauvegardes.

## Pages en erreur

Dans « Réglages », « Ignorer les pages en erreur » retire de tous les chiffres affichés les adresses dont le dernier code HTTP est 400 ou plus. Rien n'est effacé : il suffit de l'éteindre pour les retrouver. Leur liste reste visible, et les exports restent complets.

Un visiteur est compté sur la page où il arrive. S'il arrive sur une page en erreur, il n'est donc plus compté, même s'il en a vu d'autres ensuite. Le taux de rebond et les pages par visite portent toujours sur toutes les pages.

## Sauvegarder et restaurer

« Réglages », onglet « Données », permet de télécharger tous les domaines dans un seul fichier. Chaque domaine a aussi le sien, dans ses propres réglages. Le fichier contient les réglages des sites et leurs totaux. Il ne contient ni le compte, ni les visites détaillées, ni les sels.

Il se restaure depuis ce même onglet, y compris sur une autre installation ou un autre type de base :

- Un site absent est recréé.
- Seuls les jours absents sont ajoutés. Un jour qui a déjà des visites reste tel quel : rien n'est compté deux fois.
- Un fichier abîmé est refusé en entier.

## Exporter

Dans les statistiques d'un domaine, « Options » télécharge un CSV des totaux par jour : pages, liens, référents, pays,
navigateurs… Séparateur `;`, encodage UTF-8. Un texte qui ressemble à une formule de tableur est précédé d'une apostrophe. Ce fichier est fait pour un tableur : pour le relire dans Helium, utilisez la sauvegarde.

## Importer depuis Umami

Dans Umami, exporter les données d'un site, puis envoyer le zip depuis « Réglages », onglet « Données », de Helium.

- Seules les visites du domaine principal de l'export sont reprises, pas celles de `localhost` ou d'autres domaines.
- Seules les visites antérieures aux premières données du site dans Helium sont reprises. Rien n'est donc compté deux fois, même si le fichier est envoyé à nouveau. Pour recommencer, supprimer le site puis refaire l'import.
- Les visiteurs sont recomptés selon la règle de Helium, jour par jour. Leur nombre dépasse donc celui d'Umami.
- La ville, la région et les identifiants publicitaires ne sont pas repris.

`public/.user.ini` autorise des fichiers de 64 Mo, si l'hébergeur en tient compte. Le format zip demande l'extension PHP `zip`.

L'import de journaux de serveur web (Apache, nginx, Caddy) n'est pas prévu pour le moment.

## Vie privée

### Ce qui est enregistré

Page, titre, code HTTP (sauf Safari, qui ne le donne pas), référent (domaine et chemin), source et campagne UTM, largeur d'écran,
navigateur et système (version majeure), pays, langue, nom des événements, liens cliqués vers un autre site et
fichiers téléchargés (domaine et chemin, sans paramètres).

Paramètres (`?page=2`) et ancre (`#lieu=Liège`) compris, regroupés sous leur page. Le script retire avant l'envoi
les jetons, mots de passe, e-mails et identifiants publicitaires reconnaissables, mais une recherche tapée par un
visiteur peut rester. Une ancre sans `=` ni `/` désigne un endroit de la page : elle n'est pas enregistrée.

La clé `collect` des réglages d'un site désactive chaque champ : `{"collect": {"language": false}}`.
Champs possibles : `query` (paramètres), `hash` (ancre), `referrer`, `campaign`, `width`, `browser`, `system`, `country`, `language`. Pour un service, `browser` désactive le programme et `country` le pays.

### Ce qui ne l'est jamais

L'adresse IP et le user-agent servent en mémoire à calculer le pays, le navigateur, le système et le hash
de session. Helium ne les écrit ni en base ni dans ses journaux. Aucun cookie ni stockage local n'est utilisé
sur les sites suivis. Seul l'administrateur reçoit un cookie de session, pour rester connecté.

Le serveur web, lui, écrit en général l'IP, le user-agent et l'adresse demandée, qui contient ici la page
visitée, dans ses propres journaux d'accès : c'est à régler chez l'hébergeur.

### Visiteurs uniques

`sha256(sel du jour, IP, user-agent, site)` désigne une session, identifiée par un UUID aléatoire.
Le hash n'est pas copié dans les hits.

L'appel d'un service n'a pas de session. Seuls sont gardés des totaux, par heure pour l'adresse, par jour pour le programme et le pays, et l'heure du dernier appel. L'IP de l'appelant, transmise si son pays n'est pas déjà connu, sert à le trouver et n'est jamais enregistrée.

| Donnée | Durée de vie |
| --- | --- |
| Sel | Jusqu'à minuit (fuseau configuré), puis effacé |
| Hash de session | 8 h après la dernière activité |
| Hits | 30 jours par défaut |
| Détail des appels, noté seulement pendant que la cascade est ouverte | 15 minutes, jusqu'à la requête suivante |
| Échecs de connexion au backend (adresse hachée avec le sel) | 15 minutes, jusqu'au prochain passage de l'entretien |
| Totaux (par page, pays, navigateur…) | Sans limite : ils ne décrivent aucun visiteur |

L'effacement se fait au fil des visites et à chaque consultation des statistiques. Si Helium ne reçoit
plus aucune requête, il attend la suivante. La tâche cron facultative, à copier depuis « Réglages », le garantit
à heure fixe. Elle met aussi à jour la base des pays si elle est installée.
Une fois le sel effacé, un hash ne peut plus être rapproché d'une IP, et un visiteur ne peut pas être
suivi d'un jour à l'autre. Les sauvegardes de la base peuvent conserver un ancien sel : `salts` et
`sessions` sont à en exclure.

### Refus du visiteur

Helium ne tient pas compte des signaux `DNT` et `Global Privacy Control` : il ne reconnaît personne d'un jour
ou d'un site à l'autre, et ne partage aucune donnée. Un bloqueur de contenu suffit à ne pas être compté.

## Développement

```sh
composer install
vendor/bin/phpunit
HELIUM_TEST_DSN='pgsql:host=127.0.0.1;dbname=helium_test' HELIUM_TEST_USER=… HELIUM_TEST_PASSWORD=… vendor/bin/phpunit
php -S localhost:8000 -t public public/index.php
```

Pour changer le schéma, ajoutez un fichier numéroté dans `migrations/` sans modifier les précédents : chacun n'est appliqué qu'une fois.

Avec PostgreSQL, les tests **effacent tout le schéma `public`** de la base désignée.

### Le script

`public/s.js` est servi tel quel, et doit rester sous 1,2 Ko compressé : ses explications sont donc ici.

- `helium()` compte une page vue, `helium('nom')` un événement.
- `clean` retire des paramètres et de l'ancre ce qui ne doit pas quitter le navigateur.
- L'envoi se fait en GET, car des anti-robots d'hébergeurs bloquent les POST venus d'un autre site. `referrerPolicy: 'origin'` permet de reconnaître le site même si sa page masque son référent.
- `status` est le code HTTP de la page, envoyé une seule fois par chargement. Une page d'erreur n'est comptée que si elle contient la balise.
- `click` envoie les liens vers un autre site et les fichiers téléchargés, sans leurs paramètres (`e=2`). Le serveur distingue les deux. Dans un wiki, `Fichier:plan.pdf` est une page, pas un fichier.
- `moved` suit les adresses modifiées sans recharger. `a` dit au serveur ce qui a changé : `q` pour le chemin ou les paramètres, `h` pour l'ancre. Il ignore la visite si le site n'enregistre pas cette partie. Une ancre retirée referme en général un panneau : ce n'est pas une nouvelle page.

## À venir

### Priorité haute

- [ ] Mise à jour guidée, voire automatique, avec sauvegardes
- [ ] Alertes : pic de visites, nouvelle page 404, site ou service muet
- [ ] Mail automatique quand un domaine inconnu envoie des statistiques, un seul par domaine
- [ ] API

### Priorité moyenne

- [ ] Filtre des sites et services par domaine principal, avec tous ses sous-domaines
- [ ] Étiquettes (tags) sur les sites et services
- [ ] Filtre par étiquette
- [ ] Vue de toutes les pages avec leur courbe, filtre par adresse
- [ ] Lien public en lecture seule
- [ ] Interface en anglais
- [ ] Gestion des pages : fusion et suppression
- [ ] Notes sur le graphique
- [ ] Plusieurs utilisateurs

### Priorité basse

- [ ] Double authentification
- [ ] Résumé par e-mail le lundi
- [ ] Statistiques intégrables dans un autre site
- [ ] Compatibilité MySQL
- [ ] Migration complète d'un type de base à l'autre, avec le compte et les réglages. Les sites et leurs totaux passent déjà par la sauvegarde
- [ ] Filtres croisés

## Licence

Helium est distribué sous licence [AGPL-3.0](LICENSE) ou ultérieure. Qui propose une version modifiée en ligne doit en donner le code à ses utilisateurs.
