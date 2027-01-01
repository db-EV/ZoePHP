<?php
/**
 * The Renault account: signing in, vehicles of the account and what they can do.
 *
 * The password is only used for signing in. Gigya exchanges it for a login
 * token, which is saved instead and later traded for access tokens (JWT).
 *
 * The two-factor steps follow https://github.com/hacf-fr/renault-api (MIT).
 */

const GIGYA_ERROR_PASSWORD   = 403042;
const GIGYA_ERROR_LIMIT      = 403048;
const GIGYA_ERROR_TWO_FACTOR = 403101;
const GIGYA_ERROR_CODE       = 400006;

const ACCESS_TOKEN_SECONDS = 87000;

/** Younger access tokens are not replaced, because a refusal then has another reason. */
const ACCESS_TOKEN_MIN_AGE = 3600;


// ─── Gigya ──────────────────────────────────────────────────────────

/**
 * Send a request to Gigya.
 *
 * @param array $account      Needs 'country', 'gmid' and 'ucid', usually the configuration
 * @param bool  $withDevice   Identify this installation, required for signing in
 * @return array              A demand for a second factor is returned like a success
 * @throws RuntimeException   with Gigya's error number or the HTTP status as its code
 */
function gigyaRequest(string $endpoint, array $params, array $account, bool $withDevice = false): array
{
    $params += ['APIKey' => $account['country'] === 'LU' ? GIGYA_API_KEY_LU : GIGYA_API_KEY];
    $options = [];
    if ($withDevice && $account['gmid'] !== '') {
        // Gigya expects its own values back unchanged, so they are not encoded
        $cookies = array_map(fn($name, $id) => "{$name}={$id}", array_keys(deviceIds($account)), deviceIds($account));
        $options[CURLOPT_COOKIE] = implode('; ', $cookies);
    }

    // The two-factor endpoints only accept GET
    $url = GIGYA_URL . '/' . $endpoint;
    if (str_starts_with($endpoint, 'accounts.tfa.')) {
        $url .= '?' . http_build_query($params);
    } else {
        $options[CURLOPT_POST]       = true;
        $options[CURLOPT_POSTFIELDS] = http_build_query($params);
    }

    $response = curlRequest($url, $options);
    $error    = (int) ($response['errorCode'] ?? 0);
    if ($error === GIGYA_ERROR_LIMIT) {
        startPause();
    }
    if ($error !== 0 && $error !== GIGYA_ERROR_TWO_FACTOR) {
        throw new RuntimeException("Gigya error {$error}", $error);
    }
    return $response;
}

/**
 * @return array<string,string> The known device IDs
 */
function deviceIds(array $account): array
{
    return array_filter(['gmid' => $account['gmid'], 'ucid' => $account['ucid']]);
}

/**
 * Get IDs that identify this installation from now on.
 *
 * @return array{gmid: string, ucid: string}
 */
function registerDevice(array $account): array
{
    $key      = $account['country'] === 'LU' ? GIGYA_API_KEY_LU : GIGYA_API_KEY;
    $response = httpRequest(GIGYA_URL . '/accounts.webSdkBootstrap?' . http_build_query(['APIKey' => $key]));
    if (empty($response['cookies']['gmid'])) {
        throw new RuntimeException('No device ID received', $response['status']);
    }
    return [
        'gmid' => $response['cookies']['gmid'],
        'ucid' => $response['cookies']['ucid'] ?? '',
    ];
}

/**
 * Read a required text from an answer.
 */
function requiredField(array $response, string $key): string
{
    if (empty($response[$key]) || !is_string($response[$key])) {
        throw new RuntimeException("Missing {$key} in response", 500);
    }
    return $response[$key];
}


// ─── Signing In ─────────────────────────────────────────────────────

/**
 * Exchange the password for a login token.
 *
 * @return array   Either login_token and person_id, or reg_token if Renault asks for a second factor
 * @throws RuntimeException if the login fails
 */
function accountLogin(array $account, string $email, string $password): array
{
    $login = gigyaRequest('accounts.login', ['loginID' => $email, 'password' => $password], $account, true);
    if (($login['errorCode'] ?? 0) === GIGYA_ERROR_TWO_FACTOR) {
        return ['reg_token' => requiredField($login, 'regToken')];
    }

    $token = requiredField($login['sessionInfo'] ?? [], 'cookieValue');
    $info  = gigyaRequest('accounts.getAccountInfo', ['login_token' => $token], $account);

    return [
        'login_token' => $token,
        'person_id'   => requiredField($info['data'] ?? [], 'personId'),
    ];
}

/**
 * Start the second factor. The account needs its device IDs, see registerDevice().
 *
 * @return string   Assertion that all further steps need
 */
function twoFactorStart(array $account, string $regToken): string
{
    $params = ['regToken' => $regToken, 'provider' => 'gigyaEmail', 'mode' => 'verify'] + deviceIds($account);
    return requiredField(gigyaRequest('accounts.tfa.initTFA', $params, $account, true), 'gigyaAssertion');
}

/**
 * Addresses that Renault can send the code to.
 *
 * @return array<string,string>   Masked addresses by ID
 */
function twoFactorEmails(array $account, string $assertion): array
{
    $response = gigyaRequest('accounts.tfa.email.getEmails', ['gigyaAssertion' => $assertion], $account, true);
    return array_column($response['emails'] ?? [], 'obfuscated', 'id');
}

/**
 * @return string   Token that is needed to check the code
 */
function twoFactorSendCode(array $account, string $assertion, string $emailId, string $language): string
{
    $params = ['gigyaAssertion' => $assertion, 'emailID' => $emailId, 'lang' => $language];
    return requiredField(gigyaRequest('accounts.tfa.email.sendVerificationCode', $params, $account, true), 'phvToken');
}

/**
 * Check the code and make Renault trust this installation. After that, the
 * login has to be repeated.
 *
 * @param array $pending   Needs 'assertion', 'phv_token' and 'reg_token'
 * @throws RuntimeException with GIGYA_ERROR_CODE if the code is wrong
 */
function twoFactorFinish(array $account, array $pending, string $code): void
{
    $verified = gigyaRequest('accounts.tfa.email.completeVerification', [
        'gigyaAssertion' => $pending['assertion'],
        'phvToken'       => $pending['phv_token'],
        'code'           => $code,
    ], $account, true);

    // Renault asks again after about 30 days
    gigyaRequest('accounts.tfa.finalizeTFA', [
        'gigyaAssertion'    => $pending['assertion'],
        'providerAssertion' => requiredField($verified, 'providerAssertion'),
        'regToken'          => $pending['reg_token'],
        'tempDevice'        => 'false',
    ], $account, true);
}

/**
 * Get a valid access token for the Kamereon API, from the cache if possible.
 *
 * @throws RuntimeException if there is none, see isLoginExpired()
 */
function accessToken(array $config): string
{
    $cached = cachedAccessToken();
    if ($cached !== null) {
        return $cached;
    }

    $response = gigyaRequest('accounts.getJWT', [
        'login_token' => $config['login_token'],
        'fields'      => 'data.personId,data.gigyaDataCenter',
        'expiration'  => ACCESS_TOKEN_SECONDS,
    ], $config);

    $token = requiredField($response, 'id_token');
    privateFileWrite(tokenPath(), [
        'jwt_token' => $token,
        'created'   => time(),
        'expires'   => time() + ACCESS_TOKEN_SECONDS - 600,
    ]);
    return $token;
}

function cachedAccessToken(): ?string
{
    $cached = privateFileRead(tokenPath());
    return $cached !== null && $cached['expires'] > time() ? $cached['jwt_token'] : null;
}

/**
 * Get a new access token after Renault has refused one.
 *
 * @return string|null   Null if there is no better one
 */
function replaceAccessToken(string $refused): ?string
{
    $cached = privateFileRead(tokenPath());
    if ($cached !== null && $cached['jwt_token'] !== $refused) {
        return $cached['jwt_token'];   // Already replaced
    }
    if (($cached['created'] ?? 0) > time() - ACCESS_TOKEN_MIN_AGE) {
        return null;
    }

    forgetAccessToken();
    try {
        return accessToken(configLoad());
    } catch (RuntimeException $e) {
        return null;
    }
}

/**
 * Forget the access token, for example because the account has changed.
 */
function forgetAccessToken(): void
{
    if (is_file(tokenPath())) {
        unlink(tokenPath());
    }
}

/**
 * Whether accessToken() has failed because the user has to sign in again.
 * Everything but Gigya's 4xxxxx may be a temporary problem.
 */
function isLoginExpired(RuntimeException $e): bool
{
    return $e->getCode() >= 400000 && $e->getCode() < 500000 && $e->getCode() !== GIGYA_ERROR_LIMIT;
}

/**
 * Explain an error to the user, without internal details.
 */
function explainError(RuntimeException $e, array $config, array $lng): string
{
    if (pausedUntil() > 0 && in_array($e->getCode(), [LIMIT_REACHED, GIGYA_ERROR_LIMIT], true)) {
        return limitNotice($config, $lng);
    }
    return match ($e->getCode()) {
        0                    => $lng['No connection to Renault.'],
        GIGYA_ERROR_PASSWORD => $lng['Email address or password is wrong.'],
        default              => $lng['Renault reports an error'] . ' (' . $e->getCode() . ').',
    };
}

/**
 * Tell the user until when no data is requested, see pausedUntil().
 */
function limitNotice(array $config, array $lng): string
{
    $end = (new DateTimeImmutable('@' . pausedUntil()))->setTimezone(new DateTimeZone(configTimezone($config)));
    return $lng['Renault reports too many requests. New data is available again from'] . ' ' . $end->format('H:i') . '.';
}


// ─── Vehicles of the Account ────────────────────────────────────────

/**
 * All vehicles of all accounts (My Renault, My Dacia, ...) of the user.
 *
 * @return array   Identity as in vehicleDefaults(), and 'electric'
 * @throws RuntimeException if nothing could be fetched
 */
function fetchVehicles(array $config): array
{
    $token   = accessToken($config);
    $country = $config['country'];
    $person  = kamereonGet(kamereonUrl('/persons/' . urlencode($config['person_id']), $country), $token);

    $vehicles = [];
    $failure  = null;
    foreach ($person['accounts'] ?? [] as $account) {
        $accountId = $account['accountId'] ?? '';
        if ($accountId === '') {
            continue;
        }
        try {
            $url   = kamereonUrl('/accounts/' . urlencode($accountId) . '/vehicles', $country);
            $links = kamereonGet($url, $token)['vehicleLinks'] ?? [];
        } catch (RuntimeException $e) {
            if ($e->getCode() === LIMIT_REACHED) {
                throw $e;
            }
            // Technical accounts without vehicles may refuse this request
            $failure = $e;
            continue;
        }
        foreach ($links as $link) {
            if (!empty($link['vin'])) {
                $vehicles[$link['vin']] ??= parseVehicle($link, $accountId);
            }
        }
    }

    if ($vehicles === [] && $failure !== null) {
        throw $failure;
    }
    return array_values($vehicles);
}

function parseVehicle(array $link, string $accountId): array
{
    $details = $link['vehicleDetails'] ?? [];
    $model   = trim(($details['brand']['label'] ?? '') . ' ' . ($details['model']['label'] ?? ''));
    $energy  = $details['engineEnergyType'] ?? $details['energy']['code'] ?? '';

    return [
        'vin'        => $link['vin'],
        'account_id' => $accountId,
        'model'      => $model !== '' ? $model : $link['vin'],
        'plate'      => $details['registrationNumber'] ?? '',
        'electric'   => str_starts_with($energy, 'ELEC') || $energy === 'PHEV',
    ];
}


// ─── Detecting Functions ────────────────────────────────────────────

/**
 * Find out what a vehicle can do, by trying. The script does not know any
 * models: it starts with the requests that work for the Zoe and moves on to
 * the next variant if Renault refuses one.
 *
 * @return array   See featureDefaults(). What stays open keeps its present value.
 */
function detectFeatures(array $car, string $token, string $country): array
{
    // Commands can only be tested by sending them, so they start from the beginning
    $features = array_merge($car['features'], ['charge_start' => null, 'hvac' => null, 'schedule_switch' => null]);

    $refused = true;
    foreach (SCHEDULE_SOURCES as $source) {
        $answer = probe(scheduleUrl($car, $source, $country), $token);
        if (is_array($answer) && parseChargeMode($source, $answer) !== '') {
            $features['schedule'] = $source;
            $refused = false;
            break;
        }
        $refused = $refused && $answer !== null;
    }
    if ($refused) {
        $features['schedule'] = '';
    }

    $reads = [
        'location' => kamereonCarUrl($car, 'location', $country),
        'history'  => chargingHistoryUrl($car, $country),
    ];
    foreach ($reads as $feature => $url) {
        $answer = probe($url, $token);
        if ($answer !== null) {
            $features[$feature] = isset($answer['data']['attributes']);
        }
    }
    return $features;
}

/**
 * Try a request.
 *
 * @return array|false|null   The answer, false if Renault refuses the request for this
 *                            vehicle, null if this is not clear
 */
function probe(string $url, string $token): array|false|null
{
    if (pausedUntil() > 0) {
        return null;
    }
    try {
        $response = kamereonRequest($url, $token);
    } catch (RuntimeException $e) {
        return null;
    }

    if (judgeAnswer($response) === ANSWER_ACCEPTED) {
        $decoded = json_decode($response['body'], true);
        return is_array($decoded) ? $decoded : null;
    }
    return judgeAnswer($response) === ANSWER_UNSUPPORTED ? false : null;
}

const ANSWER_ACCEPTED    = 'accepted';
const ANSWER_UNSUPPORTED = 'unsupported';   // The vehicle does not know the request
const ANSWER_UNCLEAR     = 'unclear';       // Error of Renault, another variant may work
const ANSWER_TEMPORARY   = 'temporary';     // Refused at the moment, for whatever reason

/**
 * What Renault's answer says about a request.
 *
 * @param array $response   Answer of httpRequest()
 * @return string           One of the ANSWER_ constants
 */
function judgeAnswer(array $response): string
{
    $decoded = json_decode($response['body'], true);
    if ($response['status'] < 400 && empty($decoded['errors'])) {
        return ANSWER_ACCEPTED;
    }

    $error = $decoded['errors'][0] ?? [];
    $code  = strtolower($error['errorCode'] ?? (string) $response['status']);
    $text  = $code . ' ' . strtolower($error['errorMessage'] ?? '');

    // Reasons that have to do with the present state and not with the request
    if (preg_match('/battery|privacy|progress|plug|unauthori[sz]ed|overloaded|future/', $text)) {
        return ANSWER_TEMPORARY;
    }
    // Renault's different ways to say that a vehicle does not know a request
    $refused = '/^(40[0345]|501|err\.func\..*|err\.tech\.501'
        . '|err\..*(forbidden|not-?found|invalid-body|method-?not-?allowed|access\.denied).*|err\..*\.error)$/';
    if (preg_match($refused, $code)) {
        return ANSWER_UNSUPPORTED;
    }
    return preg_match('/^(err\.|5\d\d$)/', $code) ? ANSWER_UNCLEAR : ANSWER_TEMPORARY;
}


// ─── ABRP ───────────────────────────────────────────────────────────

/** Public key of the Iternio telemetry API. */
const ABRP_API_KEY = 'fd99255b-91a0-45cd-9df5-d6baa8e50ef8';
const ABRP_URL     = 'https://api.iternio.com/1/tlm';

/**
 * Models that fit the vehicle, taken from ABRP's own list.
 *
 * @return array<string,string>   Labels by model code
 */
function fetchAbrpModels(array $car): array
{
    // {"status":"ok","result":[{"Tesla;Model 3;Standard Range":"3standard"}, ...]}
    $response = curlRequest(ABRP_URL . '/get_carmodels_list?' . http_build_query(['api_key' => ABRP_API_KEY]));
    if (!is_array($response['result'] ?? null)) {
        throw new RuntimeException('No list received', 500);
    }

    $models = [];
    foreach ($response['result'] as $entry) {
        foreach ((array) $entry as $name => $code) {
            $models[(string) $code] = str_replace(';', ' ', (string) $name);
        }
    }

    $words = searchWords($car['model']);
    $brand = array_shift($words);
    $ofBrand = filterModels($models, $brand);

    // The first telling word of the vehicle's name decides, for example "zoe" or "megane"
    foreach (array_diff($words, ['e', 'tech']) as $word) {
        $found = filterModels($ofBrand, $word);
        if ($found !== []) {
            return $found;
        }
    }
    return $ofBrand;
}

function filterModels(array $models, string $word): array
{
    // A number in the name can also have an "R" in front of it
    return array_filter(
        $models,
        fn($label, $code) => array_intersect([$word, 'r' . $word], searchWords($label . ' ' . $code)) !== [],
        ARRAY_FILTER_USE_BOTH
    );
}

/**
 * @return string[]   Words in lower case without accents
 */
function searchWords(string $text): array
{
    $plain = strtolower(str_replace(['é', 'É', 'ë', 'Ë'], 'e', $text));
    return preg_split('/[^a-z0-9]+/', $plain, -1, PREG_SPLIT_NO_EMPTY) ?: [''];
}
