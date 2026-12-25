<?php /* Bascule « Ignorer les pages en erreur », commune à l'accueil et aux statistiques. */ ?>
<form class="errors" method="post">
    <input type="hidden" name="csrf" value="<?= $e($csrf) ?>">
    <button class="toggle" role="switch" name="ignore_errors" value="<?= $ignoresErrors ? '0' : '1' ?>" aria-checked="<?= $ignoresErrors ? 'true' : 'false' ?>">Ignorer les pages en erreur</button>
</form>
