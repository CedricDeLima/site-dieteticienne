<?php
declare(strict_types=1);

// Public endpoint. All secrets and dependencies are outside the web root.
ini_set('display_errors', '0');
ini_set('log_errors', '1');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private, max-age=0');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');

function contact_response(int $status, string $code, array $extra = []): never
{
    http_response_code($status);
    echo json_encode(['ok' => $status >= 200 && $status < 300, 'code' => $code] + $extra,
        JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    exit;
}

/** Diagnostic volontaire, uniquement dans les journaux privés de l'hébergement.
 * Ne jamais afficher les valeurs de configuration, chemins ou erreurs SMTP au visiteur.
 */
function contact_not_ready(string $reason, int $status = 503): never
{
    if (($_GET['diagnostic'] ?? '') === '1') {
        error_log('Emi contact diagnostic: ' . $reason);
    }
    contact_response($status, 'unavailable', ['available' => false]);
}

function contact_config_reason(mixed $cfg): string
{
    if (!is_array($cfg)) return 'CONFIG_NOT_ARRAY';
    if (($cfg['enabled'] ?? false) !== true) return 'CONFIG_DISABLED';
    $origins = $cfg['origins'] ?? null;
    if (!is_array($origins) || !$origins) return 'CONFIG_ORIGINS';
    foreach ($origins as $origin) {
        if (!is_string($origin) ||
            !in_array($origin, ['https://www.emi-nutrition.fr', 'https://emi-nutrition.fr'], true)) {
            return 'CONFIG_ORIGINS';
        }
    }
    if (($cfg['smtp_host'] ?? '') !== 'smtp.mail.ovh.net' || ($cfg['smtp_port'] ?? 0) !== 465) {
        return 'CONFIG_SMTP_HOST_PORT';
    }
    if (!is_string($cfg['smtp_username'] ?? null) ||
        filter_var($cfg['smtp_username'], FILTER_VALIDATE_EMAIL) === false ||
        !str_ends_with(strtolower($cfg['smtp_username']), '@emi-nutrition.fr')) {
        return 'CONFIG_SMTP_USERNAME';
    }
    if (!is_string($cfg['smtp_password'] ?? null) || $cfg['smtp_password'] === '') {
        return 'CONFIG_SMTP_PASSWORD_MISSING';
    }
    if (($cfg['recipient'] ?? '') !== 'contact@emi-nutrition.fr') return 'CONFIG_RECIPIENT';
    if (!is_bool($cfg['ack_enabled'] ?? null)) return 'CONFIG_ACK_ENABLED';
    if (!is_string($cfg['rate_secret'] ?? null) ||
        preg_match('/\A[a-f0-9]{64}\z/i', $cfg['rate_secret']) !== 1) {
        return 'CONFIG_RATE_SECRET';
    }
    return 'CONFIG_INVALID';
}

$method = $_SERVER['REQUEST_METHOD'] ?? '';
if (!in_array($method, ['GET', 'POST'], true)) {
    header('Allow: GET, POST');
    contact_response(405, 'method');
}

// The standard OVH layout is HOME/www/api/contact.php and HOME/emi-contact-private/.
$private = realpath(dirname(__DIR__, 2) . '/emi-contact-private');
$webRoot = !empty($_SERVER['DOCUMENT_ROOT']) ? realpath($_SERVER['DOCUMENT_ROOT']) : false;
if ($private === false || !is_dir($private)) {
    contact_not_ready('PRIVATE_DIRECTORY_MISSING_OR_INACCESSIBLE');
}
if ($webRoot === false || !is_dir($webRoot)) {
    contact_not_ready('DOCUMENT_ROOT_UNRESOLVED');
}
if ($private === $webRoot || str_starts_with($private, $webRoot . DIRECTORY_SEPARATOR)) {
    contact_not_ready('PRIVATE_DIRECTORY_IN_WEB_ROOT');
}

$secure = in_array(strtolower((string) ($_SERVER['HTTPS'] ?? '')), ['on', '1'], true)
    || (string) ($_SERVER['SERVER_PORT'] ?? '') === '443';
$host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
if (!$secure || !in_array($host, ['www.emi-nutrition.fr', 'emi-nutrition.fr'], true)) {
    contact_not_ready('HTTPS_OR_DOMAIN_INVALID', 403);
}
$currentOrigin = 'https://' . $host;

try {
    $required = [
        'config.php' => 'CONFIG_FILE',
        'contact-core.php' => 'CONTACT_CORE',
        'vendor/autoload.php' => 'COMPOSER_AUTOLOAD',
    ];
    foreach ($required as $relative => $label) {
        $path = realpath($private . '/' . $relative);
        if ($path === false || !str_starts_with($path, $private . DIRECTORY_SEPARATOR) ||
            !is_file($path) || !is_readable($path)) {
            contact_not_ready($label . '_MISSING_OR_INACCESSIBLE');
        }
    }
    try {
        require_once $private . '/contact-core.php';
        if (!function_exists('contact_config_valid')) {
            contact_not_ready('CONTACT_CORE_INVALID');
        }
    } catch (Throwable) {
        contact_not_ready('CONTACT_CORE_PHP_ERROR');
    }
    try {
        $cfg = require $private . '/config.php';
    } catch (Throwable) {
        contact_not_ready('CONFIG_PHP_ERROR');
    }
    if (!contact_config_valid($cfg)) {
        contact_not_ready(contact_config_reason($cfg));
    }
    if (!in_array($currentOrigin, $cfg['origins'], true)) {
        contact_not_ready('CONFIG_ORIGIN_NOT_ALLOWED');
    }
    if (!is_writable($private)) {
        contact_not_ready('PRIVATE_DIRECTORY_NOT_WRITABLE');
    }
    try {
        require_once $private . '/vendor/autoload.php';
    } catch (Throwable) {
        contact_not_ready('COMPOSER_AUTOLOAD_PHP_ERROR');
    }
    if (!class_exists(\PHPMailer\PHPMailer\PHPMailer::class)) {
        contact_not_ready('PHPMAILER_MISSING');
    }
    if (!extension_loaded('openssl')) {
        contact_not_ready('OPENSSL_MISSING');
    }
} catch (Throwable) {
    contact_not_ready('READINESS_CHECK_FAILED');
}

if ($method === 'GET') {
    // Readiness check only; it does not transmit a message or verify SMTP credentials.
    contact_response(200, 'ready', ['available' => true, 'ack_enabled' => $cfg['ack_enabled']]);
}

if (($_SERVER['HTTP_ORIGIN'] ?? '') !== $currentOrigin) {
    contact_response(403, 'unavailable');
}
$contentType = strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0]));
if ($contentType !== 'application/json') {
    contact_response(415, 'invalid');
}
if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 8192) {
    contact_response(413, 'invalid');
}
$body = file_get_contents('php://input', false, null, 0, 8193);
if ($body === false || strlen($body) > 8192) {
    contact_response(413, 'invalid');
}
try {
    $payload = json_decode($body, true, 8, JSON_THROW_ON_ERROR);
} catch (JsonException) {
    contact_response(422, 'invalid');
}
$data = is_array($payload) ? contact_validate($payload) : null;
if ($data === null) {
    contact_response(422, 'invalid');
}
try {
    // Use the server's IP observation, never client-supplied forwarding headers.
    $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
    if (!contact_rate_limit($private . '/rate.json', $cfg['rate_secret'], $ip, $data['email'])) {
        header('Retry-After: 900');
        contact_response(429, 'rate_limited');
    }
} catch (Throwable) {
    error_log('Emi contact: rate protection unavailable');
    contact_response(503, 'unavailable');
}
try {
    $ackSent = contact_send($cfg, $data);
} catch (Throwable) {
    error_log('Emi contact: main SMTP acceptance not confirmed');
    contact_response(502, 'send_failed');
}
contact_response(200, 'accepted', ['ack_sent' => $ackSent]);
