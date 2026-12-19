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

$method = $_SERVER['REQUEST_METHOD'] ?? '';
if (!in_array($method, ['GET', 'POST'], true)) {
    header('Allow: GET, POST');
    contact_response(405, 'method');
}

// The standard OVH layout is HOME/www/api/contact.php and HOME/emi-contact-private/.
$private = realpath(dirname(__DIR__, 2) . '/emi-contact-private');
$webRoot = realpath($_SERVER['DOCUMENT_ROOT'] ?? '');
if ($private === false || $webRoot === false || $private === $webRoot ||
    str_starts_with($private, $webRoot . DIRECTORY_SEPARATOR)) {
    contact_response(503, 'unavailable', ['available' => false]);
}

$secure = in_array(strtolower((string) ($_SERVER['HTTPS'] ?? '')), ['on', '1'], true)
    || (string) ($_SERVER['SERVER_PORT'] ?? '') === '443';
$host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
if (!$secure || !in_array($host, ['www.emi-nutrition.fr', 'emi-nutrition.fr'], true)) {
    contact_response(403, 'unavailable');
}
$currentOrigin = 'https://' . $host;

try {
    foreach (['config.php', 'contact-core.php', 'vendor/autoload.php'] as $relative) {
        $path = realpath($private . '/' . $relative);
        if ($path === false || !str_starts_with($path, $private . DIRECTORY_SEPARATOR) || !is_file($path)) {
            contact_response(503, 'unavailable', ['available' => false]);
        }
    }
    require_once $private . '/contact-core.php';
    $cfg = require $private . '/config.php';
    if (!contact_config_valid($cfg) || !in_array($currentOrigin, $cfg['origins'], true) ||
        !is_writable($private)) {
        contact_response(503, 'unavailable', ['available' => false]);
    }
    require_once $private . '/vendor/autoload.php';
    if (!class_exists(\PHPMailer\PHPMailer\PHPMailer::class) || !extension_loaded('openssl')) {
        contact_response(503, 'unavailable', ['available' => false]);
    }
} catch (Throwable) {
    error_log('Emi contact: private configuration unavailable');
    contact_response(503, 'unavailable', ['available' => false]);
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
if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 4096) {
    contact_response(413, 'invalid');
}
$body = file_get_contents('php://input', false, null, 0, 4097);
if ($body === false || strlen($body) > 4096) {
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
