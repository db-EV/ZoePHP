<?php
/**
 * Configuration of the dashboard: defaults, storage and changes.
 *
 * Written by settings.php and, for a single value, by saveFeature(). Nobody has
 * to edit it by hand.
 */

/** Countries served by Renault's European servers, with their time zones. */
const COUNTRIES = [
    'BE' => ['name' => 'België / Belgique', 'timezone' => 'Europe/Brussels'],
    'BG' => ['name' => 'България',          'timezone' => 'Europe/Sofia'],
    'CZ' => ['name' => 'Česko',             'timezone' => 'Europe/Prague'],
    'DK' => ['name' => 'Danmark',           'timezone' => 'Europe/Copenhagen'],
    'DE' => ['name' => 'Deutschland',       'timezone' => 'Europe/Berlin'],
    'ES' => ['name' => 'España',            'timezone' => 'Europe/Madrid'],
    'FR' => ['name' => 'France',            'timezone' => 'Europe/Paris'],
    'HR' => ['name' => 'Hrvatska',          'timezone' => 'Europe/Zagreb'],
    'IE' => ['name' => 'Ireland',           'timezone' => 'Europe/Dublin'],
    'IT' => ['name' => 'Italia',            'timezone' => 'Europe/Rome'],
    'LU' => ['name' => 'Luxembourg',        'timezone' => 'Europe/Luxembourg'],
    'HU' => ['name' => 'Magyarország',      'timezone' => 'Europe/Budapest'],
    'NL' => ['name' => 'Nederland',         'timezone' => 'Europe/Amsterdam'],
    'NO' => ['name' => 'Norge',             'timezone' => 'Europe/Oslo'],
    'AT' => ['name' => 'Österreich',        'timezone' => 'Europe/Vienna'],
    'PL' => ['name' => 'Polska',            'timezone' => 'Europe/Warsaw'],
    'PT' => ['name' => 'Portugal',          'timezone' => 'Europe/Lisbon'],
    'RO' => ['name' => 'România',           'timezone' => 'Europe/Bucharest'],
    'CH' => ['name' => 'Schweiz / Suisse',  'timezone' => 'Europe/Zurich'],
    'SI' => ['name' => 'Slovenija',         'timezone' => 'Europe/Ljubljana'],
    'SK' => ['name' => 'Slovensko',         'timezone' => 'Europe/Bratislava'],
    'FI' => ['name' => 'Suomi',             'timezone' => 'Europe/Helsinki'],
    'SE' => ['name' => 'Sverige',           'timezone' => 'Europe/Stockholm'],
    'GB' => ['name' => 'United Kingdom',    'timezone' => 'Europe/London'],
];

/** Number of characters that are at least needed to name a vehicle by the end of its VIN. */
const SHORT_VIN_LENGTH = 6;

/** Languages offered in the settings. The key is the name of the file in lng/. */
const LANGUAGES = [
    'EN' => 'English',
    'DE' => 'Deutsch',
    'ES' => 'Español',
    'FR' => 'Français',
    'IT' => 'Italiano',
    'SE' => 'Svenska',
];


// ─── Defaults ───────────────────────────────────────────────────────

/**
 * Account and settings shared by all vehicles.
 * The Renault password is deliberately not part of it.
 */
function configDefaults(): array
{
    return [
        'email'           => '',
        'country'         => '',
        'login_token'     => '',   // Replaces the password after signing in
        'person_id'       => '',
        'gmid'            => '',   // gmid and ucid identify this installation, so that
        'ucid'            => '',   // Renault does not ask for a code at every login
        'language'        => '',   // Empty: derived from the country
        'map_provider'    => 'google',
        'show_weather'    => false,   // Sends the position to Open-Meteo
        'cron_ncs'        => 60,   // Minutes between two requests when NOT charging
        'cron_acs'        => 15,   // Minutes between two requests when charging
        'vehicles'        => [],
    ];
}

/**
 * One vehicle: identity, settings and what it can do.
 */
function vehicleDefaults(): array
{
    return [
        'vin'        => '',
        'account_id' => '',
        'model'      => '',
        'plate'      => '',
        'name'       => '',
        'hide_cm'    => false,
        'save_in_db' => false,
        'notify_bl'  => 80,
        'mail_bl'    => false,
        'cmon_bl'    => false,
        'exec_bl'    => '',
        'mail_csf'   => false,
        'exec_csf'   => '',
        'abrp_token' => '',
        'abrp_model' => '',
        'features'   => featureDefaults(),
    ];
}

/**
 * Abilities of a vehicle, see detectFeatures(). null = not known yet.
 */
function featureDefaults(): array
{
    return [
        'schedule' => null,   // Key of SCHEDULE_SOURCES, '' = not supported
        'location' => null,   // true / false
        'history'  => null,   // true / false

        // Found out when the user sends the command for the first time
        'charge_start'    => null,   // One of CHARGE_START_WAYS, '' = not supported
        'hvac'            => null,   // true / false
        'schedule_switch' => null,   // true / false
    ];
}


// ─── Storage ────────────────────────────────────────────────────────

/** Folder for the data, unless the user has chosen another one. */
const DEFAULT_DATA_DIR = __DIR__ . '/data';

/** Remembers the folder that the user has chosen. It cannot be inside of that folder. */
const DATA_DIR_FILE = __DIR__ . '/data-path.php';

/** Everything that the script saves in the folder. Other files there are never touched. */
const DATA_FILES = '/^((config|token|pause)\.php|session-[\w-]+\.(php|lock)|database-[\w-]+\.csv\.php|.+\.tmp\.php)$/';

/**
 * Folder of all files written by the script. Created when it is first needed.
 */
function dataDir(): string
{
    $dir = privateFileRead(DATA_DIR_FILE)['path'] ?? DEFAULT_DATA_DIR;
    if (!is_dir($dir) && @mkdir($dir, 0700)) {
        denyWebAccess($dir);
    }
    return $dir;
}

/**
 * Tell the user which folder needs write permissions.
 */
function notWritableNotice(array $lng): string
{
    $dir = is_dir(dataDir()) ? dataDir() : dirname(dataDir());
    return $lng['The script cannot save anything. Please make this folder writable:'] . ' ' . $dir;
}

/**
 * Additional protection for Apache.
 */
function denyWebAccess(string $dir): void
{
    @file_put_contents($dir . '/.htaccess', "Require all denied\n");
}

/**
 * @return string[]   Names of all files that the script has saved
 */
function dataFiles(): array
{
    return array_values(preg_grep(DATA_FILES, @scandir(dataDir()) ?: []));
}

/**
 * Move all saved data to another folder.
 *
 * It has to be empty: that way no files of others get mixed up with it, and it
 * cannot be the folder of a website that denyWebAccess() would switch off.
 * If something fails, everything stays as it was.
 *
 * @param string $path   Full path, empty for the default folder
 * @return bool          False if the folder cannot be used
 */
function moveDataDir(string $path, array $config): bool
{
    $path = $path === '' ? DEFAULT_DATA_DIR : $path;
    if (!preg_match('~^(/|\\\\\\\\|[A-Za-z]:[\\\\/])[^\x00-\x1f]*$~', $path)) {
        return false;
    }

    $isNew = !@is_dir($path);
    if ($isNew && !@mkdir($path, 0700)) {
        return false;
    }
    $source = realpath(dataDir());
    $target = realpath($path);
    if ($target !== false && $target === $source) {
        return true;
    }

    // A cron job must not write to the old folder in the meantime
    $locks = array_map('lockVehicle', $config['vehicles']);
    $files = dataFiles();

    $present = $target !== false ? @scandir($target) : false;
    $isEmpty = $present !== false && array_diff($present, ['.', '..', '.htaccess']) === [];
    if (!$isEmpty || !copyFiles($files, $source, $target) || !saveDataDir($target)) {
        if ($isEmpty) {
            deleteFiles($files, $target);
        }
        if ($isNew) {
            @rmdir($path);
        }
        return false;
    }

    denyWebAccess($target);
    deleteFiles($files, $source);
    return true;
}

/**
 * @param string[] $files   File names
 * @return bool             False if one of them could not be copied
 */
function copyFiles(array $files, string $source, string $target): bool
{
    foreach ($files as $file) {
        $from = $source . '/' . $file;
        $to   = $target . '/' . $file;
        if (!@copy($from, $to) || filesize($to) !== filesize($from)) {
            return false;
        }
        protectFile($to);
    }
    return true;
}

/**
 * @param string[] $files   File names
 */
function deleteFiles(array $files, string $dir): void
{
    foreach ($files as $file) {
        @unlink($dir . '/' . $file);
    }
}

function saveDataDir(string $dir): bool
{
    if ($dir === realpath(DEFAULT_DATA_DIR)) {
        return !is_file(DATA_DIR_FILE) || @unlink(DATA_DIR_FILE);
    }
    return privateFileWrite(DATA_DIR_FILE, ['path' => $dir]);
}

function configPath(): string
{
    return dataDir() . '/config.php';
}

function tokenPath(): string
{
    return dataDir() . '/token.php';
}

function pausePath(): string
{
    return dataDir() . '/pause.php';
}

function sessionPath(array $car): string
{
    return dataDir() . '/session-' . fileSafe($car['vin']) . '.php';
}

function lockPath(array $car): string
{
    return dataDir() . '/session-' . fileSafe($car['vin']) . '.lock';
}

function csvPath(array $car): string
{
    return dataDir() . '/database-' . fileSafe($car['vin']) . '.csv.php';
}

/**
 * Delete the saved data of vehicles that are no longer part of the configuration.
 *
 * @param array $before   Configuration with the previous vehicles
 */
function deleteRemovedVehicles(array $before, array $config): void
{
    $vins = array_column($config['vehicles'], 'vin');
    foreach ($before['vehicles'] as $car) {
        if (!in_array($car['vin'], $vins, true)) {
            foreach ([sessionPath($car), csvPath($car), lockPath($car)] as $path) {
                @unlink($path);
            }
        }
    }
}

function configLoad(): array
{
    $stored = privateFileRead(configPath());
    if ($stored === null) {
        return configDefaults();
    }

    $config = array_merge(configDefaults(), $stored);
    foreach ($config['vehicles'] as $i => $car) {
        $car = array_merge(vehicleDefaults(), $car);
        $car['features'] = array_merge(featureDefaults(), $car['features']);
        $config['vehicles'][$i] = $car;
    }
    return $config;
}

function configSave(array $config): bool
{
    return privateFileWrite(configPath(), $config);
}

/**
 * True as soon as the dashboard can be shown.
 */
function isConfigured(array $config): bool
{
    return $config['login_token'] !== '' && $config['vehicles'] !== [];
}


// ─── Reading Values ─────────────────────────────────────────────────

/**
 * Find a vehicle by its VIN or by the end of it, see shortVin(). An ending that
 * fits several vehicles is not accepted. Without a VIN, the first one is meant.
 */
function findVehicle(array $config, string $vin = ''): ?array
{
    if ($vin === '') {
        return $config['vehicles'][0] ?? null;
    }
    foreach ($config['vehicles'] as $car) {
        if ($car['vin'] === $vin) {
            return $car;
        }
    }

    if (strlen($vin) < SHORT_VIN_LENGTH) {
        return null;
    }
    $matches = array_filter(
        $config['vehicles'],
        fn(array $car): bool => str_ends_with(strtoupper($car['vin']), strtoupper($vin))
    );
    return count($matches) === 1 ? reset($matches) : null;
}

/**
 * Shortest ending of the VIN that only fits this vehicle.
 */
function shortVin(array $car, array $config): string
{
    $length = SHORT_VIN_LENGTH;
    while ($length < strlen($car['vin']) && findVehicle($config, substr($car['vin'], -$length)) === null) {
        $length++;
    }
    return substr($car['vin'], -$length);
}

function configTimezone(array $config): string
{
    return COUNTRIES[$config['country']]['timezone'] ?? 'Europe/London';
}

/**
 * Name of the language file: as selected, otherwise by country, and by the
 * browser as long as the country is not known.
 */
function languageCode(array $config): string
{
    if (isset(LANGUAGES[$config['language']])) {
        return $config['language'];
    }
    if ($config['country'] !== '') {
        $byCountry = ['DE' => 'DE', 'AT' => 'AT', 'CH' => 'DE', 'ES' => 'ES', 'FR' => 'FR', 'IT' => 'IT', 'SE' => 'SE'];
        return $byCountry[$config['country']] ?? 'EN';
    }
    $byBrowser = ['de' => 'DE', 'es' => 'ES', 'fr' => 'FR', 'it' => 'IT', 'sv' => 'SE'];
    return $byBrowser[strtolower(substr($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '', 0, 2))] ?? 'EN';
}

/**
 * Whether the vehicle has a charging schedule, as far as this is known.
 */
function hasSchedule(array $car): bool
{
    return $car['features']['schedule'] !== '';
}

/**
 * Whether the state of the charging schedule is shown, and therefore requested.
 */
function showsSchedule(array $car): bool
{
    return hasSchedule($car) && !$car['hide_cm'];
}

/**
 * Whether the charging schedule can be switched, until Renault refuses to.
 */
function canSwitchSchedule(array $car): bool
{
    return hasSchedule($car) && $car['features']['schedule_switch'] !== false;
}

/**
 * True if at least one vehicle has reported its position. Map and weather are
 * useless otherwise.
 */
function hasPositions(array $config): bool
{
    foreach ($config['vehicles'] as $car) {
        if (sessionLoad(sessionPath($car))['gps_lat'] !== '') {
            return true;
        }
    }
    return false;
}


// ─── Changing Values ────────────────────────────────────────────────

/**
 * Take over the selected vehicles. Vehicles that were already there keep their
 * settings and their place, because the first one is the default for commands.
 *
 * @param array $selected   Vehicles as returned by fetchVehicles()
 */
function selectVehicles(array $config, array $selected): array
{
    $selected = array_column($selected, null, 'vin');
    $vehicles = [];

    foreach ($config['vehicles'] as $car) {
        $found = $selected[$car['vin']] ?? null;
        if ($found !== null) {
            $vehicles[] = array_merge($car, [
                'account_id' => $found['account_id'],
                'model'      => $found['model'],
                'plate'      => $found['plate'],
            ]);
            unset($selected[$car['vin']]);
        }
    }

    foreach ($selected as $found) {
        unset($found['electric']);
        $vehicles[] = array_merge(vehicleDefaults(), $found, ['name' => $found['model']]);
    }

    $config['vehicles'] = $vehicles;
    return $config;
}

/**
 * Take over the form of the settings page for one vehicle and the common part.
 * Invalid numbers are ignored. Fields that the page has not offered keep their
 * value.
 */
function applySettings(array $config, string $vin, array $form): array
{
    foreach ($config['vehicles'] as $i => $car) {
        if ($car['vin'] !== $vin) {
            continue;
        }
        $name = formText($form, 'name');
        $car['name']       = $name !== '' ? $name : $car['model'];
        $car['save_in_db'] = isset($form['save_in_db']);
        $car['mail_csf']   = isset($form['mail_csf']);
        $car['mail_bl']    = isset($form['mail_bl']);
        $car['notify_bl']  = formNumber($form, 'notify_bl', 1, 99, $car['notify_bl']);
        $car['abrp_token'] = formText($form, 'abrp_token');
        $car['abrp_model'] = formText($form, 'abrp_model');
        if (hasSchedule($car)) {
            $car['hide_cm'] = isset($form['hide_cm']);
        }
        if (canSwitchSchedule($car)) {
            $car['cmon_bl'] = isset($form['cmon_bl']);
        }
        $config['vehicles'][$i] = $car;
    }

    $language = formText($form, 'language');
    $config['language'] = isset(LANGUAGES[$language]) ? $language : '';
    $config['cron_ncs'] = formNumber($form, 'cron_ncs', 1, 1440, $config['cron_ncs']);
    $config['cron_acs'] = formNumber($form, 'cron_acs', 1, 1440, $config['cron_acs']);
    if (isset($form['map_provider'])) {
        $config['map_provider'] = $form['map_provider'] === 'osm' ? 'osm' : 'google';
        $config['show_weather'] = isset($form['show_weather']);
    }
    return $config;
}

/**
 * Remember a function that was found out outside of the settings. The
 * configuration is loaded again to keep changes made in the meantime.
 */
function saveFeature(string $vin, string $feature, string|bool $value): void
{
    $config = configLoad();
    foreach ($config['vehicles'] as $i => $car) {
        if ($car['vin'] === $vin) {
            $config['vehicles'][$i]['features'][$feature] = $value;
            configSave($config);
        }
    }
}

function formText(array $form, string $key): string
{
    return is_string($form[$key] ?? null) ? trim($form[$key]) : '';
}

function formNumber(array $form, string $key, int $min, int $max, int $default): int
{
    $value = filter_var($form[$key] ?? null, FILTER_VALIDATE_INT, [
        'options' => ['min_range' => $min, 'max_range' => $max],
    ]);
    return $value === false ? $default : $value;
}
