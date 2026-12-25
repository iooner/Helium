<?php $count = array_sum(array_map(count(...), $groups)) ?>
<main id="cascade" class="wide cascade" data-rows="<?= $e($base) ?>/cascade/rows">
    <div class="top">
        <h1>Cascade</h1>
        <div class="direct"><span id="state" role="status">En direct</span><span id="rate"></span></div>
        <button id="pause" type="button" class="quiet">Pause</button>
        <button id="open" type="button" class="quiet open" aria-expanded="true" aria-controls="sources"><span>Sites et services : <?= $count ?> sur <?= $count ?></span>
            <svg class="side" viewBox="0 0 24 24" aria-hidden="true"><path d="M3 4h18v16H3zM15 4v16"/></svg>
            <svg class="down" viewBox="0 0 24 24" aria-hidden="true"><path d="M5 9l7 7 7-7"/></svg></button>
    </div>
    <div class="columns">
        <div id="sources">
            <?php foreach ($groups as $name => $domains): ?>
                <section class="group" data-name="<?= $name ?>">
                    <h2><span class="dot<?= $name === 'Services' ? ' call' : '' ?>"></span><?= $name ?><button type="button" data-all aria-label="<?= $name ?> : aucun">Aucun</button></h2>
                    <ul>
                        <?php foreach ($domains as $domain): ?>
                            <li>
                                <label><input type="checkbox" value="<?= $e($domain) ?>" autocomplete="off" checked><span title="<?= $e($domain) ?>"><?= $e($domain) ?></span></label>
                                <b>0</b>
                                <button type="button" data-only aria-label="Afficher seulement <?= $e($domain) ?>">Seul</button>
                            </li>
                        <?php endforeach ?>
                    </ul>
                </section>
            <?php endforeach ?>
        </div>
        <div>
            <div class="stream" hidden>
                <table>
                    <thead><tr><th scope="col">Heure</th><th scope="col">Page</th><th scope="col">Pays</th><th scope="col">Provenance</th><th scope="col">Programme</th></tr></thead>
                    <tbody></tbody>
                </table>
            </div>
            <p id="waiting" class="empty">Chargement…</p>
            <noscript><p class="empty">Cette page demande JavaScript.</p></noscript>
            <p class="note">Passages du jour, sans adresse IP ni identifiant de visiteur. Les appels aux services ne sont notés que pendant que cette page est ouverte, puis effacés après 15 minutes.</p>
        </div>
    </div>
</main>
