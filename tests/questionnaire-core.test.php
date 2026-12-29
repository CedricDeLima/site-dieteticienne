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
// The production path must be safe with no native ZIP support.
check(!questionnaire_encryption_ready(), 'missing PhpZip fails closed');
require __DIR__ . '/../questionnaire-private/vendor/autoload.php';
check(questionnaire_encryption_ready(), 'AES-256 synthetic round-trip');

function check_archive(array $rows, string $title): void
{
    $password = bin2hex(random_bytes(32));
    $expected = ['questionnaire.docx' => questionnaire_docx($rows, $title), 'questionnaire.csv' => questionnaire_csv($rows)];
    $archive = questionnaire_archive($rows, $password, $title);
    check($archive !== questionnaire_archive($rows, $password, $title), 'fresh randomness');
    $zip = new \PhpZip\ZipFile();
    try {
        $zip->openFromString($archive);
        check($zip->getListFiles() === array_keys($expected), 'two generic filenames');
        foreach ($expected as $name => $contents) {
            $entry = $zip->getEntry($name);
            check($entry->isEncrypted(), 'encrypted flag');
            check($entry->getEncryptionMethod() === \PhpZip\Constants\ZipEncryptionMethod::WINZIP_AES_256, 'AES-256 method');
            check($entry->getCompressedSize() === strlen($contents) + 28, 'encrypted stored size');
            check(!str_contains($archive, $contents), 'no plaintext document in archive');
        }
    } finally { $zip->close(); }

    // Reopen for each password and each file to avoid caching any decrypted contents.
    foreach ([null, bin2hex(random_bytes(32)), $password] as $attempt) {
        foreach ($expected as $name => $contents) {
            $zip = new \PhpZip\ZipFile();
            try {
                $zip->openFromString($archive);
                if ($attempt !== null) $zip->setReadPassword($attempt);
                $decoded = null;
                try { $decoded = $zip->getEntryContents($name); } catch (\PhpZip\Exception\ZipException) {}
                if ($attempt === $password) check($decoded === $contents, 'correct password and intact entry');
                else check($decoded === null, 'no read without correct password');
            } finally { $zip->close(); }
        }
    }

    // Independent decoder when the test machine has native AES read support.
    // Production never relies on this extension.
    if (class_exists(ZipArchive::class) && method_exists(ZipArchive::class, 'isEncryptionMethodSupported')
        && ZipArchive::isEncryptionMethodSupported(ZipArchive::EM_AES_256, false)) {
        $file = tempnam(sys_get_temp_dir(), 'emi-test-');
        check($file !== false, 'synthetic archive temp file');
        $native = new ZipArchive();
        try {
            check(file_put_contents($file, $archive) === strlen($archive), 'synthetic archive write');
            check($native->open($file) === true, 'native decoder opens archive');
            try {
                check($native->numFiles === 2, 'native decoder sees both files');
                foreach ($expected as $name => $contents) {
                    check($native->statName($name)['encryption_method'] === ZipArchive::EM_AES_256, 'native decoder confirms AES-256');
                    check($native->getFromName($name) === false, 'native decoder rejects no password');
                }
                check($native->setPassword($password), 'native password');
                foreach ($expected as $name => $contents) {
                    check($native->getFromName($name) === $contents, 'native decoder confirms exact content');
                }
            } finally { $native->close(); }
        } finally { unlink($file); }
        echo "Independent native AES-256 decoder passed: " . $title . "\n";
    } else {
        echo "Native AES decoder unavailable (PhpZip tests still mandatory).\n";
    }
}

check_archive($rows, 'Questionnaire de première consultation');
try {
    questionnaire_archive($rows, '');
    throw new LogicException('empty archive password accepted');
} catch (RuntimeException $e) { check($e->getMessage() === 'archive_password', 'unsafe password refused'); }

// Women's health profile: independent schema, optional medical answers and title.
$femaleSchema = questionnaire_schema(__DIR__ . '/../questionnaire-private/schema-sante-femme.json');
$femaleAnswers = [
    'nom' => 'Exemple', 'prenom' => 'Test', 'date_naissance' => '1980-02-29',
    'situation' => [], 'situation_autre' => '', 'symptomes' => [], 'symptomes_autres' => '',
    'diagnostic' => '', 'diagnostic_precision' => '', 'problematiques' => '',
];
$femalePayload = ['version' => 1, 'privacy_read' => true, 'answers' => $femaleAnswers];
$femaleClean = questionnaire_validate($femalePayload, $femaleSchema, '2026-12-28');
check($femaleClean !== null, 'optional medical answers');
check(questionnaire_validate($femalePayload, $schema, '2026-12-28') === null, 'female payload refused by first profile');
check(questionnaire_validate($payload, $femaleSchema, '2026-12-28') === null, 'first payload refused by female profile');
$femaleCombined = $femalePayload;
$femaleCombined['answers']['situation'] = ['Cycles menstruels réguliers', 'Contraception hormonale'];
check(questionnaire_validate($femaleCombined, $femaleSchema, '2026-12-28') !== null, 'compatible choices');
$femaleCombined['answers']['situation'][] = 'Je préfère ne pas répondre';
check(questionnaire_validate($femaleCombined, $femaleSchema, '2026-12-28') === null, 'exclusive choice');
$femaleRows = questionnaire_rows($femaleSchema, $femaleClean);
check(count($femaleRows) === count($femaleAnswers), 'female export includes all fields');
check(str_contains(questionnaire_csv($femaleRows), 'Santé féminine'), 'female CSV section');
check(str_contains(questionnaire_docx($femaleRows, 'Questionnaire de santé féminine'), 'Questionnaire de santé féminine'), 'female DOCX title');
check(str_contains(questionnaire_docx($rows), 'Questionnaire de première consultation'), 'first DOCX title retained');
check(!questionnaire_config_valid(require __DIR__ . '/../questionnaire-private/config-sante-femme.example.php'), 'female default disabled');
check_archive($femaleRows, 'Questionnaire de santé féminine');
echo "Questionnaire core checks passed (both profiles)\n";
