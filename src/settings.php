<?php
/**
 * Renault EV Dashboard — Setup and Settings
 *
 * First start: sign in, confirm a code if Renault asks for one, select
 * vehicles. After that, this page changes the settings.
 *
 * Every form is answered with a redirect, so that reloading a page never
 * repeats an action. What is needed in between is kept in the PHP session:
 *   tfa        Login that waits for the code, without the readable password
 *   vehicles   Vehicles found in the account
 *   drafts     Entries on the settings page that are not saved yet, by VIN
 *   notices    Messages for the next page
 */
require __DIR__ . '/bootstrap.php';
require __DIR__ . '/settings-actions.php';

if (PHP_SAPI === 'cli') {
    setCommandFromCli($config, $argv);
    exit;
}

startBrowserSession();

// ─── Actions ────────────────────────────────────────────────────────

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['csrf_token'], formText($_POST, 'csrf_token'))) {
        redirect(pageWithNotice('settings.php', $lng['The page has expired. Please try again.']));
    }
    redirect(handleAction($config, $_POST, $lng));
}

// ─── Pages ──────────────────────────────────────────────────────────

$page = formText($_GET, 'page');
$car  = findVehicle($config, formText($_GET, 'vin')) ?? findVehicle($config);

if ($page === 'code' && !isset($_SESSION['tfa'])) {
    $page = 'login';
}
if ($config['login_token'] === '' && $page !== 'code') {
    $page = 'login';
} elseif (!isConfigured($config) && !in_array($page, ['login', 'code', 'confirm'], true)) {
    $page = 'select';
}

if ($page === 'export') {
    exportDatabase($car);
    exit;
}

sendPageHeaders();

$csrfToken = $_SESSION['csrf_token'];
$notices   = takeNotices();

switch ($page) {
    case 'login':
        unset($_SESSION['tfa']);
        if (!is_writable(dataDir())) {
            $notices[] = notWritableNotice($lng);
        }
        $email     = $_SESSION['login']['email'] ?? $config['email'];
        $country   = $_SESSION['login']['country'] ?? ($config['country'] ?: browserCountry());
        $pageTitle = 'ZoePHP';
        require __DIR__ . '/templates/login.php';
        break;

    case 'code':
        $pending   = $_SESSION['tfa'];
        $pageTitle = $lng['Two-factor authentication'];
        require __DIR__ . '/templates/code.php';
        break;

    case 'select':
        $vehicles = [];
        try {
            $vehicles = accountVehicles($config, isset($_GET['reload']));
            if ($vehicles === []) {
                $notices[] = $lng['There are no vehicles in this account.'];
            }
        } catch (RuntimeException $e) {
            if (isLoginExpired($e)) {
                redirect(pageWithNotice('settings.php?page=login', $lng['Your login has expired.']));
            }
            $notices[] = explainError($e, $config, $lng);
        }
        $pageTitle = $lng['Select vehicles'];
        require __DIR__ . '/templates/select.php';
        break;

    case 'models':
        $models = [];
        try {
            $models = fetchAbrpModels($car);
            if ($models === []) {
                $notices[] = $lng['No matching model was found. Please enter the code in the settings.'];
            }
        } catch (RuntimeException $e) {
            $notices[] = $lng["ABRP's list could not be loaded."];
        }
        $capacity  = estimatedCapacity($car);
        $current   = findVehicle(withDrafts($config), $car['vin'])['abrp_model'];
        $pageTitle = $lng['Select ABRP model'];
        require __DIR__ . '/templates/models.php';
        break;

    case 'confirm':
        $isSignOut = $car === null || !isset($_GET['csv']);
        $pageTitle = $lng['Settings'];
        require __DIR__ . '/templates/confirm.php';
        break;

    default:
        // Only some ways lead back to entries that are not saved yet
        if (!isset($_GET['draft'])) {
            unset($_SESSION['drafts']);
        }
        $saved  = $config;
        $config = withDrafts($config);
        $car    = findVehicle($config, $car['vin']);
        $dataDir = draftDataDir();
        if ($config !== $saved || $dataDir !== dataDir()) {
            $notices[] = $lng['Press Save to apply the changes.'];
        }
        $pageTitle = $lng['Settings'];
        require __DIR__ . '/templates/settings.php';
}
