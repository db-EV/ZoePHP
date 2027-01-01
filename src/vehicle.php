<?php
/**
 * Everything that happens to a vehicle on a page load or cron run: commands,
 * new data, notifications and data export.
 */

const COMMAND_COOLDOWN_SECONDS = 60;

/** Output of cron runs for each command. */
const COMMAND_LABELS = ['acnow' => 'AC NOW', 'chargenow' => 'CHARGE NOW', 'cmon' => 'CM ON', 'cmoff' => 'CM OFF'];

/** Confirmation of each command, as a key of $lng. */
const COMMANDS = [
    'acnow'     => 'Preconditioning requested.',
    'chargenow' => 'Instant charging requested.',
    'cmon'      => 'Activation of the charging schedule requested.',
    'cmoff'     => 'Deactivation of the charging schedule requested.',
];

/** Why processVehicle() is called: page of the dashboard, cron job, or another program that reads the data. */
const RUN_PAGE = 'page';
const RUN_CRON = 'cron';
const RUN_JSON = 'json';

/** Errors of a vehicle in the JSON output. */
const ERROR_NO_DATA       = 'no_data';
const ERROR_LOGIN_EXPIRED = 'login_expired';
const ERROR_LIMIT         = 'limit';
const ERROR_NOT_SAVED     = 'not_saved';

/** Columns of a new CSV file, the same as in the app. Weather belongs to the position. */
const CSV_COLUMNS_WITHOUT_POSITION = [
    'Date', 'Time', 'Mileage', 'Battery level', 'Battery capacity', 'Range', 'Cable status', 'Charging status',
    'Charging speed', 'Remaining charging time', 'Charging schedule',
];
const CSV_COLUMNS = [
    'Date', 'Time', 'Mileage', 'Battery level', 'Battery capacity', 'Range', 'Cable status', 'Charging status',
    'Charging speed', 'Remaining charging time', 'GPS Latitude', 'GPS Longitude', 'GPS date', 'GPS time',
    'Outside temperature', 'Weather condition', 'Charging schedule',
];


// ─── Orchestration ──────────────────────────────────────────────────

/**
 * Send commands to a vehicle and update its data.
 *
 * @param string[] $commands   Keys of COMMANDS
 * @param string   $run        One of the RUN_ constants. Cron jobs respect the configured interval,
 *                             other programs get saved data if the last request was in the same minute.
 *                             Commands are always sent, only new data has to wait.
 * @return array{status: string, car: array, session: array, notices: string[], login_expired: bool, is_saved: bool}
 *                             The status is the output of cron runs. The car may have
 *                             lost a function that Renault has refused.
 */
function processVehicle(array $car, array $config, array $commands, string $run, array $lng): array
{
    $lock    = lockVehicle($car);
    $path    = sessionPath($car);
    $session = sessionLoad($path);
    $result  = [
        'status'        => '',
        'car'           => $car,
        'session'       => $session,
        'notices'       => [],
        'login_expired' => false,
        'is_saved'      => true,
    ];

    $interval = match ($run) {
        RUN_CRON => $session['charging_status'] == 1 ? $config['cron_acs'] : $config['cron_ncs'],
        RUN_JSON => 1,
        RUN_PAGE => 0,
    };
    if ($commands === [] && !minutesPassed($session['last_request'], $interval)) {
        return ['status' => 'INTERVAL NOT REACHED'] + $result;
    }

    // At most one update per minute
    $isDue = minutesPassed($session['last_request'], max(1, $interval));

    // After too many requests only commands are sent
    if (pausedUntil() > 0 && $commands === []) {
        return ['status' => 'LIMIT REACHED', 'notices' => [limitNotice($config, $lng)]] + $result;
    }

    $messages = [];
    try {
        $token = accessToken($config);
    } catch (RuntimeException $e) {
        $result['status']        = 'AUTH ERROR';
        $result['login_expired'] = isLoginExpired($e);
        if (pausedUntil() > 0) {
            $result['status']    = 'LIMIT REACHED';
            $result['notices'][] = limitNotice($config, $lng);
        } elseif (!$result['login_expired']) {
            $result['notices'][] = $lng['No new data'];
        }
        if ($run !== RUN_PAGE) {
            if ($result['login_expired']) {
                reportExpiredLogin($car, $session, $messages, $lng);
            }
            $session['last_request'] = $isDue ? currentMinute() : $session['last_request'];
            $session['last_error']   = $result['login_expired'] ? ERROR_LOGIN_EXPIRED : ERROR_NO_DATA;
            $result['session']       = $session;
            $result['is_saved']      = sessionSave($path, $session);
            if ($result['is_saved']) {
                $lock = null;
                deliverMessages($messages, $car, $config);
            }
        }
        return $result;
    }
    $session['login_reported'] = false;

    $isCommandSent = false;
    $hasFailed     = false;
    foreach ($commands as $command) {
        [$outcome, $notice] = runCommand($car, $command, $config, $session, $token, $lng);
        $result['status']   .= COMMAND_LABELS[$command] . ($outcome !== '' ? ' ' . $outcome : '') . "\n";
        $result['notices'][] = $notice;
        $isCommandSent       = $isCommandSent || $outcome === '';
        $hasFailed           = $hasFailed || $outcome !== '';
    }

    $mayUpdate = $isDue && pausedUntil() === 0;
    $isUpdated = $mayUpdate && updateVehicle($car, $config, $session, $token, $messages, $lng);
    if ($mayUpdate) {
        $session['last_request'] = currentMinute();
        $session['last_error']   = $isUpdated ? '' : ERROR_NO_DATA;
    }
    if (pausedUntil() > 0) {
        $result['notices'][] = limitNotice($config, $lng);
    } elseif ($mayUpdate && !$isUpdated) {
        $result['notices'][] = $lng['No new data'];
    }

    $isSaved = true;
    if ($mayUpdate || $isCommandSent) {
        $isSaved = sessionSave($path, $session);
    }

    // Commands of the user may call this script again, so the vehicle must not be locked any more
    $lock = null;
    if ($isSaved) {
        deliverMessages($messages, $car, $config);
    } else {
        // Without saving, the same mail would be sent again and again
        $result['notices'][] = notWritableNotice($lng);
    }

    if (!$isSaved) {
        $result['status'] .= 'NOT SAVED';
    } elseif (!$isUpdated && pausedUntil() > 0) {
        $result['status'] .= 'LIMIT REACHED';
    } elseif ($mayUpdate && !$isUpdated) {
        $result['status'] .= 'NO DATA';
    } elseif (!$hasFailed) {
        $result['status'] .= 'OK';   // Only if really everything has worked
    }
    $result['car']      = $car;
    $result['session']  = $session;
    $result['is_saved'] = $isSaved;
    return $result;
}

/**
 * Send one command, unless it was already sent a moment ago.
 *
 * @return array{string, string}   Outcome for cron runs, empty if the command was sent, and
 *                                 the notice for the user
 */
function runCommand(array &$car, string $command, array $config, array &$session, string $token, array $lng): array
{
    if (!cmdAllowed($session, $command, COMMAND_COOLDOWN_SECONDS)) {
        return ['RATE LIMITED', $lng['Command rate limited.']];
    }
    try {
        if (!sendCommand($car, $command, $token, $config['country'])) {
            return ['NOT SUPPORTED', $lng['The vehicle does not support this function. It is no longer shown.']];
        }
    } catch (RuntimeException $e) {
        // Generic notice only — the exception detail may reference internal
        // endpoints and must not be exposed to the client.
        return ['FAILED', $lng['Command could not be completed.']];
    }
    $session['last_cmd'][$command] = time();
    return ['', $lng[COMMANDS[$command]]];
}

/**
 * @return bool   False if the vehicle does not support the command
 * @throws RuntimeException if the command was not accepted
 */
function sendCommand(array &$car, string $command, string $token, string $country): bool
{
    return match ($command) {
        'acnow'     => tryCommand($car, 'hvac', fn() => sendHvacStart($car, $token, $country)),
        'chargenow' => startCharging($car, $token, $country),
        'cmon'      => switchSchedule($car, $token, $country, true),
        'cmoff'     => switchSchedule($car, $token, $country, false),
    };
}

function switchSchedule(array &$car, string $token, string $country, bool $isOn): bool
{
    return tryCommand($car, 'schedule_switch', fn() => sendChargeMode($car, $token, $country, $isOn));
}

/**
 * Send a command and remember whether the vehicle supports it. Renault also
 * refuses commands now and then that usually work, so what has worked once is
 * never given up.
 *
 * @param string   $feature   Key of featureDefaults()
 * @param callable $send      Returns the answer of kamereonPost()
 * @return bool   False if the vehicle does not support the command
 * @throws RuntimeException if the command was not accepted for another reason
 */
function tryCommand(array &$car, string $feature, callable $send): bool
{
    $known = $car['features'][$feature];
    if ($known === false) {
        return false;
    }

    $answer     = judgeAnswer($send());
    $isAccepted = $answer === ANSWER_ACCEPTED;
    if (!$isAccepted && ($known === true || $answer !== ANSWER_UNSUPPORTED)) {
        throw new RuntimeException('Command not accepted', 500);
    }
    if ($known === null) {
        rememberFeature($car, $feature, $isAccepted);
    }
    return $isAccepted;
}

/**
 * Use the first way that Renault accepts, and keep to it from then on. Whether
 * the car really charges does not matter, it may for example be full already.
 *
 * @return bool   False if Renault has refused all ways
 * @throws RuntimeException if the command was not accepted for another reason
 */
function startCharging(array &$car, string $token, string $country): bool
{
    $known = $car['features']['charge_start'];
    if ($known === '') {
        return false;
    }

    $isUnsupported = true;
    foreach ($known !== null ? [$known] : CHARGE_START_WAYS as $way) {
        $answer = judgeAnswer(sendChargingStart($car, $way, $token, $country));
        if ($answer === ANSWER_ACCEPTED) {
            if ($known === null) {
                rememberFeature($car, 'charge_start', $way);
            }
            return true;
        }
        if ($answer === ANSWER_TEMPORARY) {
            throw new RuntimeException('Charging refused at the moment', 500);
        }
        $isUnsupported = $isUnsupported && $answer === ANSWER_UNSUPPORTED;
    }

    // A way that has worked once is never given up
    if ($known !== null || !$isUnsupported) {
        throw new RuntimeException('Charging could not be started', 500);
    }
    rememberFeature($car, 'charge_start', '');
    return false;
}

function rememberFeature(array &$car, string $feature, string|bool $value): void
{
    $car['features'][$feature] = $value;
    saveFeature($car['vin'], $feature, $value);
}

/**
 * Tell users of mail notifications once that they have to sign in again.
 * Otherwise they would simply not hear from the vehicle any more.
 */
function reportExpiredLogin(array $car, array &$session, array &$messages, array $lng): void
{
    if (!$session['login_reported'] && ($car['mail_bl'] || $car['mail_csf'])) {
        $messages[] = ['by_mail' => true, 'command' => '', 'text' => $lng['Your login has expired.']];
        $session['login_reported'] = true;
    }
}


// ─── New Data ───────────────────────────────────────────────────────

/**
 * Fetch new data. Everything but the battery status is only requested if the
 * battery status has changed, or if it is still missing.
 *
 * @param array $messages   Gets the messages for deliverMessages()
 * @return bool             False if Renault has not delivered data
 */
function updateVehicle(
    array &$car, array $config, array &$session, string $token, array &$messages, array $lng
): bool
{
    try {
        $battery = fetchBatteryStatus($car, $token, $config['country']);
    } catch (RuntimeException $e) {
        return false;   // Continue with cached data
    }
    if (!isset($battery['data']['attributes']['batteryLevel'])) {
        return false;   // Incomplete, would look like an empty battery that is not charging
    }

    $statusTime = readBatteryStatus($battery['data']['attributes'], $session, configTimezone($config));

    $hash  = md5(json_encode($battery));
    $isNew = $hash !== $session['data_hash'];
    $session['data_hash']    = $hash;
    $session['last_success'] = time();

    updateDetails($car, $config, $session, $token, $isNew);

    // Not only with new data, because a failed action is tried again
    notifyBatteryLevel($car, $config, $session, $token, $messages, $lng);
    notifyChargingFinished($car, $session, $messages, $lng);

    exportData($car, $session, $statusTime, $isNew, $lng);
    return true;
}

/**
 * @return int|null   Time of the status, if it can be read
 */
function readBatteryStatus(array $attributes, array &$session, string $timezone): ?int
{
    $time = parseApiTimestamp($attributes['timestamp'] ?? '-', $timezone);
    if ($time !== null) {
        $session['status_date'] = $time->format('d.m.Y');
        $session['status_time'] = $time->format('H:i');
    }
    $session['status_timestamp'] = $time?->getTimestamp() ?? 0;

    $session['charging_status'] = $attributes['chargingStatus'] ?? '';
    $session['plug_status']     = $attributes['plugStatus'] ?? '';
    $session['battery_level']   = $attributes['batteryLevel'];
    $session['battery_energy']  = $attributes['batteryAvailableEnergy'] ?? '';
    $session['range_km']        = $attributes['batteryAutonomy'] ?? '';
    $session['charging_time']   = $attributes['chargingRemainingTime'] ?? '';

    // The Zoe Ph1 reports watts. No car charges with more than 500 kW.
    $power = $attributes['chargingInstantaneousPower'] ?? '';
    if ($power !== '' && $power > 500) {
        $session['reports_watts'] = true;
    }
    $session['charging_power'] = $power !== '' && $session['reports_watts'] ? $power / 1000 : $power;

    return $time?->getTimestamp();
}

/**
 * Update mileage, charging schedule, position and weather.
 *
 * @param bool $isNew   False to request only what is missing
 */
function updateDetails(array $car, array $config, array &$session, string $token, bool $isNew): void
{
    $country = $config['country'];

    if (!showsSchedule($car)) {
        // Not requested while it is hidden. Empty means missing as soon as it is shown again.
        $session['charge_mode'] = '';
    }

    // These endpoints are independent, so they are fetched concurrently
    $urls = [];
    if ($isNew || $session['mileage_missing']) {
        $urls['cockpit'] = kamereonCarUrl($car, 'cockpit', $country);
    }
    $scheduleSource = $car['features']['schedule'] ?? SCHEDULE_SOURCES[0];
    if (showsSchedule($car) && ($isNew || $session['charge_mode'] === '')) {
        $urls['schedule'] = scheduleUrl($car, $scheduleSource, $country);
    }
    if ($isNew && $car['features']['location'] !== false) {
        $urls['location'] = kamereonCarUrl($car, 'location', $country);
    }
    $answers = $urls !== [] ? kamereonGetMulti($urls, $token) : [];

    if (isset($urls['cockpit'])) {
        $mileage = $answers['cockpit']['data']['attributes']['totalMileage'] ?? null;
        // A vehicle that answers without ever reporting a mileage is not asked again
        $session['mileage_missing'] = $mileage === null
            && ($answers['cockpit'] === null || $session['mileage'] !== '');
        $session['mileage'] = $mileage ?? $session['mileage'];
    }

    if (isset($urls['schedule'])) {
        $chargeMode = parseChargeMode($scheduleSource, $answers['schedule'] ?? []);
        // Keep the previous value if the request failed
        if ($chargeMode !== '' || $answers['schedule'] !== null || $session['charge_mode'] === '') {
            $session['charge_mode'] = $chargeMode !== '' ? $chargeMode : 'n/a';
        }
    }

    $position     = $answers['location']['data']['attributes'] ?? [];
    $positionTime = parseApiTimestamp($position['lastUpdateTime'] ?? '-', configTimezone($config));
    if ($positionTime !== null && isset($position['gpsLatitude'], $position['gpsLongitude'])) {
        $session['gps_lat']  = (string) $position['gpsLatitude'];
        $session['gps_lon']  = (string) $position['gpsLongitude'];
        $session['gps_date'] = $positionTime->format('d.m.Y');
        $session['gps_time'] = $positionTime->format('H:i');
        $session['gps_timestamp'] = $positionTime->getTimestamp();
    }

    updateWeather($config['show_weather'], $session);
}

/**
 * Request the weather for the place and time of the last position. This is only
 * done again if the answer would be another one, or as long as the weather is missing.
 */
function updateWeather(bool $isWanted, array &$session): void
{
    $url = weatherUrl((float) $session['gps_lat'], (float) $session['gps_lon'], $session['gps_timestamp']);
    if ($isWanted && $session['temperature'] !== '' && $session['weather_url'] === $url) {
        return;
    }

    // An old value would be misleading
    $session['temperature']    = '';
    $session['weather_code']   = '';
    $session['weather_failed'] = false;
    $isAvailable = $session['gps_timestamp'] > time() - WEATHER_MAX_DAYS * 86400;
    if (!$isWanted || $session['gps_lat'] === '' || !$isAvailable) {
        return;
    }

    try {
        $weather = fetchWeather($url);
        $session['temperature']  = $weather['temperature'];
        $session['weather_code'] = $weather['code'];
        $session['weather_url']  = $url;
    } catch (RuntimeException $e) {
        $session['weather_failed'] = true;
    }
}


// ─── JSON Output ────────────────────────────────────────────────────

/**
 * A vehicle in the JSON output. Whatever is not known is null and never 0. The
 * VIN is shortened, because it is not needed completely to recognize a vehicle.
 *
 * @param array $result   Result of processVehicle()
 */
function vehicleJson(array $result, array $config, array $lng): array
{
    $session = $result['session'];
    $error   = $session['last_error'];
    if (pausedUntil() > 0) {
        $error = ERROR_LIMIT;
    } elseif ($error === '' && !$result['is_saved']) {
        $error = ERROR_NOT_SAVED;
    }

    return [
        'vin'        => shortVin($result['car'], $config),
        'name'       => $result['car']['name'],
        'error'      => $error ?: null,
        'fetched_at' => $session['last_success'] ?: null,
        'data'       => $session['last_success'] > 0 ? vehicleDataJson($session, $lng) : null,
    ];
}

function vehicleDataJson(array $session, array $lng): array
{
    $known = fn(string $key): mixed => $session[$key] === '' ? null : $session[$key];

    return [
        'status_at'       => $session['status_timestamp'] ?: null,
        'battery_level'   => $known('battery_level'),
        'battery_energy'  => $known('battery_energy'),
        'range'           => $known('range_km'),
        'mileage'         => $known('mileage'),
        'plug_status'     => $known('plug_status'),
        'charging_status' => $known('charging_status'),
        'charging_time'   => $known('charging_time'),
        'charging_power'  => $known('charging_power'),
        'reports_watts'   => $session['reports_watts'],
        'charge_mode'     => $session['charge_mode'] === 'n/a' ? null : $known('charge_mode'),
        'gps'             => $session['gps_lat'] === '' ? null : [
            'lat' => (float) $session['gps_lat'],
            'lon' => (float) $session['gps_lon'],
            'at'  => $session['gps_timestamp'] ?: null,
        ],
        'temperature'     => $known('temperature'),
        'weather'         => weatherText($session['weather_code'], $lng) ?: null,
        'weather_code'    => $known('weather_code'),
    ];
}


// ─── Notifications ──────────────────────────────────────────────────

/**
 * Actions when the configured battery level is reached while charging.
 * They are done once per charge, and again if the level is raised meanwhile.
 *
 * If the charging schedule cannot be activated, this is tried again with every
 * update. The user gets one mail about the failure, and another one when it works.
 */
function notifyBatteryLevel(
    array &$car, array $config, array &$session, string $token, array &$messages, array $lng
): void
{
    if ($session['charging_status'] != 1) {
        $session['bl_action_done']   = 0;
        $session['bl_action_failed'] = false;
        return;
    }

    $usesSchedule = $car['cmon_bl'] && canSwitchSchedule($car);
    $isWanted     = $car['mail_bl'] || $usesSchedule || $car['exec_bl'] !== '';
    if (!$isWanted || $session['battery_level'] < $car['notify_bl'] || $session['bl_action_done'] >= $car['notify_bl']) {
        return;
    }

    $hasFailedBefore = $session['bl_action_failed'];
    $hasFailed       = false;
    $scheduleResult  = '';
    if ($usesSchedule) {
        try {
            $isSupported    = switchSchedule($car, $token, $config['country'], true);
            $scheduleResult = $isSupported
                ? $lng['Activation of the charging schedule requested.']
                : $lng['The vehicle does not support this function. It is no longer shown.'];
        } catch (RuntimeException $e) {
            $hasFailed      = true;
            $scheduleResult = $lng['The charging schedule could not be activated. The script will try again.'];
        }
    }
    $session['bl_action_failed'] = $hasFailed;
    if (!$hasFailed) {
        $session['bl_action_done'] = $car['notify_bl'];
    }

    if ($hasFailed && $hasFailedBefore) {
        return;   // Already reported
    }
    $text = implode("\n", array_filter([
        $lng['Specified battery level reached.'],
        $lng['Battery level'] . ': ' . $session['battery_level'] . ' %',
        $lng['Remaining charging time'] . ': ' . ($session['charging_time'] ?: $lng['some']) . ' ' . $lng['minutes'],
        $lng['Range'] . ': ' . withUnit($session['range_km'], 'km'),
        $lng['Status update'] . ': ' . $session['status_date'] . ' ' . $session['status_time'],
        $scheduleResult,
    ]));
    $messages[] = [
        'by_mail' => $car['mail_bl'],
        'command' => $hasFailedBefore ? '' : $car['exec_bl'],
        'text'    => $text,
    ];
}

function notifyChargingFinished(array $car, array &$session, array &$messages, array $lng): void
{
    $wasCharging = $session['is_charging'];
    $session['is_charging'] = $session['charging_status'] == 1;

    if ($wasCharging && !$session['is_charging']) {
        $text = implode("\n", [
            $lng['Charging finished.'],
            $lng['Battery level'] . ': ' . $session['battery_level'] . ' %',
            $lng['Range'] . ': ' . withUnit($session['range_km'], 'km'),
            $lng['Status update'] . ': ' . $session['status_date'] . ' ' . $session['status_time'],
        ]);
        $messages[] = ['by_mail' => $car['mail_csf'], 'command' => $car['exec_csf'], 'text' => $text];
    }
}

/**
 * Send mails and run commands. The data has to be saved before: otherwise the
 * same messages would come again if something goes wrong here.
 *
 * @param array $messages   Each with 'by_mail', 'command' and 'text'
 */
function deliverMessages(array $messages, array $car, array $config): void
{
    foreach ($messages as $message) {
        if ($message['by_mail']) {
            sendMail($config, $car['name'], $message['text']);
        }
        execSafe($message['command'], $message['text']);
    }
}


// ─── Data Export ────────────────────────────────────────────────────

/**
 * Write every status to the CSV database and to ABRP, but only once. If this
 * fails, the next update tries again with the status it has by then.
 */
function exportData(array $car, array &$session, ?int $statusTime, bool $isNew, array $lng): void
{
    $session['csv_pending'] = $car['save_in_db']
        && ($isNew || $session['csv_pending'])
        && !saveInDatabase($car, $session, $lng);

    $account = abrpAccount($car);
    // A changed token or model is used at once, so that a mistake is noticed
    $isDue = $isNew || $session['abrp_pending'] || $session['abrp_account'] !== $account;
    if ($account === '' || $statusTime === null || !$isDue) {
        return;
    }
    $error = sendToAbrp($car, $session, $statusTime);
    $session['abrp_account'] = $account;
    $session['abrp_pending'] = $error === null;
    $session['abrp_error']   = $error ?? '';
}

/**
 * Token and model for ABRP as one text, empty if ABRP is not used.
 */
function abrpAccount(array $car): string
{
    return $car['abrp_token'] === '' || $car['abrp_model'] === '' ? '' : "{$car['abrp_token']} {$car['abrp_model']}";
}

/**
 * Why ABRP does not accept the data, empty without a problem or if token or model have changed since then.
 */
function abrpProblem(array $car, array $session): string
{
    return abrpAccount($car) === $session['abrp_account'] ? $session['abrp_error'] : '';
}

/**
 * @return bool   False if the row could not be written
 */
function saveInDatabase(array $car, array $session, array $lng): bool
{
    $columns = $car['features']['location'] === false ? CSV_COLUMNS_WITHOUT_POSITION : CSV_COLUMNS;
    return csvAppend(csvPath($car), [
        'Date'                    => $session['status_date'],
        'Time'                    => $session['status_time'],
        'Mileage'                 => $session['mileage'],
        'Battery level'           => $session['battery_level'],
        'Battery capacity'        => $session['battery_energy'],
        'Range'                   => $session['range_km'],
        'Cable status'            => $session['plug_status'],
        'Charging status'         => $session['charging_status'],
        'Charging speed'          => $session['charging_power'],
        'Remaining charging time' => $session['charging_time'],
        'GPS Latitude'            => $session['gps_lat'],
        'GPS Longitude'           => $session['gps_lon'],
        'GPS date'                => $session['gps_date'],
        'GPS time'                => $session['gps_time'],
        'Outside temperature'     => $session['temperature'],
        'Weather condition'       => weatherText($session['weather_code'], $lng),
        'Charging schedule'       => $session['charge_mode'],
    ], $columns);
}

/**
 * @return string|null   Empty if ABRP has accepted the data, otherwise its reason. Data that it refuses is not
 *                       sent again. Null if ABRP could not be reached.
 */
function sendToAbrp(array $car, array $session, int $statusTime): ?string
{
    try {
        $response = httpRequest(ABRP_URL . '/send?' . http_build_query([
            'api_key' => ABRP_API_KEY,
            'token'   => $car['abrp_token'],
            'tlm'     => json_encode([
                'car_model'   => $car['abrp_model'],
                'utc'         => $statusTime,
                'soc'         => $session['battery_level'],
                'odometer'    => $session['mileage'],
                'is_charging' => $session['charging_status'] == 1 ? 1 : 0,
            ]),
        ]));
    } catch (RuntimeException $e) {
        return null;
    }
    if ($response['status'] >= 500) {
        return null;
    }

    $answer = json_decode($response['body'], true);
    $status = $answer['status'] ?? 'HTTP ' . $response['status'];
    if ($status === 'ok') {
        return '';
    }
    $reason = $answer['errortext'] ?? $answer['errors'] ?? $status;
    return is_string($reason) ? $reason : (string) json_encode($reason, JSON_UNESCAPED_UNICODE);
}
