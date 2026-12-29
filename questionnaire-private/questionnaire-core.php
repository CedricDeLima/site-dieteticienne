<?php
declare(strict_types=1);

const QUESTIONNAIRE_RECIPIENT = 'contact@emi-nutrition.fr';
const QUESTIONNAIRE_ORIGINS = ['https://www.emi-nutrition.fr', 'https://emi-nutrition.fr'];

function questionnaire_config_valid(mixed $cfg): bool
{
    if (!is_array($cfg) || ($cfg['enabled'] ?? false) !== true ||
        ($cfg['security_validated'] ?? false) !== true ||
        !is_array($cfg['origins'] ?? null) || !$cfg['origins']) return false;
    foreach ($cfg['origins'] as $origin) {
        if (!in_array($origin, QUESTIONNAIRE_ORIGINS, true)) return false;
    }
    return ($cfg['recipient'] ?? null) === QUESTIONNAIRE_RECIPIENT
        && ($cfg['smtp_host'] ?? null) === 'smtp.mail.ovh.net'
        && ($cfg['smtp_port'] ?? null) === 465
        && is_string($cfg['smtp_username'] ?? null)
        && filter_var($cfg['smtp_username'], FILTER_VALIDATE_EMAIL) !== false
        && str_ends_with(strtolower($cfg['smtp_username']), '@emi-nutrition.fr')
        && is_string($cfg['smtp_password'] ?? null) && $cfg['smtp_password'] !== ''
        && is_string($cfg['archive_password'] ?? null)
        && preg_match('/\A[a-f0-9]{64}\z/', $cfg['archive_password']) === 1
        && is_string($cfg['rate_secret'] ?? null)
        && preg_match('/\A[a-f0-9]{64}\z/', $cfg['rate_secret']) === 1
        && $cfg['rate_secret'] !== $cfg['archive_password']
        && is_string($cfg['privacy_notice'] ?? null)
        && trim($cfg['privacy_notice']) !== '' && strlen($cfg['privacy_notice']) <= 6000;
}

function questionnaire_schema(string $file): array
{
    $schema = json_decode(file_get_contents($file), true, 16, JSON_THROW_ON_ERROR);
    if (($schema['version'] ?? null) !== 1 || !is_array($schema['groups'] ?? null)) {
        throw new RuntimeException('schema');
    }
    return $schema;
}

function questionnaire_validate(array $payload, array $schema, ?string $today = null): ?array
{
    if (count($payload) !== 3 || ($payload['version'] ?? null) !== $schema['version'] ||
        ($payload['privacy_read'] ?? null) !== true || !is_array($payload['answers'] ?? null)) return null;
    $answers = $payload['answers'];
    $expected = [];
    foreach ($schema['groups'] as $group) {
        foreach ($group['fields'] as $field) $expected[$field['id']] = $field;
    }
    if (array_diff_key($answers, $expected) || array_diff_key($expected, $answers)) return null;
    $today ??= (new DateTimeImmutable('today', new DateTimeZone('Europe/Paris')))->format('Y-m-d');
    $clean = [];
    foreach ($expected as $id => $field) {
        $value = $answers[$id];
        $type = $field['type'];
        if ($type === 'checkbox') {
            if (!is_array($value) || !array_is_list($value) || count($value) > count($field['options'])) return null;
            foreach ($value as $item) {
                if (!is_string($item) || !in_array($item, $field['options'], true)) return null;
            }
            if (count(array_unique($value)) !== count($value) || ($field['required'] && !$value)) return null;
            if (isset($field['exclusive_option']) && count($value) > 1 && in_array($field['exclusive_option'], $value, true)) return null;
            // Put multiple choices in the original order.
            $clean[$id] = array_values(array_intersect($field['options'], $value));
            continue;
        }
        if (!is_string($value)) return null;
        $value = trim(str_replace(["\r\n", "\r"], "\n", $value));
        if ($field['required'] && $value === '') return null;
        if ($type === 'radio') {
            if ($value !== '' && !in_array($value, $field['options'], true)) return null;
        } elseif ($type === 'date') {
            $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
            if (!$date || $date->format('Y-m-d') !== $value || $value < '1900-01-01' || $value > $today) return null;
        } else {
            // Unicode, bounded text; exclude XML-invalid control characters.
            if (preg_match('/\A[^\x00-\x08\x0B\x0C\x0E-\x1F\x7F\x{FFFE}\x{FFFF}]{0,' . $field['maxlength'] . '}\z/u', $value) !== 1) return null;
            if ($id === 'nom' || $id === 'prenom') {
                if (preg_match("/\A[\p{L}\p{M}][\p{L}\p{M} .'’\x{2010}-\x{2011}-]*\z/u", $value) !== 1) return null;
            }
        }
        $clean[$id] = $value;
    }
    return $clean;
}

/** No patient identity in the rate-limit file; only keyed IP hashes and timestamps. */
function questionnaire_rate_limit(string $file, string $secret, string $ip, ?int $now = null): bool
{
    $now ??= time();
    $hash = hash_hmac('sha256', $ip, $secret);
    $old = umask(0077);
    try { $fp = fopen($file, 'c+b'); } finally { umask($old); }
    if ($fp === false) throw new RuntimeException('rate_storage');
    try {
        if (!flock($fp, LOCK_EX)) throw new RuntimeException('rate_lock');
        $raw = stream_get_contents($fp, 65537);
        if ($raw === false || strlen($raw) > 65536) throw new RuntimeException('rate_read');
        $entries = $raw === '' ? [] : json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
        if (!is_array($entries)) throw new RuntimeException('rate_format');
        $live = [];
        $perIp = 0;
        foreach ($entries as $entry) {
            if (!is_int($entry['t'] ?? null) || !is_string($entry['h'] ?? null)) throw new RuntimeException('rate_entry');
            if ($entry['t'] <= $now - 3600 || $entry['t'] > $now) continue;
            $live[] = $entry;
            if ($entry['t'] > $now - 900 && hash_equals($entry['h'], $hash)) $perIp++;
        }
        $allowed = count($live) < 60 && $perIp < 5;
        if ($allowed) $live[] = ['t' => $now, 'h' => $hash];
        $out = json_encode($live, JSON_THROW_ON_ERROR);
        rewind($fp);
        if (!ftruncate($fp, 0) || fwrite($fp, $out) !== strlen($out) || !fflush($fp)) throw new RuntimeException('rate_write');
        return $allowed;
    } finally { flock($fp, LOCK_UN); fclose($fp); }
}

/** Rows preserve section and question order, including empty answers. */
function questionnaire_rows(array $schema, array $answers): array
{
    $rows = [];
    foreach ($schema['groups'] as $group) {
        foreach ($group['fields'] as $field) {
            $answer = $answers[$field['id']];
            $question = isset($field['number']) ? $field['number'] . '. ' . $field['label'] : $field['label'];
            $rows[] = [$group['title'], $field['id'], $question, is_array($answer) ? implode(' | ', $answer) : $answer];
        }
    }
    return $rows;
}

/** Neutralize formula prefixes, including whitespace/control-prefixed spreadsheet formulas. */
function questionnaire_csv_cell(string $value): string
{
    return preg_match('/\A(?:[\t\r\n]|[\p{Z}\s\p{C}]*[=+\-@＝＋－＠])/u', $value) === 1 ? "'" . $value : $value;
}

function questionnaire_csv(array $rows): string
{
    $fp = fopen('php://memory', 'w+b');
    if ($fp === false) throw new RuntimeException('csv');
    try {
        fwrite($fp, "\xEF\xBB\xBF");
        fputcsv($fp, ['Rubrique', 'Identifiant', 'Question', 'Réponse'], ';', '"', '', "\r\n");
        foreach ($rows as $row) {
            if (fputcsv($fp, array_map('questionnaire_csv_cell', $row), ';', '"', '', "\r\n") === false) throw new RuntimeException('csv');
        }
        rewind($fp);
        $csv = stream_get_contents($fp);
        if ($csv === false) throw new RuntimeException('csv');
        return $csv;
    } finally { fclose($fp); }
}

/** Build the small, uncompressed OOXML container in RAM (no plaintext temporary DOCX). */
function questionnaire_zip_in_memory(array $files): string
{
    $body = '';
    $central = '';
    foreach ($files as $name => $content) {
        $offset = strlen($body);
        $size = strlen($content);
        $crc = crc32($content);
        // ZIP timestamps: 1980-01-01, generic filenames only.
        $body .= pack('VvvvvvVVVvv', 0x04034b50, 20, 0, 0, 0, 33, $crc, $size, $size, strlen($name), 0) . $name . $content;
        $central .= pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, 0, 0, 0, 33, $crc, $size, $size, strlen($name), 0, 0, 0, 0, 0, $offset) . $name;
    }
    return $body . $central . pack('VvvvvVVv', 0x06054b50, 0, 0, count($files), count($files), strlen($central), strlen($body), 0);
}

function questionnaire_xml(string $value): string
{
    return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function questionnaire_paragraph(string $text, string $style = ''): string
{
    $properties = $style ? '<w:pPr><w:pStyle w:val="' . $style . '"/></w:pPr>' : '';
    $parts = array_map(fn($line) => '<w:t xml:space="preserve">' . questionnaire_xml($line) . '</w:t>', explode("\n", $text));
    return '<w:p>' . $properties . '<w:r>' . implode('<w:br/>', $parts) . '</w:r></w:p>';
}

function questionnaire_docx(array $rows, string $title = 'Questionnaire de première consultation'): string
{
    $body = questionnaire_paragraph($title, 'Title');
    $last = '';
    foreach ($rows as [$section, $id, $question, $answer]) {
        if ($last !== $section) {
            $body .= questionnaire_paragraph($section, 'Heading1');
            $last = $section;
        }
        $body .= questionnaire_paragraph($question, 'Heading2');
        $body .= questionnaire_paragraph($answer === '' ? 'Non renseigné' : $answer);
    }
    $decl = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';
    $w = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
    $rels = 'http://schemas.openxmlformats.org/package/2006/relationships';
    $officeRels = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships/';
    return questionnaire_zip_in_memory([
        '[Content_Types].xml' => $decl . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/><Override PartName="/word/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.styles+xml"/></Types>',
        '_rels/.rels' => $decl . '<Relationships xmlns="' . $rels . '"><Relationship Id="rId1" Type="' . $officeRels . 'officeDocument" Target="word/document.xml"/></Relationships>',
        'word/_rels/document.xml.rels' => $decl . '<Relationships xmlns="' . $rels . '"><Relationship Id="rId1" Type="' . $officeRels . 'styles" Target="styles.xml"/></Relationships>',
        'word/document.xml' => $decl . '<w:document xmlns:w="' . $w . '"><w:body>' . $body . '<w:sectPr><w:pgSz w:w="11906" w:h="16838"/><w:pgMar w:top="1134" w:right="1134" w:bottom="1134" w:left="1134" w:header="567" w:footer="567" w:gutter="0"/></w:sectPr></w:body></w:document>',
        'word/styles.xml' => $decl . '<w:styles xmlns:w="' . $w . '"><w:style w:type="paragraph" w:default="1" w:styleId="Normal"><w:name w:val="Normal"/><w:pPr><w:spacing w:after="120"/></w:pPr><w:rPr><w:rFonts w:ascii="Calibri" w:hAnsi="Calibri"/><w:sz w:val="22"/></w:rPr></w:style><w:style w:type="paragraph" w:styleId="Title"><w:name w:val="Title"/><w:basedOn w:val="Normal"/><w:rPr><w:b/><w:color w:val="544263"/><w:sz w:val="36"/></w:rPr></w:style><w:style w:type="paragraph" w:styleId="Heading1"><w:name w:val="heading 1"/><w:basedOn w:val="Normal"/><w:pPr><w:keepNext/><w:spacing w:before="240" w:after="120"/><w:outlineLvl w:val="0"/></w:pPr><w:rPr><w:b/><w:color w:val="544263"/><w:sz w:val="28"/></w:rPr></w:style><w:style w:type="paragraph" w:styleId="Heading2"><w:name w:val="heading 2"/><w:basedOn w:val="Normal"/><w:pPr><w:keepNext/><w:outlineLvl w:val="1"/></w:pPr><w:rPr><w:b/><w:sz w:val="22"/></w:rPr></w:style></w:styles>'
    ]);
}

/**
 * PhpZip 4.2.0: non-empty seekable memory streams and STORED entries avoid
 * its plaintext php://temp input and compression buffers. Only ciphertext
 * can spill to PHP's temporary storage; use restrictive permissions.
 */
function questionnaire_encrypted_zip(array $files, string $password): string
{
    if (preg_match('/\A[a-f0-9]{64}\z/', $password) !== 1 || !$files) {
        throw new RuntimeException('archive_password');
    }
    $zip = new \PhpZip\ZipFile();
    $streams = [];
    $mask = umask(0077);
    try {
        foreach ($files as $name => $content) {
            if ($content === '') throw new RuntimeException('archive_empty_entry');
            $stream = fopen('php://memory', 'w+b');
            if ($stream === false) throw new RuntimeException('archive_memory');
            $streams[] = $stream;
            if (fwrite($stream, $content) !== strlen($content) || !rewind($stream)) {
                throw new RuntimeException('archive_memory');
            }
            $zip->addFromStream($stream, $name, \PhpZip\Constants\ZipCompressionMethod::STORED);
        }
        // Apply the encryption explicitly AFTER adding all entries.
        $zip->setPassword($password, \PhpZip\Constants\ZipEncryptionMethod::WINZIP_AES_256);
        $archive = $zip->outputAsString();
        if ($archive === '') throw new RuntimeException('archive_write');

        // Fail closed on missing entries, wrong encryption mode or size.
        // Do not decrypt patient documents on the server for this check.
        $reader = new \PhpZip\ZipFile();
        try {
            $reader->openFromString($archive);
            if ($reader->getListFiles() !== array_keys($files)) throw new RuntimeException('archive_entries');
            foreach ($files as $name => $content) {
                $entry = $reader->getEntry($name);
                if (!$entry->isEncrypted()
                    || $entry->getEncryptionMethod() !== \PhpZip\Constants\ZipEncryptionMethod::WINZIP_AES_256
                    || $entry->getUncompressedSize() !== strlen($content)
                    // Stored WinZip AES-256: 16-byte salt + 2-byte verifier + 10-byte authenticator.
                    || $entry->getCompressedSize() !== strlen($content) + 28) {
                    throw new RuntimeException('archive_encrypt');
                }
            }
        } finally { $reader->close(); }
        return $archive;
    } finally {
        try { $zip->close(); }
        finally {
            foreach ($streams as $stream) if (is_resource($stream)) fclose($stream);
            umask($mask);
        }
    }
}

/** Real synthetic round-trip, not merely an extension/version check. */
function questionnaire_encryption_ready(): bool
{
    if (!extension_loaded('openssl') || !extension_loaded('zlib')) return false;
    try {
        // The memory-only input path below was checked against this exact release.
        if (!class_exists(\Composer\InstalledVersions::class)
            || !\Composer\InstalledVersions::isInstalled('nelexa/zip')
            || \Composer\InstalledVersions::getVersion('nelexa/zip') !== '4.2.0.0'
            || !class_exists(\PhpZip\ZipFile::class)) return false;
        $password = bin2hex(random_bytes(32));
        $files = ['probe-one.txt' => 'EMI AES probe one', 'probe-two.txt' => 'EMI AES probe two'];
        $archive = questionnaire_encrypted_zip($files, $password);
        $reader = new \PhpZip\ZipFile();
        try {
            $reader->openFromString($archive);
            $reader->setReadPassword($password);
            foreach ($files as $name => $content) {
                if ($reader->getEntryContents($name) !== $content) return false;
            }
            return true;
        } finally { $reader->close(); }
    } catch (Throwable) { return false; }
}

/** Both documents are built in RAM and encrypted before SMTP. */
function questionnaire_archive(array $rows, string $password, string $title = 'Questionnaire de première consultation'): string
{
    return questionnaire_encrypted_zip([
        'questionnaire.docx' => questionnaire_docx($rows, $title),
        'questionnaire.csv' => questionnaire_csv($rows),
    ], $password);
}

function questionnaire_send(array $cfg, string $archive, string $subject = 'Nouveau questionnaire de première consultation'): void
{
    $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
    $mail->isSMTP();
    $mail->Host = $cfg['smtp_host'];
    $mail->Port = $cfg['smtp_port'];
    $mail->SMTPAuth = true;
    $mail->Username = $cfg['smtp_username'];
    $mail->Password = $cfg['smtp_password'];
    $mail->SMTPSecure = \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS;
    $mail->SMTPDebug = 0;
    $mail->Timeout = 15;
    $mail->getSMTPInstance()->Timelimit = 15;
    $mail->CharSet = 'UTF-8';
    $mail->setFrom($cfg['smtp_username'], 'Emi Nutrition');
    $mail->addAddress(QUESTIONNAIRE_RECIPIENT);
    $mail->isHTML(false);
    $mail->Subject = $subject;
    $mail->Body = "Un questionnaire a été transmis. Les deux fichiers sont dans l’archive chiffrée jointe.\nLe mot de passe n’est pas communiqué dans ce message.";
    $mail->addStringAttachment($archive, 'questionnaire-' . bin2hex(random_bytes(6)) . '.zip', 'base64', 'application/zip');
    if (!$mail->send()) throw new RuntimeException('smtp');
}
