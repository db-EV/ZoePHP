<?php
require __DIR__ . '/header.php';
if (isConfigured($config)) {
    $backUrl = 'index.php';
    require __DIR__ . '/nav.php';
}
?>
<form action="settings.php" method="post">
<input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
<article>
<table>
    <tr align="left"><th colspan="2">ZoePHP</th></tr>
    <?php require __DIR__ . '/notices.php'; ?>
    <tr><td colspan="2"><?= $lng['Sign in with your My Renault account.'] ?></td></tr>
    <tr>
        <td><label for="email"><?= $lng['Email'] ?></label>:</td>
        <td><input type="email" id="email" name="email" autocomplete="username" required value="<?= e($email) ?>"></td>
    </tr>
    <tr>
        <td><label for="password"><?= $lng['Password'] ?></label>:</td>
        <td><input type="password" id="password" name="password" autocomplete="current-password" required></td>
    </tr>
    <tr>
        <td><label for="country"><?= $lng['Country of registration'] ?></label>:</td>
        <td><select id="country" name="country">
            <?php foreach (COUNTRIES as $code => $entry): ?>
            <option value="<?= $code ?>"<?= $code === $country ? ' selected' : '' ?>><?= e($entry['name']) ?></option>
            <?php endforeach; ?>
        </select></td>
    </tr>
    <tr class="choice"><td colspan="2"><button type="submit" name="action" value="signin"><?= $lng['Sign in'] ?></button></td></tr>
    <tr><td colspan="2"><small><?= $lng['The password is only used to sign in to Renault and is not saved.'] ?></small></td></tr>
</table>
</article>
</form>
<?php require __DIR__ . '/footer.php'; ?>
