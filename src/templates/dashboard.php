<?php
$pageTitle = $car['name'];
$page = 'dashboard';
$backUrl = null;
require __DIR__ . '/header.php';
require __DIR__ . '/nav.php';
?>
<article>
<table>
    <tr class="title" align="left">
        <th><?= e($car['name']) ?></th>
        <td><small><a href="<?= carLink('index.php', $car, $config) ?>"><?= $lng['Update'] ?></a></small></td>
    </tr>

    <?php require __DIR__ . '/notices.php'; ?>
    <?php if ($result['login_expired']): ?>
    <tr><td colspan="2"><?= $lng['Your login has expired.'] ?> <a href="settings.php?page=login"><?= $lng['Sign in again'] ?></a></td></tr>
    <?php endif; ?>

    <tr>
        <td><?= $lng['Mileage'] ?>:</td>
        <td><?= e(withUnit($session['mileage'], 'km')) ?></td>
    </tr>
    <tr>
        <td><?= $lng['Connected'] ?>:</td>
        <td><?= $session['plug_status'] === '' ? UNKNOWN_VALUE : ($session['plug_status'] == 0 ? $lng['No'] : $lng['Yes']) ?></td>
    </tr>
    <tr>
        <td><?= $lng['Charging'] ?>:</td>
        <td><?= $session['charging_status'] === '' ? UNKNOWN_VALUE : ($session['charging_status'] == 1 ? $lng['Yes'] : $lng['No']) ?></td>
    </tr>
    <?php if ($session['charging_status'] == 1): ?>
    <tr>
        <td><?= $lng['Ready'] ?>:</td>
        <td><?= e($readyTime) ?></td>
    </tr>
    <?php if ($session['reports_watts'] && (float) $session['charging_power'] > 0): ?>
    <tr>
        <td><?= $lng['Power'] ?>:</td>
        <td><?= e(withUnit($session['charging_power'], 'kW')) ?></td>
    </tr>
    <?php endif; ?>
    <?php endif; ?>

    <?php if (showsSchedule($car)): ?>
    <tr>
        <td><?= $lng['Charging schedule'] ?>:</td>
        <td><?php $cm = (string) $session['charge_mode'];
            if ($cm === '' || $cm === 'n/a') {
                echo UNKNOWN_VALUE;   // Without a present state, nothing is claimed about it
            } else {
                echo str_starts_with($cm, 'always') ? $lng['Inactive'] : $lng['Active'];
            } ?></td>
    </tr>
    <?php endif; ?>

    <tr>
        <td><?= $lng['Battery level'] ?>:</td>
        <td><?= e(withUnit($session['battery_level'], '%')) ?></td>
    </tr>

    <tr>
        <td><?= $lng['Range'] ?>:</td>
        <td><?= e(withUnit($session['range_km'], 'km')) ?></td>
    </tr>

    <tr>
        <td><?= $lng['Status update'] ?>:</td>
        <td><?= e(trim($session['status_date'] . ' ' . $session['status_time']) ?: UNKNOWN_VALUE) ?></td>
    </tr>

    <?php if ($session['temperature'] !== '' || $session['weather_failed']): ?>
    <tr>
        <td class="label"><?= sprintf($lng['%s weather'], WEATHER_LINK) ?>:</td>
        <?php if ($session['weather_failed']): ?>
        <td><?= UNKNOWN_VALUE ?> (<?= $lng['Open-Meteo does not answer'] ?>)</td>
        <?php else: ?>
        <td><?= e(withUnit($session['temperature'], '°C')) ?> (<?= e(weatherText($session['weather_code'], $lng) ?: UNKNOWN_VALUE) ?>)</td>
        <?php endif; ?>
    </tr>
    <?php endif; ?>

    <?php if ($session['gps_lat'] !== ''): ?>
    <?php $lat = e((string) $session['gps_lat']); $lon = e((string) $session['gps_lon']); ?>
    <tr>
        <td><?= $lng['Car position'] ?>:</td>
        <td>
        <?php if ($config['map_provider'] === 'osm'): ?>
            <a href="https://www.openstreetmap.org/?mlat=<?= $lat ?>&amp;mlon=<?= $lon ?>&amp;zoom=17" target="_blank" rel="noopener noreferrer">OpenStreetMap</a>
        <?php else: ?>
            <a href="https://www.google.com/maps/place/<?= $lat ?>,<?= $lon ?>" target="_blank" rel="noopener noreferrer">Google Maps</a>
        <?php endif; ?>
        </td>
    </tr>
    <tr>
        <td><?= $lng['Position update'] ?>:</td>
        <td><?= e((string) $session['gps_date']) ?> <?= e((string) $session['gps_time']) ?></td>
    </tr>
    <?php endif; ?>

    <?php if ($car['features']['hvac'] !== false): ?>
    <tr class="choice"><td colspan="2"><a href="<?= carLink('index.php', $car, $config, 'acnow') ?>"><?= $lng['Start preconditioning'] ?></a></td></tr>
    <?php endif; ?>

    <?php if (!$car['hide_cm'] && canSwitchSchedule($car)): ?>
    <tr class="choice"><td colspan="2"><?= $lng['Charging schedule'] ?>: <a class="switch" href="<?= carLink('index.php', $car, $config, 'cmon') ?>"><?= $lng['on'] ?></a> | <a class="switch" href="<?= carLink('index.php', $car, $config, 'cmoff') ?>"><?= $lng['off'] ?></a></td></tr>
    <?php endif; ?>
    <?php if ($car['features']['charge_start'] !== ''): ?>
    <tr class="choice"><td colspan="2"><a href="<?= carLink('index.php', $car, $config, 'chargenow') ?>"><?= $lng['Start charging'] ?></a></td></tr>
    <?php endif; ?>

    <?php if ($car['features']['history'] !== false): ?>
    <tr class="choice"><td colspan="2"><a href="<?= carLink('history.php', $car, $config) ?>"><?= $lng['Charging history'] ?></a></td></tr>
    <?php endif; ?>
</table>
</article>
<?php require __DIR__ . '/footer.php'; ?>
