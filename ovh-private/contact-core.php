<?php
declare(strict_types=1);

const CONTACT_TOPICS = [
    'infos_pratiques' => 'Informations pratiques et tarifs',
    'ateliers' => 'Organisation d’ateliers collectifs',
    'entreprise' => 'Interventions en entreprise',
    'collaboration' => 'Collaboration professionnelle',
    'autre_admin' => 'Autre demande administrative',
];

/** Optional administrative message only; no attachments. */
function contact_validate(array $data): ?array
{
    $keys = ['name', 'email', 'phone', 'topic', 'website', 'ack'];
    if (array_diff($keys, array_keys($data)) || array_diff(array_keys($data), [...$keys, 'message'])) {
        return null;
    }
    foreach (['name', 'email', 'phone', 'topic', 'website'] as $key) {
        if (!isset($data[$key]) || !is_string($data[$key])) {
            return null;
        }
    }
    if (!isset($data['ack']) || !is_bool($data['ack']) || $data['website'] !== '') {
        return null;
    }
    $name = trim($data['name']);
    $email = trim($data['email']);
    $phone = trim($data['phone']);
    $topic = $data['topic'];
    // Keep old clients working during deployment; reject unexpected types.
    $message = array_key_exists('message', $data) ? $data['message'] : '';
    if (!is_string($message)) {
        return null;
    }
    $message = str_replace(["\r\n", "\r"], "\n", $message);
    if (!preg_match('/\A[^\x00-\x08\x0B-\x1F\x7F]{0,1000}\z/u', $message)) {
        return null;
    }
    $message = trim($message);
    if (!$name || strlen($name) > 400 ||
        !preg_match("/\A[\p{L}\p{M}][\p{L}\p{M} .'’\x{2010}-\x{2011}-]{0,99}\z/u", $name) ||
        strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL) ||
        preg_match('/[\r\n]/', $email) ||
        strlen($phone) > 25 ||
        ($phone !== '' && !preg_match('/\A\+?[0-9][0-9 .()\-]{5,24}\z/', $phone)) ||
        !isset(CONTACT_TOPICS[$topic])) {
        return null;
    }
    return ['name' => $name, 'email' => $email, 'phone' => $phone,
        'topic' => CONTACT_TOPICS[$topic], 'message' => $message, 'ack' => $data['ack']];
}

/**
 * Stores only keyed hashes and timestamps. One locked file per installation.
 * No raw address/name/phone/topic/message and no request bodies.
 * Returns false for a rate limit; throws if private storage is not usable.
 */
function contact_rate_limit(string $file, string $secret, string $ip, string $email, ?int $now = null): bool
{
    $now ??= time();
    $ipHash = hash_hmac('sha256', 'ip:' . $ip, $secret);
    $emailHash = hash_hmac('sha256', 'email:' . strtolower($email), $secret);
    $mask = umask(0077);
    try {
        $fp = fopen($file, 'c+b');
    } finally {
        umask($mask);
    }
    if ($fp === false) {
        throw new RuntimeException('rate_storage');
    }
    try {
        if (!flock($fp, LOCK_EX)) {
            throw new RuntimeException('rate_lock');
        }
        $raw = stream_get_contents($fp, 65537);
        if ($raw === false || strlen($raw) > 65536) {
            throw new RuntimeException('rate_read');
        }
        $entries = $raw === '' ? [] : json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
        if (!is_array($entries)) {
            throw new RuntimeException('rate_format');
        }
        $live = [];
        $ipCount = $emailCount = 0;
        foreach ($entries as $entry) {
            if (!is_array($entry) || !isset($entry['t'], $entry['i'], $entry['e']) ||
                !is_int($entry['t']) || !is_string($entry['i']) || !is_string($entry['e'])) {
                throw new RuntimeException('rate_entry');
            }
            if ($entry['t'] <= $now - 3600 || $entry['t'] > $now) {
                continue;
            }
            $live[] = $entry;
            if ($entry['t'] > $now - 900) {
                if (hash_equals($ipHash, $entry['i'])) $ipCount++;
                if (hash_equals($emailHash, $entry['e'])) $emailCount++;
            }
        }
        // Limit attempts, including failed SMTP, before contacting the mail server.
        $allowed = count($live) < 60 && $ipCount < 6 && $emailCount < 2;
        if ($allowed) {
            $live[] = ['t' => $now, 'i' => $ipHash, 'e' => $emailHash];
        }
        $out = json_encode($live, JSON_THROW_ON_ERROR);
        rewind($fp);
        if (!ftruncate($fp, 0) || fwrite($fp, $out) !== strlen($out) || !fflush($fp)) {
            throw new RuntimeException('rate_write');
        }
        return $allowed;
    } finally {
        flock($fp, LOCK_UN);
        fclose($fp);
    }
}

function contact_config_valid(mixed $cfg): bool
{
    if (!is_array($cfg) || ($cfg['enabled'] ?? false) !== true ||
        !is_array($cfg['origins'] ?? null) || count($cfg['origins']) === 0 ||
        array_diff($cfg['origins'], ['https://www.emi-nutrition.fr', 'https://emi-nutrition.fr'])) {
        return false;
    }
    return ($cfg['smtp_host'] ?? '') === 'smtp.mail.ovh.net' &&
        ($cfg['smtp_port'] ?? 0) === 465 &&
        is_string($cfg['smtp_username'] ?? null) &&
        filter_var($cfg['smtp_username'], FILTER_VALIDATE_EMAIL) !== false &&
        str_ends_with(strtolower($cfg['smtp_username']), '@emi-nutrition.fr') &&
        is_string($cfg['smtp_password'] ?? null) && $cfg['smtp_password'] !== '' &&
        ($cfg['recipient'] ?? '') === 'contact@emi-nutrition.fr' &&
        is_bool($cfg['ack_enabled'] ?? null) &&
        is_string($cfg['rate_secret'] ?? null) &&
        preg_match('/\A[a-f0-9]{64}\z/i', $cfg['rate_secret']) === 1;
}

function contact_mail(array $cfg): \PHPMailer\PHPMailer\PHPMailer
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
    $mail->Timeout = 10;
    $mail->getSMTPInstance()->Timelimit = 10;
    $mail->CharSet = 'UTF-8';
    $mail->isHTML(false);
    $mail->setFrom($cfg['smtp_username'], 'Emi Nutrition');
    // Keep PHPMailer’s default TLS certificate verification enabled.
    return $mail;
}

/** ACK failure does not invalidate the main accepted message. */
function contact_send(array $cfg, array $data, ?callable $factory = null): bool
{
    $factory ??= fn() => contact_mail($cfg);
    $mail = $factory();
    $mail->addAddress($cfg['recipient']);
    $mail->addReplyTo($data['email']);
    $mail->Subject = 'Nouvelle demande administrative — site Emi Nutrition';
    $mail->Body = "Nouvelle demande administrative\n\n"
        . "Nom : " . $data['name'] . "\n"
        . "E-mail : " . $data['email'] . "\n"
        . "Téléphone : " . ($data['phone'] ?: 'Non renseigné') . "\n"
        . "Objet : " . $data['topic'] . "\n\n"
        . "Message :\n" . ($data['message'] !== '' ? $data['message'] : 'Non renseigné') . "\n";
    if (!$mail->send()) {
        throw new RuntimeException('smtp_rejected');
    }
    if (!$data['ack'] || !$cfg['ack_enabled']) {
        return false;
    }
    try {
        $ack = $factory();
        $ack->addAddress($data['email']);
        $ack->Subject = 'Votre demande de contact';
        $ack->Body = "Bonjour,\n\nVotre demande de contact a été reçue. "
            . "Je vous répondrai dans les meilleurs délais.\n\n"
            . "Bien cordialement,\nÉmilie De Lima";
        return $ack->send();
    } catch (Throwable) {
        // Do not log recipient, SMTP conversation or form values.
        error_log('Emi contact: acknowledgement not accepted');
        return false;
    }
}
