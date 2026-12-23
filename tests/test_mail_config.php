<?php
declare(strict_types=1);
// Tests unitaires config e-mail : dissociation authentification / expédition.
require dirname(__DIR__) . '/src/bootstrap.php';

$pass = 0; $fail = 0;
function check_mail(string $name, bool $ok): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "OK   $name\n"; }
    else { $fail++; echo "ÉCHEC $name\n"; }
}

$cfg = [
    'mail_from' => 'ancien@example.org',
    'smtp_user' => 'contact@example.fr',
    'smtp_from' => 'partitions@example.fr',
    'smtp_password' => 'present',
];
check_mail('smtp_from distinct de smtp_user', smtp_from_address($cfg) === 'partitions@example.fr');
check_mail('aucun avertissement même domaine', smtp_config_warnings($cfg) === []);

$fallback = $cfg; unset($fallback['smtp_from']);
check_mail('repli historique mail_from', smtp_from_address($fallback) === 'ancien@example.org');
$warnings = smtp_config_warnings($fallback);
check_mail('avertissement expéditeur hors domaine', count($warnings) === 1
    && str_contains($warnings[0], 'hors du domaine'));

$invalid = $cfg; $invalid['smtp_from'] = "partitions@example.fr\r\nBcc: x@example.fr";
try { smtp_from_address($invalid); check_mail('injection en-tête refusée', false); }
catch (RuntimeException) { check_mail('injection en-tête refusée', true); }

$noPassword = $cfg; $noPassword['smtp_password'] = '';
check_mail('mot de passe absent signalé sans valeur', smtp_config_warnings($noPassword) === ['Mot de passe SMTP absent.']);
try { smtp_send($noPassword, 'admin@example.fr', 'Test', 'Corps'); check_mail('envoi sans mot de passe refusé avant réseau', false); }
catch (RuntimeException $e) { check_mail('envoi sans mot de passe refusé avant réseau', str_contains($e->getMessage(), 'smtp_password absent')); }

// Nom d'expéditeur affiché : défaut, encodage UTF-8, vide, injection.
check_mail('nom expéditeur par défaut', mail_from_name($cfg) === 'Partitions du groupe');
$header = mail_from_header($cfg, 'partitions@example.fr');
check_mail('en-tête From nom encodé + adresse inchangée',
    $header === '=?UTF-8?B?' . base64_encode('Partitions du groupe') . '?= <partitions@example.fr>');
$accent = $cfg; $accent['mail_from_name'] = 'Partitions — été';
check_mail('nom accentué encodé UTF-8',
    mail_from_header($accent, 'partitions@example.fr')
        === '=?UTF-8?B?' . base64_encode('Partitions — été') . '?= <partitions@example.fr>');
$empty = $cfg; $empty['mail_from_name'] = '';
check_mail('nom vide explicite : adresse seule',
    mail_from_header($empty, 'partitions@example.fr') === 'partitions@example.fr');
$inject = $cfg; $inject['mail_from_name'] = "Nom\r\nBcc: x@example.fr";
try { mail_from_header($inject, 'partitions@example.fr'); check_mail('injection nom refusée', false); }
catch (RuntimeException) { check_mail('injection nom refusée', true); }

echo $fail === 0 ? "Config e-mail : tout est vert ($pass/$pass)\n" : "Config e-mail : $fail échec(s)\n";
exit($fail === 0 ? 0 : 1);
