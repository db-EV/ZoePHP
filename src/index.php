<?php
/**
 * Renault EV Dashboard — Main Entry Point
 *
 * Shows a vehicle, sends commands, updates all vehicles as a cron job and
 * passes on their data as JSON.
 */
require __DIR__ . '/bootstrap.php';
require __DIR__ . '/vehicle.php';

// ─── Parse Commands ─────────────────────────────────────────────────

// "php index.php acnow 001234" is the same as "index.php?acnow&vin=001234". The
// last 6 characters of the VIN are sufficient. Without a VIN, all vehicles are meant.
$input = $_GET;
if (PHP_SAPI === 'cli') {
    $input = [($argv[1] ?? '') => ''] + (isset($argv[2]) ? ['vin' => $argv[2]] : []);
}

$isCron   = isset($input['cron']);
$isJson   = isset($input['json']);
$commands = array_keys(array_intersect_key(COMMANDS, $input));

// cmon and cmoff are mutually exclusive
if (in_array('cmon', $commands, true)) {
    $commands = array_diff($commands, ['cmoff']);
}

// Other programs only read. They send commands without the JSON output.
if ($isJson && ($isCron || $commands !== [])) {
    sendJson(['error' => 'bad_request'], 400);
}

// Messages about commands of the previous request, see below
$notices = [];
if (!$isCron && !$isJson && $commands === [] && isset($_COOKIE[SESSION_COOKIE])) {
    startBrowserSession();
    $notices = takeNotices();
    session_write_close();
}

if ($isCron) {
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
} elseif (!$isJson) {
    sendPageHeaders();
}

if ($isJson && !is_writable(dataDir())) {
    sendJson(['error' => 'not_writable'], 503);
}
if (($isCron || PHP_SAPI === 'cli') && !is_writable(dataDir())) {
    exit("DATA FOLDER NOT WRITABLE - run the script as the same user as the web server\n");
}
if (!isConfigured($config)) {
    if ($isJson) {
        sendJson(['error' => 'not_configured'], 503);
    }
    if ($isCron || PHP_SAPI === 'cli') {
        exit("NOT CONFIGURED - open settings.php in a browser\n");
    }
    redirect('settings.php');
}

// An empty VIN is a mistake of the caller and must not address all vehicles
$vin = formText($input, 'vin');
$car = findVehicle($config, $vin);
if ($car === null || (isset($input['vin']) && $vin === '')) {
    if ($isJson) {
        sendJson(['error' => 'unknown_vehicle'], 404);
    }
    http_response_code(404);
    exit('UNKNOWN VEHICLE');
}

$vehicles = isset($input['vin']) ? [$car] : $config['vehicles'];

// ─── Cron ───────────────────────────────────────────────────────────

if ($isCron) {
    foreach ($vehicles as $vehicle) {
        $result = processVehicle($vehicle, $config, $commands, RUN_CRON, $lng);
        echo count($vehicles) > 1 ? "{$vehicle['name']}: {$result['status']}\n" : $result['status'];
    }
    exit;
}

// ─── JSON ───────────────────────────────────────────────────────────

if ($isJson) {
    $output = [];
    foreach ($vehicles as $vehicle) {
        $output[] = vehicleJson(processVehicle($vehicle, $config, [], RUN_JSON, $lng), $config, $lng);
    }
    sendJson(['limit_until' => pausedUntil() ?: null, 'vehicles' => $output]);
}

// ─── Dashboard ──────────────────────────────────────────────────────

$result  = processVehicle($car, $config, $commands, RUN_PAGE, $lng);
$car     = $result['car'];
$session = $result['session'];
$notices = array_merge($notices, $result['notices']);

// The page shows one vehicle, but the commands may be meant for the others as well
if ($commands !== []) {
    foreach ($vehicles as $vehicle) {
        if ($vehicle['vin'] !== $car['vin']) {
            foreach (processVehicle($vehicle, $config, $commands, RUN_PAGE, $lng)['notices'] as $notice) {
                $notices[] = $vehicle['name'] . ': ' . $notice;
            }
        }
    }

    // Leave the address with the command, so that reloading the page does not send it again
    if (PHP_SAPI !== 'cli') {
        startBrowserSession();
        $_SESSION['notices'] = $notices;
        redirect(carUrl('index.php', $car, $config));
    }
}
$problem = abrpProblem($car, $session);
if ($problem !== '') {
    $notices[] = $lng['ABRP reports'] . ': ' . $problem;
}
$notices = array_unique($notices);

// Calculate "ready" time
$readyTime = $lng['Soon'];
if ($session['charging_status'] == 1 && $session['charging_time'] !== '') {
    $statusTime = DateTimeImmutable::createFromFormat('d.m.YH:i', $session['status_date'] . $session['status_time']);
    if ($statusTime) {
        $readyTime = $statusTime->modify('+' . (int) $session['charging_time'] . ' minutes')->format('H:i');
    }
}

require __DIR__ . '/templates/dashboard.php';
