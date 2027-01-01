<?php
require __DIR__ . '/header.php';
if (isConfigured($config)) {
    $backUrl = 'settings.php';
    require __DIR__ . '/nav.php';
}
?>
<form action="settings.php" method="post">
<input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
<article>
<table>
    <tr align="left"><th><?= e($pageTitle) ?></th></tr>
    <?php require __DIR__ . '/notices.php'; ?>
    <?php if ($vehicles === []): ?>
    <tr class="choice"><td><a href="settings.php?page=select&amp;reload"><?= $lng['Search again'] ?></a></td></tr>
    <?php else: ?>
    <tr><td><?= $lng['Which vehicles should be shown?'] ?></td></tr>
    <?php foreach ($vehicles as $vehicle): ?>
    <tr class="choice"><td><label>
        <input type="checkbox" name="vins[]" value="<?= e($vehicle['vin']) ?>"<?= isPreselected($vehicle, $config) ? ' checked' : '' ?>>
        <?= e($vehicle['model']) ?>
        <small>(<?= e($vehicle['plate'] ?: $vehicle['vin']) ?><?= $vehicle['electric'] ? '' : ', ' . $lng['no electric car'] ?>)</small>
    </label></td></tr>
    <?php endforeach; ?>
    <?php if (isConfigured($config)): ?>
    <tr><td><small><?= $lng['The saved data of vehicles that are no longer selected is deleted, including the CSV files.'] ?></small></td></tr>
    <?php endif; ?>
    <tr class="choice"><td><button type="submit" name="action" value="select"><?= $lng['Save'] ?></button></td></tr>
    <?php endif; ?>
    <?php if (!isConfigured($config)): ?>
    <tr class="choice"><td><a href="settings.php?page=confirm"><?= $lng['Sign out'] ?></a></td></tr>
    <?php endif; ?>
</table>
</article>
</form>
<?php require __DIR__ . '/footer.php'; ?>
