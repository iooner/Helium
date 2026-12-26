<main class="access">
    <h1 class="logo">Installer Helium</h1>
    <p>Créez votre accès. La base de données est déjà prête.</p>
    <?php if ($error): ?><p class="notice error" role="alert"><?= $e($error) ?></p><?php endif ?>
    <form method="post">
        <input type="hidden" name="csrf" value="<?= $e($csrf) ?>">
        <label for="email">E-mail</label>
        <input id="email" name="email" type="email" autocomplete="username" required value="<?= $e($email) ?>">
        <label for="password">Mot de passe</label>
        <input id="password" name="password" type="password" autocomplete="new-password" required
               minlength="<?= Helium\Accounts::MIN_PASSWORD ?>" aria-describedby="hint">
        <small id="hint"><?= Helium\Accounts::MIN_PASSWORD ?> caractères au minimum.</small>
        <button>Installer</button>
    </form>
</main>
