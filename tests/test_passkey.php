<?php
declare(strict_types=1);
// Authenticator virtuel WebAuthn pour les tests d'intégration :
// clé ES256 réelle (OpenSSL), attestation « none », assertions signées.
// Usage : php tests/test_passkey.php BASE EMAIL MOTDEPASSE ADMIN_EMAIL ADMIN_MDP
// Affiche des marqueurs « PASS:nom » / « FAIL:nom » vérifiés par run_tests.sh.

[$script, $base, $email, $password, $adminEmail, $adminPassword] = $argv + [null, '', '', '', '', ''];
$origin = $base;
$rpId = parse_url($base, PHP_URL_HOST);

function mark(string $name, bool $ok): void
{
    echo ($ok ? 'PASS:' : 'FAIL:') . $name . "\n";
}
function b64u(string $bin): string
{
    return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
}
function b64uDec(string $s): string
{
    return base64_decode(strtr($s, '-_', '+/')) ?: '';
}

// --- Client HTTP minimal avec cookies ---
final class Client
{
    public string $jar;
    public function __construct(private string $base)
    {
        $this->jar = tempnam(sys_get_temp_dir(), 'pkjar');
    }
    public function req(string $method, string $path, mixed $data = null, bool $json = false): array
    {
        $ch = curl_init($this->base . $path);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true,
            CURLOPT_COOKIEJAR => $this->jar, CURLOPT_COOKIEFILE => $this->jar,
            CURLOPT_CUSTOMREQUEST => $method,
        ]);
        if ($data !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $json ? json_encode($data) : http_build_query($data));
            if ($json) {
                curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
            }
        }
        $raw = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $headSize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        curl_close($ch);
        return [$status, substr($raw, 0, $headSize), substr($raw, $headSize)];
    }
    public function csrf(string $path): string
    {
        [, , $body] = $this->req('GET', $path);
        preg_match('/name="csrf" value="([a-f0-9]+)"/', $body, $m);
        if (preg_match('/csrf:\"([a-f0-9]+)\"/', $body, $m2)) {
            return $m2[1];
        }
        return $m[1] ?? '';
    }
    public function loginPassword(string $email, string $password): void
    {
        $token = $this->csrf('/login');
        $this->req('POST', '/login', ['csrf' => $token, 'email' => $email, 'password' => $password]);
    }
}

// --- CBOR encode minimal ---
function cborEnc(mixed $v): string
{
    if (is_int($v)) {
        if ($v >= 0) {
            return cborHead(0, $v);
        }
        return cborHead(1, -1 - $v);
    }
    if (is_string($v)) { // traité en octets si préfixé \x00B, sinon texte
        if (str_starts_with($v, "\x00B")) {
            $bin = substr($v, 2);
            return cborHead(2, strlen($bin)) . $bin;
        }
        return cborHead(3, strlen($v)) . $v;
    }
    if (is_array($v)) {
        $isMap = array_keys($v) !== range(0, count($v) - 1);
        if (!$isMap) {
            return cborHead(4, count($v)) . implode('', array_map('cborEnc', $v));
        }
        $out = cborHead(5, count($v));
        foreach ($v as $k => $val) {
            $out .= cborEnc($k) . cborEnc($val);
        }
        return $out;
    }
    throw new RuntimeException('cborEnc: type non géré');
}
function cborHead(int $major, int $n): string
{
    if ($n < 24) return chr(($major << 5) | $n);
    if ($n < 256) return chr(($major << 5) | 24) . chr($n);
    if ($n < 65536) return chr(($major << 5) | 25) . pack('n', $n);
    return chr(($major << 5) | 26) . pack('N', $n);
}

// --- Authenticator virtuel ES256 ---
final class VirtualKey
{
    public string $credId;
    public int $count = 0;
    private mixed $priv;
    private string $x;
    private string $y;
    public function __construct(private string $rpId, private string $origin)
    {
        $this->credId = random_bytes(32);
        $this->priv = openssl_pkey_new(['curve_name' => 'prime256v1',
            'private_key_type' => OPENSSL_KEYTYPE_EC]);
        $details = openssl_pkey_get_details($this->priv);
        $this->x = str_pad($details['ec']['x'], 32, "\x00", STR_PAD_LEFT);
        $this->y = str_pad($details['ec']['y'], 32, "\x00", STR_PAD_LEFT);
    }
    private function clientData(string $type, string $challenge): string
    {
        return json_encode(['type' => $type, 'challenge' => $challenge,
            'origin' => $this->origin, 'crossOrigin' => false]);
    }
    public function attestation(string $challenge): array
    {
        $cose = [1 => 2, 3 => -7, -1 => 1, -2 => "\x00B" . $this->x, -3 => "\x00B" . $this->y];
        $authData = hash('sha256', $this->rpId, true) . chr(0x45) . pack('N', 0)
            . str_repeat("\x00", 16) . pack('n', strlen($this->credId)) . $this->credId
            . cborEnc($cose);
        // {fmt: none, attStmt: {}, authData}
        $att = cborHead(5, 3)
            . cborEnc('fmt') . cborEnc('none')
            . cborEnc('attStmt') . cborHead(5, 0)
            . cborEnc('authData') . cborEnc("\x00B" . $authData);
        return ['id' => b64u($this->credId), 'type' => 'public-key', 'response' => [
            'clientDataJSON' => b64u($this->clientData('webauthn.create', $challenge)),
            'attestationObject' => b64u($att),
            'transports' => ['internal'],
        ]];
    }
    public function assertion(string $challenge, ?int $forceCount = null, ?string $userHandle = null): array
    {
        $count = $forceCount ?? ++$this->count;
        $authData = hash('sha256', $this->rpId, true) . chr(0x05) . pack('N', $count);
        $clientData = $this->clientData('webauthn.get', $challenge);
        openssl_sign($authData . hash('sha256', $clientData, true), $sig, $this->priv, OPENSSL_ALGO_SHA256);
        return ['id' => b64u($this->credId), 'type' => 'public-key', 'response' => [
            'clientDataJSON' => b64u($clientData),
            'authenticatorData' => b64u($authData),
            'signature' => b64u($sig),
            'userHandle' => $userHandle,
        ]];
    }
}

function registerKey(Client $c, VirtualKey $key, string $name): array
{
    $csrf = $c->csrf('/profile');
    [, , $body] = $c->req('POST', '/passkeys/register/options', ['csrf' => $csrf], true);
    $opts = json_decode($body, true);
    $handle = $opts['user']['id'] ?? null;
    [$status, , $body] = $c->req('POST', '/passkeys/register',
        ['csrf' => $csrf, 'name' => $name, 'credential' => $key->attestation($opts['challenge'] ?? '')], true);
    return [$status, json_decode($body, true), $handle, $opts];
}
function passkeyLogin(Client $c, VirtualKey $key, ?int $forceCount = null, ?string $handle = null): array
{
    $csrf = $c->csrf('/login');
    [, , $body] = $c->req('POST', '/passkeys/login/options', ['csrf' => $csrf], true);
    $opts = json_decode($body, true);
    [$status, , $body] = $c->req('POST', '/passkeys/login',
        ['csrf' => $csrf, 'remember' => false,
         'credential' => $key->assertion($opts['challenge'] ?? '', $forceCount, $handle)], true);
    return [$status, json_decode($body, true)];
}

// --- 0. Unité : défi expiré refusé ---
require dirname(__DIR__) . '/src/bootstrap.php';
require dirname(__DIR__) . '/src/webauthn.php';
start_session();
$_SESSION['passkey_login'] = ['challenge' => 'x', 'expires' => time() - 1, 'user_id' => null];
try {
    passkey_consume_challenge('login');
    mark('passkey défi expiré refusé', false);
} catch (RuntimeException) {
    mark('passkey défi expiré refusé', true);
}
// Unité : COSE Ed25519 + RS256 vérifiables
$kp = sodium_crypto_sign_keypair();
$edPub = sodium_crypto_sign_publickey($kp);
[$edPem, $edAlg] = cose_key_to_pem([1 => 1, 3 => -8, -1 => 6, -2 => $edPub]);
$edSig = sodium_crypto_sign_detached('message-test', sodium_crypto_sign_secretkey($kp));
mark('passkey EdDSA vérifiée', $edAlg === -8
    && passkey_verify_signature(-8, $edPem, 'message-test', $edSig)
    && !passkey_verify_signature(-8, $edPem, 'autre', $edSig));
$rsa = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
$rsaDetails = openssl_pkey_get_details($rsa);
[$rsaPem, $rsaAlg] = cose_key_to_pem([1 => 3, 3 => -257,
    -1 => $rsaDetails['rsa']['n'], -2 => $rsaDetails['rsa']['e']]);
openssl_sign('message-test', $rsaSig, $rsa, OPENSSL_ALGO_SHA256);
mark('passkey RS256 vérifiée', $rsaAlg === -257
    && passkey_verify_signature(-257, $rsaPem, 'message-test', $rsaSig));

// --- 1. Enregistrement depuis Mon profil ---
$laurent = new Client($base);
$laurent->loginPassword($email, $password);
[, , $profile] = $laurent->req('GET', '/profile');
mark('passkey section profil', str_contains($profile, 'Mes clés d’accès')
    && str_contains($profile, 'Ajouter une clé d’accès'));
$key = new VirtualKey($rpId, $origin);
[$status, $res, $handle, $opts] = registerKey($laurent, $key, 'Téléphone de test');
mark('passkey enregistrement', $status === 200 && ($res['ok'] ?? false));
mark('passkey resident key exigée', ($opts['authenticatorSelection']['residentKey'] ?? '') === 'required'
    && ($opts['attestation'] ?? '') === 'none');
// Forme exacte des options servies au navigateur (bug Pixel 20/12/2026 :
// NotAllowedError générique si un champ est mal encodé).
mark('passkey options forme exacte',
    ($opts['rp']['id'] ?? '') === $rpId
    && preg_match('/^[A-Za-z0-9_-]+$/', $opts['challenge'] ?? '') === 1
    && strlen((string)base64_decode(strtr($opts['challenge'] ?? '', '-_', '+/'))) >= 16
    && preg_match('/^[A-Za-z0-9_-]+$/', $opts['user']['id'] ?? '') === 1
    && ($opts['user']['name'] ?? '') !== '' && ($opts['user']['displayName'] ?? '') !== ''
    && array_column($opts['pubKeyCredParams'] ?? [], 'alg') === [-7, -257]
    && array_column($opts['pubKeyCredParams'] ?? [], 'type') === ['public-key', 'public-key']
    && ($opts['timeout'] ?? 0) === 60000
    && ($opts['authenticatorSelection']['requireResidentKey'] ?? null) === true
    && ($opts['authenticatorSelection']['userVerification'] ?? '') === 'preferred'
    && is_array($opts['excludeCredentials'] ?? null));
mark('passkey repli compatible Android présent', str_contains($profile, 'pkCreate')
    && str_contains($profile, 'residentKey:"preferred"')
    && str_contains($profile, 'authenticatorAttachment:"platform"')
    && str_contains($profile, 'NotAllowedError'));
// 21/12/2026 : journal client_error = « WebAuthn is not supported on sites
// with TLS certificate errors. » alors que le certificat est valide
// (SSL Labs A-) : message dédié guidant vers la purge de l'état Chrome,
// pas de repli inutile, et 3e essai ultra-minimal ES256 seul.
mark('passkey erreur TLS message dédié', str_contains($profile, 'TLS certificate')
    && str_contains($profile, 'effacez les données du site')
    && str_contains($profile, 'register-second')
    && str_contains($profile, 'alg:-7'));
// Bug 20/12/2026 23:47 : pkSupported appelé sans être défini -> ReferenceError
// avant addEventListener, clic sans aucun effet. La définition doit précéder
// le premier appel, et l'initialisation ne doit jamais échouer en silence.
$pkDef = strpos($profile, 'window.pkSupported=function');
$pkCall = strpos($profile, 'if(!pkSupported())');
mark('passkey pkSupported défini avant usage', $pkDef !== false && $pkCall !== false
    && $pkDef < $pkCall
    && str_contains($profile, 'Erreur d’initialisation de la clé d’accès')
    && str_contains($profile, 'Préparation…'));
// Remontée d'erreur navigateur journalisée, sans donnée sensible.
$csrf = $laurent->csrf('/profile');
[$status, , $body] = $laurent->req('POST', '/passkeys/client-error',
    ['csrf' => $csrf, 'context' => 'register', 'name' => 'NotAllowedError',
     'message' => 'test diagnostic'], true);
$dbTmp = new PDO('sqlite:' . dirname(__DIR__) . '/storage/test.sqlite');
$journalRow = $dbTmp->query("SELECT detail FROM partitions_journal
    WHERE action = 'passkey.client_error' ORDER BY id DESC LIMIT 1")->fetchColumn();
mark('passkey erreur client journalisée', $status === 200
    && str_contains((string)$journalRow, 'NotAllowedError'));
[, , $profile] = $laurent->req('GET', '/profile');
mark('passkey listée au profil', str_contains($profile, 'Téléphone de test'));
// Présentation en cartes compactes (21/12/2026) : icône, dates françaises
// courtes (jamais ISO), renommage replié dans un <details>, révocation
// discrète, formulaire d'ajout séparé.
mark('passkey carte compacte dates françaises',
    str_contains($profile, 'class="passkey-card"')
    && str_contains($profile, 'class="passkey-icon"')
    && str_contains($profile, 'Créée le ' . date('d/m/Y') . ' · jamais utilisée')
    && preg_match('/créée le \d{4}-\d{2}-\d{2}/', $profile) !== 1
    && str_contains($profile, 'class="passkey-add"'));
mark('passkey renommage replié',
    str_contains($profile, '<details class="passkey-rename">')
    && str_contains($profile, 'Renommer</summary>')
    && str_contains($profile, '>Valider</button>')
    && str_contains($profile, '>Annuler</a>')
    && str_contains($profile, 'class="passkey-revoke-btn"'));
// Renommage toujours fonctionnel depuis la carte.
$dbCard = new PDO('sqlite:' . dirname(__DIR__) . '/storage/test.sqlite');
$cardCredId = (int)$dbCard->query('SELECT id FROM partitions_passkey_credentials ORDER BY id DESC LIMIT 1')->fetchColumn();
$csrf = $laurent->csrf('/profile');
$laurent->req('POST', "/profile/passkeys/$cardCredId/rename",
    ['csrf' => $csrf, 'name' => 'Téléphone renommé']);
[, , $profile] = $laurent->req('GET', '/profile');
mark('passkey renommage fonctionnel', str_contains($profile, 'Téléphone renommé'));
// Même carte sur la fiche membre admin, révocation seule.
$adminCard = new Client($base);
$adminCard->loginPassword($adminEmail, $adminPassword);
$laurentMemberId = (int)$dbCard->query(
    "SELECT member_id FROM partitions_users WHERE email = 'laurent@example.fr'")->fetchColumn();
[, , $memberPage] = $adminCard->req('GET', "/admin/members/$laurentMemberId/edit");
mark('passkey carte admin',
    str_contains($memberPage, 'Clés d’accès du membre')
    && str_contains($memberPage, 'class="passkey-card"')
    && str_contains($memberPage, 'Téléphone renommé')
    && str_contains($memberPage, 'Créée le ' . date('d/m/Y'))
    && str_contains($memberPage, "/admin/members/$laurentMemberId/passkeys/$cardCredId/revoke")
    && !str_contains($memberPage, 'passkey-rename'));

// --- 2. Connexion sans e-mail ---
$anon = new Client($base);
[, , $loginPage] = $anon->req('GET', '/login');
mark('passkey bouton connexion', str_contains($loginPage, 'Se connecter avec une clé d’accès')
    && str_contains($loginPage, 'Mot de passe'));
// 22/12/2026 : Chrome desktop bloqué en « Préparation… », aucune erreur
// journalisée, seule clé active sur le téléphone (hybrid). Options de
// connexion avec hints hybrid/client-device, watchdog anti-blocage
// (fetch 15 s, cérémonie 65 s, TimeoutError explicite), favicon présent.
$csrfOpts = $anon->csrf('/login');
[, , $optsBody] = $anon->req('POST', '/passkeys/login/options', ['csrf' => $csrfOpts], true);
$loginOpts = json_decode($optsBody, true);
mark('passkey options connexion desktop',
    ($loginOpts['rpId'] ?? '') === $rpId
    && ($loginOpts['allowCredentials'] ?? null) === []
    && ($loginOpts['timeout'] ?? 0) === 60000
    && ($loginOpts['hints'] ?? null) === ['hybrid', 'client-device']);
mark('passkey watchdog anti-blocage',
    str_contains($loginPage, 'pkCeremony')
    && str_contains($loginPage, 'AbortController')
    && str_contains($loginPage, 'TimeoutError')
    && str_contains($loginPage, 'téléphone / QR code'));
mark('favicon présent',
    str_contains($loginPage, 'rel="icon" href="/assets/favicon.svg"')
    && is_file(dirname(__DIR__) . '/public/assets/favicon.svg'));
[$status, $res] = passkeyLogin($anon, $key, null, $handle);
mark('passkey connexion sans e-mail', $status === 200 && ($res['ok'] ?? false));
[, , $songs] = $anon->req('GET', '/songs');
mark('passkey session ouverte', str_contains($songs, 'Sortir'));

// --- 3. Rejeu du même défi / compteur qui recule ---
$anon2 = new Client($base);
$csrf = $anon2->csrf('/login');
[, , $body] = $anon2->req('POST', '/passkeys/login/options', ['csrf' => $csrf], true);
$challenge = json_decode($body, true)['challenge'] ?? '';
$assertion = $key->assertion($challenge, null, $handle); // count = 2
[$s1] = $anon2->req('POST', '/passkeys/login', ['csrf' => $csrf, 'credential' => $assertion], true);
$csrf2 = $anon2->csrf('/songs'); // session régénérée après connexion : nouveau CSRF
[$s2, , $b2] = $anon2->req('POST', '/passkeys/login', ['csrf' => $csrf2, 'credential' => $assertion], true);
mark('passkey défi rejoué refusé', $s1 === 200 && $s2 === 400);
$anon3 = new Client($base);
[$status, $res] = passkeyLogin($anon3, $key, 1, $handle); // compteur 1 <= 2 stocké
mark('passkey compteur qui recule refusé', $status === 400
    && str_contains($res['error'] ?? '', 'Compteur'));

// --- 4. Révocation par le membre, puis refus ---
$db = new PDO('sqlite:' . dirname(__DIR__) . '/storage/test.sqlite');
$credRowId = (int)$db->query('SELECT id FROM partitions_passkey_credentials ORDER BY id DESC LIMIT 1')->fetchColumn();
$csrf = $laurent->csrf('/profile');
$laurent->req('POST', "/profile/passkeys/$credRowId/revoke", ['csrf' => $csrf]);
$anon4 = new Client($base);
[$status, $res] = passkeyLogin($anon4, $key, null, $handle);
mark('passkey révoquée refusée', $status === 400
    && str_contains($res['error'] ?? '', 'révoquée'));

// --- 5. Ré-enregistrement, compte désactivé refusé, réactivation OK ---
[$status, $res] = registerKey($laurent, $key, 'Téléphone de test');
mark('passkey ré-enregistrement après révocation', $status === 200 && ($res['ok'] ?? false));
$admin = new Client($base);
$admin->loginPassword($adminEmail, $adminPassword);
$userId = (int)$db->query('SELECT user_id FROM partitions_passkey_credentials ORDER BY id DESC LIMIT 1')->fetchColumn();
$csrf = $admin->csrf('/admin');
$admin->req('POST', "/admin/users/$userId/toggle", ['csrf' => $csrf]);
$anon5 = new Client($base);
[$status, $res] = passkeyLogin($anon5, $key, null, $handle);
mark('passkey compte désactivé refusé', $status === 400
    && str_contains($res['error'] ?? '', 'désactivé'));
$csrf = $admin->csrf('/admin');
$admin->req('POST', "/admin/users/$userId/toggle", ['csrf' => $csrf]);
$anon6 = new Client($base);
[$status, $res] = passkeyLogin($anon6, $key, null, $handle);
mark('passkey connexion après réactivation', $status === 200 && ($res['ok'] ?? false));

// --- 6. Mot de passe toujours fonctionnel ---
$anon7 = new Client($base);
$anon7->loginPassword($email, $password);
[, , $songs] = $anon7->req('GET', '/songs');
mark('passkey mot de passe toujours OK', str_contains($songs, 'Sortir'));

// --- 7. Activation par invitation : proposition, Plus tard, création ---
$csrf = $admin->csrf('/admin');
$admin->req('POST', '/admin/members', ['csrf' => $csrf, 'display_name' => 'Nouveau Membre', 'instruments' => 'Chant']);
$memberId = (int)$db->query("SELECT id FROM partitions_members WHERE display_name = 'Nouveau Membre'")->fetchColumn();
$csrf = $admin->csrf('/admin');
$admin->req('POST', "/admin/members/$memberId/invite", ['csrf' => $csrf, 'email' => 'nouveau@example.fr']);
$mail = file_get_contents(dirname(__DIR__) . '/storage/mail.log');
preg_match_all('/\/invite\?token=([a-f0-9]+)/', $mail, $mm);
$inviteToken = end($mm[1]);
$newbie = new Client($base);
$csrf = $newbie->csrf('/invite?token=' . $inviteToken);
[, $headers] = $newbie->req('POST', '/invite',
    ['csrf' => $csrf, 'token' => $inviteToken, 'password' => 'motdepasse-nouveau']);
mark('activation redirige vers proposition clé', str_contains($headers, '/welcome-passkey'));
[, , $welcome] = $newbie->req('GET', '/welcome-passkey');
mark('activation proposition affichée', str_contains($welcome, 'Crée ta clé d’accès')
    && str_contains($welcome, 'Plus tard') && str_contains($welcome, 'Créer ma clé d’accès'));
[, , $songs] = $newbie->req('GET', '/songs'); // « Plus tard » mène à l'accueil
mark('activation Plus tard vers accueil', str_contains($songs, 'Sortir'));
$newKey = new VirtualKey($rpId, $origin);
[$status, $res, $newHandle] = registerKey($newbie, $newKey, 'Mon téléphone');
mark('activation création clé pendant activation', $status === 200 && ($res['ok'] ?? false));
$csrf = $newbie->csrf('/songs');
$newbie->req('POST', '/logout', ['csrf' => $csrf]);
$anon8 = new Client($base);
[$status, $res] = passkeyLogin($anon8, $newKey, null, $newHandle);
mark('activation clé utilisable à la connexion', $status === 200 && ($res['ok'] ?? false));
