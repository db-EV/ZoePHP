<?php require __DIR__ . '/header.php'; ?>
<form action="settings.php" method="post" autocomplete="off">
<input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
<article>
<table>
    <tr align="left"><th colspan="2"><?= e($pageTitle) ?></th></tr>
    <?php require __DIR__ . '/notices.php'; ?>
    <?php if (isset($pending['phv_token'])): ?>
    <tr><td colspan="2"><?= $lng['Renault has sent a code to'] ?> <?= e($pending['emails'][$pending['email_id']]) ?></td></tr>
    <tr>
        <td><label for="code"><?= $lng['Code'] ?></label>:</td>
        <td><input type="text" id="code" name="code" inputmode="numeric" autocomplete="one-time-code" required autofocus></td>
    </tr>
    <tr class="choice"><td colspan="2"><button type="submit" name="action" value="code"><?= $lng['Confirm'] ?></button></td></tr>
    <tr class="choice"><td colspan="2"><button type="submit" class="link" name="action" value="sendcode:<?= e($pending['email_id']) ?>" formnovalidate><?= $lng['Send a new code'] ?></button></td></tr>
    <?php elseif ($pending['emails'] === []): ?>
    <tr><td colspan="2"><?= $lng['Renault requires a second step that this script does not know yet.'] ?></td></tr>
    <?php else: ?>
    <tr><td colspan="2"><?= $lng['Renault sends you a code by email. Where should it go?'] ?></td></tr>
    <?php foreach ($pending['emails'] as $id => $address): ?>
    <tr class="choice"><td colspan="2"><button type="submit" class="link" name="action" value="sendcode:<?= e((string) $id) ?>"><?= e($address) ?></button></td></tr>
    <?php endforeach; ?>
    <?php endif; ?>
    <tr class="choice"><td colspan="2"><a href="settings.php?page=login"><?= $lng['Cancel'] ?></a></td></tr>
</table>
</article>
</form>
<?php require __DIR__ . '/footer.php'; ?>
