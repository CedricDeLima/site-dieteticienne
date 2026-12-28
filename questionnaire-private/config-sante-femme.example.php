<?php
declare(strict_types=1);

// Copy only on the approved host, as config-sante-femme.php outside all web roots.
// Never put personal configuration, passwords, patient answers or real test data in GitHub.
return [
    'enabled' => false,
    'security_validated' => false, // Only after documented hosting, privacy and security checks for this questionnaire.
    'origins' => ['https://www.emi-nutrition.fr', 'https://emi-nutrition.fr'],
    'recipient' => 'contact@emi-nutrition.fr',
    'smtp_host' => 'smtp.mail.ovh.net',
    'smtp_port' => 465,
    'smtp_username' => 'formulaire@emi-nutrition.fr',
    'smtp_password' => '',
    'archive_password' => '', // 64 lowercase hex characters, generated from 32 random bytes.
    'rate_secret' => '', // Different 64 lowercase hex characters generated separately.
    // Public notice returned via GET; include actual retention, legal bases, hosting/recipients,
    // rights and how to exercise them. No secrets. Keep empty until reviewed.
    'privacy_notice' => '',
];
