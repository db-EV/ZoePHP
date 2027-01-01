<?php
$pageTitle = $car['name'];
$page = 'history';
$backUrl = carUrl('index.php', $car, $config);
require __DIR__ . '/header.php';
require __DIR__ . '/nav.php';
?>
<article>
<table>
    <tr align="left"><th colspan="2"><?= $lng['Charging history'] ?></th></tr>
    <?php require __DIR__ . '/notices.php'; ?>
    <tr><td colspan="2"><hr></td></tr>

    <?php foreach ($charges as $charge): ?>
    <tr>
        <td><?= $lng['Start'] ?>:</td>
        <td><?= e($charge['start_date']) ?> <?= e($charge['start_time']) ?></td>
    </tr>
    <tr>
        <td><?= $lng['Charging'] ?>:</td>
        <td><?= e((string) $charge['energy']) ?> kWh <?= $lng['in'] ?> <?= (int) $charge['duration_min'] ?> <?= $lng['minutes'] ?></td>
    </tr>
    <?php if ($charge['duration_min'] > 0): ?>
    <tr>
        <td><?= $lng['AverageChargingPower'] ?>:</td>
        <td><?= e((string) $charge['avg_power']) ?> kW</td>
    </tr>
    <?php endif; ?>
    <tr>
        <td><?= $lng['Status'] ?>:</td>
        <td><?= e($charge['end_status']) ?> <?= $lng['at'] ?> <?= e($charge['end_date']) ?> <?= e($charge['end_time']) ?></td>
    </tr>
    <tr><td colspan="2"><hr></td></tr>
    <?php endforeach; ?>
</table>
</article>
<?php require __DIR__ . '/footer.php'; ?>
