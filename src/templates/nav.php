<?php
/**
 * First row of a page: vehicles or the name of the present one on the left, a
 * symbol on the right.
 *
 * $page      'dashboard' and 'settings' offer all vehicles. The settings switch
 *            with their form to keep its entries.
 * $backUrl   Where the arrow leads. Null on the dashboard, which has a gear instead.
 */
?>
<nav>
<div>
    <?php if ($page === 'history' || $page === 'models'): ?>
    <b><?= e($car['name']) ?></b>
    <?php elseif ($page === 'login'): ?>
    <?php /* The name of the script is the title below */ ?>
    <?php elseif ($page === 'select' || count($config['vehicles']) === 1): ?>
    <b>ZoePHP</b>
    <?php else: ?>
    <?php foreach ($config['vehicles'] as $i => $vehicle): ?>
    <?= $i > 0 ? '|' : '' ?>
    <?php if ($vehicle['vin'] === $car['vin']): ?>
    <b><?= e($vehicle['name']) ?></b>
    <?php elseif ($page === 'settings'): ?>
    <button type="submit" class="link" name="action" value="switch:<?= e($vehicle['vin']) ?>" formnovalidate><?= e($vehicle['name']) ?></button>
    <?php else: ?>
    <a href="<?= carLink('index.php', $vehicle, $config) ?>"><?= e($vehicle['name']) ?></a>
    <?php endif; ?>
    <?php endforeach; ?>
    <?php endif; ?>
</div>
<?php if ($backUrl === null): ?>
<a class="icon" href="<?= carLink('settings.php', $car, $config) ?>" title="<?= $lng['Settings'] ?>" aria-label="<?= $lng['Settings'] ?>"><svg viewBox="0 0 24 24" aria-hidden="true"><path fill-rule="evenodd" d="M10.0 4.7L10.2 1.6L13.8 1.6L14.0 4.7A7.6 7.6 0 0 1 15.7 5.4L18.1 3.3L20.7 5.9L18.6 8.3A7.6 7.6 0 0 1 19.3 10.0L22.4 10.2L22.4 13.8L19.3 14.0A7.6 7.6 0 0 1 18.6 15.7L20.7 18.1L18.1 20.7L15.7 18.6A7.6 7.6 0 0 1 14.0 19.3L13.8 22.4L10.2 22.4L10.0 19.3A7.6 7.6 0 0 1 8.3 18.6L5.9 20.7L3.3 18.1L5.4 15.7A7.6 7.6 0 0 1 4.7 14.0L1.6 13.8L1.6 10.2L4.7 10.0A7.6 7.6 0 0 1 5.4 8.3L3.3 5.9L5.9 3.3L8.3 5.4A7.6 7.6 0 0 1 10.0 4.7ZM12 8.4a3.6 3.6 0 1 0 0 7.2a3.6 3.6 0 1 0 0-7.2Z"/></svg></a>
<?php else: ?>
<a class="icon" href="<?= e($backUrl) ?>" title="<?= $lng['Back'] ?>" aria-label="<?= $lng['Back'] ?>"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M22 10.5H7.4L13.6 4.3L11.5 2.2L1.7 12L11.5 21.8L13.6 19.7L7.4 13.5H22Z"/></svg></a>
<?php endif; ?>
</nav>
