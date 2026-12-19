<?php
declare(strict_types=1);

// Copier en config.php UNIQUEMENT dans emi-contact-private, hors de toute racine web.
// Ne jamais ajouter ce fichier personnalisé à GitHub.
return [
    'enabled' => false, // Activer uniquement après validation du périmètre des données et configuration.
    'origins' => ['https://www.emi-nutrition.fr', 'https://emi-nutrition.fr'],
    'smtp_host' => 'smtp.mail.ovh.net',
    'smtp_port' => 465,
    'smtp_username' => 'formulaire@emi-nutrition.fr',
    'smtp_password' => '', // Mot de passe propre à la boîte dédiée.
    'recipient' => 'contact@emi-nutrition.fr',
    'ack_enabled' => true, // L’accusé reste facultatif pour le visiteur.
    'rate_secret' => '', // 64 caractères hexadécimaux aléatoires (32 octets).
];
