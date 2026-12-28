<?php
declare(strict_types=1);

// Public API. No request-body logging, no patient data in response or in mail metadata.
ini_set('display_errors', '0');
ini_set('log_errors', '0');
ini_set('zend.exception_ignore_args', '1');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private, max-age=0');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');

function questionnaire_response(int $status, string $code, array $extra = []): never
{
    http_response_code($status);
    echo json_encode(['ok' => $status >= 200 && $status < 300, 'code' => $code] + $extra, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    exit;
}
function questionnaire_unavailable(): never
{
    questionnaire_response(503, 'unavailable', ['available' => false]);
}

$method = $_SERVER['REQUEST_METHOD'] ?? '';
if (!in_array($method, ['GET', 'POST'], true)) {
    header('Allow: GET, POST');
    questionnaire_response(405, 'method');
}
$secure = in_array(strtolower((string) ($_SERVER['HTTPS'] ?? '')), ['on', '1'], true)
    || (string) ($_SERVER['SERVER_PORT'] ?? '') === '443';
$host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
if (!$secure || !in_array($host, ['www.emi-nutrition.fr', 'emi-nutrition.fr'], true)) questionnaire_response(403, 'unavailable');
$origin = 'https://' . $host;
// The profile is selected by the local PHP entry point, never by submitted data.
$women = defined('EMI_QUESTIONNAIRE_SANTE_FEMME') && EMI_QUESTIONNAIRE_SANTE_FEMME === true;
$configFile = $women ? 'config-sante-femme.php' : 'config.php';
$schemaFile = $women ? 'schema-sante-femme.json' : 'schema.json';
$rateFile = $women ? 'rate-sante-femme.json' : 'rate.json';
$title = $women ? 'Questionnaire de santé féminine' : 'Questionnaire de première consultation';
$subject = $women ? 'Nouveau questionnaire de santé féminine' : 'Nouveau questionnaire de première consultation';

// Expected layout: HOME/www/api/questionnaire.php and HOME/emi-questionnaire-private/.
$private = realpath(dirname(__DIR__, 2) . '/emi-questionnaire-private');
$webRoot = !empty($_SERVER['DOCUMENT_ROOT']) ? realpath($_SERVER['DOCUMENT_ROOT']) : false;
if ($private === false || $webRoot === false || !is_dir($private) || !is_writable($private)
    || $private === $webRoot || str_starts_with($private, $webRoot . DIRECTORY_SEPARATOR)) questionnaire_unavailable();
try {
    foreach ([$configFile, 'questionnaire-core.php', $schemaFile, 'vendor/autoload.php'] as $relative) {
        $path = realpath($private . '/' . $relative);
        if ($path === false || !str_starts_with($path, $private . DIRECTORY_SEPARATOR) || !is_file($path) || !is_readable($path)) questionnaire_unavailable();
    }
    require_once $private . '/questionnaire-core.php';
    $cfg = require $private . '/' . $configFile;
    if (!questionnaire_config_valid($cfg) || !in_array($origin, $cfg['origins'], true)
        || !extension_loaded('openssl') || !class_exists(ZipArchive::class)
        || !ZipArchive::isEncryptionMethodSupported(ZipArchive::EM_AES_256, true)) questionnaire_unavailable();
    require_once $private . '/vendor/autoload.php';
    if (!class_exists(\PHPMailer\PHPMailer\PHPMailer::class)) questionnaire_unavailable();
    $schema = questionnaire_schema($private . '/' . $schemaFile);
} catch (Throwable) { questionnaire_unavailable(); }

if ($method === 'GET') questionnaire_response(200, 'ready', ['available' => true, 'privacy_notice' => $cfg['privacy_notice']]);
if (($_SERVER['HTTP_ORIGIN'] ?? '') !== $origin) questionnaire_response(403, 'unavailable');
if (strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0])) !== 'application/json') questionnaire_response(415, 'invalid');
$limit = 524288;
if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > $limit) questionnaire_response(413, 'invalid');
try {
    $body = file_get_contents('php://input', false, null, 0, $limit + 1);
    if ($body === false || strlen($body) > $limit) questionnaire_response(413, 'invalid');
    $payload = json_decode($body, true, 12, JSON_THROW_ON_ERROR);
    $answers = is_array($payload) ? questionnaire_validate($payload, $schema) : null;
    if ($answers === null) questionnaire_response(422, 'invalid');
} catch (Throwable) { questionnaire_response(422, 'invalid'); }
try {
    if (!questionnaire_rate_limit($private . '/' . $rateFile, $cfg['rate_secret'], (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown'))) {
        header('Retry-After: 900');
        questionnaire_response(429, 'rate_limited');
    }
} catch (Throwable) { questionnaire_unavailable(); }
try {
    $rows = questionnaire_rows($schema, $answers);
    $archive = questionnaire_archive($private, $rows, $cfg['archive_password'], $title);
    questionnaire_send($cfg, $archive, $subject);
} catch (Throwable) {
    // Do not expose or log errors that could contain confidential data or paths.
    questionnaire_response(502, 'send_failed');
}
questionnaire_response(200, 'accepted');
