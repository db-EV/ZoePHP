<?php
/**
 * Renault EV Dashboard — Debug / Raw API Response Viewer
 */
require __DIR__ . '/bootstrap.php';

header('Content-Type: text/plain; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

$car     = isConfigured($config) ? findVehicle($config, formText($_GET, 'vin')) : null;
$country = $config['country'];

if ($car === null) {
    die("Error: No vehicle found. Open settings.php first to sign in.\n");
}

try {
    $token = accessToken($config);
} catch (RuntimeException $e) {
    die('Error: ' . $e->getMessage() . "\n");
}

$endpoints = [
    'battery-status' => fn() => fetchBatteryStatus($car, $token, $country),
    'cockpit'        => fn() => fetchCockpit($car, $token, $country),
    'charge-mode'    => fn() => fetchChargeMode($car, $token, $country),
    'hvac-status'    => fn() => fetchHvacStatus($car, $token, $country),
    'location'       => fn() => fetchLocation($car, $token, $country),
];

foreach ($endpoints as $name => $fetcher) {
    echo "{$name}: ";
    try {
        $data = $fetcher();
        echo json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    } catch (RuntimeException $e) {
        echo "ERROR — " . $e->getMessage();
    }
    echo "\n\n";
}
