<main class="narrow">
    <h1 class="logo">Helium</h1>
    <?php if ($error): ?><p class="notice error" role="alert"><?= $e($error) ?></p><?php endif ?>
    <form method="post">
        <input type="hidden" name="csrf" value="<?= $e($csrf) ?>">
        <label for="email">E-mail</label>
        <input id="email" name="email" type="email" autocomplete="username" required value="<?= $e($email) ?>">
        <label for="password">Mot de passe</label>
        <input id="password" name="password" type="password" autocomplete="current-password" required>
        <button>Se connecter</button>
    </form>
</main>
