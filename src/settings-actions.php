<?php
/**
 * Functions behind the forms of settings.php.
 */

/** The list of vehicles is kept for this time, to avoid needless requests. */
const VEHICLE_LIST_SECONDS = 600;

/** Cookie with the key for the password of a login that waits for the code. */
const TWO_FACTOR_COOKIE = 'zoephp_tfa';


// ─── Addresses ────────────────────────────────────────────────

/**
 * Leave a message for the next page and return its address.
 */
function pageWithNotice(string $url, string $notice): string
{
    $_SESSION['notices'] = [$notice];
    return $url;
}

/**
 * Address of the settings page of a vehicle.
 */
function settingsUrl(array $car, array $config, bool $keepDrafts = false): string
{
    return 'settings.php?vin=' . urlencode(shortVin($car, $config)) . ($keepDrafts ? '&draft' : '');
}

/**
 * Country of the browser's language, for example SE for "sv-SE".
 */
function browserCountry(): string
{
    preg_match('/[a-z]{2}-([A-Z]{2})/', $_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '', $match);
    return isset(COUNTRIES[$match[1] ?? '']) ? $match[1] : 'GB';
}


// ─── Dispatcher ─────────────────────────────────────────────────────

/**
 * Carry out the action of a form. The buttons send "action" or "action:argument".
 *
 * @return string   Address of the next page
 */
function handleAction(array $config, array $form, array $lng): string
{
    [$action, $argument] = explode(':', formText($form, 'action'), 2) + ['', ''];

    // Possible without being signed in
    switch ($action) {
        case 'signin':
            return signIn($config, $form, $lng);
        case 'sendcode':
            return sendCode($config, $argument, $lng);
        case 'code':
            return checkCode($config, formText($form, 'code'), $lng);
    }

    if ($config['login_token'] === '') {
        return 'settings.php';
    }
    switch ($action) {
        case 'select':
            return saveSelection($config, $form, $lng);
        case 'signout':
            return signOut();
    }

    // Everything else belongs to a vehicle
    $car = findVehicle($config, formText($form, 'vin'));
    if (!isConfigured($config) || $car === null) {
        return 'settings.php';
    }
    switch ($action) {
        case 'save':
            return saveSettings($config, $car, $form, $lng);
        case 'switch':
            keepDraft($car, $form);
            return settingsUrl(findVehicle($config, $argument) ?? $car, $config, true);
        case 'models':
            keepDraft($car, $form);
            return 'settings.php?page=models&vin=' . urlencode(shortVin($car, $config));
        case 'model':
            if (isset($_SESSION['drafts'][$car['vin']])) {
                $_SESSION['drafts'][$car['vin']]['abrp_model'] = $argument;
            }
            return settingsUrl($car, $config, true);
        case 'detect':
            keepDraft($car, $form);
            return detectAgain($config, $car, $lng);
        case 'deletecsv':
            if (is_file(csvPath($car))) {
                unlink(csvPath($car));
            }
            return pageWithNotice(settingsUrl($car, $config), $lng['The saved data has been deleted.']);
        default:
            return settingsUrl($car, $config);
    }
}


// ─── Signing In ─────────────────────────────────────────────────────

function signIn(array $config, array $form, array $lng): string
{
    $email    = formText($form, 'email');
    $password = is_string($form['password'] ?? null) ? $form['password'] : '';
    $country  = formText($form, 'country');
    if (!isset(COUNTRIES[$country])) {
        return 'settings.php?page=login';
    }

    // Fill in the form again if something goes wrong
    $_SESSION['login'] = ['email' => $email, 'country' => $country];

    try {
        $account = ['country' => $country] + $config;
        $login   = accountLogin($account, $email, $password);
        if (!isset($login['reg_token'])) {
            return finishLogin($config, $email, $country, $login, $lng);
        }

        $_SESSION['tfa'] = [
            'email'     => $email,
            'country'   => $country,
            'password'  => hidePassword($password),
            'reg_token' => $login['reg_token'],
        ];
        return startTwoFactor($config, $account, $lng);
    } catch (RuntimeException $e) {
        return pageWithNotice('settings.php?page=login', explainError($e, $config, $lng));
    }
}

/**
 * Ask Renault for the addresses that can receive a code. A single one is used
 * right away.
 *
 * @throws RuntimeException if Renault refuses
 */
function startTwoFactor(array $config, array $account, array $lng): string
{
    $isKnown = $account['gmid'] !== '';
    if (!$isKnown) {
        [$config, $account] = saveNewDevice($config, $account);
    }

    $regToken = $_SESSION['tfa']['reg_token'];
    try {
        $assertion = twoFactorStart($account, $regToken);
    } catch (RuntimeException $e) {
        if (!$isKnown) {
            throw $e;
        }
        // Perhaps the device ID of an earlier login is no longer accepted
        [$config, $account] = saveNewDevice($config, $account);
        $assertion = twoFactorStart($account, $regToken);
    }

    $emails = twoFactorEmails($account, $assertion);
    $_SESSION['tfa'] += ['assertion' => $assertion, 'emails' => $emails];

    return count($emails) === 1
        ? sendCode($config, (string) array_key_first($emails), $lng)
        : 'settings.php?page=code';
}

/**
 * @return array{array, array}   Configuration and account with the new device IDs
 */
function saveNewDevice(array $config, array $account): array
{
    $device = registerDevice($account);
    $config = array_merge($config, $device);
    configSave($config);
    return [$config, array_merge($account, $device)];
}

function sendCode(array $config, string $emailId, array $lng): string
{
    global $language_code;   // Defined by the language file

    $pending = $_SESSION['tfa'] ?? null;
    if (!isset($pending['emails'][$emailId])) {
        return 'settings.php?page=login';
    }

    try {
        $account  = ['country' => $pending['country']] + $config;
        $phvToken = twoFactorSendCode($account, $pending['assertion'], $emailId, $language_code);
    } catch (RuntimeException $e) {
        return pageWithNotice('settings.php?page=login', explainError($e, $config, $lng));
    }

    $_SESSION['tfa']['email_id']  = $emailId;
    $_SESSION['tfa']['phv_token'] = $phvToken;
    return 'settings.php?page=code';
}

function checkCode(array $config, string $code, array $lng): string
{
    $pending = $_SESSION['tfa'] ?? null;
    if (!isset($pending['phv_token'])) {
        return 'settings.php?page=login';
    }

    $account = ['country' => $pending['country']] + $config;
    try {
        twoFactorFinish($account, $pending, preg_replace('/\s+/', '', $code));
    } catch (RuntimeException $e) {
        return $e->getCode() === GIGYA_ERROR_CODE
            ? pageWithNotice('settings.php?page=code', $lng['The code is wrong. Please try again.'])
            : pageWithNotice('settings.php?page=login', explainError($e, $config, $lng));
    }

    try {
        $login = accountLogin($account, $pending['email'], revealPassword($pending['password']));
    } catch (RuntimeException $e) {
        return pageWithNotice('settings.php?page=login', explainError($e, $config, $lng));
    }
    if (isset($login['reg_token'])) {
        // Should not happen: Renault asks for a second factor once more
        return pageWithNotice('settings.php?page=login', $lng['Renault reports an error'] . ' (' . GIGYA_ERROR_TWO_FACTOR . ').');
    }
    return finishLogin($config, $pending['email'], $pending['country'], $login, $lng);
}

/**
 * Save the login and go on to the dashboard, or to the selection of vehicles.
 *
 * @param array $login   Result of accountLogin()
 */
function finishLogin(array $config, string $email, string $country, array $login, array $lng): string
{
    unset($_SESSION['tfa'], $_SESSION['login'], $_SESSION['vehicles'], $_SESSION['drafts']);
    setcookie(TWO_FACTOR_COOKIE, '', ['expires' => 1] + cookieOptions());
    forgetAccessToken();

    $before = $config;
    if (strcasecmp($config['email'], $email) !== 0) {
        // The vehicles of another account have nothing to do with this one
        $config['vehicles'] = [];
    }
    $config = array_merge($config, $login, ['email' => $email, 'country' => $country]);

    if (!configSave($config)) {
        return pageWithNotice('settings.php?page=login', $lng['The settings could not be saved.']);
    }
    deleteRemovedVehicles($before, $config);
    return isConfigured($config) ? 'index.php' : 'settings.php?page=select';
}

/**
 * The password is needed once more after the code was entered. Until then, the
 * server only keeps it encrypted (one-time pad), and only the browser has the key.
 */
function hidePassword(string $password): string
{
    $key = random_bytes(max(1, strlen($password)));
    setcookie(TWO_FACTOR_COOKIE, bin2hex($key), cookieOptions());
    return bin2hex($password ^ $key);
}

function revealPassword(string $hidden): string
{
    $key = $_COOKIE[TWO_FACTOR_COOKIE] ?? '';
    return is_string($key) && ctype_xdigit($key) && strlen($key) === strlen($hidden)
        ? hex2bin($hidden) ^ hex2bin($key)
        : '';
}

/**
 * Delete everything that the script has saved.
 */
function signOut(): string
{
    deleteFiles(dataFiles(), dataDir());
    $_SESSION = [];
    session_destroy();
    return 'settings.php';
}


// ─── Selecting Vehicles ─────────────────────────────────────────────

/**
 * Vehicles of the account, from the browser session if possible.
 *
 * @throws RuntimeException if they cannot be fetched
 */
function accountVehicles(array $config, bool $reload): array
{
    $cached = $_SESSION['vehicles'] ?? null;
    if (!$reload && $cached !== null && $cached['loaded'] > time() - VEHICLE_LIST_SECONDS) {
        return $cached['list'];
    }
    $list = fetchVehicles($config);
    if ($list !== []) {
        $_SESSION['vehicles'] = ['list' => $list, 'loaded' => time()];
    }
    return $list;
}

/**
 * Whether a vehicle is preselected: electric ones at first, later the present ones.
 */
function isPreselected(array $vehicle, array $config): bool
{
    return $config['vehicles'] === []
        ? $vehicle['electric']
        : findVehicle($config, $vehicle['vin']) !== null;
}

/**
 * Save the selected vehicles and find out what new ones can do.
 */
function saveSelection(array $config, array $form, array $lng): string
{
    $vins     = is_array($form['vins'] ?? null) ? $form['vins'] : [];
    $selected = array_filter(
        $_SESSION['vehicles']['list'] ?? [],
        fn(array $vehicle): bool => in_array($vehicle['vin'], $vins, true)
    );
    if ($selected === []) {
        return pageWithNotice('settings.php?page=select', $lng['Please select at least one vehicle.']);
    }

    // Later changes are made from the settings page
    $isFirstTime = !isConfigured($config);
    $before      = $config;
    $config      = selectVehicles($config, $selected);

    foreach ($config['vehicles'] as $i => $car) {
        if ($car['features'] === featureDefaults()) {
            try {
                $config['vehicles'][$i]['features'] = detectFeatures($car, accessToken($config), $config['country']);
            } catch (RuntimeException $e) {
                // Everything is shown until the functions are detected on request
            }
        }
    }

    if (!configSave($config)) {
        return pageWithNotice('settings.php?page=select', $lng['The settings could not be saved.']);
    }
    deleteRemovedVehicles($before, $config);
    return $isFirstTime ? 'index.php' : 'settings.php';
}


// ─── Settings ───────────────────────────────────────────────────────

/**
 * Keep the entries of a vehicle without saving them.
 */
function keepDraft(array $car, array $form): void
{
    unset($form['csrf_token'], $form['action'], $form['vin']);
    // The last one decides about the settings for all vehicles
    unset($_SESSION['drafts'][$car['vin']]);
    $_SESSION['drafts'][$car['vin']] = $form;
}

/**
 * The configuration as it would be after saving.
 */
function withDrafts(array $config): array
{
    foreach ($_SESSION['drafts'] ?? [] as $vin => $form) {
        $config = applySettings($config, (string) $vin, $form);
    }
    return $config;
}

/**
 * Data folder as entered on the settings page, otherwise the present one.
 */
function draftDataDir(): string
{
    $drafts = $_SESSION['drafts'] ?? [];
    return $drafts === [] ? dataDir() : formText(end($drafts) + ['data_dir' => dataDir()], 'data_dir');
}

/**
 * Save the entries of all vehicles that were changed since the page was opened.
 */
function saveSettings(array $config, array $car, array $form, array $lng): string
{
    keepDraft($car, $form);
    if (isset($form['data_dir']) && !moveDataDir(formText($form, 'data_dir'), $config)) {
        return pageWithNotice(
            settingsUrl($car, $config, true),
            $lng['This data folder cannot be used. It has to be empty and writable, and the path has to be complete.']
        );
    }
    if (!configSave(withDrafts($config))) {
        return pageWithNotice(settingsUrl($car, $config, true), $lng['The settings could not be saved.']);
    }
    unset($_SESSION['drafts']);
    return carUrl('index.php', $car, $config);
}

/**
 * Find out again what a vehicle can do, for example after booking a subscription.
 */
function detectAgain(array $config, array $car, array $lng): string
{
    $url  = settingsUrl($car, $config, true);
    $last = $_SESSION['detected'][$car['vin']] ?? 0;
    if ($last > time() - 60) {
        return pageWithNotice($url, $lng['Command rate limited.']);
    }

    try {
        $features = detectFeatures($car, accessToken($config), $config['country']);
    } catch (RuntimeException $e) {
        return isLoginExpired($e)
            ? pageWithNotice('settings.php?page=login', $lng['Your login has expired.'])
            : pageWithNotice($url, explainError($e, $config, $lng));
    }

    if (pausedUntil() > 0) {
        // The answers are incomplete, so the present knowledge is kept
        return pageWithNotice($url, limitNotice($config, $lng));
    }

    foreach ($config['vehicles'] as $i => $vehicle) {
        if ($vehicle['vin'] === $car['vin']) {
            $config['vehicles'][$i]['features'] = $features;
        }
    }
    $_SESSION['detected'][$car['vin']] = time();
    return pageWithNotice($url, configSave($config)
        ? $lng['The functions have been detected.']
        : $lng['The settings could not be saved.']);
}

/**
 * Battery size in kWh derived from energy and level, 0 if unknown.
 */
function estimatedCapacity(array $car): int
{
    $session = sessionLoad(sessionPath($car));
    $energy  = (float) $session['battery_energy'];
    $level   = (int) $session['battery_level'];
    return $energy < 5 || $level < 20 ? 0 : (int) round($energy * 100 / $level);
}

/**
 * Send the CSV database of a vehicle as a download.
 */
function exportDatabase(array $car): void
{
    if (!is_file(csvPath($car))) {
        http_response_code(404);
        return;
    }
    header('Content-Type: text/csv; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    header('Content-Disposition: attachment; filename="' . fileSafe($car['name']) . '.csv"');

    $fp = fopen(csvPath($car), 'r');
    fgets($fp);   // PRIVATE_FILE_GUARD
    fpassthru($fp);
}


// ─── Command Line ───────────────────────────────────────────────────

/**
 * Set the shell commands: php settings.php exec_bl 'bash hello.sh' [VIN]
 * Without a VIN, the command is set for all vehicles.
 *
 * This is deliberately not possible in the browser. Otherwise everybody who
 * can open the settings could run any command on the server.
 */
function setCommandFromCli(array $config, array $argv): void
{
    $key     = $argv[1] ?? '';
    $command = $argv[2] ?? null;
    $vin     = $argv[3] ?? null;
    $car     = $vin === '' ? null : findVehicle($config, $vin ?? '');

    if (!in_array($key, ['exec_bl', 'exec_csf'], true) || $command === null) {
        echo "Usage: php settings.php exec_bl|exec_csf 'command' [VIN]\n"
            . "  exec_bl    Run a command when the battery level is reached\n"
            . "  exec_csf   Run a command when charging is finished\n"
            . "An empty command switches the function off.\n";
        return;
    }
    if ($car === null) {
        echo "No vehicle found. Open settings.php in a browser first.\n";
        return;
    }

    $names = [];
    foreach ($config['vehicles'] as $i => $vehicle) {
        if ($vin === null || $vehicle['vin'] === $car['vin']) {
            $config['vehicles'][$i][$key] = $command;
            $names[] = $vehicle['name'];
        }
    }
    echo configSave($config)
        ? 'Saved for ' . implode(', ', $names) . ".\n"
        : "The settings could not be saved.\n";
}
