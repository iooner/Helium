<?php
$choices = [
    'site' => ['Les visites de ses pages', 'Pour un site qu’on ouvre dans un navigateur. Un script à coller dans les pages.'],
    'service' => ['Les appels à son serveur', 'Pour une API, un flux ou une tâche planifiée. Un code PHP ou curl côté serveur.'],
];
?>
<main>
    <form class="stack" method="post">
        <?= $hidden() ?>
        <h1>Ajouter un domaine</h1>
        <?php if ($error): ?><p id="error" class="notice error" role="alert"><?= $e($error) ?></p><?php endif ?>
        <label class="field">Domaine
            <input name="domain" value="<?= $e($domain) ?>" placeholder="exemple.fr" autocapitalize="none" autocomplete="off" spellcheck="false" required<?= $error ? ' aria-invalid="true" aria-describedby="error"' : '' ?>>
        </label>
        <fieldset class="group">
            <legend>Que voulez-vous mesurer ?</legend>
            <div class="choices">
                <?php foreach ($choices as $use => [$label, $help]): ?>
                    <label class="choice">
                        <input type="checkbox" name="<?= $use ?>" value="1"<?= in_array($use, $uses, true) ? ' checked' : '' ?>>
                        <span><strong><?= $label ?></strong><small><?= $help ?></small></span>
                    </label>
                <?php endforeach ?>
            </div>
            <small>Vous pourrez changer d’avis dans les réglages du domaine.</small>
        </fieldset>
        <div class="acts">
            <button>Ajouter et installer</button>
            <a class="button quiet" href="<?= $e($base) ?>/">Annuler</a>
        </div>
    </form>
</main>
