<?php $count = count($domains) ?>
<main id="cascade" class="stack" data-rows="<?= $e($base) ?>/cascade/rows">
    <div class="title">
        <h1>Cascade</h1>
        <div class="state"><span id="state" role="status">En direct</span><span id="rate"></span></div>
        <div class="acts">
            <button id="pause" type="button" class="quiet">Pause</button>
            <button id="open" type="button" class="quiet" aria-expanded="true" aria-controls="sources"><span>Domaines : <?= $count ?> sur <?= $count ?></span><?= $icon('panel') ?></button>
        </div>
    </div>
    <div class="columns">
        <div id="sources">
            <fieldset id="kinds" class="picks seg">
                <legend>Type de passage</legend>
                <label><input type="radio" name="kind" value="" autocomplete="off" checked>Tout</label>
                <label><input type="radio" name="kind" value="visit" autocomplete="off"><span class="dot"></span>Visites</label>
                <label><input type="radio" name="kind" value="call" autocomplete="off"><span class="dot call"></span>Appels</label>
            </fieldset>
            <ul>
                <?php foreach ($domains as $domain): ?>
                    <li>
                        <label><input type="checkbox" value="<?= $e($domain) ?>" autocomplete="off" checked><span title="<?= $e($domain) ?>"><?= $e($domain) ?></span></label>
                        <b>0</b>
                        <button type="button" data-only aria-label="Afficher seulement <?= $e($domain) ?>">Seul</button>
                    </li>
                <?php endforeach ?>
            </ul>
        </div>
        <div>
            <div class="stream" hidden>
                <table>
                    <thead><tr><th scope="col">Heure</th><th scope="col">Page</th><th scope="col">Pays</th><th scope="col">Provenance</th><th scope="col">Programme</th></tr></thead>
                    <tbody></tbody>
                </table>
            </div>
            <p id="waiting" class="soft">Chargement…</p>
            <noscript><p class="soft">Cette page demande JavaScript.</p></noscript>
            <small>Passages du jour, sans adresse IP ni identifiant de visiteur. Les appels ne sont notés que pendant que cette page est ouverte, puis effacés après 15 minutes.</small>
        </div>
    </div>
</main>
