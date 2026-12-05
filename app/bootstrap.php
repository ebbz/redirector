<?php
declare(strict_types=1);

const APP_TIMEZONE = 'Europe/Amsterdam';

function appConfig(): array
{
    static $config = null;
    if (is_array($config)) {
        return $config;
    }

    $path = dirname(__DIR__) . '/config.php';
    if (!is_file($path)) {
        throw new RuntimeException('The config.php file is missing. Copy config.example.php and configure it.');
    }

    $loaded = require $path;
    if (!is_array($loaded)) {
        throw new RuntimeException('The config.php file must return a configuration array.');
    }

    $database = $loaded['database'] ?? null;
    $admin = $loaded['admin'] ?? null;
    if (
        !is_array($database)
        || !is_string($database['dsn'] ?? null)
        || $database['dsn'] === ''
        || !is_string($database['username'] ?? null)
        || !is_string($database['password'] ?? null)
        || !is_array($admin)
        || !is_string($admin['username'] ?? null)
        || $admin['username'] === ''
        || !is_string($admin['password_hash'] ?? null)
        || $admin['password_hash'] === ''
        || password_get_info($admin['password_hash'])['algo'] === null
    ) {
        throw new RuntimeException('The config.php file is missing required database or admin settings.');
    }

    $config = $loaded;
    return $config;
}

function database(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $settings = appConfig()['database'];

    $pdo = new PDO($settings['dsn'], $settings['username'], $settings['password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);

    return $pdo;
}

function escape(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function isValidDestinationUrl(string $url): bool
{
    if ($url === '' || strlen($url) > 2048 || preg_match('/[\x00-\x20\x7f]/', $url)) {
        return false;
    }

    try {
        $parts = parse_url($url);
    } catch (ValueError) {
        return false;
    }

    return filter_var($url, FILTER_VALIDATE_URL) !== false
        && is_array($parts)
        && isset($parts['scheme'], $parts['host'])
        && in_array(strtolower($parts['scheme']), ['http', 'https'], true);
}

function amsterdamLocalToUtc(string $value): string
{
    if (!preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/D', $value)) {
        throw new InvalidArgumentException('Enter a valid start date and time.');
    }

    $utc = new DateTimeZone('UTC');
    $localAsUtc = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $value, $utc);
    $parseErrors = DateTimeImmutable::getLastErrors();
    if (
        $localAsUtc === false
        || ($parseErrors !== false && ($parseErrors['warning_count'] > 0 || $parseErrors['error_count'] > 0))
        || $localAsUtc->format('Y-m-d\TH:i') !== $value
    ) {
        throw new InvalidArgumentException('Enter a valid start date and time.');
    }

    $timezone = new DateTimeZone(APP_TIMEZONE);
    $localTimestamp = $localAsUtc->getTimestamp();
    $transitions = $timezone->getTransitions($localTimestamp - 86400, $localTimestamp + 86400);
    if ($transitions === false) {
        throw new RuntimeException('Unable to resolve the configured timezone.');
    }

    $matches = [];
    foreach ($transitions as $transition) {
        $candidateTimestamp = $localTimestamp - (int) $transition['offset'];
        $candidate = (new DateTimeImmutable('@' . $candidateTimestamp))->setTimezone($timezone);
        if ($candidate->format('Y-m-d\TH:i') === $value) {
            $matches[$candidateTimestamp] = true;
        }
    }

    if (count($matches) === 0) {
        throw new InvalidArgumentException('That local time does not exist because of the daylight-saving change.');
    }
    if (count($matches) > 1) {
        throw new InvalidArgumentException('That local time occurs twice because of the daylight-saving change; choose another time.');
    }

    $timestamp = (int) array_key_first($matches);
    return gmdate('Y-m-d H:i:s', $timestamp);
}

function utcToAmsterdamInput(string $value): string
{
    $utc = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, new DateTimeZone('UTC'));
    if ($utc === false) {
        throw new RuntimeException('A stored rule has an invalid start time.');
    }

    return $utc->setTimezone(new DateTimeZone(APP_TIMEZONE))->format('Y-m-d\TH:i');
}

function startAdminSession(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    session_name('redirector_admin');
    session_set_cookie_params([
        'httponly' => true,
        'secure' => isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'samesite' => 'Lax',
        'path' => '/',
    ]);
    session_start();
}

function csrfToken(): string
{
    if (!isset($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['csrf_token'];
}

function verifyCsrfToken(mixed $submitted): bool
{
    return is_string($submitted)
        && isset($_SESSION['csrf_token'])
        && is_string($_SESSION['csrf_token'])
        && hash_equals($_SESSION['csrf_token'], $submitted);
}
