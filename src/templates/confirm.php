<?php require __DIR__ . '/header.php'; ?>
<form action="settings.php" method="post">
<input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
<input type="hidden" name="vin" value="<?= e($car['vin'] ?? '') ?>">
<article>
<table>
    <?php if ($isSignOut): ?>
    <tr align="left"><th><?= $lng['Sign out'] ?></th></tr>
    <tr><td><?= $lng['Sign out and delete all data saved by this script, including the CSV files?'] ?></td></tr>
    <tr class="choice"><td><button type="submit" name="action" value="signout"><?= $lng['Sign out'] ?></button></td></tr>
    <?php else: ?>
    <tr align="left"><th><?= e($car['name']) ?></th></tr>
    <tr><td><?= $lng['Delete the saved data of this vehicle?'] ?></td></tr>
    <tr class="choice"><td><button type="submit" name="action" value="deletecsv"><?= $lng['Delete'] ?></button></td></tr>
    <?php endif; ?>
    <tr class="choice"><td><a href="settings.php"><?= $lng['Cancel'] ?></a></td></tr>
</table>
</article>
</form>
<?php require __DIR__ . '/footer.php'; ?>
