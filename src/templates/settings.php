<?php
/** Attribute of a checkbox. */
$checked = fn(bool $isOn): string => $isOn ? ' checked' : '';
/** Attribute of an option. */
$selected = fn(string $value, string $current): string => $value === $current ? ' selected' : '';

require __DIR__ . '/header.php';
?>
<form action="settings.php" method="post" autocomplete="off">
<input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
<input type="hidden" name="vin" value="<?= e($car['vin']) ?>">
<?php /* The Enter key uses the first button of a form */ ?>
<button type="submit" class="default" name="action" value="save" tabindex="-1" aria-hidden="true"></button>
<?php
$page = 'settings';
$backUrl = carUrl('index.php', $car, $config);
require __DIR__ . '/nav.php';
?>
<article>
<table>
    <tr align="left"><th colspan="2"><?= $lng['Settings'] ?></th></tr>
    <?php require __DIR__ . '/notices.php'; ?>
    <tr><td colspan="2"><hr></td></tr>
    <tr>
        <td><label for="name"><?= $lng['Name'] ?></label>:</td>
        <td><input type="text" id="name" name="name" maxlength="40" value="<?= e($car['name']) ?>"></td>
    </tr>
    <tr>
        <td><?= $lng['VIN for commands'] ?>:</td>
        <td><code>vin=<?= e(shortVin($car, $config)) ?></code></td>
    </tr>
    <?php if (hasSchedule($car)): ?>
    <tr><td colspan="2"><label><input type="checkbox" name="hide_cm"<?= $checked($car['hide_cm']) ?>> <?= $lng['Hide charging schedule'] ?></label></td></tr>
    <?php endif; ?>
    <tr><td colspan="2"><label><input type="checkbox" name="mail_csf"<?= $checked($car['mail_csf']) ?>> <?= $lng['Send mail when charging is finished'] ?></label></td></tr>
    <?php if ($car['exec_csf'] !== ''): ?>
    <tr><td colspan="2"><small><?= $lng['Command'] ?>: <code><?= e($car['exec_csf']) ?></code></small></td></tr>
    <?php endif; ?>
    <tr><td colspan="2"><label><input type="checkbox" name="save_in_db"<?= $checked($car['save_in_db']) ?>> <?= $lng['Save data (CSV)'] ?></label></td></tr>

    <tr><td colspan="2"><hr></td></tr>
    <tr><td colspan="2"><b><?= $lng['Actions at battery level'] ?></b></td></tr>
    <tr>
        <td><label for="notify_bl"><?= $lng['Battery level'] ?></label>:</td>
        <td><input type="number" id="notify_bl" name="notify_bl" min="1" max="99" required value="<?= (int) $car['notify_bl'] ?>"> %</td>
    </tr>
    <tr><td colspan="2"><label><input type="checkbox" name="mail_bl"<?= $checked($car['mail_bl']) ?>> <?= $lng['Send mail'] ?></label></td></tr>
    <?php if (canSwitchSchedule($car)): ?>
    <tr><td colspan="2"><label><input type="checkbox" name="cmon_bl"<?= $checked($car['cmon_bl']) ?>> <?= $lng['Activate charging schedule (stops charging)'] ?></label></td></tr>
    <?php endif; ?>
    <?php if ($car['exec_bl'] !== ''): ?>
    <tr><td colspan="2"><small><?= $lng['Command'] ?>: <code><?= e($car['exec_bl']) ?></code></small></td></tr>
    <?php endif; ?>

    <tr><td colspan="2"><hr></td></tr>
    <tr><td colspan="2"><b>A Better Routeplanner (ABRP)</b></td></tr>
    <tr><td colspan="2"><small><?= $lng['You get the token in ABRP when you set up live data for the car (Generic).'] ?></small></td></tr>
    <tr>
        <td><label for="abrp_token"><?= $lng['ABRP token'] ?></label>:</td>
        <td><input type="text" id="abrp_token" name="abrp_token" value="<?= e($car['abrp_token']) ?>"></td>
    </tr>
    <tr>
        <td><label for="abrp_model"><?= $lng['ABRP model'] ?></label>:</td>
        <td><input type="text" id="abrp_model" name="abrp_model" value="<?= e($car['abrp_model']) ?>"></td>
    </tr>
    <tr class="choice"><td colspan="2"><button type="submit" class="link" name="action" value="models" formnovalidate><?= $lng['Select ABRP model'] ?></button></td></tr>

    <tr><td colspan="2"><hr></td></tr>
    <tr><td colspan="2"><b><?= $lng['All vehicles'] ?></b></td></tr>
    <tr>
        <td><label for="language"><?= $lng['Language'] ?></label>:</td>
        <td><select id="language" name="language">
            <option value=""><?= $lng['Automatic'] ?></option>
            <?php foreach (LANGUAGES as $code => $language): ?>
            <option value="<?= $code ?>"<?= $selected($code, $config['language']) ?>><?= $language ?></option>
            <?php endforeach; ?>
        </select></td>
    </tr>
    <?php if (hasPositions($config)): ?>
    <tr>
        <td><label for="map_provider"><?= $lng['Map'] ?></label>:</td>
        <td><select id="map_provider" name="map_provider">
            <option value="google"<?= $selected('google', $config['map_provider']) ?>>Google Maps</option>
            <option value="osm"<?= $selected('osm', $config['map_provider']) ?>>OpenStreetMap</option>
        </select></td>
    </tr>
    <tr><td colspan="2"><label><input type="checkbox" name="show_weather"<?= $checked($config['show_weather']) ?>> <?= $lng['Show weather (Open-Meteo)'] ?></label></td></tr>
    <tr><td colspan="2"><small><?= sprintf($lng['For this, the position of the vehicle is sent to %s, rounded to about 1 km.'], WEATHER_LINK) ?></small></td></tr>
    <?php endif; ?>
    <tr><td colspan="2"><small><?= $lng['Mails, CSV and ABRP need a cron job that opens index.php?cron regularly. These intervals limit how often it asks Renault.'] ?></small></td></tr>
    <tr>
        <td><label for="cron_ncs"><?= $lng['Interval'] ?></label>:</td>
        <td><input type="number" id="cron_ncs" name="cron_ncs" min="1" max="1440" required value="<?= (int) $config['cron_ncs'] ?>"> <?= $lng['minutes'] ?></td>
    </tr>
    <tr>
        <td><label for="cron_acs"><?= $lng['while charging'] ?></label>:</td>
        <td><input type="number" id="cron_acs" name="cron_acs" min="1" max="1440" required value="<?= (int) $config['cron_acs'] ?>"> <?= $lng['minutes'] ?></td>
    </tr>
    <tr>
        <td><label for="data_dir"><?= $lng['Data folder'] ?></label>:</td>
        <td><input type="text" id="data_dir" name="data_dir" value="<?= e($dataDir) ?>"></td>
    </tr>
    <tr><td colspan="2"><small><?= $lng['The folder can be outside of the web root. Saved data is moved to it. Leave the field empty for the default folder.'] ?></small></td></tr>
    <tr class="choice"><td colspan="2"><button type="submit" name="action" value="save"><?= $lng['Save'] ?></button></td></tr>

    <tr><td colspan="2"><hr></td></tr>
    <tr class="choice"><td colspan="2"><a href="settings.php?page=select"><?= $lng['Select vehicles'] ?></a></td></tr>
    <tr class="choice"><td colspan="2"><button type="submit" class="link" name="action" value="detect" formnovalidate><?= $lng['Detect functions again'] ?></button></td></tr>
    <?php if (is_file(csvPath($car))): ?>
    <tr class="choice"><td colspan="2"><a href="settings.php?page=export&amp;vin=<?= e(urlencode(shortVin($car, $config))) ?>"><?= $lng['Export CSV'] ?></a></td></tr>
    <tr class="choice"><td colspan="2"><a href="settings.php?page=confirm&amp;csv&amp;vin=<?= e(urlencode(shortVin($car, $config))) ?>"><?= $lng['Delete CSV'] ?></a></td></tr>
    <?php endif; ?>
    <tr class="choice"><td colspan="2"><a href="settings.php?page=confirm"><?= $lng['Sign out'] ?></a></td></tr>
</table>
</article>
</form>
<?php require __DIR__ . '/footer.php'; ?>
