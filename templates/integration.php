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
?>
<main>
    <h1>Intégration</h1>
    <p>Codes de <strong><?= $e($site['domain']) ?></strong>, <?= $isSite ? $key === null ? 'suivi comme site' : 'suivi comme site et comme service' : 'suivi comme service' ?>.</p>
    <?php if ($isSite): ?>
    <section>
        <h2>Site</h2>
        <?php require __DIR__ . '/snippets.php' ?>
    </section>
    <?php endif ?>
    <?php if ($key !== null): ?>
    <section>
        <h2>Service</h2>
        <p>Pour tout ce que <strong><?= $e($site['domain']) ?></strong> fait sans page HTML. Helium compte des appels, pas des visiteurs.</p>
        <p>Choisissez <strong>PHP ou curl</strong> pour un même service : avec les deux, chaque appel compterait double.</p>
        <p class="notice"><strong>Gardez ces codes côté serveur.</strong> Ils contiennent la clé de ce domaine : ne les mettez ni dans une page publique, ni dans un dépôt public.</p>
        <h3>PHP</h3>
        <p>Pour une API, un flux ou un fichier servi par PHP. À coller au début du fichier, juste après <code>&lt;?php</code> et les éventuelles lignes <code>declare</code>, <code>namespace</code> et <code>use</code>.</p>
        <div class="snippet">
            <code id="php" class="block"><?= $e($php) ?></code>
            <button type="button" data-copy="php">Copier</button>
        </div>
        <p class="note">De celui qui appelle, Helium reçoit seulement le nom et la version majeure de son programme, tels qu’il les annonce, et son pays si le domaine passe par Cloudflare. Sinon, il reçoit son adresse IP, qui sert à trouver le pays puis est oubliée. Le user-agent complet n’est jamais transmis.</p>
        <p class="note">Le code demande l’extension PHP curl. Sur la plupart des hébergements, il n’attend pas Helium pour répondre ; sinon, il ajoute 2 secondes au plus.</p>
        <h3>curl</h3>
        <p>Pour un script, une tâche planifiée ou un autre langage. Chaque exécution compte un appel.</p>
        <div class="snippet">
            <code id="curl" class="block"><?= $e($curl) ?></code>
            <button type="button" data-copy="curl">Copier</button>
        </div>
        <p class="help"><code>program</code> dit <strong>qui</strong> appelle, par exemple <code>cron</code>. <code>path</code> dit <strong>ce qui</strong> est appelé. C’est un nom libre, qui apparaît dans la liste des adresses :</p>
        <ul>
            <li><code>path=/</code> : le service en général ;</li>
            <li><code>path=/meteo</code> : une route précise ;</li>
            <li><code>path=/backup-nuit</code> : une tâche planifiée.</li>
        </ul>
    </section>
    <?php endif ?>
    <a class="button quiet" href="<?= $e("$base/site/" . rawurlencode($site['code'])) ?>">Voir les statistiques</a>
</main>
