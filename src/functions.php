<?php
/**
 * Helper functions for Renault EV Dashboard
 */

// ─── Session Management ─────────────────────────────────────────────

/**
 * Session keys with their default values.
 */
function sessionDefaults(): array
{
    return [
        'data_hash'        => '',
        'last_request'     => 0,       // Timestamp, see currentMinute()
        'last_success'     => 0,       // Timestamp of the last complete answer
        'last_error'       => '',      // One of the ERROR_ constants if the last request has failed
        'bl_action_done'   => 0,       // Battery level for which the action was done
        'bl_action_failed' => false,   // The schedule could not be activated, is tried again
        'csv_pending'      => false,   // The last status could not be written, is tried again
        'abrp_pending'     => false,   // ABRP could not be reached, is tried again
        'abrp_error'       => '',      // Why ABRP has refused the last data
        'abrp_account'     => '',      // Token and model of the last data, see abrpAccount()
        'mileage_missing'  => false,   // Request the mileage again with the next update
        'is_charging'      => false,
        'login_reported'   => false,   // Mail about the expired login was sent
        'mileage'          => '',
        'status_date'      => '',
        'status_time'      => '',
        'status_timestamp' => 0,

        // Battery status, empty if Renault has not reported a value
        'charging_status'  => '',
        'plug_status'      => '',
        'battery_level'    => '',
        'range_km'         => '',
        'charging_time'    => '',
        'charging_power'   => '',
        'battery_energy'   => '',

        'reports_watts'    => false,   // Charging power in W instead of kW (Zoe Ph1)
        'gps_lat'          => '',
        'gps_lon'          => '',
        'gps_date'         => '',
        'gps_time'         => '',
        'gps_timestamp'    => 0,
        'temperature'      => '',
        'weather_code'     => '',      // WMO code, see WEATHER_NAMES
        'weather_url'      => '',      // Place and time of the weather, see weatherUrl()
        'weather_failed'   => false,
        'charge_mode'      => '',
        'last_cmd'         => [
            'acnow'     => 0,
            'chargenow' => 0,
            'cmon'      => 0,
            'cmoff'     => 0,
        ],
    ];
}

/**
 * Load the cached data of a vehicle, returning associative array.
 */
function sessionLoad(string $path): array
{
    $defaults = sessionDefaults();

    $decoded = privateFileRead($path);
    if ($decoded === null) {
        return $defaults;
    }

    $session = array_merge($defaults, $decoded);

    // Merge nested 'last_cmd' so new commands get default value 0
    if (!is_array($session['last_cmd'])) {
        $session['last_cmd'] = $defaults['last_cmd'];
    } else {
        $session['last_cmd'] = array_merge($defaults['last_cmd'], $session['last_cmd']);
    }

    // No null values instead of scalar defaults, because e() only accepts strings
    foreach ($defaults as $key => $default) {
        if (!is_array($default) && $session[$key] === null) {
            $session[$key] = $default;
        }
    }

    return $session;
}

/**
 * Check whether a command may be sent based on its own cooldown timer.
 *
 * @param array  $session       Current session data
 * @param string $cmd           Command key (e.g. 'acnow')
 * @param int    $cooldownSec   Minimum seconds between identical commands
 */
function cmdAllowed(array $session, string $cmd, int $cooldownSec): bool
{
    $age = time() - $session['last_cmd'][$cmd];
    // A time in the future means that the clock was changed
    return $age < 0 || $age >= $cooldownSec;
}

/**
 * Wait until no other request works with a vehicle, and keep others waiting.
 * Otherwise a double click would send a command twice, and a page load during a
 * cron run could overwrite its results.
 *
 * @return resource|null   The lock. It ends as soon as nothing refers to it any more.
 */
function lockVehicle(array $car)
{
    $lock = @fopen(lockPath($car), 'c');
    return $lock !== false && flock($lock, LOCK_EX) ? $lock : null;
}

/**
 * Save the cached data of a vehicle.
 */
function sessionSave(string $path, array $session): bool
{
    return privateFileWrite($path, $session);
}


// ─── HTTP / cURL ────────────────────────────────────────────────────

/**
 * Default cURL timeout options, shared by every HTTP helper below.
 *
 * Kept deliberately low: a single page load makes several sequential API
 * calls (access token, battery, details, weather …), so a generous
 * per-request timeout could stack up into a minutes-long hang when an
 * upstream is unresponsive. Adjust here to tune all requests at once.
 *
 * @return array<int,int>
 */
function httpTimeoutOptions(): array
{
    return [
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT        => 15,
    ];
}

/**
 * Request headers for the Kamereon API.
 */
function kamereonHeaders(string $token): array
{
    return [
        'apikey: ' . KAMEREON_API_KEY,
        'x-gigya-id_token: ' . $token,
    ];
}

/** Exception code if Renault does not accept any more requests for now. */
const LIMIT_REACHED = 429;

/** After that, no data is requested for this time. Commands are sent anyway. */
const PAUSE_SECONDS = 3600;

/**
 * End of the pause after too many requests as a timestamp, 0 without a pause.
 */
function pausedUntil(): int
{
    $until = privateFileRead(pausePath())['until'] ?? 0;
    $rest  = $until - time();
    // More than the full pause is only possible if the clock was changed
    return $rest > 0 && $rest <= PAUSE_SECONDS ? $until : 0;
}

function startPause(): void
{
    privateFileWrite(pausePath(), ['until' => time() + PAUSE_SECONDS]);
}

/**
 * Start a pause if the answer says that there were too many requests.
 */
function checkRequestLimit(int $status, string $body): void
{
    if ($status === 429 || str_contains($body, 'err.func.wired.overloaded')) {
        startPause();
    }
}

/**
 * Perform any request to the Kamereon API. If Renault does not accept the access
 * token any more, the request is repeated once with a new one.
 *
 * @param array $options   Additional cURL options, without headers
 * @param array $headers   Additional headers
 * @return array           Answer as in httpRequest()
 * @throws RuntimeException with code 0 on network errors
 */
function kamereonRequest(string $url, string $token, array $options = [], array $headers = []): array
{
    $send = fn(string $token): array => httpRequest(
        $url,
        $options + [CURLOPT_HTTPHEADER => array_merge($headers, kamereonHeaders($token))]
    );

    $response = $send($token);
    if ($response['status'] === 401) {
        $newToken = replaceAccessToken($token);
        $response = $newToken !== null ? $send($newToken) : $response;
    }
    checkRequestLimit($response['status'], $response['body']);
    return $response;
}

/**
 * @throws RuntimeException with LIMIT_REACHED during a pause
 */
function requireNoPause(): void
{
    if (pausedUntil() > 0) {
        throw new RuntimeException('Request limit reached', LIMIT_REACHED);
    }
}

/**
 * Perform a GET request to the Kamereon API.
 *
 * @throws RuntimeException on cURL or API errors, with LIMIT_REACHED during a pause
 */
function kamereonGet(string $url, string $token): array
{
    requireNoPause();
    $response = kamereonRequest($url, $token);
    requireNoPause();   // The answer may have started a pause
    return decodeAnswer($response, $url);
}

/**
 * Perform several Kamereon GET requests concurrently via curl_multi.
 *
 * Unlike kamereonGet() this does not throw: callers degrade gracefully on
 * missing data, so each request that fails (cURL error or HTTP >= 400)
 * yields null for its key instead of aborting the whole batch.
 *
 * The token may have been replaced since the caller got it, see kamereonRequest().
 *
 * @param array<string,string> $urls   Map of key => request URL
 * @return array<string,?array>        Map of key => decoded response, or null on failure
 */
function kamereonGetMulti(array $urls, string $token): array
{
    $headers = kamereonHeaders(cachedAccessToken() ?? $token);
    $mh      = curl_multi_init();
    $handles = [];

    foreach ($urls as $key => $url) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => $headers,
        ] + httpTimeoutOptions());
        curl_multi_add_handle($mh, $ch);
        $handles[$key] = $ch;
    }

    // Run all transfers concurrently, blocking on activity to avoid a busy loop.
    do {
        $status = curl_multi_exec($mh, $running);
        if ($running) {
            if (curl_multi_select($mh) === -1) {
                usleep(1000);
            }
        }
    } while ($running > 0 && $status === CURLM_OK);

    $results = [];
    foreach ($handles as $key => $ch) {
        $response = curl_multi_getcontent($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $decoded  = null;
        checkRequestLimit($httpCode, (string) $response);

        if ($httpCode < 400 && is_string($response) && $response !== '') {
            $tmp = json_decode($response, true);
            if (is_array($tmp)) {
                $decoded = $tmp;
            }
        }

        $results[$key] = $decoded;
        curl_multi_remove_handle($mh, $ch);
    }

    curl_multi_close($mh);

    return $results;
}

/**
 * Send a command to the Kamereon API.
 *
 * @return array   Answer as in httpRequest(), see judgeAnswer()
 * @throws RuntimeException with code 0 on network errors
 */
function kamereonPost(string $url, string $token, string $type, array $attributes): array
{
    return kamereonRequest($url, $token, [
        CURLOPT_POST       => true,
        CURLOPT_POSTFIELDS => json_encode(['data' => ['type' => $type, 'attributes' => $attributes]]),
    ], ['Content-type: application/vnd.api+json']);
}

/**
 * Low-level cURL wrapper. Returns every answer, whatever its HTTP status is.
 *
 * @return array{status: int, body: string, cookies: array<string,string>}
 * @throws RuntimeException with code 0 on network errors
 */
function httpRequest(string $url, array $options = []): array
{
    $cookies = [];
    $ch = curl_init($url);
    curl_setopt_array($ch, $options + [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADERFUNCTION => function ($ch, string $line) use (&$cookies): int {
            if (preg_match('/^Set-Cookie:\s*([^=;\s]+)=([^;\r\n]*)/i', $line, $match)) {
                $cookies[$match[1]] = $match[2];
            }
            return strlen($line);
        },
    ] + httpTimeoutOptions());

    $body = curl_exec($ch);

    if ($body === false) {
        throw new RuntimeException('cURL error: ' . curl_error($ch));
    }

    return ['status' => curl_getinfo($ch, CURLINFO_HTTP_CODE), 'body' => $body, 'cookies' => $cookies];
}

/**
 * Perform a request and decode its JSON answer.
 *
 * @throws RuntimeException on errors, with the HTTP status as its code
 */
function curlRequest(string $url, array $options = []): array
{
    return decodeAnswer(httpRequest($url, $options), $url);
}

/**
 * Decode the JSON of an answer.
 *
 * @throws RuntimeException on errors, with the HTTP status as its code
 */
function decodeAnswer(array $response, string $url): array
{
    if ($response['status'] >= 400) {
        // Keep only the host in the message — the full URL contains the
        // account ID and VIN, which must not leak into user-facing
        // notices, cron output, or server logs.
        $host = parse_url($url, PHP_URL_HOST) ?: 'API';
        throw new RuntimeException("HTTP {$response['status']} from {$host}", $response['status']);
    }

    $decoded = json_decode($response['body'], true);
    if ($decoded === null && json_last_error() !== JSON_ERROR_NONE) {
        throw new RuntimeException('JSON decode error: ' . json_last_error_msg(), $response['status']);
    }

    return is_array($decoded) ? $decoded : [];
}


// ─── Kamereon URL Builder ───────────────────────────────────────────

function kamereonUrl(string $path, string $country): string
{
    return KAMEREON_URL . '/commerce/v1' . $path . '?country=' . urlencode($country);
}

function kamereonCarUrl(array $car, string $endpoint, string $country, int $version = 1): string
{
    $path = '/accounts/' . urlencode($car['account_id'])
        . "/kamereon/kca/car-adapter/v{$version}/cars/" . urlencode($car['vin']) . "/{$endpoint}";
    return kamereonUrl($path, $country);
}

/**
 * Newer services of Renault, used by the Megane E-Tech among others.
 */
function kamereonKcmUrl(array $car, string $endpoint, string $country): string
{
    $path = '/accounts/' . urlencode($car['account_id'])
        . '/kamereon/kcm/v1/vehicles/' . urlencode($car['vin']) . "/{$endpoint}";
    return kamereonUrl($path, $country);
}


// ─── Kamereon API Actions ───────────────────────────────────────────

function fetchBatteryStatus(array $car, string $token, string $country): array
{
    $url = kamereonCarUrl($car, 'battery-status', $country, 2);
    return kamereonGet($url, $token);
}

function fetchCockpit(array $car, string $token, string $country): array
{
    $url = kamereonCarUrl($car, 'cockpit', $country);
    return kamereonGet($url, $token);
}

/**
 * Where the state of the charging schedule can be read, in the order in which
 * it is tried. The Megane E-Tech for example does not know 'charge-mode'.
 */
const SCHEDULE_SOURCES = ['charge-mode', 'charging-settings', 'ev-settings'];

function scheduleUrl(array $car, string $source, string $country): string
{
    return $source === 'ev-settings'
        ? kamereonKcmUrl($car, 'ev/settings', $country)
        : kamereonCarUrl($car, $source, $country);
}

/**
 * Read the charge mode from the answer of a schedule source.
 *
 * @return string "always..." without a schedule, '' if it is missing
 */
function parseChargeMode(string $source, array $response): string
{
    return (string) match ($source) {
        'ev-settings'       => strtolower($response['chargeModeRq'] ?? ''),
        'charging-settings' => $response['data']['attributes']['mode'] ?? '',
        default             => $response['data']['attributes']['chargeMode'] ?? '',
    };
}

function fetchChargeMode(array $car, string $token, string $country): array
{
    $source = $car['features']['schedule'] ?: SCHEDULE_SOURCES[0];
    return kamereonGet(scheduleUrl($car, $source, $country), $token);
}

function fetchHvacStatus(array $car, string $token, string $country): array
{
    $url = kamereonCarUrl($car, 'hvac-status', $country);
    return kamereonGet($url, $token);
}

function fetchLocation(array $car, string $token, string $country): array
{
    $url = kamereonCarUrl($car, 'location', $country);
    return kamereonGet($url, $token);
}

// The following commands return the answer of kamereonPost()

function sendHvacStart(array $car, string $token, string $country, int $targetTemp = 21): array
{
    $url = kamereonCarUrl($car, 'actions/hvac-start', $country);
    return kamereonPost($url, $token, 'HvacStart', [
        'action'            => 'start',
        'targetTemperature' => (string) $targetTemp,
    ]);
}

/**
 * Ways to start charging, in the order in which they are tried: the one of the
 * Zoe, the one of the Megane E-Tech, and the one of the Dacia Spring until 2024.
 */
const CHARGE_START_WAYS = ['kca', 'kcm', 'kcm-resume'];

/**
 * Start charging in one of the known ways.
 */
function sendChargingStart(array $car, string $way, string $token, string $country): array
{
    [$url, $type, $action] = match ($way) {
        'kca'        => [kamereonCarUrl($car, 'actions/charging-start', $country), 'ChargingStart', 'start'],
        'kcm'        => [kamereonKcmUrl($car, 'charge/start', $country), 'ChargingStart', 'start'],
        'kcm-resume' => [kamereonKcmUrl($car, 'charge/pause-resume', $country), 'ChargePauseResume', 'resume'],
    };
    return kamereonPost($url, $token, $type, ['action' => $action]);
}

function sendChargeMode(array $car, string $token, string $country, bool $scheduleMode): array
{
    $action = $scheduleMode ? 'schedule_mode' : 'always_charging';
    $url    = kamereonCarUrl($car, 'actions/charge-mode', $country);
    return kamereonPost($url, $token, 'ChargeMode', ['action' => $action]);
}

/**
 * Charges of the last month.
 */
function chargingHistoryUrl(array $car, string $country): string
{
    return kamereonCarUrl($car, 'charges', $country)
        . '&start=' . date('Ymd', strtotime('-1 month')) . '&end=' . date('Ymd');
}

function fetchChargingHistory(array $car, string $token, string $country): array
{
    return kamereonGet(chargingHistoryUrl($car, $country), $token);
}


// ─── Weather ────────────────────────────────────────────────────────

/** Source of the weather. Its licence requires this link next to the data. */
const WEATHER_LINK = '<a href="https://open-meteo.com/" target="_blank" rel="noopener noreferrer">Open-Meteo</a>';

/** Open-Meteo has no older data. */
const WEATHER_MAX_DAYS = 92;

/** WMO codes used by Open-Meteo and their names as keys of $lng. */
const WEATHER_NAMES = [
    0  => 'clear sky',
    1  => 'mainly clear',
    2  => 'partly cloudy',
    3  => 'overcast',
    45 => 'fog',
    48 => 'freezing fog',
    51 => 'light drizzle',
    53 => 'drizzle',
    55 => 'heavy drizzle',
    56 => 'freezing drizzle',
    57 => 'freezing drizzle',
    61 => 'light rain',
    63 => 'rain',
    65 => 'heavy rain',
    66 => 'freezing rain',
    67 => 'freezing rain',
    71 => 'light snow',
    73 => 'snow',
    75 => 'heavy snow',
    77 => 'snow grains',
    80 => 'light rain showers',
    81 => 'rain showers',
    82 => 'heavy rain showers',
    85 => 'light snow showers',
    86 => 'heavy snow showers',
    95 => 'thunderstorm',
    96 => 'thunderstorm with hail',
    97 => 'heavy thunderstorm',
    99 => 'thunderstorm with hail',
];

/**
 * Address for the weather at a place in the hour closest to a point in time. The
 * position is rounded to about one kilometre, Open-Meteo does not have to know more.
 */
function weatherUrl(float $lat, float $lon, int $time): string
{
    $hour = gmdate('Y-m-d\TH:00', $time + 1800);
    return 'https://api.open-meteo.com/v1/forecast?' . http_build_query([
        'latitude'   => round($lat, 2),
        'longitude'  => round($lon, 2),
        'hourly'     => 'temperature_2m,weather_code',
        'timezone'   => 'GMT',
        'start_hour' => $hour,
        'end_hour'   => $hour,
    ]);
}

/**
 * @param string $url   Result of weatherUrl()
 * @return array{temperature: float, code: int}
 * @throws RuntimeException if there is no answer or no data
 */
function fetchWeather(string $url): array
{
    $data        = curlRequest($url);
    $temperature = $data['hourly']['temperature_2m'][0] ?? null;
    $code        = $data['hourly']['weather_code'][0] ?? null;
    if ($temperature === null || $code === null) {
        throw new RuntimeException('No weather received', 500);
    }
    return ['temperature' => $temperature, 'code' => (int) $code];
}

/**
 * Description of a WMO code, empty if it is not known.
 */
function weatherText(int|string $code, array $lng): string
{
    $name = $code === '' ? null : WEATHER_NAMES[$code] ?? null;
    return $name === null ? '' : $lng[$name];
}


// ─── Notification Helpers ───────────────────────────────────────────

/**
 * Send a mail to the user. Without a header with the character set, umlauts would
 * be shown wrongly by some mail programs.
 */
function sendMail(array $config, string $subject, string $message): void
{
    if (!function_exists('mail')) {
        return;   // Switched off by some hosting providers
    }
    mail($config['email'], '=?UTF-8?B?' . base64_encode($subject) . '?=', $message, [
        'MIME-Version'              => '1.0',
        'Content-Type'              => 'text/plain; charset=UTF-8',
        'Content-Transfer-Encoding' => '8bit',
    ]);
}

/**
 * Execute a command safely with the message as escaped argument.
 */
function execSafe(string $command, string $message): void
{
    if ($command === '' || !function_exists('shell_exec')) {
        return;
    }
    $escaped = escapeshellarg($message);
    shell_exec($command . ' ' . $escaped);
}


// ─── CSV / Database ─────────────────────────────────────────────────

/**
 * Append a row to the CSV database with file locking.
 *
 * Like all private files, it starts with PRIVATE_FILE_GUARD. An existing file
 * keeps its columns, even if the vehicle can do more or less by now.
 *
 * @param array<string,mixed> $row      Values by column name
 * @param string[]            $header   Columns of a new file
 * @return bool                         False if the row could not be written
 */
function csvAppend(string $path, array $row, array $header): bool
{
    $fp = @fopen($path, 'a+');
    if ($fp === false) {
        return false;
    }

    $success = false;
    if (flock($fp, LOCK_EX)) {
        $size = fstat($fp)['size'];
        if ($size === 0) {
            protectFile($path);
            $success = @fwrite($fp, PRIVATE_FILE_GUARD) === strlen(PRIVATE_FILE_GUARD)
                && @fputcsv($fp, $header, ';', '"', '') !== false;
        } else {
            rewind($fp);
            fgets($fp);
            $header  = fgetcsv($fp, null, ';', '"', '') ?: $header;
            $success = true;
        }
        $fields  = array_map(fn($column) => $row[$column] ?? '', $header);
        $success = $success && @fputcsv($fp, $fields, ';', '"', '') !== false;
        if (!$success) {
            ftruncate($fp, $size);   // Leave nothing incomplete behind
        }
    }

    fclose($fp);
    return $success;
}


// ─── File Helpers ───────────────────────────────────────────────────

/** First line of private files. A web server that runs PHP never shows the rest. */
const PRIVATE_FILE_GUARD = "<?php exit; ?>\n";

/**
 * Read a file written by privateFileWrite(). Returns null if it is missing or damaged.
 */
function privateFileRead(string $path): ?array
{
    $raw  = is_file($path) ? @file_get_contents($path) : false;
    $data = $raw === false ? null : json_decode(substr($raw, strlen(PRIVATE_FILE_GUARD)), true);
    return is_array($data) ? $data : null;
}

/**
 * Save data as JSON in a PHP file that cannot be read from outside.
 *
 * The data is written to a second file that then replaces the old one. So
 * others never read an incomplete file, and nothing is lost if the disk is full.
 */
function privateFileWrite(string $path, array $data): bool
{
    $content = PRIVATE_FILE_GUARD
        . json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    $newPath = $path . '.' . bin2hex(random_bytes(4)) . '.tmp.php';

    if (@file_put_contents($newPath, '') === false) {
        return false;
    }
    protectFile($newPath);
    $isWritten = @file_put_contents($newPath, $content) === strlen($content) && @rename($newPath, $path);
    if (!$isWritten) {
        @unlink($newPath);
    }
    return $isWritten;
}

/**
 * Hide a file from other users of the server. If a cron job of root has created
 * it, it is handed over to the owner of the folder, so that the web server can read it.
 */
function protectFile(string $path): void
{
    $owner = @fileowner(dirname($path));
    if ($owner !== false && $owner !== @fileowner($path)) {
        @chown($path, $owner);
    }
    @chmod($path, 0600);   // Not possible on every file system
}

/**
 * Reduce a text to characters that are safe in a file name.
 */
function fileSafe(string $text): string
{
    return preg_replace('/[^A-Za-z0-9_-]/', '_', $text);
}


// ─── Timestamp / Date Helpers ───────────────────────────────────────

/**
 * Parse an ISO 8601 timestamp and convert to the local timezone.
 */
function parseApiTimestamp(string $isoString, string $timezone): ?DateTimeImmutable
{
    try {
        $dt = new DateTimeImmutable($isoString);
        return $dt->setTimezone(new DateTimeZone($timezone));
    } catch (\Exception $e) {
        return null;
    }
}

/**
 * Start of this request to the minute, as stored in 'last_request'. The end
 * would be wrong: if Renault answers slowly, it can be a minute later, and a
 * cron job that runs every minute would then skip the next run.
 */
function currentMinute(): int
{
    return $_SERVER['REQUEST_TIME'] - $_SERVER['REQUEST_TIME'] % 60;
}

/**
 * Whether the given number of minutes has passed since a stored minute.
 */
function minutesPassed(int $since, int $minutes): bool
{
    $seconds = $_SERVER['REQUEST_TIME'] - $since;
    // Far in the future is only possible if the clock was changed
    return $seconds >= $minutes * 60 || $seconds < -3600;
}


// ─── Page Helpers ───────────────────────────────────────────────────

/** Shown instead of a value that is not known. */
const UNKNOWN_VALUE = '–';

/**
 * Escape text for HTML content and quoted attributes.
 */
function e(string $text): string
{
    return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
}

/**
 * Value with its unit, or a dash if the value is not known.
 */
function withUnit(int|float|string $value, string $unit): string
{
    return $value === '' ? UNKNOWN_VALUE : $value . ' ' . $unit;
}

/**
 * Headers of every HTML page. Scripts and foreign content are not allowed.
 */
function sendPageHeaders(): void
{
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Frame-Options: DENY');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: no-referrer');
    header("Content-Security-Policy: default-src 'none'; base-uri 'none'; form-action 'self'; style-src 'self'; script-src 'none'; img-src 'self' data:; manifest-src 'self'");
}

/**
 * Address of a page for one vehicle. With a single vehicle, the VIN is left out.
 * Commands always contain it, because without a VIN they are meant for all vehicles.
 * Addresses end up in the browser history and in log files, so the VIN is shortened.
 *
 * @param string $command   Optional command, for example 'acnow'
 */
function carUrl(string $page, array $car, array $config, string $command = ''): string
{
    $query = $command === '' ? [] : [$command];
    if ($command !== '' || count($config['vehicles']) > 1) {
        $query[] = 'vin=' . urlencode(shortVin($car, $config));
    }
    return $page . ($query === [] ? '' : '?' . implode('&', $query));
}

/**
 * carUrl(), ready to be used in an HTML attribute.
 */
function carLink(string $page, array $car, array $config, string $command = ''): string
{
    return e(carUrl($page, $car, $config, $command));
}

function redirect(string $url): void
{
    header('Location: ' . $url, true, 303);
    exit;
}


// ─── JSON Output ────────────────────────────────────────────────────

/** Has to be raised if existing keys of the JSON output change. */
const JSON_FORMAT = 1;

/**
 * Send an answer to "index.php?json" and stop.
 */
function sendJson(array $data, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    exit(json_encode(['format' => JSON_FORMAT] + $data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . "\n");
}


// ─── Browser Session ────────────────────────────────────────────────

/** Cookie of the PHP session. */
const SESSION_COOKIE = 'zoephp';

function startBrowserSession(): void
{
    session_name(SESSION_COOKIE);
    session_start(['use_strict_mode' => 1] + cookieOptions('cookie_'));
    $_SESSION['csrf_token'] ??= bin2hex(random_bytes(16));
}

/**
 * Cookies are only sent to this script and are not readable for scripts in the browser.
 */
function cookieOptions(string $prefix = ''): array
{
    return [
        $prefix . 'path'     => rtrim(dirname($_SERVER['SCRIPT_NAME']), '/\\') . '/',
        $prefix . 'httponly' => true,
        $prefix . 'secure'   => ($_SERVER['HTTPS'] ?? 'off') !== 'off',
        $prefix . 'samesite' => 'Strict',
    ];
}

/**
 * Messages that were left for this page. They are only shown once.
 *
 * @return string[]
 */
function takeNotices(): array
{
    $notices = $_SESSION['notices'] ?? [];
    unset($_SESSION['notices']);
    return $notices;
}
