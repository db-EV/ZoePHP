<?php
/**
 * Common start of every page: helper functions, configuration and language.
 *
 * Provides $config, $lng and $language_code.
 */
require __DIR__ . '/api-keys.php';
require __DIR__ . '/functions.php';
require __DIR__ . '/config-store.php';
require __DIR__ . '/renault-account.php';

$config = configLoad();

require __DIR__ . '/lng/' . languageCode($config) . '.php';
