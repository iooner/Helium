<?php
if ($key !== null) {
    $php = strtr(<<<'PHP'
        // Compte cet appel dans Helium, une fois la réponse envoyée.
        register_shutdown_function(static function (): void {
            foreach (['fastcgi_finish_request', 'litespeed_finish_request'] as $finish) {
                if (function_exists($finish)) {
                    $finish();
                    break;
                }
            }
            // Du user-agent, seuls partent le nom et la version majeure du programme.
            $agent = substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 1024);
            $program = 'Inconnu';
            foreach ([
                '~\(compatible; ([a-z][a-z_-]{0,30})/(\d{1,4})(?!\d)~i',
                '~^Mozilla/.*\b(Edg|EdgA|EdgiOS|OPR|Firefox|FxiOS|Chrome|CriOS|Version)/(\d{1,4})(?!\d)~',
                '~^(?!Mozilla/)([a-z][a-z_-]{0,30}(?: [a-z_-]{1,20}){0,2})/(?:v?(\d{1,4})(?!\d))?~i',
                '~^([a-z][a-z_-]{0,30})$~i',
            ] as $pattern) {
                if (preg_match($pattern, $agent, $match)) {
                    $program = trim($match[1] . ' ' . ($match[2] ?? ''));
                    break;
                }
            }
            // Pays donné par Cloudflare. Sinon, Helium le cherche avec l'IP, puis l'oublie.
            $country = $_SERVER['HTTP_CF_IPCOUNTRY'] ?? '';
            $ip = $country === '' ? $_SERVER['REMOTE_ADDR'] ?? '' : '';
            $curl = curl_init({url} . http_build_query([
                'site' => {site},
                'path' => parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/',
                'program' => $program,
                'country' => $country,
            ]));
            curl_setopt_array($curl, [
                CURLOPT_HTTPHEADER => [{key}, "X-Helium-IP: $ip"],
                CURLOPT_USERAGENT => 'Helium',
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 2,
            ]);
            curl_exec($curl);
        });
        PHP, [
        '{url}' => var_export("$url/call?", true),
        '{site}' => var_export($site['domain'], true),
        '{key}' => var_export("X-Helium-Key: $key", true),
    ]);
    $curl = strtr(<<<'SH'
        curl -fsS -o /dev/null --max-time 5 -G {url} \
          -H {key} \
          -d {site} \
          -d 'program=cron' \
          -d 'path=/'
        SH, [
        '{url}' => escapeshellarg("$url/call"),
        '{key}' => escapeshellarg("X-Helium-Key: $key"),
        '{site}' => escapeshellarg("site=$site[domain]"),
    ]);
}
$called = $site['last_call_at'] === null ? null : $e(Helium\Text::moment($site['last_call_at'], time()));
$live = '';
?>
<main class="stack">
    <?php require __DIR__ . '/domain.php' ?>
    <?php if ($uses['site']): ?>
        <section class="card">
            <div class="title"><h2>Visites</h2><span class="state<?= $hasVisits ? '' : ' off' ?>"><?= $hasVisits ? 'Installé, visites reçues' : 'En attente de la première visite' ?></span></div>
            <p>Collez ce script dans toutes les pages, avant <code>&lt;/head&gt;</code>. Il est le même pour tous vos sites.</p>
            <?= $snippet('script', "<script defer src=\"$url/s.js\"></script>") ?>
            <details>
                <summary>Compter aussi les visiteurs sans JavaScript</summary>
                <p>Facultatif, en plus du script. À coller avant <code>&lt;/body&gt;</code>.</p>
                <?= $snippet('pixel', "<noscript><img src=\"$url/c\" referrerpolicy=\"no-referrer-when-downgrade\" alt=\"\"></noscript>") ?>
            </details>
        </section>
    <?php endif ?>
    <?php if ($key !== null): ?>
        <section class="card swap">
            <div class="title"><h2>Appels</h2><span class="state<?= $called === null ? ' off' : '' ?>"><?= $called === null ? 'En attente du premier appel' : "Installé, dernier appel $called" ?></span></div>
            <p>Choisissez un seul des deux codes, sinon chaque appel compterait double.</p>
            <p><strong>Gardez ce code côté serveur :</strong> il contient la clé secrète du domaine. Ne le mettez ni dans une page publique, ni dans un dépôt public.</p>
            <fieldset class="picks seg">
                <legend>Code</legend>
                <label><input type="radio" name="code" checked autocomplete="off">PHP</label>
                <label><input type="radio" name="code" autocomplete="off">curl</label>
            </fieldset>
            <div class="panes">
                <div>
                    <p>Pour une API, un flux ou un fichier servi par PHP. À coller au début du fichier, juste après <code>&lt;?php</code> et les éventuelles lignes <code>declare</code>, <code>namespace</code> et <code>use</code>. Demande l’extension curl.</p>
                    <?= $snippet('php', $php) ?>
                    <details>
                        <summary>Ce que Helium reçoit</summary>
                        <p>De celui qui appelle, seulement le nom et la version majeure de son programme, tels qu’il les annonce, et son pays si le domaine passe par Cloudflare. Sinon, son adresse IP, qui sert à trouver le pays puis est oubliée. Le user-agent complet n’est jamais transmis.</p>
                        <p>Sur la plupart des hébergements, le code n’attend pas Helium pour répondre. Sinon, il ajoute 2 secondes au plus.</p>
                    </details>
                </div>
                <div>
                    <p>Pour un script, une tâche planifiée ou un autre langage. Chaque exécution compte un appel.</p>
                    <?= $snippet('curl', $curl) ?>
                    <details>
                        <summary>Choisir <code>program</code> et <code>path</code></summary>
                        <p><code>program</code> dit <strong>qui</strong> appelle, par exemple <code>cron</code>. <code>path</code> dit <strong>ce qui</strong> est appelé. C’est un nom libre, qui apparaît dans la liste des adresses :</p>
                        <ul>
                            <li><code>path=/</code> : le service en général ;</li>
                            <li><code>path=/meteo</code> : une route précise ;</li>
                            <li><code>path=/backup-nuit</code> : une tâche planifiée.</li>
                        </ul>
                    </details>
                </div>
            </div>
        </section>
    <?php endif ?>
    <p class="soft">Autre chose à mesurer ? <a href="<?= $siteUrl($site['code'], '/settings') ?>">Changer dans les réglages</a></p>
</main>
