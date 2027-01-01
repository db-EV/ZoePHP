<?php
/**
 * Renault EV Dashboard — Charging History
 */
require __DIR__ . '/bootstrap.php';

sendPageHeaders();

$car = isConfigured($config) ? findVehicle($config, formText($_GET, 'vin')) : null;
if ($car === null) {
    redirect('index.php');
}

$timezone = configTimezone($config);
$charges  = [];
$notices  = [];

try {
    $historyData = fetchChargingHistory($car, accessToken($config), $config['country']);

    $rawCharges = $historyData['data']['attributes']['charges'] ?? [];

    // Sort by start date descending
    usort($rawCharges, fn($a, $b) => ($b['chargeStartDate'] ?? '') <=> ($a['chargeStartDate'] ?? ''));

    // Transform into template-friendly format
    foreach ($rawCharges as $entry) {
        if (empty($entry['chargeStartDate']) || empty($entry['chargeEndDate']) || empty($entry['chargeEnergyRecovered'])) {
            continue;
        }

        // Reuse the shared timestamp helper (parses and converts to the
        // local timezone, returns null on a malformed value).
        $startDt = parseApiTimestamp($entry['chargeStartDate'], $timezone);
        $endDt   = parseApiTimestamp($entry['chargeEndDate'], $timezone);
        if ($startDt === null || $endDt === null) {
            continue;
        }

        $diffMinutes = (int) (($endDt->getTimestamp() - $startDt->getTimestamp()) / 60);
        $energy      = round($entry['chargeEnergyRecovered'], 2);
        $avgPower    = $diffMinutes > 0 ? round($energy * 60 / $diffMinutes, 2) : 0;

        $charges[] = [
            'start_date'   => $startDt->format('d.m.Y'),
            'start_time'   => $startDt->format('H:i'),
            'end_date'     => $endDt->format('d.m.Y'),
            'end_time'     => $endDt->format('H:i'),
            'energy'       => $energy,
            'duration_min' => $diffMinutes,
            'avg_power'    => $avgPower,
            'end_status'   => $entry['chargeEndStatus'] ?? '',
        ];
    }
} catch (RuntimeException $e) {
    $notices[] = isLoginExpired($e) ? $lng['Your login has expired.'] : explainError($e, $config, $lng);
}

// ─── Render ─────────────────────────────────────────────────────────

require __DIR__ . '/templates/history.php';
