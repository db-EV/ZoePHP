<?php
$backUrl = settingsUrl($car, $config, true);
require __DIR__ . '/header.php';
require __DIR__ . '/nav.php';
?>
<form action="settings.php" method="post">
<input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
<input type="hidden" name="vin" value="<?= e($car['vin']) ?>">
<article>
<table>
    <tr align="left"><th><?= e($pageTitle) ?></th></tr>
    <?php require __DIR__ . '/notices.php'; ?>
    <?php if ($models !== []): ?>
    <tr><td><?= $lng['Pick the variant with the same battery and motor as in ABRP.'] ?></td></tr>
    <?php endif; ?>
    <?php if ($capacity > 0): ?>
    <tr><td><?= $lng['Estimated battery size of your car'] ?>: <?= $capacity ?> kWh</td></tr>
    <?php endif; ?>
    <?php foreach ($models as $code => $label): ?>
    <tr class="choice"><td>
        <button type="submit" class="link" name="action" value="model:<?= e((string) $code) ?>"><?= e($label) ?></button><?= (string) $code === $current ? ' ✓' : '' ?><br>
        <small><?= e((string) $code) ?></small>
    </td></tr>
    <?php endforeach; ?>
</table>
</article>
</form>
<?php require __DIR__ . '/footer.php'; ?>
