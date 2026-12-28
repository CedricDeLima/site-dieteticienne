<?php
declare(strict_types=1);
// Synthetic data only. No SMTP, no network.
require __DIR__ . '/../questionnaire-private/questionnaire-core.php';

function check(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}
$schema = questionnaire_schema(__DIR__ . '/../questionnaire-private/schema.json');
check(count($schema['groups']) === 10, 'section count');
$answers = [];
foreach ($schema['groups'] as $group) {
    foreach ($group['fields'] as $field) $answers[$field['id']] = $field['type'] === 'checkbox' ? [] : '';
}
$answers['nom'] = 'Exemple';
$answers['prenom'] = 'Test';
$answers['date_naissance'] = '1980-02-29';
$answers['q1_4'] = 'Questionnaire fictif, caractères & < >';
$answers['q2_1'] = 'Non';
// Use the original exact apostrophe character in option values.
$answers['q1_5'] = ['Améliorer mon alimentation', "Retrouver de l'énergie et de la vitalité"];
$answers['q1_6'] = '=1+1';
$payload = ['version' => 1, 'privacy_read' => true, 'answers' => $answers];
$clean = questionnaire_validate($payload, $schema, '2026-12-28');
check($clean !== null, 'valid synthetic payload');
$invalid = $payload; $invalid['answers']['date_naissance'] = '1981-02-29';
check(questionnaire_validate($invalid, $schema, '2026-12-28') === null, 'invalid date');
$invalid = $payload; $invalid['answers']['q2_1'] = '';
check(questionnaire_validate($invalid, $schema, '2026-12-28') === null, 'required health response');
$invalid = $payload; $invalid['answers']['q1_5'] = ['Unknown'];
check(questionnaire_validate($invalid, $schema, '2026-12-28') === null, 'unknown choice');
$invalid = $payload; $invalid['privacy_read'] = false;
check(questionnaire_validate($invalid, $schema, '2026-12-28') === null, 'notice not acknowledged');
$invalid = $payload; $invalid['answers']['extra'] = 'unexpected';
check(questionnaire_validate($invalid, $schema, '2026-12-28') === null, 'unknown field');
$rows = questionnaire_rows($schema, $clean);
check(count($rows) === count($answers), 'one row per field');
$csv = questionnaire_csv($rows);
check(str_starts_with($csv, "\xEF\xBB\xBF"), 'CSV BOM');
check(str_contains($csv, "'=1+1"), 'CSV formula escaped');
check(questionnaire_csv_cell(' +1') === "' +1", 'whitespace formula escaped');
$docx = questionnaire_docx($rows);
check(str_starts_with($docx, "PK\x03\x04"), 'OOXML zip');
check(str_contains($docx, '&amp; &lt; &gt;'), 'XML metacharacters escaped');
check(!questionnaire_config_valid(require __DIR__ . '/../questionnaire-private/config.example.php'), 'default disabled');
if (class_exists(ZipArchive::class) && ZipArchive::isEncryptionMethodSupported(ZipArchive::EM_AES_256, true)) {
    $dir = sys_get_temp_dir() . '/emi-test-' . bin2hex(random_bytes(8));
    check(mkdir($dir, 0700), 'temporary private folder');
    try {
        $password = bin2hex(random_bytes(32));
        $archive = questionnaire_archive($dir, $rows, $password);
        check(count(scandir($dir)) === 2, 'temporary archive removed');
        $file = $dir . '/encrypted.zip';
        file_put_contents($file, $archive);
        $zip = new ZipArchive();
        check($zip->open($file) === true, 'encrypted archive opens');
        check($zip->numFiles === 2, 'two files');
        check($zip->getFromName('questionnaire.docx') === false, 'DOCX requires password');
        check($zip->getFromName('questionnaire.csv') === false, 'CSV requires password');
        $zip->setPassword($password);
        check($zip->getFromName('questionnaire.docx') === $docx, 'DOCX decrypted');
        check($zip->getFromName('questionnaire.csv') === $csv, 'CSV decrypted');
        $zip->close();
        unlink($file);
    } finally { @unlink($dir . '/encrypted.zip'); rmdir($dir); }
} else {
    echo "SKIP: AES-256 ZipArchive unavailable\n";
}
echo "Questionnaire core checks passed\n";
