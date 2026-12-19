# Installation du formulaire administratif — Emi Nutrition

## Important avant activation

Le formulaire est préparé pour l'hébergement web OVHcloud Perso avec PHP et Zimbra. Il est **désactivé par défaut**. GitHub Pages reste une démonstration statique : aucun envoi de données à partir de cette URL. Le code n'a besoin d'aucune donnée personnelle réelle pour les tests.

L'offre Perso n'est pas identifiée parmi les offres couvertes par la certification HDS d'OVHcloud. Ce formulaire n'est donc pas destiné aux données de santé, aux demandes de suivi, aux documents médicaux ou aux urgences. Les objets sont prédéfinis ; aucun champ de message libre ou de pièce jointe n'est accepté, même côté serveur. Les demandes de contact relatives à une prise en charge peuvent elles-mêmes révéler des informations de santé. **Avant activation**, confirmer que les usages administratifs retenus et les prestations effectivement souscrites (hébergement, messagerie et éventuels sous-traitants) sont appropriés, que les garanties contractuelles et les obligations RGPD sont satisfaites et que la politique d'information reflète la réalité. Si le traitement relève de l'hébergement de données de santé, ne pas activer sur cette infrastructure ; retenir une solution dédiée et un canal sécurisé. Vérifier également Cal.com et Zimbra séparément pour les rendez-vous existants.

Aucun nouvel abonnement n'est prévu pour le périmètre strictement administratif si l'offre actuelle le permet. L'accusé de réception est facultatif (choix du visiteur) et ne répète pas ses données.

## 1. Vérifier l'hébergement et préparer une sauvegarde

1. Ouvrir [le Manager OVHcloud](https://www.ovh.com/manager/).
2. Web Cloud → Hébergements web → sélectionner l'hébergement. Vérifier dans Multisite que le dossier racine de `www.emi-nutrition.fr` est bien `www`. Vérifier aussi les autres domaines et sous-domaines : aucun ne doit exposer le dossier privé décrit ci-dessous.
3. Vérifier HTTPS pour le domaine et le sous-domaine www, et choisir PHP 8.3 ou une version plus récente compatible et maintenue (environnement Stable64 selon l'offre). Ne pas modifier les réglages globaux sans vérifier les autres sites éventuellement hébergés au même endroit. Vérifier que l'extension OpenSSL est activée et que les erreurs PHP ne s'affichent pas publiquement (mode production).
4. Sauvegarder sur son ordinateur les fichiers actuels de l'hébergement, en particulier `index.html`, `confidentialite.html`, les fichiers CSS/JS et les éventuels réglages `.ovhconfig` et `.htaccess`.
5. Télécharger la dernière version de GitHub (Code → Download ZIP). Le domaine OVH et GitHub Pages ne se synchronisent pas automatiquement : publier les fichiers effectivement voulus sur OVH. Avant remplacement, comparer l'état du site réel au dépôt et vérifier que les autres pages et ressources sont présentes.

Documentation OVH :
- [Configurer l'environnement PHP](https://docs.ovhcloud.com/fr/guides/web-cloud/web-hosting/configure-your-web-hosting)
- [Versions disponibles](https://docs.ovhcloud.com/fr/guides/web-cloud/web-hosting/web-hosting-main-info)
- [Connexion au stockage FTP/SFTP](https://docs.ovhcloud.com/fr/guides/web-cloud/web-hosting/ftp-connection)
- [Activer le SFTP](https://docs.ovhcloud.com/fr/guides/web-cloud/web-hosting/enable-sftp)

## 2. Préparer l'adresse d'envoi

Dans OVH, créer si possible une boîte dédiée `formulaire@emi-nutrition.fr` (et non un simple alias sans authentification). À défaut, utiliser une boîte OVH/Zimbra existante autorisée pour l'envoi automatique. Le destinataire principal reste `contact@emi-nutrition.fr`.

Paramètres SMTP :
- Serveur : `smtp.mail.ovh.net`
- Port : 465
- Chiffrement : SSL/TLS
- Identifiant : adresse complète de la boîte d'envoi
- Mot de passe : celui de cette boîte, conservé exclusivement dans le fichier privé

La boîte authentifiée est également l'expéditeur des mails. Le Reply-To du message administratif correspond à l'adresse du visiteur. L'accusé utilise un objet neutre. Il faut vérifier que SMTP authentifié est autorisé pour cette offre et que les DNS SPF/DKIM sont correctement configurés pour le domaine ; ne pas désactiver la vérification TLS.

[Configuration SMTP Zimbra (documentation OVH)](https://docs.ovhcloud.com/en/guides/web-cloud/email-and-collaborative-solutions/zimbra/mail-apps) · [Envoi authentifié depuis un hébergement web](https://docs.ovhcloud.com/fr/guides/web-cloud/web-hosting/mail-function-script-records)

## 3. Installer PHPMailer sur l'ordinateur

OVH Perso peut ne pas proposer de terminal SSH. Installer les dépendances sur l'ordinateur, puis transférer le dossier complet.

1. Installer PHP 8.3+ et [Composer](https://getcomposer.org/download/) sur l'ordinateur, depuis leurs sources officielles.
2. Ouvrir un terminal (PowerShell sous Windows) dans le dossier `ovh-private` extrait de GitHub.
3. Exécuter :

```powershell
composer install --no-dev --prefer-dist --optimize-autoloader
composer audit
```

Le dossier `vendor` et le fichier `composer.lock` seront créés localement. Vérifier les alertes éventuelles avant de continuer. Garder le fichier lock pour les futures réinstallations et mettre régulièrement à jour la dépendance après vérification de sécurité. Ni Composer ni l'accès SSH ne sont requis sur OVH pour l'exécution du formulaire.

## 4. Créer la configuration privée

Toujours dans le dossier local `ovh-private`, copier `config.example.php` en `config.php`. Ouvrir ce fichier dans un éditeur de texte et compléter `smtp_username` et `smtp_password` avec les identifiants de la boîte d'envoi. Générer une clé d'antispam aléatoire sur l'ordinateur :

```powershell
php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"
```

Copier les 64 caractères générés dans `rate_secret`. Ne pas utiliser une chaîne prévisible. Pour une valeur PHP entre apostrophes, échapper les apostrophes et antislashs du mot de passe si nécessaire (ou faire générer une valeur correctement échappée par un éditeur sûr).

Laisser `'enabled' => false`. Si l'accusé de réception n'est pas souhaité, fixer `'ack_enabled' => false`. Ne modifier ni les origines ni le serveur SMTP sans adapter les vérifications du code.

**Ne jamais publier config.php, le mot de passe, les fichiers de limitation, ou les identifiants de transfert sur GitHub.** Ne pas les mettre dans `www`, les sauvegardes publiques ou un dossier exposé par un autre site. Conserver la copie locale dans un espace protégé, séparé du dépôt.

## 5. Transférer les fichiers sur OVH

Utiliser FileZilla ou Cyberduck en **SFTP** d'après les paramètres du Manager. Le schéma attendu est :

```text
/home/identifiant-ovh/
├── emi-contact-private/              ← hors de toute racine web
│   ├── config.php                    ← secret, jamais sur GitHub
│   ├── contact-core.php
│   ├── composer.json
│   ├── composer.lock
│   └── vendor/                       ← installé localement
│       └── autoload.php
└── www/                              ← dossier public du site
    ├── index.html
    ├── styles.css                    ← feuille de style existante
    ├── script.js                     ← script existant
    ├── contact.css
    ├── contact.js
    ├── confidentialite.html
    ├── reservation.html              ← existante, inchangée
    └── api/
        └── contact.php
```

- Créer le dossier `emi-contact-private` au même niveau que `www`. Transférer seulement les fichiers privés listés, pas le dossier de tests. Restreindre les droits au compte d'hébergement (par exemple 700 pour le dossier et 600 pour config.php si PHP est exécuté sous le même compte). Le processus PHP doit pouvoir lire les fichiers et écrire dans le dossier privé. Si ce n'est pas possible, demander conseil à OVH au lieu d'élargir les droits à tous.
- Vérifier le dossier racine des autres multisites : ne jamais rendre ce dossier accessible par URL. Si le site est installé ailleurs que dans `HOME/www`, adapter **le chemin privé dans `api/contact.php`** à l'arborescence réelle, toujours hors de toute racine publique. Le point d'accès refuse les dossiers situés dans la racine web.
- Transférer en premier `api/contact.php`, puis `contact.css` et `contact.js`, puis `index.html` et `confidentialite.html`. Ne pas mettre `ovh-private`, `tests` ou ce guide dans la racine publique OVH. Les autres pages restent inchangées.
- Vérifier qu'aucun fichier privé n'est téléchargeable, sans afficher ni recopier ses contenus sensibles.

## 6. Vérifier avant réception de vraies demandes

Sur l'ordinateur (depuis la racine du dépôt), les tests ne nécessitent aucune connexion SMTP :

```powershell
php -l api/contact.php
php -l ovh-private/contact-core.php
php -l ovh-private/config.example.php
php tests/contact-core.test.php
node tests/contact-client.test.cjs
```

Le script PHP simule la messagerie et crée un fichier temporaire pour le limiteur. Le script Node.js simule le navigateur et les réponses HTTP. Aucun vrai message ni donnée personnelle n'est envoyé.

Tant que le fichier privé est désactivé, ouvrir `https://www.emi-nutrition.fr/api/contact.php` : une réponse JSON 503 (`available: false`) est attendue. La page d'accueil garde les champs désactivés et propose l'adresse administrative. GitHub Pages ne doit jamais déclencher la requête.

Après validation du périmètre, activer `'enabled' => true` dans le fichier privé. Le contrôle GET sur la même URL doit renvoyer :

```json
{"ok":true,"code":"ready","available":true,"ack_enabled":true}
```

Cela confirme la présence des dépendances et la validité formelle de la configuration, pas les identifiants SMTP.

**Test de bout en bout avec tes propres adresses uniquement**, par exemple un nom fictif « Test Emi Nutrition », une adresse de test que tu contrôles et un objet administratif :
1. Vérifier l'envoi sur ordinateur et smartphone. Confirmer que le message arrive bien dans la boîte Zimbra, puis que le Reply-To est correct.
2. Répéter en demandant un accusé de réception et vérifier sa réception dans la boîte de test ; vérifier aussi les courriers indésirables.
3. Tester un formulaire vide, un e-mail mal formé, une demande sans téléphone et la limitation d'envois. Ne pas utiliser de données patients.
4. Si l'envoi échoue ou n'est pas confirmé, ne pas réessayer automatiquement. Vérifier le serveur et Zimbra. Les messages d'erreur ne révèlent pas les détails SMTP. En cas de doute, remettre `enabled` à false.
5. Contrôler que le menu, la réservation Cal.com et son agenda n'ont pas changé. Aucun test de rendez-vous réel n'est nécessaire.

## 7. Exploitation et protection des données

- Aucun stockage applicatif des messages. Ils sont reçus dans la messagerie professionnelle ; en vérifier les sauvegardes, règles de conservation et accès. Le message affiché signifie « accepté pour envoi », pas preuve de remise au destinataire final.
- Les limites portent sur les tentatives valides : 6 par IP et 2 par adresse sur 15 minutes, 60 au total par heure. Le fichier privé `rate.json` ne garde que des empreintes HMAC pseudonymisées et des horodatages ; les entrées expirent à une heure et sont supprimées lors d'une demande ultérieure. En l'absence de trafic, prévoir de purger le fichier expiré périodiquement lorsque le formulaire est désactivé (ne pas supprimer pendant un envoi/une écriture).
- Pas de cookies, CAPTCHA tiers, bibliothèque JavaScript externe ou stockage local ajouté par le formulaire. L'hébergeur peut conserver ses journaux techniques : vérifier leur contenu et leur durée de conservation. Ne jamais journaliser les corps de requête ou la conversation SMTP.
- L'accusé peut être désactivé séparément. Activer l'authentification forte sur les comptes de messagerie si disponible. Répondre aux demandes administratives sans échanger de données de santé par e-mail ordinaire.
- Confirmer les bases légales, les destinataires, les éventuels transferts et les durées de conservation dans la politique de confidentialité et le registre des traitements. La mise à jour fournie décrit le fonctionnement prévu ; elle doit être relue avec les pratiques réelles avant activation.
- En cas de réception accidentelle de données de santé, ne pas les transférer via la messagerie ordinaire ; appliquer une procédure adaptée et convenir d'un canal sécurisé.

Références : [CNIL — référentiel des cabinets](https://www.cnil.fr/fr/les-cabinets-medicaux-et-paramedicaux-un-referentiel-pour-vous-accompagner-dans-la-gestion-de), [CNIL — information au moment de la collecte](https://www.cnil.fr/fr/exemples-de-formulaire-de-collecte-de-donnees-caractere-personnel), [ANS — hébergement HDS](https://esante.gouv.fr/labels-certifications/hebergement-des-donnees-de-sante), [OVH — périmètre HDS](https://docs.ovhcloud.com/fr/guides/account-and-service-management/account-information/hds-certification).

## 8. Désactivation et retour arrière

Mettre `enabled` à false dans le fichier privé. Après rechargement, le formulaire n'accepte plus de demandes. Ne pas désactiver HTTPS ou TLS pour contourner une erreur. Si nécessaire, restaurer les fichiers publics sauvegardés, en veillant à ne pas remettre en service un formulaire inadapté. L'agenda et la réservation ne sont pas affectés.
