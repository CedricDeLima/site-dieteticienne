<?php
declare(strict_types=1);
require __DIR__ . '/../ovh-private/contact-core.php';

function check(bool $condition, string $test): void
{
    if (!$condition) throw new RuntimeException('ÉCHEC : ' . $test);
    echo 'OK : ' . $test . PHP_EOL;
}
$valid = ['name'=>'Émilie Test', 'email'=>'test@example.invalid', 'phone'=>'+33 6 00 00 00 00',
    'topic'=>'ateliers', 'message'=>"  Quels sont les tarifs ?\r\nMerci !  ", 'website'=>'', 'ack'=>true];
$data = contact_validate($valid);
check($data !== null, 'Demande valide (accents et téléphone)');
foreach ([
    ['name'=>"Nom\r\nBcc: spam@example.invalid"],
    ['email'=>"a@example.invalid\r\nBcc: spam@example.invalid"],
    ['email'=>'invalide'],
    ['topic'=>'autre'],
    ['website'=>'bot'],
    ['ack'=>'true'],
    ['phone'=>'contact par SMS'],
    ['name'=>str_repeat('a',101)],
    ['attachment'=>'champ non prévu'],
    ['message'=>str_repeat('é',1001)],
    ['message'=>['texte']],
    ['message'=>null],
    ['message'=>"Test\0interdit"]
] as $change) {
    check(contact_validate(array_replace($valid,$change)) === null, 'Champ invalide rejeté : '.array_key_first($change));
}
check(contact_validate(array_replace($valid,['phone'=>'','message'=>'','ack'=>false])) !== null, 'Champs facultatifs vides');
check($data['message'] === "Quels sont les tarifs ?\nMerci !", 'Message multiligne normalisé');
check(contact_validate(array_replace($valid,['message'=>str_repeat('é',1000)])) !== null, 'Limite de 1 000 caractères accentués');
$oldClient = $valid; unset($oldClient['message']);
check(contact_validate($oldClient)['message'] === '', 'Ancien client sans champ message accepté');

$file = tempnam(sys_get_temp_dir(), 'emi-test-');
try {
    $secret = str_repeat('a',64);
    check(contact_rate_limit($file,$secret,'192.0.2.1','test@example.invalid',10000), 'Première tentative');
    check(contact_rate_limit($file,$secret,'192.0.2.1','test@example.invalid',10001), 'Deuxième tentative');
    check(!contact_rate_limit($file,$secret,'192.0.2.2','test@example.invalid',10002), 'Limite par adresse');
    $raw = file_get_contents($file);
    check(!str_contains($raw,'test@example.invalid') && !str_contains($raw,'192.0.2.1'), 'Aucune adresse brute dans le limiteur');
    check(contact_rate_limit($file,$secret,'192.0.2.1','test@example.invalid',13602), 'Expiration des empreintes');
} finally { unlink($file); }

class FakeMail {
    public string $Subject = '';
    public string $Body = '';
    public array $recipients = [];
    public array $replyTo = [];
    public function __construct(private bool $works) {}
    public function addAddress(string $address): void { $this->recipients[]=$address; }
    public function addReplyTo(string $address): void { $this->replyTo[]=$address; }
    public function send(): bool { return $this->works; }
}
$cfg = ['ack_enabled'=>true, 'recipient'=>'contact@emi-nutrition.fr'];
$messages = [];
$factory = function () use (&$messages) {
    $m = new FakeMail(true); $messages[]=$m; return $m;
};
check(contact_send($cfg, $data, $factory), 'Demande et accusé acceptés (simulateur)');
check(count($messages)===2 && $messages[0]->recipients===['contact@emi-nutrition.fr']
    && $messages[0]->replyTo===['test@example.invalid'], 'Destinataire et Reply-To corrects');
check(str_contains($messages[0]->Body, $data['message']), 'Message transmis au destinataire');
check(!str_contains($messages[1]->Body, $data['message']) && !str_contains($messages[1]->Body, 'Émilie Test') &&
    !str_contains($messages[1]->Body, '+33 6') && !str_contains($messages[1]->Body, 'ateliers'), 'Accusé neutre');
$messages=[]; check(!contact_send($cfg,array_replace($data,['ack'=>false]),$factory) && count($messages)===1,'Pas d’accusé sans demande');
$counter=0;
$ackFails=function () use (&$counter) {return new FakeMail(++$counter===1);};
check(!contact_send($cfg,$data,$ackFails) && $counter===2,'Échec de l’accusé distinct de l’envoi principal');
$counter=0;
$allFail=function () use (&$counter) {$counter++; return new FakeMail(false);};
try {
    contact_send($cfg,$data,$allFail);
    throw new LogicException('Un échec SMTP doit interrompre le traitement');
} catch (RuntimeException $e) {
    check($e->getMessage()==='smtp_rejected' && $counter===1, 'Échec principal sans accusé');
}
$cfgExample = require __DIR__ . '/../ovh-private/config.example.php';
check(!contact_config_valid($cfgExample), 'Exemple volontairement inactif');
echo 'Tests PHP terminés. Aucun courrier réel envoyé.' . PHP_EOL;
