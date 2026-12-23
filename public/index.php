<?php
declare(strict_types=1);
require dirname(__DIR__) . '/src/bootstrap.php';
require dirname(__DIR__) . '/src/pdf.php';
require dirname(__DIR__) . '/src/webauthn.php';
require_once dirname(__DIR__) . '/src/editor.php';
require dirname(__DIR__) . '/src/chord_editor.php';
require dirname(__DIR__) . '/src/page.php';
require dirname(__DIR__) . '/src/songs.php';
require dirname(__DIR__) . '/src/deposits.php';
require dirname(__DIR__) . '/src/sync.php';
require dirname(__DIR__) . '/src/sets.php';
require dirname(__DIR__) . '/src/avatars.php';
require dirname(__DIR__) . '/src/variants.php';
require dirname(__DIR__) . '/src/members.php';
require dirname(__DIR__) . '/src/passkey_pages.php';
require dirname(__DIR__) . '/src/editor_page.php';

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

// Serveur intégré PHP (tests locaux) : laisser servir les fichiers statiques.
// Sous Apache/OVH, .htaccess s'en charge et ce bloc ne s'exécute pas.
if (PHP_SAPI === 'cli-server' && $path !== '/'
    && is_file(__DIR__ . $path) && basename($path) !== 'index.php') {
    return false;
}
send_security_headers();

// ---------- Authentification ----------
if ($path === '/login' && $method === 'GET') {
    if (current_user() !== null) {
        redirect('/songs'); // session ou cookie « rester connecté » valide
    }
    // Après « Sortir » : le service worker a normalement déjà effacé les pages
    // privées ; le redemander couvre une page chargée sans lui.
    $effacer = isset($_GET['deconnexion'])
        ? '<script>if("serviceWorker" in navigator){navigator.serviceWorker.ready.then(function(r){'
          . 'if(r.active)r.active.postMessage("effacer-pages");});}</script>'
        : '';
    layout('Connexion', '<h1>Partitions du groupe</h1>' . $effacer
        . '<p><button type="button" class="primary" id="passkey-login">Se connecter avec une clé d’accès</button></p>'
        . '<p class="muted" id="passkey-msg" role="status"></p>'
        . '<p class="muted">ou avec votre mot de passe :</p>'
        . '<form method="post" action="/login" class="auth-form">' . csrf_field()
        . '<label>E-mail <input type="email" name="email" required autocomplete="username webauthn"></label>'
        . '<label>Mot de passe <input type="password" name="password" required autocomplete="current-password"></label>'
        . '<div class="form-actions-row"><label class="check"><input type="checkbox" name="remember" value="1" id="remember-check"> Rester connecté</label>'
        . '<button class="primary">Se connecter</button></div></form>'
        . '<p><a href="/forgot">Mot de passe oublié</a></p>'
        . passkey_js()
        . '<script>(function(){var btn=document.getElementById("passkey-login"),msg=document.getElementById("passkey-msg");try{'
        . 'if(!pkSupported()){btn.disabled=true;msg.textContent="Clés d’accès non prises en charge par ce navigateur : utilisez votre mot de passe ci-dessous.";return;}'
        . 'btn.addEventListener("click",async function(){btn.disabled=true;msg.textContent="Préparation… suivez ensuite les instructions de votre appareil.";'
        . 'try{var opts=await pkPost("/passkeys/login/options",{csrf:' . json_encode(csrf_token()) . '});'
        . 'opts.challenge=pkBuf(opts.challenge);opts.allowCredentials=[];'
        . 'msg.textContent="Choisissez votre clé dans la fenêtre de Chrome (sur ordinateur : téléphone / QR code si votre clé est sur votre téléphone)…";'
        . 'var cred=await pkCeremony(function(signal){return navigator.credentials.get({publicKey:opts,signal:signal});});'
        . 'var remember=document.getElementById("remember-check").checked;'
        . 'await pkPost("/passkeys/login",{csrf:' . json_encode(csrf_token()) . ',remember:remember,credential:{'
        . 'id:cred.id,type:cred.type,response:{clientDataJSON:pkB64(cred.response.clientDataJSON),'
        . 'authenticatorData:pkB64(cred.response.authenticatorData),signature:pkB64(cred.response.signature),'
        . 'userHandle:cred.response.userHandle?pkB64(cred.response.userHandle):null}}});'
        . 'location.href="/songs";'
        . '}catch(e){pkReport(' . json_encode(csrf_token()) . ',"login",e);msg.textContent=pkError(e);btn.disabled=false;}});' . '}catch(e){if(msg)msg.textContent="Erreur d’initialisation de la clé d’accès ("+((e&&e.name)||"Erreur")+"). Rechargez la page, ou utilisez votre mot de passe ci-dessous.";}})();</script>');
    exit;
}
if ($path === '/login' && $method === 'POST') {
    csrf_check();
    $email = mb_strtolower(trim($_POST['email'] ?? ''));
    // Limitation : 5 échecs / 15 minutes par e-mail.
    $since = date('Y-m-d H:i:s', time() - 900);
    $st = db()->prepare('SELECT COUNT(*) c FROM partitions_login_attempts
                          WHERE email = ? AND success = 0 AND attempted_at >= ?');
    $st->execute([$email, $since]);
    if ((int)$st->fetch()['c'] >= 5) {
        http_response_code(429);
        exit('Trop de tentatives, réessayez dans 15 minutes.');
    }
    $st = db()->prepare('SELECT * FROM partitions_users WHERE email = ? AND disabled_at IS NULL');
    $st->execute([$email]);
    $user = $st->fetch();
    $ok = $user && password_verify($_POST['password'] ?? '', $user['password_hash']);
    db()->prepare('INSERT INTO partitions_login_attempts (email, ip, attempted_at, success) VALUES (?,?,?,?)')
        ->execute([$email, $_SERVER['REMOTE_ADDR'] ?? '', now(), $ok ? 1 : 0]);
    if (!$ok) {
        flash('E-mail ou mot de passe incorrect.');
        redirect('/login');
    }
    open_user_session((int)$user['id'], $user['password_hash']);
    db()->prepare('UPDATE partitions_users SET last_login_at = ? WHERE id = ?')->execute([now(), $user['id']]);
    if (!empty($_POST['remember'])) {
        issue_remember_token((int)$user['id']); // cookie 90 jours + journal
    } else {
        // Sans la case : aucun cookie persistant, et l'ancien éventuel est révoqué.
        revoke_remember_token_current('login_without_remember');
    }
    redirect('/songs');
}
if ($path === '/logout' && $method === 'POST') {
    csrf_check();
    $imp = impersonation_state();
    if ($imp !== null) {
        // « Sortir » pendant une impersonation : retour au compte admin,
        // sans déconnecter l'admin ni toucher à son jeton persistant.
        $me = current_user();
        journal($imp['admin_user_id'], 'admin.impersonate_stop', 'member',
                $imp['member_id'],
                ['member_name' => $me['display_name'] ?? $imp['member_name']]);
        unset($_SESSION['impersonated_member_id'], $_SESSION['impersonator_name'],
              $_SESSION['impersonated_name']);
        session_regenerate_id(true);
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
        flash('Retour à votre compte administrateur.');
        redirect('/admin');
    }
    revoke_remember_token_current('logout');
    start_session();
    $_SESSION = [];
    setcookie(session_name(), '', remember_cookie_params(time() - 3600));
    session_destroy();
    redirect('/login?deconnexion=1');
}
if ($path === '/forgot' && $method === 'GET') {
    layout('Mot de passe oublié', '<h1>Mot de passe oublié</h1>'
        . '<form method="post" action="/forgot" class="auth-form">' . csrf_field()
        . '<label>E-mail <input type="email" name="email" required></label>'
        . '<button class="primary">Recevoir un lien</button></form>');
    exit;
}
if ($path === '/forgot' && $method === 'POST') {
    if (is_impersonating()) { http_response_code(403); exit('Indisponible en navigation en tant qu’autre musicien.'); }
    csrf_check();
    $email = mb_strtolower(trim($_POST['email'] ?? ''));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        flash('E-mail invalide.');
        redirect('/forgot');
    }
    if (!allow_reset_request($email, $_SERVER['REMOTE_ADDR'] ?? '')) {
        http_response_code(429);
        exit('Trop de demandes, réessayez dans une heure. Les liens déjà reçus restent valables 1 heure.');
    }
    $st = db()->prepare('SELECT * FROM partitions_users WHERE email = ? AND disabled_at IS NULL');
    $st->execute([$email]);
    if ($user = $st->fetch()) {
        $token = issue_password_reset((int)$user['id']);
        send_mail($email, 'Réinitialisation de votre mot de passe',
            "Bonjour,\n\nLien valable 1 heure :\n" . config()['base_url'] . "/reset?token=$token\n");
    }
    flash('Si un compte existe pour cet e-mail, un lien vient d’être envoyé.');
    redirect('/login');
}
if ($path === '/reset') {
    if (is_impersonating()) { http_response_code(403); exit('Indisponible en navigation en tant qu’autre musicien.'); }
    $token = $_GET['token'] ?? ($_POST['token'] ?? '');
    $st = db()->prepare('SELECT * FROM partitions_password_resets
                          WHERE token_hash = ? AND used_at IS NULL AND expires_at >= ?');
    $st->execute([hash('sha256', $token), now()]);
    $reset = $st->fetch();
    if (!$reset) {
        http_response_code(410);
        exit('Lien invalide ou expiré.');
    }
    if ($method === 'GET') {
        layout('Nouveau mot de passe', '<h1>Nouveau mot de passe</h1>'
            . '<form method="post" action="/reset" class="auth-form">' . csrf_field()
            . '<input type="hidden" name="token" value="' . e($token) . '">'
            . '<label>Mot de passe (10 caractères min.) <input type="password" name="password" required minlength="10"></label>'
            . '<button class="primary">Enregistrer</button></form>');
        exit;
    }
    csrf_check();
    if (mb_strlen($_POST['password'] ?? '') < 10) {
        flash('Mot de passe trop court.');
        redirect('/reset?token=' . urlencode($token));
    }
    $passwordHash = password_hash($_POST['password'], PASSWORD_ARGON2ID);
    in_transaction(function () use ($reset, $passwordHash): void {
        db()->prepare('UPDATE partitions_users SET password_hash = ? WHERE id = ?')
            ->execute([$passwordHash, $reset['user_id']]);
        // Les autres liens encore en attente pour ce compte tombent aussi.
        db()->prepare('UPDATE partitions_password_resets SET used_at = ?
                        WHERE user_id = ? AND used_at IS NULL')
            ->execute([now(), $reset['user_id']]);
        // Mot de passe changé : tous les « rester connecté » du compte tombent.
        // Ses sessions ouvertes aussi, par leur empreinte (current_user()).
        revoke_all_remember_tokens((int)$reset['user_id'], 'password_reset');
    });
    flash('Mot de passe modifié, connectez-vous.');
    redirect('/login');
}
if ($path === '/invite') {
    $token = $_GET['token'] ?? ($_POST['token'] ?? '');
    $st = db()->prepare('SELECT i.*, m.display_name FROM partitions_invitations i
                           JOIN partitions_members m ON m.id = i.member_id
                          WHERE i.token_hash = ? AND i.accepted_at IS NULL AND i.revoked_at IS NULL AND i.expires_at >= ?');
    $st->execute([hash('sha256', $token), now()]);
    $inv = $st->fetch();
    if (!$inv) {
        http_response_code(410);
        exit('Invitation invalide ou expirée (7 jours). Demandez-en une nouvelle à l\'administrateur.');
    }
    if ($method === 'GET') {
        layout('Invitation', '<h1>Bienvenue ' . e($inv['display_name']) . ' '
            . hint_html('Invitation',
                'Créez votre mot de passe pour ' . $inv['email'] . '.')
            . '</h1>'
            . '<form method="post" action="/invite" class="auth-form">' . csrf_field()
            . '<input type="hidden" name="token" value="' . e($token) . '">'
            . '<label>Mot de passe (10 caractères min.) <input type="password" name="password" required minlength="10"></label>'
            . '<button class="primary">Créer mon compte</button></form>');
        exit;
    }
    csrf_check();
    if (mb_strlen($_POST['password'] ?? '') < 10) {
        flash('Mot de passe trop court.');
        redirect('/invite?token=' . urlencode($token));
    }
    $passwordHash = password_hash($_POST['password'], PASSWORD_ARGON2ID);
    db()->prepare('INSERT INTO partitions_users (member_id, email, password_hash, role, created_at)
                   VALUES (?,?,?,?,?)')
        ->execute([$inv['member_id'], $inv['email'], $passwordHash, 'member', now()]);
    $newUserId = (int)db()->lastInsertId();
    db()->prepare('UPDATE partitions_invitations SET accepted_at = ? WHERE id = ?')
        ->execute([now(), $inv['id']]);
    journal($newUserId, 'invitation.accept', 'member', $inv['member_id'], ['email' => $inv['email']]);
    // Connexion directe, puis proposition facultative de créer une clé
    // d'accès tout de suite (jamais bloquant : « Plus tard » mène à l'accueil,
    // la clé reste créable depuis Mon profil).
    open_user_session($newUserId, $passwordHash);
    db()->prepare('UPDATE partitions_users SET last_login_at = ? WHERE id = ?')
        ->execute([now(), $newUserId]);
    flash('Compte créé, bienvenue !');
    redirect('/welcome-passkey');
}

// ---------- Clés d'accès : cérémonies WebAuthn (JSON) ----------
// Remontée des erreurs navigateur (diagnostic : NotAllowedError Android…).
// Aucune donnée sensible : contexte, nom d'erreur, message tronqué.
if ($path === '/passkeys/client-error' && $method === 'POST') {
    $body = json_body();
    json_csrf_check($body);
    $context = in_array($body['context'] ?? '', ['register', 'register-first', 'register-second', 'login'], true)
        ? $body['context'] : 'autre';
    $name = preg_match('/^[A-Za-z]{3,40}$/', (string)($body['name'] ?? ''))
        ? (string)$body['name'] : 'Erreur';
    $user = current_user();
    journal($user ? (int)$user['id'] : null, 'passkey.client_error', 'user',
        $user ? $user['id'] : null,
        ['context' => $context, 'name' => $name,
         'message' => mb_substr((string)($body['message'] ?? ''), 0, 200)]);
    json_out(['ok' => true]);
}
if ($path === '/passkeys/register/options' && $method === 'POST') {
    $user = require_login();
    if (!empty($user['impersonating'])) {
        json_out(['error' => 'Création de clé indisponible en navigation en tant qu’autre musicien.'], 403);
    }
    json_csrf_check(json_body());
    $exclude = [];
    foreach (passkeys_for_user((int)$user['id']) as $c) {
        $exclude[] = ['id' => $c['credential_id'], 'type' => 'public-key',
                      'transports' => json_decode($c['transports'] ?? '[]', true) ?: []];
    }
    json_out([
        'challenge' => passkey_issue_challenge('register', (int)$user['id']),
        'rp' => ['id' => passkey_rp_id(), 'name' => 'Partitions du groupe'],
        'user' => ['id' => b64url_encode(passkey_user_handle((int)$user['id'])),
                   'name' => $user['email'], 'displayName' => $user['display_name']],
        // ES256 d'abord (Android/Windows Hello), RS256 en second ; EdDSA
        // retiré de l'offre le 21/12/2026 (options minimales Android, la
        // vérification serveur le supporte toujours). Timeout 60 s : le
        // défi serveur reste valable 5 min, mais 300000 ms dépasse ce
        // qu'Android accepte sans broncher.
        'pubKeyCredParams' => [['type' => 'public-key', 'alg' => -7],
                               ['type' => 'public-key', 'alg' => -257]],
        'timeout' => 60000,
        'attestation' => 'none',
        'excludeCredentials' => $exclude,
        'authenticatorSelection' => ['residentKey' => 'required',
                                     'requireResidentKey' => true,
                                     'userVerification' => 'preferred'],
    ]);
}
if ($path === '/passkeys/register' && $method === 'POST') {
    $user = require_login();
    if (!empty($user['impersonating'])) {
        json_out(['error' => 'Création de clé indisponible en navigation en tant qu’autre musicien.'], 403);
    }
    $body = json_body();
    json_csrf_check($body);
    try {
        $stored = passkey_consume_challenge('register');
        if (($stored['user_id'] ?? null) !== (int)$user['id']) {
            throw new RuntimeException('Défi émis pour un autre compte');
        }
        $cred = $body['credential'] ?? [];
        $clientData = b64url_decode((string)($cred['response']['clientDataJSON'] ?? ''));
        $attestation = b64url_decode((string)($cred['response']['attestationObject'] ?? ''));
        if ($clientData === null || $attestation === null) {
            throw new RuntimeException('Réponse de l’appareil illisible');
        }
        verify_client_data($clientData, 'webauthn.create', $stored['challenge']);
        [$att] = cbor_decode($attestation);
        if (!is_array($att) || ($att['fmt'] ?? '') !== 'none' || !isset($att['authData'])) {
            throw new RuntimeException('Attestation non prise en charge (seule « none » est acceptée)');
        }
        $parsed = parse_authenticator_data($att['authData']);
        verify_auth_data_common($parsed);
        if ($parsed['credential_id'] === null || $parsed['cose_key'] === null) {
            throw new RuntimeException('Clé publique absente de la réponse');
        }
        $credentialId = b64url_encode($parsed['credential_id']);
        if (($cred['id'] ?? '') !== '' && !hash_equals($credentialId, (string)$cred['id'])) {
            throw new RuntimeException('Identifiant de clé incohérent');
        }
        [$pem, $alg] = cose_key_to_pem($parsed['cose_key']);
        $transports = array_values(array_intersect(
            (array)($cred['response']['transports'] ?? []),
            ['internal', 'hybrid', 'usb', 'nfc', 'ble', 'smart-card']));
        $name = mb_substr(trim((string)($body['name'] ?? '')), 0, 120);
        if ($name === '') {
            $name = 'Clé d’accès du ' . date('d/m/Y');
        }
        $existing = passkey_by_credential_id($credentialId);
        if ($existing !== null && (int)$existing['user_id'] !== (int)$user['id']) {
            throw new RuntimeException('Cette clé appartient déjà à un autre compte');
        }
        if ($existing !== null && empty($existing['revoked_at'])) {
            throw new RuntimeException('Cette clé est déjà enregistrée');
        }
        if ($existing !== null) { // ré-enregistrement après révocation, même compte
            db()->prepare('UPDATE partitions_passkey_credentials
                              SET public_key_pem = ?, alg = ?, sign_count = ?, transports = ?,
                                  name = ?, revoked_at = NULL, last_used_at = NULL
                            WHERE id = ?')
                ->execute([$pem, $alg, $parsed['sign_count'], json_encode($transports),
                           $name, $existing['id']]);
        } else {
            db()->prepare('INSERT INTO partitions_passkey_credentials
                (user_id, member_id, credential_id, public_key_pem, alg, sign_count,
                 transports, name, created_at)
                VALUES (?,?,?,?,?,?,?,?,?)')
                ->execute([$user['id'], $user['member_id'], $credentialId, $pem, $alg,
                           $parsed['sign_count'], json_encode($transports), $name, now()]);
        }
        journal((int)$user['id'], 'passkey.register', 'user', $user['id'],
            ['name' => $name, 'alg' => $alg]);
        json_out(['ok' => true]);
    } catch (RuntimeException $ex) {
        json_out(['error' => $ex->getMessage()], 400);
    }
}
if ($path === '/passkeys/login/options' && $method === 'POST') {
    json_csrf_check(json_body());
    // Sans e-mail : allowCredentials vide, l'appareil propose ses clés du site.
    // hints (22/12/2026, Chrome desktop bloqué en « Préparation… ») : la
    // seule clé active peut vivre sur le téléphone (hybrid) ; indiquer à
    // Chrome de proposer aussi le téléphone / QR code, pas seulement une
    // clé locale de l'ordinateur qui n'existe pas encore.
    json_out([
        'challenge' => passkey_issue_challenge('login'),
        'rpId' => passkey_rp_id(),
        'timeout' => 60000,
        'allowCredentials' => [],
        'userVerification' => 'preferred',
        'hints' => ['hybrid', 'client-device'],
    ]);
}
if ($path === '/passkeys/login' && $method === 'POST') {
    $body = json_body();
    json_csrf_check($body);
    try {
        $stored = passkey_consume_challenge('login');
        $cred = $body['credential'] ?? [];
        $credentialId = (string)($cred['id'] ?? '');
        $clientData = b64url_decode((string)($cred['response']['clientDataJSON'] ?? ''));
        $authData = b64url_decode((string)($cred['response']['authenticatorData'] ?? ''));
        $signature = b64url_decode((string)($cred['response']['signature'] ?? ''));
        if ($credentialId === '' || $clientData === null || $authData === null || $signature === null) {
            throw new RuntimeException('Réponse de l’appareil illisible');
        }
        verify_client_data($clientData, 'webauthn.get', $stored['challenge']);
        $parsed = parse_authenticator_data($authData);
        verify_auth_data_common($parsed);
        $row = passkey_by_credential_id($credentialId);
        if ($row === null || !empty($row['revoked_at'])) {
            throw new RuntimeException('Clé inconnue ou révoquée. Connectez-vous avec votre mot de passe, puis enregistrez une nouvelle clé dans Mon profil.');
        }
        $userHandle = $cred['response']['userHandle'] ?? null;
        if ($userHandle !== null && $userHandle !== '') {
            $handle = b64url_decode((string)$userHandle);
            if ($handle === null || !hash_equals(passkey_user_handle((int)$row['user_id']), $handle)) {
                throw new RuntimeException('Clé rattachée à un autre compte');
            }
        }
        $message = $authData . hash('sha256', $clientData, true);
        if (!passkey_verify_signature((int)$row['alg'], $row['public_key_pem'], $message, $signature)) {
            throw new RuntimeException('Signature invalide');
        }
        // Compteur anti-clonage : il ne doit jamais reculer ni stagner
        // (sauf authenticators qui le laissent toujours à 0).
        $newCount = $parsed['sign_count'];
        if (($newCount > 0 || (int)$row['sign_count'] > 0) && $newCount <= (int)$row['sign_count']) {
            journal((int)$row['user_id'], 'passkey.login_failed', 'user', $row['user_id'],
                ['reason' => 'counter_regression', 'name' => $row['name']]);
            throw new RuntimeException('Compteur de clé incohérent (clone possible) : connexion refusée, prévenez l\'administrateur.');
        }
        $st = db()->prepare('SELECT * FROM partitions_users WHERE id = ? AND disabled_at IS NULL');
        $st->execute([$row['user_id']]);
        $user = $st->fetch();
        if (!$user) {
            journal((int)$row['user_id'], 'passkey.login_failed', 'user', $row['user_id'],
                ['reason' => 'account_disabled', 'name' => $row['name']]);
            throw new RuntimeException('Compte désactivé : connexion refusée.');
        }
        db()->prepare('UPDATE partitions_passkey_credentials
                          SET sign_count = ?, last_used_at = ? WHERE id = ?')
            ->execute([$newCount, now(), $row['id']]);
        open_user_session((int)$user['id'], $user['password_hash']);
        db()->prepare('UPDATE partitions_users SET last_login_at = ? WHERE id = ?')
            ->execute([now(), $user['id']]);
        journal((int)$user['id'], 'passkey.login', 'user', $user['id'], ['name' => $row['name']]);
        if (!empty($body['remember'])) {
            issue_remember_token((int)$user['id']);
        } else {
            revoke_remember_token_current('login_without_remember');
        }
        json_out(['ok' => true, 'redirect' => '/songs']);
    } catch (RuntimeException $ex) {
        json_out(['error' => $ex->getMessage()], 400);
    }
}
if (preg_match('#^/profile/passkeys/(\d+)/(revoke|rename)$#', $path, $m) && $method === 'POST') {
    $user = require_login();
    if (!empty($user['impersonating'])) {
        http_response_code(403);
        exit('Gestion des clés indisponible en navigation en tant qu’autre musicien.');
    }
    csrf_check();
    $st = db()->prepare('SELECT * FROM partitions_passkey_credentials WHERE id = ? AND user_id = ?');
    $st->execute([(int)$m[1], $user['id']]);
    $cred = $st->fetch();
    if ($cred) {
        if ($m[2] === 'revoke') {
            revoke_passkey($cred, (int)$user['id']);
            flash('Clé « ' . $cred['name'] . ' » révoquée.');
        } else {
            $name = mb_substr(trim($_POST['name'] ?? ''), 0, 120);
            if ($name !== '') {
                db()->prepare('UPDATE partitions_passkey_credentials SET name = ? WHERE id = ?')
                    ->execute([$name, $cred['id']]);
                flash('Clé renommée.');
            }
        }
    }
    redirect('/profile');
}
if (preg_match('#^/admin/members/(\d+)/passkeys/(\d+)/revoke$#', $path, $m) && $method === 'POST') {
    $admin = require_admin();
    csrf_check();
    $member = member_or_404((int)$m[1]);
    $st = db()->prepare('SELECT * FROM partitions_passkey_credentials WHERE id = ? AND member_id = ?');
    $st->execute([(int)$m[2], $member['id']]);
    if ($cred = $st->fetch()) {
        revoke_passkey($cred, (int)$admin['id'], 'admin');
        flash('Clé du membre révoquée.');
    }
    redirect('/admin/members/' . $member['id'] . '/edit');
}


// Étape facultative après activation du compte : créer sa clé d'accès.
if ($path === '/welcome-passkey' && $method === 'GET') {
    $user = require_login();
    if (passkeys_for_user((int)$user['id']) !== []) {
        redirect('/songs'); // déjà une clé : rien à proposer
    }
    $body = '<h1>Crée ta clé d’accès pour te connecter sans mot de passe '
        . hint_html('Clé d’accès',
            'Avec une clé d’accès, tu te connecteras ensuite d’un toucher '
            . '(empreinte ou code de ton téléphone), sans e-mail ni mot de passe à retenir. '
            . 'Ton mot de passe reste valable en secours, et tu pourras toujours créer ta clé plus tard depuis Mon profil.')
        . '</h1>'
        . '<p><label class="field-medium">Nom de la clé <input id="passkey-name" maxlength="120" value="Mon téléphone"></label></p>'
        . '<p><button type="button" class="primary" id="passkey-add">Créer ma clé d’accès</button> '
        . '<a class="button" href="/songs">Plus tard</a></p>'
        . '<p class="muted" id="passkey-msg" role="status"></p>'
        . passkey_js()
        . '<script>(function(){var btn=document.getElementById("passkey-add"),msg=document.getElementById("passkey-msg");try{'
        . 'if(!pkSupported()){btn.disabled=true;msg.textContent="Ce navigateur ne prend pas en charge les clés d’accès : clique sur « Plus tard », tu pourras la créer depuis Mon profil sur ton téléphone.";return;}'
        . 'btn.addEventListener("click",async function(){btn.disabled=true;msg.textContent="Préparation… suivez ensuite les instructions de votre appareil.";'
        . 'try{var name=document.getElementById("passkey-name").value.trim();'
        . 'var cred=await pkCreate(' . json_encode(csrf_token()) . ',msg);'
        . 'await pkPost("/passkeys/register",{csrf:' . json_encode(csrf_token()) . ',name:name,credential:{'
        . 'id:cred.id,type:cred.type,response:{clientDataJSON:pkB64(cred.response.clientDataJSON),'
        . 'attestationObject:pkB64(cred.response.attestationObject),'
        . 'transports:(cred.response.getTransports?cred.response.getTransports():[])}}});'
        . 'msg.textContent="Clé créée ! À la prochaine connexion, touche « Se connecter avec une clé d’accès ».";'
        . 'setTimeout(function(){location.href="/songs";},1200);'
        . '}catch(e){pkReport(' . json_encode(csrf_token()) . ',"register",e);msg.textContent=pkError(e)+" Tu peux aussi cliquer sur « Plus tard ».";btn.disabled=false;}});' . '}catch(e){if(msg)msg.textContent="Erreur d’initialisation de la clé d’accès ("+((e&&e.name)||"Erreur")+"). Clique sur « Plus tard », tu pourras la créer depuis Mon profil.";}})();</script>';
    layout('Bienvenue', $body, $user);
    exit;
}

// ---------- Bibliothèque (lecture seule) ----------
if ($path === '/' ) {
    redirect(current_user() ? '/songs' : '/login');
}
if ($path === '/songs' && $method === 'GET') {
    $user = require_login();
    $q = trim($_GET['q'] ?? '');
    $year = $_GET['year'] ?? '';
    // Tris offerts (difficulté et rythme ne sont plus affichés côté groupe,
    // décision du 20/12/2026 ; les données restent synchronisées depuis Muse).
    $sorts = [
        'title_asc'     => 'Titre A → Z',
        'title_desc'    => 'Titre Z → A',
        'author_asc'    => 'Auteur A → Z',
        'year_desc'     => 'Année d’ajout : récent d’abord',
        'year_asc'      => 'Année d’ajout : ancien d’abord',
        'duration_asc'  => 'Durée : court d’abord',
        'duration_desc' => 'Durée : long d’abord',
    ];
    $sort = $_GET['sort'] ?? 'title_asc';
    if (!isset($sorts[$sort])) {
        $sort = 'title_asc';
    }
    $view = $_GET['view'] ?? 'all';
    if (!in_array($view, ['all', 'mine', 'public'], true)) {
        $view = 'all';
    }
    $where = ['s.deleted_at IS NULL'];
    $params = [];
    if ($user['role'] !== 'admin') {
        $where[] = "(s.visibility = 'public' OR s.owner_member_id = ?)";
        $params[] = (int)$user['member_id'];
    }
    if ($view === 'mine') {
        $where[] = 's.owner_member_id = ?';
        $params[] = (int)$user['member_id'];
    } elseif ($view === 'public') {
        $where[] = "s.visibility = 'public'";
    }
    if ($q !== '') {
        $where[] = '(s.title LIKE ? OR s.author LIKE ?)';
        $params[] = "%$q%"; $params[] = "%$q%";
    }
    if ($year !== '') {
        $where[] = 'EXISTS (SELECT 1 FROM partitions_song_years y WHERE y.song_uuid = s.uuid AND y.year = ?)';
        $params[] = (int)$year;
    }
    $st = db()->prepare('SELECT s.uuid, s.title, s.author, s.visibility, s.owner_member_id,
                                  g.duration_seconds, g.added_year, m.display_name AS owner_name
                           FROM partitions_songs s
                           LEFT JOIN partitions_song_group g ON g.song_uuid = s.uuid
                           LEFT JOIN partitions_members m ON m.id = s.owner_member_id
                          WHERE ' . implode(' AND ', $where));
    $st->execute($params);
    $songs = $st->fetchAll();
    // Clés de tri calculées une seule fois par fiche, pas à chaque comparaison.
    $titleKeys = $authorKeys = [];
    foreach ($songs as $s) {
        $titleKeys[$s['uuid']] = song_title_sort_key($s['title']);
        if ($sort === 'author_asc') {
            $authorKeys[$s['uuid']] = song_title_sort_key($s['author'] ?? '');
        }
    }
    // Tri en PHP : accents/casse/articles gérés pareil en MySQL et SQLite,
    // valeurs absentes (année, durée) toujours en fin de liste.
    usort($songs, function ($a, $b) use ($sort, $titleKeys, $authorKeys) {
        $byTitle = $titleKeys[$a['uuid']] <=> $titleKeys[$b['uuid']];
        switch ($sort) {
            case 'title_desc':
                return -$byTitle;
            case 'author_asc':
                $byAuthor = $authorKeys[$a['uuid']] <=> $authorKeys[$b['uuid']];
                return $byAuthor !== 0 ? $byAuthor : $byTitle;
            case 'year_desc':
            case 'year_asc':
                $ya = $a['added_year'] !== null ? (int)$a['added_year'] : null;
                $yb = $b['added_year'] !== null ? (int)$b['added_year'] : null;
                if ($ya === null || $yb === null) {
                    return ($ya === null) <=> ($yb === null) ?: $byTitle;
                }
                return ($sort === 'year_desc' ? $yb <=> $ya : $ya <=> $yb) ?: $byTitle;
            case 'duration_asc':
            case 'duration_desc':
                $da = $a['duration_seconds'] !== null ? (int)$a['duration_seconds'] : null;
                $db = $b['duration_seconds'] !== null ? (int)$b['duration_seconds'] : null;
                if ($da === null || $db === null) {
                    return ($da === null) <=> ($db === null) ?: $byTitle;
                }
                return ($sort === 'duration_asc' ? $da <=> $db : $db <=> $da) ?: $byTitle;
            default:
                return $byTitle;
        }
    });
    // Ascenseur par lettre : tris titre A→Z, titre Z→A (lettres inversées)
    // et auteur (initiale de l'auteur, article écarté comme les titres).
    // Absent pour les tris année et durée. Ancres sur le premier élément
    // de chaque lettre dans l'ordre affiché.
    $alphaIndex = '';
    $letterOf = null;
    if ($songs !== [] && in_array($sort, ['title_asc', 'title_desc', 'author_asc'], true)) {
        $letterKeys = $sort === 'author_asc' ? $authorKeys : $titleKeys;
        $letterOf = fn($s) => sort_key_letter($letterKeys[$s['uuid']]);
        $anchors = [];
        foreach ($songs as $s) {
            $anchors[$letterOf($s)] = true;
        }
        $letters = $sort === 'title_desc'
            ? array_merge(array_reverse(range('A', 'Z')), ['#'])
            : array_merge(['#'], range('A', 'Z'));
        $links = '';
        foreach ($letters as $letter) {
            $id = $letter === '#' ? 'lettre-autre' : 'lettre-' . $letter;
            $links .= isset($anchors[$letter])
                ? '<a href="#' . $id . '" aria-label="Aller aux '
                  . ($sort === 'author_asc' ? 'auteurs' : 'titres') . ' en '
                  . ($letter === '#' ? 'chiffres et autres' : $letter) . '">' . $letter . '</a>'
                : '<span class="alpha-off" aria-hidden="true">' . $letter . '</span>';
        }
        $alphaIndex = '<nav class="alpha-index" aria-label="Aller à une lettre">' . $links . '</nav>';
    }
    $rows = '';
    $anchored = [];
    $currentYear = false; // false = pas encore d'en-tête (tri année)
    foreach ($songs as $s) {
        if ($sort === 'year_desc' || $sort === 'year_asc') {
            $yearGroup = $s['added_year'] !== null ? (int)$s['added_year'] : null;
            if ($yearGroup !== $currentYear) {
                $currentYear = $yearGroup;
                $rows .= '<li class="year-group">' . ($yearGroup !== null ? $yearGroup : 'Sans année') . '</li>';
            }
        }
        $anchorAttr = '';
        $classes = 'song-row';
        if ($letterOf !== null) {
            $letter = $letterOf($s);
            if (!isset($anchored[$letter])) {
                $anchored[$letter] = true;
                $anchorAttr = ' id="' . ($letter === '#' ? 'lettre-autre' : 'lettre-' . $letter) . '"';
                $classes .= ' song-anchor';
            }
        }
        // Ni tonalité ni tiret dans la liste (décision du 20/12/2026) :
        // auteur, durée et année seulement si renseignés.
        $meta = array_filter([
            trim($s['author'] ?? ''),
            $s['duration_seconds'] !== null ? fmt_duration((int)$s['duration_seconds']) : '',
            $s['added_year'] ? (string)(int)$s['added_year'] : '',
        ]);
        $rows .= '<li' . $anchorAttr . ' class="' . $classes . '">'
               . '<a class="song-title" href="/songs/' . e($s['uuid']) . '">' . e($s['title']) . '</a> '
               . song_visibility_badge($s, $user)
               . ($meta !== [] ? ' <span class="song-meta muted">' . e(implode(' · ', $meta)) . '</span>' : '')
               . '</li>';
    }
    $sortOptions = implode('', array_map(
        fn($k, $label) => '<option value="' . $k . '"' . ($k === $sort ? ' selected' : '')
                        . '>' . e($label) . '</option>',
        array_keys($sorts), $sorts));
    layout('Partitions', '<h1>Partitions</h1>'
        . '<p class="actions"><a class="button primary" href="/songs/new">'
        . 'Créer une partition sans fichier</a> '
        . hint_html('Créer une partition sans fichier',
            'Crée une fiche vide, privée par défaut, puis ouvre l’éditeur '
            . 'pour saisir les paroles et placer les accords mot à mot. '
            . 'Pour partir d’un PDF ou DOCX, utilisez plutôt les dépôts.')
        . '</p>'
        . '<form method="get" action="/songs" class="filters' . ($alphaIndex !== '' ? ' filters-indexed' : '') . '">' 
        . '<input name="q" placeholder="Titre ou auteur" value="' . e($q) . '">'
        . '<input name="year" placeholder="Année" size="5" value="' . e($year) . '">'
        . '<label class="sort-label">Voir <select name="view" onchange="this.form.submit()">'
        . '<option value="all"' . ($view === 'all' ? ' selected' : '') . '>Toutes visibles</option>'
        . '<option value="mine"' . ($view === 'mine' ? ' selected' : '') . '>Mes partitions</option>'
        . '<option value="public"' . ($view === 'public' ? ' selected' : '') . '>Publiques</option>'
        . '</select></label>'
        . '<label class="sort-label">Trier <select name="sort" onchange="this.form.submit()">'
        . $sortOptions . '</select></label>'
        . '<button>Filtrer</button></form>'
        . $alphaIndex
        . '<ul class="songs' . ($alphaIndex !== '' ? ' songs-indexed' : '') . '">'
        . ($rows ?: '<li class="muted">Aucune partition pour le moment — créez-en une sans fichier ou déposez un PDF/DOCX !</li>') . '</ul>', $user);
    exit;
}


// ---------- Création directe sans fichier déposé (23/12/2026) ----------
// Tout membre connecté crée sa fiche (propriétaire = créateur, en
// impersonation le musicien navigué), privée par défaut, puis éditeur B.
if ($path === '/songs/new') {
    $user = require_login();
    $values = ['title' => '', 'author' => '', 'song_key' => '', 'capo' => '',
               'tempo' => '', 'duration' => '', 'video_url' => '',
               'lyrics' => '', 'visibility' => 'private'];
    $error = null;
    if ($method === 'POST') {
        csrf_check();
        foreach (array_keys($values) as $k) {
            $values[$k] = trim((string)($_POST[$k] ?? ''));
        }
        $values['lyrics'] = (string)($_POST['lyrics'] ?? '');
        $values['visibility'] = $values['visibility'] === 'public' ? 'public' : 'private';
        $capo = $tempo = $durationSeconds = null;
        if ($values['title'] === '' || $values['author'] === '') {
            $error = 'Titre et auteur sont obligatoires.';
        } elseif ($values['song_key'] !== '' && !editor_valid_chord($values['song_key'])) {
            $error = 'Tonalité non reconnue : « ' . $values['song_key'] . ' » (ex. G, Em, F#).';
        } elseif ($values['capo'] !== ''
            && (!ctype_digit($values['capo']) || (int)$values['capo'] > 12)) {
            $error = 'Capo : un nombre de 0 à 12, ou vide pour aucun capo.';
        } elseif ($values['tempo'] !== ''
            && (!ctype_digit($values['tempo'])
                || (int)$values['tempo'] < 20 || (int)$values['tempo'] > 300)) {
            $error = 'Tempo : un nombre de 20 à 300 bpm, ou vide.';
        } elseif ($values['video_url'] !== ''
            && !preg_match('#^https?://#i', $values['video_url'])) {
            $error = 'Vidéo : une adresse commençant par http:// ou https://, ou vide.';
        } elseif ($values['duration'] !== ''
            && ($durationSeconds = parse_duration($values['duration'])) === null) {
            $error = 'Durée : minutes:secondes (ex. 3:30), ou vide.';
        }
        if ($error === null) {
            $capo = $values['capo'] !== '' ? (int)$values['capo'] : null;
            $tempo = $values['tempo'] !== '' ? (int)$values['tempo'] : null;
            // Doublon probable : avertissement non bloquant, comme au dépôt.
            $similars = find_similar_partitions($values['title'], null,
                (int)$user['member_id'], $user['role'] === 'admin');
            if ($similars !== [] && empty($_POST['confirm_similar'])) {
                $items = '';
                foreach ($similars as $sim) {
                    $items .= '<li>' . e($sim['title'])
                        . ($sim['author'] !== '' ? ' — ' . e($sim['author']) : '')
                        . ' <span class="muted">('
                        . ($sim['origin'] === 'song'
                            ? 'déjà dans la bibliothèque'
                            : 'dépôt en attente de relecture') . ')</span></li>';
                }
                $hidden = '';
                foreach ($values as $k => $v) {
                    $hidden .= '<input type="hidden" name="' . $k . '" value="' . e($v) . '">';
                }
                layout('Partition similaire détectée',
                    '<h1>Une partition similaire existe déjà</h1>'
                    . '<p>Vous créez « ' . e($values['title']) . ' » de '
                    . e($values['author']) . ' alors qu’une partition similaire existe :</p>'
                    . '<ul>' . $items . '</ul>'
                    . '<p>Ce n’est pas bloquant : créez quand même si c’est une autre version, '
                    . 'ou annulez et ouvrez la fiche existante depuis la liste.</p>'
                    . '<form method="post" action="/songs/new">' . csrf_field() . $hidden
                    . '<input type="hidden" name="confirm_similar" value="1">'
                    . '<button class="primary">Créer quand même et ouvrir l’éditeur</button></form>'
                    . '<p><a href="/songs">Annuler</a></p>', $user);
                exit;
            }
            $uuid = new_song_uuid();
            $lyrics = trim($values['lyrics']) !== '' ? $values['lyrics'] : null;
            $hash = hash('sha256', json_encode([
                $values['title'], $values['author'], $values['song_key'],
                $capo, $tempo, $lyrics, $values['video_url'],
            ], JSON_UNESCAPED_UNICODE));
            db()->prepare('INSERT INTO partitions_songs
                (uuid, title, author, song_key, capo, tempo, difficulty, rhythm,
                 chords, lyrics, tablature, video_url, content_hash, published_at,
                 owner_member_id, visibility)
                VALUES (?,?,?,?,?,?,NULL,NULL,?,?,NULL,?,?,?,?,?)')
                ->execute([$uuid, $values['title'], $values['author'],
                    $values['song_key'] !== '' ? $values['song_key'] : null,
                    $capo, $tempo, editor_chords_list((string)$lyrics), $lyrics,
                    $values['video_url'] !== '' ? $values['video_url'] : null,
                    $hash, now(), (int)$user['member_id'], $values['visibility']]);
            if ($durationSeconds !== null) {
                db()->prepare('INSERT INTO partitions_song_group
                    (song_uuid, duration_seconds, comments, added_year, updated_at)
                    VALUES (?,?,NULL,NULL,?)')
                    ->execute([$uuid, $durationSeconds, now()]);
            }
            journal((int)$user['id'], 'song.create', 'song', $uuid,
                ['title' => $values['title'], 'author' => $values['author'],
                 'visibility' => $values['visibility'],
                 'owner_member_id' => (int)$user['member_id'],
                 'source' => 'sans_fichier']);
            flash('Partition créée'
                . ($values['visibility'] === 'private' ? ' en privé' : ' en public')
                . ' : placez les accords dans l’éditeur, puis enregistrez.');
            redirect('/songs/' . $uuid . '/edit');
        }
        http_response_code(422);
    }
    layout('Créer une partition', '<h1>Créer une partition sans fichier '
        . hint_html('Créer une partition sans fichier',
            'La fiche est créée tout de suite, privée par défaut et à votre nom, '
            . 'puis l’éditeur s’ouvre pour placer les accords mot à mot. '
            . 'Pour partir d’un PDF ou DOCX, passez par les dépôts : '
            . 'la partition sera relue avant publication.')
        . '</h1>'
        . ($error !== null ? '<p class="flash">' . e($error) . '</p>' : '')
        . '<form method="post" action="/songs/new">' . csrf_field()
        . '<div class="form-grid">'
        . '<label>Titre (obligatoire) <input name="title" required value="'
        . e($values['title']) . '"></label>'
        . '<label>Auteur (obligatoire) <input name="author" required value="'
        . e($values['author']) . '"></label></div>'
        . '<div class="edit-fields">'
        . '<label>Tonalité <input name="song_key" placeholder="ex. G, Em" value="'
        . e($values['song_key']) . '"></label>'
        . '<label>Capo <input name="capo" inputmode="numeric" placeholder="vide = aucun" value="'
        . e($values['capo']) . '"></label>'
        . '<label>Tempo (bpm) <input name="tempo" inputmode="numeric" placeholder="ex. 120" value="'
        . e($values['tempo']) . '"></label>'
        . '<label>Durée <input name="duration" placeholder="m:ss, ex. 3:30" value="'
        . e($values['duration']) . '"></label></div>'
        . '<div class="form-grid">'
        . '<label class="field-wide">Vidéo (adresse, optionnel) '
        . '<input name="video_url" placeholder="https://…" value="'
        . e($values['video_url']) . '"></label>'
        . '<label class="field-wide">Paroles (optionnel) '
        . hint_html('Paroles',
            'Collez ou tapez les paroles, une ligne par ligne ; '
            . 'les accords se placeront ensuite dans l’éditeur, mot à mot. '
            . 'Vous pouvez aussi laisser vide et tout saisir plus tard.')
        . ' <textarea name="lyrics" rows="8" '
        . 'placeholder="Une ligne de paroles par ligne…">'
        . e($values['lyrics']) . '</textarea></label></div>'
        . '<fieldset><legend>Visibilité '
        . hint_html('Visibilité',
            'Privée par défaut : seul vous (et l’administrateur) verrez la partition. '
            . 'Vous pourrez la rendre publique ensuite depuis sa fiche.')
        . '</legend>'
        . '<label class="check"><input type="radio" name="visibility" value="private"'
        . ($values['visibility'] === 'private' ? ' checked' : '') . '> Privée (moi seul)</label>'
        . '<label class="check"><input type="radio" name="visibility" value="public"'
        . ($values['visibility'] === 'public' ? ' checked' : '') . '> Publique (tout le groupe)</label>'
        . '</fieldset>'
        . '<button class="primary">Créer et ouvrir l’éditeur</button></form>'
        . '<p><a href="/songs">Retour à la liste</a></p>', $user);
    exit;
}

if (preg_match('#^/songs/([0-9a-f-]{36})$#', $path, $m) && $method === 'GET') {
    $user = require_login();
    $song = song_or_404($m[1], $user);
    $st = db()->prepare('SELECT * FROM partitions_song_group WHERE song_uuid = ?');
    $st->execute([$song['uuid']]);
    $group = $st->fetch() ?: ['duration_seconds' => null, 'comments' => '', 'added_year' => null];
    $years = db()->prepare('SELECT year FROM partitions_song_years WHERE song_uuid = ? ORDER BY year');
    $years->execute([$song['uuid']]);
    $yearList = array_column($years->fetchAll(), 'year');
    $files = db()->prepare('SELECT * FROM partitions_song_files WHERE song_uuid = ?');
    $files->execute([$song['uuid']]);
    $fileLinks = '';
    foreach ($files->fetchAll() as $f) {
        $fileLinks .= '<li><a href="/files/' . (int)$f['id'] . '">' . e($f['filename']) . '</a></li>';
    }
    $members = db()->query('SELECT * FROM partitions_members WHERE deleted_at IS NULL AND active = 1 ORDER BY display_name')->fetchAll();
    $memberOptions = implode('', array_map(fn($mm) => '<option value="' . (int)$mm['id'] . '">' . e($mm['display_name']) . '</option>', $members));
    $variantOptions = variant_member_options($members, member_variants_map());
    // Annotations actuelles
    $cfgRows = '';
    $q = db()->prepare('SELECT m.id AS member_id, m.display_name, m.avatar_path, m.avatar_updated_at, m.avatar_initials, m.avatar_color, o.label, o.color FROM partitions_song_member_configs c
                          JOIN partitions_members m ON m.id = c.member_id
                          JOIN partitions_config_options o ON o.id = c.config_option_id WHERE c.song_uuid = ?');
    $q->execute([$song['uuid']]);
    foreach ($q->fetchAll() as $r) {
        $cfgRows .= '<span class="badge badge-member" style="background:' . e($r['color'] ?: '#444') . '">'
                  . avatar_html($r) . e($r['display_name'] . ' : ' . $r['label']) . '</span> ';
    }
    $transpose = (int)($_GET['transpose'] ?? 0);
    $isPrivate = ($song['visibility'] ?? 'public') === 'private';
    $canToggle = $user['role'] === 'admin'
        || (int)($song['owner_member_id'] ?? 0) === (int)$user['member_id'];
    $visibilityBox = '';
    if ($canToggle) {
        $visibilityBox = '<section class="annot-section"><h3>Visibilité '
            . hint_html('Visibilité',
                'Une partition privée n’est visible que par son propriétaire '
                . 'et l’administrateur ; une partition publique est visible '
                . 'par tout le groupe.')
            . '</h3>'
            . '<p>' . ($isPrivate
                ? 'Partition <strong>privée</strong> : visible par '
                  . ((int)($song['owner_member_id'] ?? 0) === (int)$user['member_id']
                      ? 'vous seul' : e($song['owner_name'] ?? 'son propriétaire'))
                  . ' et l’administrateur.'
                : 'Partition <strong>publique</strong> : visible par tout le groupe.') . '</p>'
            . '<form method="post" action="/songs/' . e($song['uuid']) . '/visibility"'
            . ' onsubmit="return confirm(\''
            . ($isPrivate ? 'Rendre cette partition publique pour tout le groupe ?'
                          : 'Rendre cette partition privée ? Les autres membres ne la verront plus.')
            . '\')">' . csrf_field()
            . '<input type="hidden" name="visibility" value="' . ($isPrivate ? 'public' : 'private') . '">'
            . '<button>' . ($isPrivate ? 'Rendre publique' : 'Rendre privée') . '</button></form></section>';
    }
    $body = '<h1>' . e($song['title']) . '</h1><p class="muted">' . e($song['author'] ?? '') . '</p>'
        . '<p>' . song_visibility_badge($song, $user)
        . ($song['song_key'] ? '<span class="badge">Tonalité ' . e(transpose_chord($song['song_key'], $transpose)) . '</span> ' : '')
        . ($song['capo'] !== null ? '<span class="badge">Capo ' . (int)$song['capo'] . '</span> ' : '')
        . ($song['tempo'] ? '<span class="badge">' . (int)$song['tempo'] . ' bpm</span> ' : '')
        . ($group['duration_seconds'] !== null ? '<span class="badge">Durée ' . fmt_duration((int)$group['duration_seconds']) . '</span>' : '') . '</p>'
        . '<p class="actions"><a class="button primary" href="/songs/' . e($song['uuid']) . '/play">Jouer (plein écran)</a> '
        . '<a class="button" href="/songs/' . e($song['uuid']) . '/pdf">Export PDF</a>'
        . ($canToggle
            ? ' <a class="button" href="/songs/' . e($song['uuid']) . '/edit">Éditer</a>'
              . ' <a class="button" href="/songs/' . e($song['uuid']) . '/versions">Historique</a>'
            : '')
        . ($song['video_url'] ? ' <a class="button" href="' . e($song['video_url']) . '" target="_blank" rel="noopener">Vidéo</a>' : '')
        . '</p>'
        . '<form method="get" class="transpose"><label for="transpose">Transposer</label>'
        . '<input id="transpose" type="number" name="transpose" value="' . $transpose . '" min="-11" max="11">'
        . '<button>Appliquer</button></form>'
        . chords_box_html(transpose_lyrics($song['lyrics'] ?? '', $transpose),
            $song['uuid'], false, false, $transpose)
        . '<div class="sheet">' . render_lyrics(transpose_lyrics($song['lyrics'] ?? '', $transpose)) . '</div>'
        . ($song['tablature'] ? '<h2>Tablature</h2><pre>' . e($song['tablature']) . '</pre>' : '')
        . ($fileLinks ? '<h2>Fichiers joints</h2><ul>' . $fileLinks . '</ul>' : '')
        . ($canToggle
            ? '<section class="annot-section collapsible-block">'
              . '<div class="block-head"><h3>Mettre à jour depuis un fichier</h3>'
              . hint_html('Mettre à jour depuis un fichier',
                  'Chargez un PDF ou DOCX : il part en dépôt, déclaré comme mise à jour '
                  . 'de cette partition, et sera relu avant tout remplacement. '
                  . 'Rien ne change sur cette fiche tant que la relecture n’a pas abouti ; '
                  . 'le suivi se fait dans la page Dépôts. Propriétaire, visibilité, '
                  . 'annotations et présence dans les sets seront conservés.')
              . '<button type="button" class="block-toggle" aria-expanded="false"'
              . ' aria-controls="champs-maj-fichier">'
              . '<span class="toggle-word">Déplier</span>'
              . '<span class="chev" aria-hidden="true">▾</span></button></div>'
              . '<div class="annot-current"><strong>Actuellement enregistré :</strong>'
              . '<p>Le contenu ci-dessus reste en place jusqu’à la relecture du fichier déposé.</p></div>'
              . '<div class="collapsible-fields" id="champs-maj-fichier" hidden>'
              . '<form method="post" action="/songs/' . e($song['uuid']) . '/update-deposit"'
              . ' enctype="multipart/form-data">' . csrf_field()
              . '<div class="form-grid">'
              . '<label class="field-wide">Fichier PDF ou DOCX '
              . '<input type="file" name="file" accept=".pdf,.docx" required></label>'
              . '<label class="field-wide">Commentaires (optionnel) '
              . '<textarea name="comments" rows="2"></textarea></label></div>'
              . '<p>Ce fichier sera déposé comme <strong>mise à jour de « '
              . e($song['title']) . ' »</strong> et relu avant remplacement : '
              . 'aucun changement immédiat sur cette fiche.</p>'
              . '<button class="primary">Déposer pour relecture</button></form></div></section>'
            : '')
        . $visibilityBox
        . '<h2>Annotations du groupe '
        . hint_html('Annotations du groupe',
            ($isPrivate
                ? 'Partition privée : ces informations ne sont visibles que par son propriétaire et l’administrateur.'
                : 'Ces informations sont partagées par tout le groupe et modifiables par chaque membre.')
            . ' Elles ne changent pas la partition elle-même (paroles et accords s’éditent '
            . 'par le bouton « Éditer », réservé au propriétaire et à l’administrateur).')
        . '</h2>'

        // --- Section 1 : le morceau dans le groupe ---
        . '<section class="annot-section collapsible-block">'
        . '<div class="block-head"><h3>Le morceau dans le groupe</h3>'
        . hint_html('Le morceau dans le groupe',
            'Durée, notes et années du morceau. La durée sert au total des sets, '
            . 'les années au tri et au filtre de la liste des partitions.')
        . '<button type="button" class="block-toggle" aria-expanded="false"'
        . ' aria-controls="champs-morceau-groupe">'
        . '<span class="toggle-word">Déplier</span>'
        . '<span class="chev" aria-hidden="true">▾</span></button></div>'
        . '<div class="annot-current"><strong>Actuellement enregistré :</strong><ul>'
        . '<li>Durée de référence : ' . ($group['duration_seconds'] !== null
            ? e(fmt_duration((int)$group['duration_seconds'])) : '<span class="muted">non renseignée</span>') . '</li>'
        . '<li>Année d’ajout : ' . (!empty($group['added_year'])
            ? e((string)(int)$group['added_year']) : '<span class="muted">non renseignée</span>') . '</li>'
        . '<li>Années de répertoire : ' . ($yearList !== []
            ? e(implode(', ', $yearList)) : '<span class="muted">aucune</span>') . '</li>'
        . '<li>Commentaires : ' . (!empty($group['comments'])
            ? nl2br(e($group['comments'])) : '<span class="muted">aucun</span>') . '</li>'
        . '</ul></div>'
        . '<div class="collapsible-fields" id="champs-morceau-groupe" hidden>'
        . '<form method="post" action="/songs/' . e($song['uuid']) . '/annotations">' . csrf_field()
        . '<div class="form-grid">'
        . '<label class="field-wide">Durée de référence '
        . hint_html('Durée de référence',
            'Durée habituelle du morceau, utilisée pour calculer la durée totale d’un set. '
            . 'Elle peut être ajustée dans chaque set.')
        . ' <input name="duration" placeholder="m:ss, ex. 3:30" value="'
        . ($group['duration_seconds'] !== null ? fmt_duration((int)$group['duration_seconds']) : '') . '"></label>'
        . '</div><div class="form-grid">'
        . '<label>Année d’ajout '
        . hint_html('Année d’ajout',
            'Année où le groupe a commencé à jouer ce morceau. '
            . 'Elle s’affiche dans la liste et sert au tri par année.')
        . ' <input name="added_year" size="5" inputmode="numeric" placeholder="ex. 2026" value="'
        . e((string)($group['added_year'] ?? '')) . '"></label>'
        . '<label>Années de répertoire '
        . hint_html('Années de répertoire',
            'Années où le morceau était au répertoire, séparées par des virgules. '
            . 'Elles servent au filtre par année de la liste.')
        . ' <input name="years" placeholder="ex. 2024, 2025" value="'
        . e(implode(', ', $yearList)) . '"></label>'
        . '</div><div class="form-grid">'
        . '<label class="field-wide">Commentaires du groupe '
        . hint_html('Commentaires du groupe',
            'Notes partagées, visibles par tous les membres sur cette fiche.')
        . ' <textarea name="comments" rows="2" '
        . 'placeholder="ex. Intro à la guitare seule, finir en douceur…">' . e($group['comments'] ?? '') . '</textarea></label>'
        . '</div>'
        . '<button class="primary">Enregistrer les annotations du morceau</button></form></div></section>'

        // --- Section 2 : qui joue quoi ---
        . '<section class="annot-section collapsible-block">'
        . '<div class="block-head"><h3>Qui joue quoi sur ce morceau</h3>'
        . hint_html('Qui joue quoi sur ce morceau',
            'La façon habituelle de jouer de chaque membre, percussion comprise : '
            . 'une seule variante par membre, choisie parmi celles cochées dans son profil. '
            . 'Ces réglages s’affichent sur la fiche, dans les sets et en mode Jouer ; '
            . 'dans un set, on peut les changer pour un concert sans toucher à l’habitude.')
        . '<button type="button" class="block-toggle" aria-expanded="false"'
        . ' aria-controls="champs-qui-joue-quoi">'
        . '<span class="toggle-word">Déplier</span>'
        . '<span class="chev" aria-hidden="true">▾</span></button></div>'
        . '<div class="annot-current"><strong>Actuellement enregistré :</strong>'
        . '<p>Variantes : ' . ($cfgRows !== '' ? $cfgRows : '<span class="muted">aucune pour le moment</span>') . '</p></div>'
        . '<div class="collapsible-fields" id="champs-qui-joue-quoi" hidden>'
        . '<h4>Variante d’un membre</h4>'
        . '<form method="post" action="/songs/' . e($song['uuid']) . '/config" id="config-form">' . csrf_field()
        . '<div class="form-grid">'
        . '<label>Membre concerné '
        . hint_html('Membre concerné',
            'Le membre dont on définit la façon de jouer sur ce morceau.')
        . ' <select name="member_id" id="config-member">' . $memberOptions . '</select></label>'
        . '<label>Variante habituelle sur ce morceau '
        . hint_html('Variante habituelle sur ce morceau',
            'Sa façon habituelle de jouer ce morceau, parmi les variantes cochées dans son profil '
            . '— Normal, Slide, 12 Cordes, Cajon… Une seule par membre ; elle pourra être changée '
            . 'dans un set pour un concert précis. « Aucune » retire la variante.')
        . ' <select name="config_option_id" id="config-variant">' . $variantOptions . '</select></label></div>'
        . '<p class="muted" id="config-none" hidden>Aucune variante cochée pour ce membre : '
        . 'cochez-en dans son profil ou sa fiche admin.</p>'
        . '<button class="primary" id="config-submit">Définir la variante du membre choisi</button></form>'
        . '<script>(function(){var m=document.getElementById("config-member"),'
        . 'v=document.getElementById("config-variant"),b=document.getElementById("config-submit"),'
        . 'n=document.getElementById("config-none");'
        . 'function maj(){if(!m||!v)return;var mid=m.value,first=null,count=0;'
        . 'Array.prototype.forEach.call(v.options,function(o){'
        . 'var show=!o.dataset.memberId||o.dataset.memberId===mid;'
        . 'o.hidden=!show;o.disabled=!show;'
        . 'if(show&&o.dataset.memberId){count++;if(!first)first=o;}});'
        . 'if(v.selectedOptions.length&&v.selectedOptions[0].disabled)v.value="";'
        . 'if(n)n.hidden=count>0;'
        . 'if(b&&m.selectedIndex>=0)b.textContent="Définir la variante de "+m.options[m.selectedIndex].text;}'
        . 'if(m){m.addEventListener("change",maj);maj();}})();</script>'
        . '</div></section>';
    layout($song['title'], $body, $user);
    exit;
}


// Mise à jour par fichier depuis la fiche : dépôt via un autre chemin,
// déclaré mise à jour de cette partition. Propriétaire/admin seulement,
// comme l'édition du contenu ; relecture avant tout remplacement.
if (preg_match('#^/songs/([0-9a-f-]{36})/update-deposit$#', $path, $m) && $method === 'POST') {
    $user = require_login();
    csrf_check();
    $song = song_or_404($m[1], $user);
    if (!can_edit_song($song, $user)) {
        http_response_code(403);
        exit('Mise à jour par fichier réservée au propriétaire et à l’administrateur.');
    }
    if (empty($_FILES['file']['tmp_name'])) {
        flash('Choisissez un fichier PDF ou DOCX à déposer.');
        redirect('/songs/' . $song['uuid']);
    }
    $file = $_FILES['file'];
    [$ext, $uploadError] = validate_partition_upload($file);
    if ($uploadError !== null) {
        flash($uploadError);
        redirect('/songs/' . $song['uuid']);
    }
    $dir = config()['storage_dir'] . '/deposits';
    if (!is_dir($dir)) {
        mkdir($dir, 0775, true);
    }
    $stored = bin2hex(random_bytes(16)) . '.' . $ext;
    if (!move_uploaded_file($file['tmp_name'], $dir . '/' . $stored)) {
        flash('Échec de l’enregistrement du fichier.');
        redirect('/songs/' . $song['uuid']);
    }
    finalize_deposit($user, [
        'filename' => basename($file['name']), 'ext' => $ext,
        'size' => (int)$file['size'],
        'title' => $song['title'], 'author' => $song['author'] ?? '',
        'duration_seconds' => song_group_duration($song['uuid']),
        'comments' => trim($_POST['comments'] ?? ''),
        'config_label' => '',
        // Visibilité/propriétaire conservés au remplacement ; le dépôt
        // porte la visibilité actuelle de la fiche.
        'visibility' => ($song['visibility'] ?? 'public') === 'public' ? 'public' : 'private',
        'stored_path' => 'deposits/' . $stored,
    ], ['uuid' => $song['uuid'], 'deposit_id' => null, 'title' => $song['title']]);
    flash('Fichier déposé comme mise à jour de « ' . $song['title']
        . ' » : rien n’a changé sur la fiche, relecture avant remplacement. '
        . 'Suivi dans cette page Dépôts.');
    redirect('/deposits');
}

if (preg_match('#^/songs/([0-9a-f-]{36})/(annotations|config)$#', $path, $m) && $method === 'POST') {
    $user = require_login();
    csrf_check();
    $song = song_or_404($m[1], $user);
    if ($m[2] === 'annotations') {
        $duration = parse_duration($_POST['duration'] ?? '');
        $upsert = is_sqlite()
            ? 'INSERT INTO partitions_song_group (song_uuid, duration_seconds, comments, added_year, updated_at)
               VALUES (?,?,?,?,?) ON CONFLICT(song_uuid) DO UPDATE SET duration_seconds=excluded.duration_seconds,
               comments=excluded.comments, added_year=excluded.added_year, updated_at=excluded.updated_at'
            : 'INSERT INTO partitions_song_group (song_uuid, duration_seconds, comments, added_year, updated_at)
               VALUES (?,?,?,?,?) ON DUPLICATE KEY UPDATE duration_seconds=VALUES(duration_seconds),
               comments=VALUES(comments), added_year=VALUES(added_year), updated_at=VALUES(updated_at)';
        preg_match_all('/(?<!\d)\d{4}(?!\d)/', (string)($_POST['years'] ?? ''), $years);
        db()->beginTransaction();
        db()->prepare($upsert)->execute([$song['uuid'], $duration, trim($_POST['comments'] ?? ''),
            ($_POST['added_year'] ?? '') !== '' ? (int)$_POST['added_year'] : null, now()]);
        db()->prepare('DELETE FROM partitions_song_years WHERE song_uuid = ?')->execute([$song['uuid']]);
        foreach (array_unique($years[0]) as $y) {
            db()->prepare('INSERT INTO partitions_song_years (song_uuid, year) VALUES (?,?)')
                ->execute([$song['uuid'], (int)$y]);
        }
        db()->commit();
        journal((int)$user['id'], 'annotation.update', 'song', $song['uuid'],
            ['duration' => $duration, 'title' => $song['title']]);
    } else {
        $memberId = (int)($_POST['member_id'] ?? 0);
        $optionId = (int)($_POST['config_option_id'] ?? 0);
        $st = db()->prepare('SELECT id, display_name FROM partitions_members
                              WHERE id = ? AND deleted_at IS NULL AND active = 1');
        $st->execute([$memberId]);
        $member = $st->fetch();
        if (!$member) {
            flash('Membre introuvable.');
            redirect('/songs/' . $song['uuid']);
        }
        if ($optionId === 0) {
            db()->prepare('DELETE FROM partitions_song_member_configs WHERE song_uuid = ? AND member_id = ?')
                ->execute([$song['uuid'], $memberId]);
            journal((int)$user['id'], 'annotation.variant', 'song', $song['uuid'],
                ['member_id' => $memberId, 'label' => null]);
        } elseif (!member_has_variant($memberId, $optionId)) {
            flash('Variante non cochée pour ' . $member['display_name']
                . ' : cochez-la d’abord dans son profil ou sa fiche admin.');
            redirect('/songs/' . $song['uuid']);
        } else {
            $upsert = is_sqlite()
                ? 'INSERT INTO partitions_song_member_configs (song_uuid, member_id, config_option_id) VALUES (?,?,?)
                   ON CONFLICT(song_uuid, member_id) DO UPDATE SET config_option_id=excluded.config_option_id'
                : 'INSERT INTO partitions_song_member_configs (song_uuid, member_id, config_option_id) VALUES (?,?,?)
                   ON DUPLICATE KEY UPDATE config_option_id=VALUES(config_option_id)';
            db()->prepare($upsert)->execute([$song['uuid'], $memberId, $optionId]);
            $st = db()->prepare('SELECT label FROM partitions_config_options WHERE id = ?');
            $st->execute([$optionId]);
            journal((int)$user['id'], 'annotation.variant', 'song', $song['uuid'],
                ['member_id' => $memberId, 'label' => $st->fetchColumn()]);
        }
    }
    flash('Annotations enregistrées.');
    redirect('/songs/' . $song['uuid']);
}

if (preg_match('#^/songs/([0-9a-f-]{36})/visibility$#', $path, $m) && $method === 'POST') {
    $user = require_login();
    csrf_check();
    $song = song_or_404($m[1], $user);
    if ($user['role'] !== 'admin'
        && (int)($song['owner_member_id'] ?? 0) !== (int)$user['member_id']) {
        http_response_code(403);
        exit('Seul le propriétaire ou l’administrateur peut changer la visibilité.');
    }
    $target = ($_POST['visibility'] ?? '') === 'private' ? 'private' : 'public';
    if ($target === ($song['visibility'] ?? 'public')) {
        redirect('/songs/' . $song['uuid']);
    }
    if ($target === 'private') {
        // Interdit si présente dans un set partagé (décision 21/12/2026).
        $st = db()->prepare("SELECT DISTINCT st.name FROM partitions_set_items i
                               JOIN partitions_sets st ON st.id = i.set_id
                              WHERE i.song_uuid = ? AND st.visibility = 'shared'
                                AND st.deleted_at IS NULL ORDER BY st.name");
        $st->execute([$song['uuid']]);
        $sharedSets = array_column($st->fetchAll(), 'name');
        if ($sharedSets !== []) {
            flash('Impossible de rendre cette partition privée : elle est dans le(s) set(s) partagé(s) « '
                . implode(' », « ', $sharedSets) . ' ». Retirez-la d’abord de ces sets.');
            redirect('/songs/' . $song['uuid']);
        }
    } else {
        // Privé -> public : avertissement si un similaire public existe.
        $similars = array_filter(
            find_similar_partitions($song['title'], null, (int)$user['member_id'], $user['role'] === 'admin'),
            fn($x) => $x['origin'] === 'song' && $x['uuid'] !== $song['uuid']);
        if ($similars !== [] && empty($_POST['confirm_similar'])) {
            $items = '';
            foreach ($similars as $x) {
                $items .= '<li>' . e($x['title'])
                    . ($x['author'] !== '' ? ' — ' . e($x['author']) : '') . '</li>';
            }
            layout('Partition similaire déjà publique',
                '<h1>Une partition similaire existe déjà</h1>'
                . '<p>Rendre « ' . e($song['title']) . ' » publique alors qu’une partition '
                . 'similaire est déjà visible du groupe :</p><ul>' . $items . '</ul>'
                . '<form method="post" action="/songs/' . e($song['uuid']) . '/visibility">'
                . csrf_field()
                . '<input type="hidden" name="visibility" value="public">'
                . '<input type="hidden" name="confirm_similar" value="1">'
                . '<button class="primary">Rendre publique quand même</button></form>'
                . '<p><a href="/songs/' . e($song['uuid']) . '">Annuler</a></p>', $user);
            exit;
        }
    }
    db()->prepare('UPDATE partitions_songs SET visibility = ? WHERE uuid = ?')
        ->execute([$target, $song['uuid']]);
    journal((int)$user['id'], 'song.visibility', 'song', $song['uuid'],
        ['title' => $song['title'], 'visibility' => $target]);
    flash($target === 'private'
        ? 'Partition rendue privée : seuls son propriétaire et l’administrateur la voient.'
        : 'Partition rendue publique pour tout le groupe.');
    redirect('/songs/' . $song['uuid']);
}

// ---------- Éditeur visuel mot à mot (approche B) + historique ----------
// Édition propriétaire/admin, publique comme privée. Le formulaire ne
// renvoie que les accords par ancre (voir src/editor.php) : le texte
// d'origine n'est jamais reconstruit, seulement retouché localement.

if (preg_match('#^/songs/([0-9a-f-]{36})/edit$#', $path, $m) && $method === 'GET') {
    $user = require_login();
    $song = song_or_404($m[1], $user);
    if (!can_edit_song($song, $user)) {
        http_response_code(403);
        exit('Édition réservée au propriétaire et à l’administrateur.');
    }
    editor_render_page($song, $user, editor_values_from_song($song), [], null);
    exit;
}

if (preg_match('#^/songs/([0-9a-f-]{36})/edit$#', $path, $m) && $method === 'POST') {
    $user = require_login();
    csrf_check();
    $song = song_or_404($m[1], $user);
    if (!can_edit_song($song, $user)) {
        http_response_code(403);
        exit('Édition réservée au propriétaire et à l’administrateur.');
    }
    $values = [
        'title' => trim($_POST['title'] ?? ''),
        'author' => trim($_POST['author'] ?? ''),
        'song_key' => trim($_POST['song_key'] ?? ''),
        'capo' => trim($_POST['capo'] ?? ''),
        'tempo' => trim($_POST['tempo'] ?? ''),
        'duration' => trim($_POST['duration'] ?? ''),
        'video_url' => trim($_POST['video_url'] ?? ''),
        'tablature' => $_POST['tablature'] ?? ($song['tablature'] ?? ''),
    ];
    $submitted = is_array($_POST['chords'] ?? null) ? $_POST['chords'] : [];
    $error = null;
    if (isset($_POST['chords_json'])) {
        $submitted = json_decode((string)$_POST['chords_json'], true);
        if (!is_array($submitted)) {
            $submitted = [];
            $error = 'Accords reçus illisibles. Rien n’a été enregistré.';
        }
    } elseif (count($_POST, COUNT_RECURSIVE) - (isset($_POST['chords']) ? 1 : 0)
              >= (int)ini_get('max_input_vars')) {
        // Navigateur sans l'événement formdata : envoi tronqué par PHP.
        $error = 'Partition trop longue pour ce navigateur : l’envoi a été tronqué. '
            . 'Rien n’a été enregistré, utilisez un navigateur plus récent.';
    }
    // Les ancres sont numérotées sur les paroles affichées : si elles ont
    // changé depuis, les accords tomberaient sur les mauvais mots.
    if (!editor_base_unchanged($song)) {
        http_response_code(409);
        editor_render_page($song, $user, $values, [],
            'Les paroles de cette partition ont changé depuis l’ouverture de la page '
            . '(autre onglet ou autre personne). Rien n’a été enregistré : la version '
            . 'actuelle est affichée ci-dessous, reprenez vos accords puis enregistrez.');
        exit;
    }
    $capo = $tempo = null;
    $durationSeconds = null;
    if ($error !== null) {
        // Envoi illisible ou tronqué : rien d'autre à valider.
    } elseif ($values['title'] === '') {
        $error = 'Le titre est obligatoire.';
    } elseif ($values['song_key'] !== '' && !editor_valid_chord($values['song_key'])) {
        $error = 'Tonalité non reconnue : « ' . $values['song_key'] . ' » (ex. G, Em, F#).';
    } elseif ($values['capo'] !== ''
        && (!ctype_digit($values['capo']) || (int)$values['capo'] > 12)) {
        $error = 'Capo : un nombre de 0 à 12, ou vide pour aucun capo.';
    } elseif ($values['tempo'] !== ''
        && (!ctype_digit($values['tempo'])
            || (int)$values['tempo'] < 20 || (int)$values['tempo'] > 300)) {
        $error = 'Tempo : un nombre de 20 à 300 bpm, ou vide.';
    } elseif ($values['video_url'] !== ''
        && !preg_match('#^https?://#i', $values['video_url'])) {
        $error = 'Vidéo : une adresse commençant par http:// ou https://, ou vide.';
    } elseif ($values['duration'] !== ''
        && ($durationSeconds = parse_duration($values['duration'])) === null) {
        $error = 'Durée : minutes:secondes (ex. 3:30), ou vide.';
    }
    if ($values['capo'] !== '') {
        $capo = (int)$values['capo'];
    }
    if ($values['tempo'] !== '') {
        $tempo = (int)$values['tempo'];
    }
    $newLyrics = $error === null
        ? editor_apply_chords((string)($song['lyrics'] ?? ''), $submitted)
        : null;
    if ($error === null && $newLyrics === null) {
        $error = 'Un accord saisi n’est pas reconnu (ex. G, Em7, D/F#). Rien n’a été enregistré.';
    }
    if ($error !== null) {
        http_response_code(422);
        $overrides = [];
        foreach ($submitted as $id => $c) {
            if (is_string($c)) {
                $overrides[(int)$id] = trim($c);
            }
        }
        editor_render_page($song, $user, $values, $overrides, $error);
        exit;
    }
    $fields = [
        'title' => $values['title'],
        'author' => $values['author'] !== '' ? $values['author'] : null,
        'song_key' => $values['song_key'] !== '' ? $values['song_key'] : null,
        'capo' => $capo, 'tempo' => $tempo,
        'duration_seconds' => $durationSeconds,
        'video_url' => $values['video_url'] !== '' ? $values['video_url'] : null,
        'lyrics' => $newLyrics,
        'tablature' => trim((string)$values['tablature']) !== ''
            ? (string)$values['tablature'] : null,
    ];
    $changed = [];
    $before = [
        'title' => $song['title'], 'author' => $song['author'],
        'song_key' => $song['song_key'],
        'capo' => $song['capo'] === null ? null : (int)$song['capo'],
        'tempo' => $song['tempo'] === null ? null : (int)$song['tempo'],
        'duration_seconds' => song_group_duration($song['uuid']),
        'video_url' => $song['video_url'], 'lyrics' => $song['lyrics'],
        'tablature' => $song['tablature'],
    ];
    foreach ($fields as $k => $val) {
        if ($val !== $before[$k]) {
            $changed[] = $k;
        }
    }
    if ($changed === []) {
        flash('Aucun changement : la partition est déjà dans cet état.');
        redirect('/songs/' . $song['uuid']);
    }
    in_transaction(function () use ($song, $user, $fields, $changed): void {
        snapshot_song_version($song, $user);
        apply_song_content($song['uuid'], $fields);
        journal(!empty($user['id']) ? (int)$user['id'] : 0, 'song.edit', 'song',
                $song['uuid'], ['title' => $fields['title'], 'changed' => $changed]);
    });
    flash('Partition enregistrée. La version d’avant est dans l’historique.');
    redirect('/songs/' . $song['uuid']);
}

if (preg_match('#^/songs/([0-9a-f-]{36})/versions$#', $path, $m) && $method === 'GET') {
    $user = require_login();
    $song = song_or_404($m[1], $user);
    if (!can_edit_song($song, $user)) {
        http_response_code(403);
        exit('Historique réservé au propriétaire et à l’administrateur.');
    }
    $st = db()->prepare(
        'SELECT * FROM partitions_song_versions WHERE song_uuid = ? ORDER BY id DESC');
    $st->execute([$song['uuid']]);
    $rows = $st->fetchAll();
    $items = '';
    foreach ($rows as $r) {
        $when = date('d/m/Y à H:i', strtotime((string)$r['created_at']));
        $items .= '<li><strong>Version du ' . e($when) . '</strong> — contenu d’avant '
            . 'l’enregistrement de ' . e($r['editor_name'] ?? 'un membre')
            . ' <span class="muted">(' . e($r['title']) . ')</span>'
            . '<p class="actions"><a class="button" href="/songs/' . e($song['uuid'])
            . '/versions/' . (int)$r['id'] . '">Voir cette version</a> '
            . '<form method="post" class="inline" action="/songs/' . e($song['uuid'])
            . '/versions/' . (int)$r['id'] . '/restore" '
            . 'onsubmit="return confirm(\'Restaurer cette version ? Le contenu actuel '
            . 'sera lui aussi conservé dans l’historique.\')">'
            . csrf_field() . '<button>Restaurer</button></form></p></li>';
    }
    layout('Historique — ' . $song['title'],
        '<h1>Historique : ' . e($song['title']) . ' '
        . hint_html('Historique',
            'Chaque enregistrement depuis l’éditeur conserve ici le '
            . 'contenu d’avant. Restaurer ne détruit rien : le contenu actuel devient '
            . 'à son tour une version de l’historique.')
        . '</h1>'
        . ($rows === []
            ? '<p>Aucune version pour le moment : l’historique commencera au premier '
              . 'enregistrement depuis l’éditeur.</p>'
            : '<ul class="songs">' . $items . '</ul>')
        . '<p><a href="/songs/' . e($song['uuid']) . '">Retour à la fiche</a></p>',
        $user);
    exit;
}

if (preg_match('#^/songs/([0-9a-f-]{36})/versions/(\d+)$#', $path, $m) && $method === 'GET') {
    $user = require_login();
    $song = song_or_404($m[1], $user);
    if (!can_edit_song($song, $user)) {
        http_response_code(403);
        exit('Historique réservé au propriétaire et à l’administrateur.');
    }
    $st = db()->prepare(
        'SELECT * FROM partitions_song_versions WHERE id = ? AND song_uuid = ?');
    $st->execute([(int)$m[2], $song['uuid']]);
    $r = $st->fetch();
    if (!$r) {
        http_response_code(404);
        exit('Version introuvable.');
    }
    $when = date('d/m/Y à H:i', strtotime((string)$r['created_at']));
    layout('Version du ' . $when,
        '<h1>' . e($r['title']) . '</h1>'
        . '<p class="muted">' . e($r['author'] ?? '') . ' — version du ' . e($when)
        . ', contenu d’avant l’enregistrement de ' . e($r['editor_name'] ?? 'un membre') . '.</p>'
        . '<p>'
        . ($r['song_key'] ? '<span class="badge">Tonalité ' . e($r['song_key']) . '</span> ' : '')
        . ($r['capo'] !== null ? '<span class="badge">Capo ' . (int)$r['capo'] . '</span> ' : '')
        . ($r['tempo'] ? '<span class="badge">' . (int)$r['tempo'] . ' bpm</span> ' : '')
        . ($r['duration_seconds'] !== null
            ? '<span class="badge">Durée ' . fmt_duration((int)$r['duration_seconds']) . '</span>' : '')
        . '</p>'
        . '<div class="sheet">' . render_lyrics((string)($r['lyrics'] ?? '')) . '</div>'
        . (!empty($r['tablature'])
            ? '<h2>Tablature</h2><pre>' . e($r['tablature']) . '</pre>' : '')
        . '<p class="actions"><form method="post" class="inline" action="/songs/'
        . e($song['uuid']) . '/versions/' . (int)$r['id'] . '/restore" '
        . 'onsubmit="return confirm(\'Restaurer cette version ? Le contenu actuel '
        . 'sera lui aussi conservé dans l’historique.\')">'
        . csrf_field() . '<button class="primary">Restaurer cette version</button></form> '
        . '<a class="button" href="/songs/' . e($song['uuid']) . '/versions">Historique</a> '
        . '<a class="button" href="/songs/' . e($song['uuid']) . '">Fiche actuelle</a></p>',
        $user);
    exit;
}

if (preg_match('#^/songs/([0-9a-f-]{36})/versions/(\d+)/restore$#', $path, $m)
    && $method === 'POST') {
    $user = require_login();
    csrf_check();
    $song = song_or_404($m[1], $user);
    if (!can_edit_song($song, $user)) {
        http_response_code(403);
        exit('Historique réservé au propriétaire et à l’administrateur.');
    }
    $st = db()->prepare(
        'SELECT * FROM partitions_song_versions WHERE id = ? AND song_uuid = ?');
    $st->execute([(int)$m[2], $song['uuid']]);
    $r = $st->fetch();
    if (!$r) {
        http_response_code(404);
        exit('Version introuvable.');
    }
    in_transaction(function () use ($song, $user, $r): void {
        snapshot_song_version($song, $user);
        apply_song_content($song['uuid'], [
            'title' => $r['title'], 'author' => $r['author'],
            'song_key' => $r['song_key'],
            'capo' => $r['capo'] === null ? null : (int)$r['capo'],
            'tempo' => $r['tempo'] === null ? null : (int)$r['tempo'],
            'duration_seconds' => $r['duration_seconds'] === null
                ? null : (int)$r['duration_seconds'],
            'video_url' => $r['video_url'], 'lyrics' => $r['lyrics'],
            'tablature' => $r['tablature'],
        ]);
        // Doigtés du morceau : restaurés si la version les a conservés
        // (versions d'avant la migration 013 : null, on ne touche à rien).
        if (($r['chord_fingerings'] ?? null) !== null) {
            delete_song_chord_fingerings($song['uuid']);
            foreach (json_decode((string)$r['chord_fingerings'], true) ?: [] as $cf) {
                save_song_chord_fingering($song['uuid'], $cf['chord_name'],
                    $cf['fingering'], (int)$cf['base_fret'],
                    !empty($user['member_id']) ? (int)$user['member_id'] : null);
            }
        }
        journal(!empty($user['id']) ? (int)$user['id'] : 0, 'song.restore', 'song',
                $song['uuid'], ['title' => $r['title'], 'version_id' => (int)$r['id']]);
    });
    flash('Version restaurée. Le contenu remplacé est conservé dans l’historique.');
    redirect('/songs/' . $song['uuid']);
}


// Éditeur visuel d'accord, proposé uniquement dans l'écran d'édition
// de la partition : doigté propre au morceau (historique des versions)
// ou bibliothèque partagée (admin seul, journal). Depuis l'éditeur,
// l'enregistrement part en arrière-plan (réponse JSON) pour ne jamais
// perdre les modifications de la partition en cours ; sans JavaScript,
// retour à l'écran d'édition.
if (preg_match('#^/songs/([0-9a-f-]{36})/chord-fingering$#', $path, $m)
    && $method === 'POST') {
    $user = require_login();
    csrf_check();
    $ajax = ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'fetch'
        || str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json');
    $song = song_or_404($m[1], $user);
    if (!can_edit_song($song, $user)) {
        http_response_code(403);
        exit('Édition réservée au propriétaire et à l’administrateur.');
    }
    $originalName = trim($_POST['original_name'] ?? '');
    $creating = $originalName === '';
    $name = trim($_POST['name'] ?? '');
    $scope = ($_POST['scope'] ?? 'song') === 'shared' ? 'shared' : 'song';
    $rename = !$creating && !empty($_POST['rename_lyrics']);
    $validated = fingering_validate(trim($_POST['fingering'] ?? ''),
                                    (int)($_POST['base_fret'] ?? 1));
    $lyricsChords = array_filter(explode(' ',
        editor_chords_list((string)($song['lyrics'] ?? ''))));
    $inLyrics = in_array($originalName, $lyricsChords, true);
    $alreadyDefined = in_array($name, $lyricsChords, true)
        || isset(song_chord_fingerings($song['uuid'])[$name])
        || isset(shared_chord_fingerings()[$name]);
    $error = null;
    if ($creating && !editor_valid_chord($name)) {
        $error = 'Nom d’accord non reconnu : « ' . $name . ' » (ex. G, Em7, D/F#).';
    } elseif ($creating && $alreadyDefined) {
        $error = 'L’accord « ' . $name . ' » est déjà défini : utilisez son crayon '
            . 'pour modifier son doigté.';
    } elseif (!$creating && !$inLyrics && !editor_valid_chord($originalName)) {
        // Un accord valide placé dans l'éditeur mais pas encore enregistré
        // dans la partition peut recevoir son doigté dès maintenant.
        $error = 'Accord introuvable dans cette partition.';
    } elseif (!$creating && $name !== $originalName && !editor_valid_chord($name)) {
        // Nom inchangé toujours accepté : compléter le doigté d'un accord
        // au nom exotique (« doigté à compléter ») doit rester possible.
        $error = 'Nom d’accord non reconnu : « ' . $name . ' » (ex. G, Em7, D/F#).';
    } elseif ($validated === null) {
        $error = 'Doigté invalide : pose au moins une corde jouée, dans les 5 cases affichées.';
    } elseif ($scope === 'shared' && $user['role'] !== 'admin') {
        $error = 'La bibliothèque partagée est réservée à l’administrateur.';
    } elseif (!$creating && $name !== $originalName && !$rename) {
        $error = 'Le nom a changé sans renommer les paroles : rien n’a été enregistré.';
    } elseif ($rename && $name !== $originalName && !editor_base_unchanged($song)) {
        $error = EDITOR_BASE_CHANGED;
    }
    if ($error !== null) {
        if ($ajax) {
            http_response_code(422);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => false, 'error' => $error],
                             JSON_UNESCAPED_UNICODE);
            exit;
        }
        flash($error);
        redirect('/songs/' . $song['uuid'] . '/edit');
    }
    [$fingering, $base] = $validated;
    $memberId = !empty($user['member_id']) ? (int)$user['member_id'] : null;
    $newLyrics = $rename && $name !== $originalName
        ? str_replace('[' . $originalName . ']', '[' . $name . ']',
                      (string)($song['lyrics'] ?? ''))
        : null;
    in_transaction(function () use ($song, $user, $scope, $rename, $name, $originalName,
                                    $fingering, $base, $memberId, $newLyrics, $creating): void {
        if ($scope === 'song' || ($rename && $name !== $originalName)) {
            // L'historique couvre le changement : version d'avant conservée,
            // doigtés du morceau compris (snapshot_song_version).
            snapshot_song_version($song, $user);
        }
        if ($scope === 'song') {
            if ($rename && $name !== $originalName) {
                delete_song_chord_fingerings($song['uuid'], $originalName);
            }
            save_song_chord_fingering($song['uuid'], $name, $fingering, $base, $memberId);
        } else {
            save_shared_chord_fingering($name, $fingering, $base, $memberId);
        }
        if ($newLyrics !== null) {
            db()->prepare('UPDATE partitions_songs SET lyrics = ?, chords = ? WHERE uuid = ?')
                ->execute([$newLyrics, editor_chords_list($newLyrics), $song['uuid']]);
        }
        journal(!empty($user['id']) ? (int)$user['id'] : 0,
                $scope === 'shared' ? 'chord.shared_fingering' : 'chord.song_fingering',
                'song', $song['uuid'],
                ['title' => $song['title'], 'chord' => $name,
                 'original_chord' => $originalName, 'fingering' => $fingering,
                 'base_fret' => $base, 'scope' => $scope, 'renamed' => $rename,
                 'created' => $creating]);
    });
    $message = $creating
        ? 'Accord ' . $name . ' créé'
          . ($scope === 'shared'
              ? ' dans la bibliothèque partagée.'
              : ' pour ce morceau. La version d’avant est dans l’historique.')
        : ($scope === 'shared'
            ? 'Doigté de ' . $name . ' enregistré dans la bibliothèque partagée.'
            : 'Doigté de ' . $name . ' enregistré pour ce morceau. '
              . 'La version d’avant est dans l’historique.');
    if ($ajax) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'ok' => true, 'message' => $message,
            'original_name' => $originalName, 'name' => $name,
            'fingering' => $fingering, 'base' => $base, 'scope' => $scope,
            'created' => $creating,
            'renamed' => $rename && $name !== $originalName,
            'base_hash' => $newLyrics !== null ? editor_base_hash($newLyrics) : null,
            'original_effective' => effective_chord_fingering(
                $originalName, $song['uuid'], 0),
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }
    flash($message);
    redirect('/songs/' . $song['uuid'] . '/edit');
}

// Séparation d'un accord collé depuis sa tuile, dans l'écran
// d'édition seulement (option 1 validée par Guillaume le 22/12/2026,
// cas Brown Eyed Girl : [C] [G]go regroupé en tuile « C G »).
// Toutes les occurrences deviennent [C][G] à la même position
// d'ancrage ; historique des versions couvrant la séparation, journal
// chord.split. En arrière-plan (JSON) pour conserver les modifications
// en cours de l'éditeur B ; sans JavaScript, retour à l'édition.
// Le lecteur/décodage des dépôts n'est pas corrigé dans ce lot.
if (preg_match('#^/songs/([0-9a-f-]{36})/chord-split$#', $path, $m)
    && $method === 'POST') {
    $user = require_login();
    csrf_check();
    $ajax = ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'fetch'
        || str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json');
    $song = song_or_404($m[1], $user);
    if (!can_edit_song($song, $user)) {
        http_response_code(403);
        exit('Édition réservée au propriétaire et à l’administrateur.');
    }
    $name = trim($_POST['name'] ?? '');
    $result = editor_split_chord((string)($song['lyrics'] ?? ''), $name);
    $error = null;
    if ($result === null) {
        $error = '« ' . $name . ' » ne peut pas être séparé : chaque partie '
            . 'doit être un accord valide reconnu (ex. C G, G Em). '
            . 'Rien n’a été enregistré.';
    } elseif ($result[1] === 0) {
        $error = 'Aucune occurrence de « ' . $name . ' » à séparer dans les '
            . 'paroles enregistrées de cette partition. Rien n’a été enregistré.';
    } elseif (!editor_base_unchanged($song)) {
        $error = EDITOR_BASE_CHANGED;
    }
    if ($error !== null) {
        if ($ajax) {
            http_response_code(422);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => false, 'error' => $error],
                             JSON_UNESCAPED_UNICODE);
            exit;
        }
        flash($error);
        redirect('/songs/' . $song['uuid'] . '/edit');
    }
    [$newLyrics, $occurrences, $before] = $result;
    $parts = editor_chord_split_parts($name);
    // L'historique couvre la séparation : version d'avant conservée,
    // doigtés du morceau compris (snapshot_song_version). Restaurer
    // ramène l'accord collé et son bouton « Séparer ».
    in_transaction(function () use ($song, $user, $name, $newLyrics, $parts,
                                    $occurrences, $before): void {
        snapshot_song_version($song, $user);
        db()->prepare('UPDATE partitions_songs SET lyrics = ?, chords = ? WHERE uuid = ?')
            ->execute([$newLyrics, editor_chords_list($newLyrics), $song['uuid']]);
        // Un doigté propre au morceau enregistré sous le nom collé n'a plus
        // d'objet ; il reste dans la version d'avant, restaurable.
        delete_song_chord_fingerings($song['uuid'], $name);
        journal(!empty($user['id']) ? (int)$user['id'] : 0,
                'chord.split', 'song', $song['uuid'],
                ['title' => $song['title'], 'chord' => $name,
                 'parts' => $parts, 'occurrences' => $occurrences,
                 'before' => $before]);
    });
    $message = 'Accord « ' . $name . ' » séparé en '
        . implode(' et ', $parts) . ' sur ' . $occurrences
        . ' occurrence' . ($occurrences > 1 ? 's' : '')
        . '. La version d’avant est dans l’historique.';
    if ($ajax) {
        $fingerings = [];
        foreach ($parts as $part) {
            $fingerings[$part] = effective_chord_fingering(
                $part, $song['uuid'], 0);
        }
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'ok' => true, 'message' => $message,
            'original_name' => $name, 'parts' => $parts,
            'occurrences' => $occurrences, 'before' => $before,
            'fingerings' => $fingerings,
            'base_hash' => editor_base_hash($newLyrics),
            'expanded_anchors' => editor_split_expanded_anchors(
                (string)($song['lyrics'] ?? ''), $name),
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }
    flash($message);
    redirect('/songs/' . $song['uuid'] . '/edit');
}

if (preg_match('#^/songs/([0-9a-f-]{36})/pdf$#', $path, $m)) {
    $user = require_login();
    $song = song_or_404($m[1], $user);
    $lines = array_filter([
        $song['author'] ?? '',
        trim(($song['song_key'] ? 'Tonalité ' . $song['song_key'] . '  ' : '')
           . ($song['capo'] !== null ? 'Capo ' . $song['capo'] . '  ' : '')
           . ($song['tempo'] ? $song['tempo'] . ' bpm' : '')),
        '',
    ]);
    $fingeringLine = pdf_chord_fingerings_line($song['lyrics'] ?? '', $song['uuid']);
    if ($fingeringLine !== null) {
        $lines[] = $fingeringLine;
        $lines[] = '';
    }
    $lines = array_merge($lines, preg_split('/\r?\n/', $song['lyrics'] ?? ''));
    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="'
        . preg_replace('/[^\w -]+/u', '', $song['title']) . '.pdf"');
    echo build_pdf([['title' => $song['title'], 'lines' => $lines]]);
    exit;
}

if (preg_match('#^/files/(\d+)$#', $path, $m)) {
    $user = require_login();
    // Fiche parente supprimée ou inexistante : fichier refusé à tous,
    // admin compris (décision 21/12/2026).
    $st = db()->prepare('SELECT f.*, s.owner_member_id, s.visibility AS song_visibility
                           FROM partitions_song_files f
                           JOIN partitions_songs s ON s.uuid = f.song_uuid
                          WHERE f.id = ? AND s.deleted_at IS NULL');
    $st->execute([(int)$m[1]]);
    $file = $st->fetch();
    $full = config()['storage_dir'] . '/' . ($file['storage_path'] ?? '');
    if (!$file || !is_file($full) || !can_view_song(
            ['visibility' => $file['song_visibility'], 'owner_member_id' => $file['owner_member_id']], $user)) {
        http_response_code(404);
        exit('Fichier introuvable.');
    }
    header('Content-Type: ' . ($file['file_type'] === 'pdf'
        ? 'application/pdf'
        : 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'));
    header('Content-Disposition: attachment; filename="' . basename($file['filename']) . '"');
    header('Content-Length: ' . filesize($full));
    session_write_close(); // ne bloque pas les autres pages de l'utilisateur
    readfile($full);
    exit;
}

// ---------- Avatar d'un membre (servi aux seuls connectés) ----------
if (preg_match('#^/members/(\d+)/avatar$#', $path, $m) && $method === 'GET') {
    require_login();
    $st = db()->prepare('SELECT * FROM partitions_members WHERE id = ? AND deleted_at IS NULL');
    $st->execute([(int)$m[1]]);
    $member = $st->fetch();
    $full = config()['storage_dir'] . '/' . ($member['avatar_path'] ?? '');
    if (!$member || empty($member['avatar_path']) || !is_file($full)) {
        http_response_code(404);
        exit('Pas de photo pour ce membre.');
    }
    header('Content-Type: ' . ($member['avatar_mime'] ?: 'image/jpeg'));
    header('Content-Disposition: inline; filename="avatar-' . (int)$member['id'] . '"');
    header('Cache-Control: private, max-age=86400');
    header('Content-Length: ' . filesize($full));
    session_write_close(); // ne bloque pas les autres pages de l'utilisateur
    readfile($full);
    exit;
}

// ---------- Mon profil (nom, instruments, avatar ; ni rôle ni e-mail) ----------
if ($path === '/profile' && $method === 'GET') {
    $user = require_login();
    $member = member_or_404((int)$user['member_id']);
    $body = '<h1>Mon profil '
        . hint_html('Mon profil',
            'E-mail et rôle sont gérés par l’administrateur.')
        . '</h1>'
        . '<form method="post" action="/profile">' . csrf_field()
        . '<label class="field-medium">Nom affiché <input name="display_name" required value="'
        . e($member['display_name']) . '"></label>'
        . instruments_fields($member['instruments'])
        . variant_fields((int)$member['id'])
        . '<p><button class="primary">Enregistrer mon profil</button></p></form>'
        . '<h2>Mon avatar</h2>' . avatar_form($member, '/profile/avatar')
        . avatar_style_form($member, '/profile/avatar-style')
        . passkeys_profile_html($user);
    layout('Mon profil', $body, $user);
    exit;
}
if ($path === '/profile' && $method === 'POST') {
    $user = require_login();
    csrf_check();
    $name = trim($_POST['display_name'] ?? '');
    if ($name === '') {
        flash('Nom affiché obligatoire.');
        redirect('/profile');
    }
    // Rôle et e-mail volontairement ignorés : seul l'admin les modifie.
    $instruments = instruments_from_post();
    db()->prepare('UPDATE partitions_members SET display_name = ?, instruments = ? WHERE id = ?')
        ->execute([$name, $instruments, $user['member_id']]);
    journal((int)$user['id'], 'profile.update', 'member', $user['member_id'],
        ['name' => $name, 'instruments' => $instruments]);
    save_member_variants((int)$user['member_id'],
        array_map('intval', (array)($_POST['variants'] ?? [])), $user, 'profile');
    flash('Profil enregistré.');
    redirect('/profile');
}

if ($path === '/profile/avatar-style' && $method === 'POST') {
    $user = require_login();
    csrf_check();
    $member = member_or_404((int)$user['member_id']);
    $error = save_avatar_style($member, $user);
    flash($error ?? 'Lettres et couleur de l’avatar enregistrées.');
    redirect('/profile');
}
if (preg_match('#^/profile/avatar(/delete)?$#', $path, $m) && $method === 'POST') {
    $user = require_login();
    csrf_check();
    $member = member_or_404((int)$user['member_id']);
    if (($m[1] ?? '') === '/delete') {
        remove_avatar($member, $user);
        flash('Photo supprimée.');
    } else {
        $error = store_avatar($member, $user);
        flash($error ?? 'Photo enregistrée.');
    }
    redirect('/profile');
}

// ---------- Mode Jouer (plein écran, métronome, défilement auto, enchaînement set) ----------
if (preg_match('#^/songs/([0-9a-f-]{36})/play$#', $path, $m)) {
    $user = require_login();
    $song = song_or_404($m[1], $user);
    $transpose = (int)($_GET['transpose'] ?? 0);
    $capo = $song['capo'];
    $annotations = '';
    $prev = $next = null;
    if (!empty($_GET['set']) && !empty($_GET['item'])) {
        $set = set_or_404((int)$_GET['set'], $user);
        $items = set_items((int)$set['id'], $user);
        foreach ($items as $idx => $it) {
            if ((int)$it['id'] === (int)$_GET['item']) {
                $transpose = (int)$it['transpose_semitones'];
                $capo = $it['capo'] !== null ? (int)$it['capo'] : $capo;
                $badges = [];
                foreach ($it['configs'] as $c) {
                    $badges[] = '<span class="badge badge-member" style="background:'
                              . e($c['color'] ?: '#444') . '">' . avatar_html($c)
                              . e($c['display_name'] . ' : ' . $c['label']) . '</span>';
                }
                if ($it['choir_level'] > 0) {
                    $badges[] = '<span class="badge">' . e('Chœurs ' . str_repeat('🧡', (int)$it['choir_level'])) . '</span>';
                }
                if ($it['note']) {
                    $badges[] = '<span class="badge">' . e($it['note']) . '</span>';
                }
                $annotations = '<p class="play-annotations">' . implode(' ', $badges) . '</p>';
                if (isset($items[$idx - 1])) {
                    $p = $items[$idx - 1];
                    $prev = '/songs/' . $p['song_uuid'] . '/play?set=' . $set['id'] . '&item=' . $p['id'];
                }
                if (isset($items[$idx + 1])) {
                    $n = $items[$idx + 1];
                    $next = '/songs/' . $n['song_uuid'] . '/play?set=' . $set['id'] . '&item=' . $n['id'];
                }
            }
        }
    }
    $tempo = (int)($song['tempo'] ?: 80);
    echo '<!DOCTYPE html><html lang="fr"><head><meta charset="utf-8">'
       . '<meta name="viewport" content="width=device-width, initial-scale=1">'
       . '<meta name="robots" content="noindex, nofollow">'
       . '<title>' . e($song['title']) . ' — Jouer</title>'
       . '<link rel="stylesheet" href="/assets/style.css?v=57">'
       . '<link rel="icon" href="/assets/favicon.svg" type="image/svg+xml"></head><body class="play">'
       . '<header class="play-head"><div class="play-title"><strong>' . e($song['title']) . '</strong> '
       . '<span class="muted">' . e($song['author'] ?? '') . '</span></div>'
       . '<div class="play-badges">'
       . ($song['song_key'] ? '<span class="badge">' . e(transpose_chord($song['song_key'], $transpose)) . '</span>' : '')
       . ($capo !== null ? '<span class="badge">Capo ' . (int)$capo . '</span>' : '')
       . '<span class="badge">' . $tempo . ' bpm</span></div>'
       . '<a class="button play-icon-btn" href="/songs/' . e($song['uuid']) . '" aria-label="Fermer le mode Jouer" title="Fermer">✕</a></header>'
       . (!empty($user['impersonating'])
            ? '<p class="impersonation-banner" role="status">Vous naviguez en tant que '
              . '<strong>' . e($user['display_name']) . '</strong> (admin '
              . e($user['impersonator_name'] ?? '') . ').</p>' : '')
       . $annotations
       . chords_box_html(transpose_lyrics($song['lyrics'] ?? '', $transpose),
            $song['uuid'], false, false, $transpose)
       . '<div id="sheet" class="sheet play-sheet">'
       . render_lyrics(transpose_lyrics($song['lyrics'] ?? '', $transpose)) . '</div>'
       . '<div id="metro-dots" aria-hidden="true"><span></span><span></span><span></span><span></span></div>'
       . '<button id="float-pause" class="float-pause" type="button" aria-label="Faire défiler tout seul" title="Faire défiler tout seul" aria-pressed="false">▶</button>'
       . '<button id="reduce-btn" class="reduce-btn" type="button" aria-label="Quitter le plein écran" title="Quitter le plein écran">'
       . '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
       . '<path d="M9 4v5H4M15 4v5h5M9 20v-5H4M15 20v-5h5"/></svg></button>'
       . '<footer class="play-controls" id="play-controls">'
       . '<div class="play-group">'
       . ($prev ? '<a class="button play-icon-btn" href="' . e($prev) . '" aria-label="Morceau précédent du set" title="Précédent">⏮</a>' : '')
       . '<button id="scroll-btn" class="play-icon-btn primary" type="button" aria-label="Faire défiler tout seul" title="Faire défiler tout seul" aria-pressed="false">▶</button>'
       . '<button id="speed-down" class="play-icon-btn" type="button" aria-label="Vitesse de défilement plus lente" title="Plus lent">−</button>'
       . '<input id="scroll-speed" style="--speed-fill:22.222%" type="range" min="1" max="10" step="1" value="3" aria-label="Vitesse de défilement">'
       . '<button id="speed-up" class="play-icon-btn" type="button" aria-label="Vitesse de défilement plus rapide" title="Plus rapide">+</button>'
       . '<span id="speed-label" class="play-value" aria-live="polite">3/10</span>'
       . ($next ? '<a class="button play-icon-btn" href="' . e($next) . '" aria-label="Morceau suivant du set" title="Suivant">⏭</a>' : '')
       . '</div>'
       . '<div class="play-group play-metro">'
       . '<button id="metro-btn" class="play-icon-btn" type="button" aria-label="Démarrer le métronome" title="Métronome" aria-pressed="false">♩</button>'
       . '<button id="tempo-down" class="play-icon-btn" type="button" aria-label="Tempo du métronome plus lent" title="Tempo −">−</button>'
       . '<input id="metro-tempo" type="number" value="' . $tempo . '" min="30" max="240" aria-label="Tempo du métronome en bpm">'
       . '<button id="tempo-up" class="play-icon-btn" type="button" aria-label="Tempo du métronome plus rapide" title="Tempo +">+</button>'
       . '<span class="play-unit">bpm</span>'
       . '<button id="fs-btn" class="play-icon-btn" type="button" aria-label="Plein écran, masquer les contrôles" title="Plein écran">⛶</button>'
       . '</div>'
       . '</footer>'
       . '<script src="/assets/play.js?v=57"></script></body></html>';
    exit;
}

// ---------- Sets ----------
if ($path === '/sets' && $method === 'GET') {
    $user = require_login();
    // Nombre et durée agrégés en SQL, avec les mêmes règles que set_items()
    // et can_view_song() : durée adaptée sinon de référence, privées non
    // visibles du lecteur exclues.
    $isAdmin = $user['role'] === 'admin';
    $st = db()->prepare(
        "SELECT s.*, t.item_count, t.total_duration FROM partitions_sets s
           LEFT JOIN (SELECT i.set_id, COUNT(*) AS item_count,
                             SUM(COALESCE(i.duration_override_seconds, g.duration_seconds)) AS total_duration
                        FROM partitions_set_items i
                        JOIN partitions_songs so ON so.uuid = i.song_uuid
                        LEFT JOIN partitions_song_group g ON g.song_uuid = i.song_uuid
                       " . ($isAdmin ? '' : "WHERE so.visibility <> 'private' OR so.owner_member_id = ?") . "
                       GROUP BY i.set_id) t ON t.set_id = s.id
          WHERE s.deleted_at IS NULL AND (s.visibility = 'shared'
                 OR s.created_by_member_id = ? OR s.created_by = ?)
          ORDER BY COALESCE(s.event_date, s.created_at) DESC");
    $st->execute([...($isAdmin ? [] : [$user['member_id']]),
                  $user['member_id'], $user['id']]);
    $rows = '';
    foreach ($st->fetchAll() as $s) {
        $total = (int)$s['total_duration'];
        $rows .= '<li><a href="/sets/' . (int)$s['id'] . '">' . e($s['name']) . '</a> '
               . '<span class="muted">' . e($s['event_date'] ?? '') . ' ' . e($s['place'] ?? '') . '</span> '
               . '<span class="badge">' . ($s['visibility'] === 'shared' ? 'partagé' : 'privé') . '</span> '
               . '<span class="badge">' . ($s['status'] === 'final' ? 'figé' : 'brouillon') . '</span> '
               . '<span class="muted">' . (int)$s['item_count'] . ' morceaux' . ($total ? ' · ' . fmt_duration($total) : '') . '</span></li>';
    }
    layout('Sets', '<h1>Sets</h1><p><a class="button primary" href="/sets/new">Nouveau set</a></p>'
        . '<ul class="songs">' . ($rows ?: '<li class="muted">Aucun set.</li>') . '</ul>', $user);
    exit;
}
if ($path === '/sets/new') {
    $user = require_login();
    if ($method === 'GET') {
        layout('Nouveau set', '<h1>Nouveau set</h1>'
            . '<form method="post" action="/sets/new">' . csrf_field()
            . '<div class="form-grid">'
            . '<label class="field-wide">Nom <input name="name" required placeholder="Concert du…"></label>'
            . '<label>Date <input type="date" name="event_date"></label>'
            . '<label>Lieu <input name="place"></label>'
            . '<label>Visibilité <select name="visibility"><option value="shared">Partagé avec le groupe</option>'
            . '<option value="private">Privé</option></select></label></div>'
            . '<button class="primary">Créer</button></form>', $user);
        exit;
    }
    csrf_check();
    db()->prepare('INSERT INTO partitions_sets (name, event_date, place, visibility, status, created_by, created_by_member_id, created_at, updated_at)
                   VALUES (?,?,?,?,?,?,?,?,?)')
        ->execute([trim($_POST['name']), ($_POST['event_date'] ?? '') ?: null,
                   trim($_POST['place'] ?? ''), $_POST['visibility'] === 'private' ? 'private' : 'shared',
                   'draft', $user['id'], $user['member_id'], now(), now()]);
    $id = (int)db()->lastInsertId();
    db()->prepare('INSERT INTO partitions_set_parts (set_id, label, sort_order) VALUES (?,?,0)')
        ->execute([$id, 'Set 1']);
    journal((int)$user['id'], 'set.create', 'set', $id, ['name' => trim($_POST['name'])]);
    redirect('/sets/' . $id);
}

if (preg_match('#^/sets/(\d+)$#', $path, $m) && $method === 'GET') {
    $user = require_login();
    $set = set_or_404((int)$m[1], $user);
    $items = set_items((int)$set['id'], $user);
    $editable = can_edit_set($set, $user) && $set['status'] !== 'final';
    // Ajoutables : publiques ; set privé : + privées du propriétaire du set.
    $setOwner = !empty($set['created_by_member_id']) ? (int)$set['created_by_member_id'] : null;
    $songs = array_filter(
        db()->query('SELECT uuid, title, author, owner_member_id, visibility FROM partitions_songs
                      WHERE deleted_at IS NULL ORDER BY title')->fetchAll(),
        fn($x) => ($x['visibility'] ?? 'public') === 'public'
            || ($set['visibility'] === 'private' && $setOwner !== null
                && (int)($x['owner_member_id'] ?? 0) === $setOwner));
    $songOptions = implode('', array_map(fn($s) => '<option value="' . e($s['uuid']) . '">'
        . e($s['title'] . ' — ' . ($s['author'] ?? '')
            . (($s['visibility'] ?? 'public') === 'private' ? ' (privée)' : '')) . '</option>', $songs));
    $parts = db()->prepare('SELECT * FROM partitions_set_parts WHERE set_id = ? ORDER BY sort_order');
    $parts->execute([$set['id']]);
    $partRows = $parts->fetchAll();
    $partOptions = implode('', array_map(fn($p) => '<option value="' . (int)$p['id'] . '">' . e($p['label']) . '</option>', $partRows));
    $members = db()->query('SELECT * FROM partitions_members WHERE deleted_at IS NULL AND active = 1 ORDER BY display_name')->fetchAll();
    $memberOptions = implode('', array_map(fn($mm) => '<option value="' . (int)$mm['id'] . '">' . e($mm['display_name']) . '</option>', $members));
    $variantOptions = variant_member_options($members, member_variants_map());

    $body = '<h1>' . e($set['name']) . '</h1>'
        . '<p class="muted">' . e($set['event_date'] ?? '') . ' ' . e($set['place'] ?? '')
        . ' · ' . ($set['visibility'] === 'shared' ? 'partagé' : 'privé')
        . ' · ' . ($set['status'] === 'final' ? 'figé' : 'brouillon') . '</p>';
    if ($items !== []) {
        $first = $items[0];
        $body .= '<p><a class="button primary" href="/songs/' . e($first['song_uuid'])
               . '/play?set=' . (int)$set['id'] . '&item=' . (int)$first['id'] . '">Jouer le set</a> '
               . '<a class="button" href="/sets/' . (int)$set['id'] . '/pdf">Export PDF du set</a></p>'
               . set_offline_html($set, $items, $user);
    }
    $currentPart = null;
    $partTotal = 0;
    $grandTotal = 0;
    $list = '';
    foreach ($items as $it) {
        if ($it['part_label'] !== $currentPart) {
            if ($currentPart !== null) {
                if ($partTotal > 0) {
                    $list .= '<li class="part-total">Durée ' . e($currentPart) . ' : ' . fmt_duration($partTotal) . '</li>';
                }
            }
            $currentPart = $it['part_label'];
            $partTotal = 0;
            $list .= '<li class="part">' . e($currentPart ?? 'Sans partie') . '</li>';
        }
        $partTotal += (int)($it['effective_duration'] ?? 0);
        $grandTotal += (int)($it['effective_duration'] ?? 0);
        $badges = [];
        if ($it['song_key']) {
            $badges[] = '<span class="badge">' . e(transpose_chord($it['song_key'], (int)$it['transpose_semitones'])) . '</span>';
        }
        if ($it['capo'] !== null) {
            $badges[] = '<span class="badge">Capo ' . (int)$it['capo'] . '</span>';
        }
        foreach ($it['configs'] as $c) {
            $badges[] = '<span class="badge badge-member" style="background:'
                      . e($c['color'] ?: '#444') . '">' . avatar_html($c)
                      . e($c['display_name'] . ' : ' . $c['label'] . (!empty($c['override']) ? ' *' : ''))
                      . '</span>';
        }
        if ($it['choir_level'] > 0) {
            $badges[] = '<span class="badge">' . e(str_repeat('🧡', (int)$it['choir_level'])) . '</span>';
        }
        if ($it['recording']) {
            $badges[] = '<span class="badge">' . e($it['recording']) . '</span>';
        }
        $list .= '<li class="set-item"><span class="pos">' . ((int)$it['position'] + 1) . '.</span> '
               . '<a href="/songs/' . e($it['song_uuid']) . '/play?set=' . (int)$set['id'] . '&item=' . (int)$it['id'] . '">'
               . e($it['title']) . '</a> <span class="muted">' . e($it['author'] ?? '') . '</span> '
               . song_visibility_badge(['visibility' => $it['song_visibility'],
                    'owner_member_id' => $it['owner_member_id']], $user)
               . implode(' ', $badges)
               . ($it['effective_duration'] !== null
                    ? ' <span class="muted">' . fmt_duration((int)$it['effective_duration'])
                      . ($it['duration_override_seconds'] !== null ? ' (adaptée)' : '') . '</span>' : '')
               . ($it['note'] ? '<div class="note">' . e($it['note']) . '</div>' : '');
        if ($editable) {
            $list .= '<details><summary>Annoter / déplacer</summary>'
                . '<form method="post" action="/sets/' . (int)$set['id'] . '/items/' . (int)$it['id'] . '">' . csrf_field()
                . '<div class="form-grid form-grid-compact">'
                . '<label>Transposition (demi-tons) <input type="number" name="transpose" value="' . (int)$it['transpose_semitones'] . '"></label>'
                . '<label>Capo du set <input type="number" name="capo" value="' . e((string)($it['capo'] ?? '')) . '"></label>'
                . '<label>Durée adaptée <input name="duration_override" placeholder="m:ss, vide = référence" value="'
                . ($it['duration_override_seconds'] !== null ? fmt_duration((int)$it['duration_override_seconds']) : '') . '"></label>'
                . '<label>Chœurs (0-3) <input type="number" name="choir_level" min="0" max="3" value="' . (int)$it['choir_level'] . '"></label>'
                . '<label>Enregistrement <select name="recording"><option value="">—</option>'
                . '<option' . ($it['recording'] === 'record' ? ' selected' : '') . '>record</option>'
                . '<option' . ($it['recording'] === 'multitrack' ? ' selected' : '') . '>multitrack</option></select></label>'
                . '<label class="field-wide">Note libre <input name="note" value="' . e($it['note'] ?? '') . '"></label></div>'
                . '<button>Enregistrer</button></form>'
                . '<form method="post" action="/sets/' . (int)$set['id'] . '/items/' . (int)$it['id'] . '/override-config" class="variant-override-form">' . csrf_field()
                . '<div class="form-grid">'
                . '<label>Surcharge variante — membre <select name="member_id" class="variant-member"></select></label>'
                . '<label>Variante pour ce set '
                . hint_html('Variante pour ce set',
                    'Remplace la variante habituelle de ce membre pour ce concert seulement, '
                    . 'parmi celles cochées dans son profil. « Aucune » retire la surcharge.')
                . ' <select name="config_option_id" class="variant-select"></select></label></div>'
                . '<button>Surcharge</button></form>'
                . '<form method="post" action="/sets/' . (int)$set['id'] . '/items/' . (int)$it['id'] . '/move" class="inline">' . csrf_field()
                . '<button name="dir" value="up">↑</button><button name="dir" value="down">↓</button></form> '
                . '<form method="post" action="/sets/' . (int)$set['id'] . '/items/' . (int)$it['id'] . '/remove" class="inline">' . csrf_field()
                . '<button>Retirer</button></form></details>';
        }
        $list .= '</li>';
    }
    if ($currentPart !== null) {
        if ($partTotal > 0) {
            $list .= '<li class="part-total">Durée ' . e($currentPart) . ' : ' . fmt_duration($partTotal) . '</li>';
        }
    }
    $body .= '<ol class="setlist">' . $list . '</ol>'
           . ($grandTotal > 0 ? '<p><strong>Durée totale : ' . fmt_duration($grandTotal) . '</strong></p>' : '');
    if ($editable) {
        $body .= '<h2>Ajouter un morceau</h2>'
            . '<form method="post" action="/sets/' . (int)$set['id'] . '/items" class="set-add-song-form">' . csrf_field()
            . '<div class="form-grid form-grid-main-side">'
            . '<label>Morceau '
            . hint_html('Ajouter un morceau',
                'Tapez une partie du titre ou de l’auteur : la liste se filtre en direct, '
                . 'sans tenir compte des accents ni de la casse. Choisissez ensuite le morceau '
                . 'dans les résultats, au toucher ou au clavier, puis la partie du set.')
            . '<select name="song_uuid" required>' . $songOptions . '</select></label>'
            . '<label>Partie <select name="part_id">' . $partOptions . '</select></label></div>'
            . '<button type="submit">Ajouter</button></form>'
            . '<script src="/assets/set-song-picker.js?v=57" defer></script>'
            . '<h2>Ajouter une partie</h2>'
            . '<form method="post" action="/sets/' . (int)$set['id'] . '/parts">' . csrf_field()
            . '<label class="field-medium">Libellé <input name="label" placeholder="Set 2, Rappel…"></label>'
            . '<button>Ajouter la partie</button></form>';
    }
    if (can_edit_set($set, $user)) {
        $body .= '<h2>Gestion</h2>'
            . '<form method="post" action="/sets/' . (int)$set['id'] . '/duplicate" class="inline">' . csrf_field()
            . '<button>Dupliquer (nouvelle version)</button></form> '
            . '<form method="post" action="/sets/' . (int)$set['id'] . '/toggle-status" class="inline">' . csrf_field()
            . '<button>' . ($set['status'] === 'final' ? 'Repasser en brouillon' : 'Figer le set') . '</button></form> '
            . '<form method="post" action="/sets/' . (int)$set['id'] . '/delete" class="inline">' . csrf_field()
            . '<button>Supprimer</button></form>';
    }
    // Listes membres/variantes identiques pour chaque morceau : envoyées une
    // seule fois, copiées dans un formulaire quand on déplie son morceau.
    if ($editable && $items !== []) {
        $body .= '<template id="variant-options"><select>' . $memberOptions . '</select>'
            . '<select>' . $variantOptions . '</select></template>'
            . '<script>document.querySelectorAll(".variant-override-form").forEach(function(f){'
        . 'var d=f.closest("details"),m=f.querySelector(".variant-member"),v=f.querySelector(".variant-select");'
        . 'function remplir(){if(m.options.length)return;'
        . 'var l=document.getElementById("variant-options").content.cloneNode(true).querySelectorAll("select");'
        . 'm.append.apply(m,l[0].childNodes);v.append.apply(v,l[1].childNodes);m.selectedIndex=0;v.selectedIndex=0;maj();}'
        . 'function maj(){Array.prototype.forEach.call(v.options,function(o){'
        . 'var show=!o.dataset.memberId||o.dataset.memberId===m.value;'
        . 'o.hidden=!show;o.disabled=!show;});'
        . 'if(v.selectedOptions.length&&v.selectedOptions[0].disabled)v.value="";}'
        . 'm.addEventListener("change",maj);d.addEventListener("toggle",remplir);if(d.open)remplir();});</script>';
    }
    layout($set['name'], $body, $user);
    exit;
}

if (preg_match('#^/sets/(\d+)/(items|parts|duplicate|toggle-status|delete)$#', $path, $m) && $method === 'POST') {
    $user = require_login();
    csrf_check();
    $set = set_or_404((int)$m[1], $user);
    if (!can_edit_set($set, $user)) {
        http_response_code(403);
        exit('Set non modifiable par vous.');
    }
    if (in_array($m[2], ['items', 'parts'], true) && $set['status'] === 'final') {
        http_response_code(403);
        exit('Set figé ou non modifiable.');
    }
    if ($m[2] === 'items') {
        $song = song_or_404($_POST['song_uuid'] ?? '', $user);
        $partId = (int)($_POST['part_id'] ?? 0);
        $st = db()->prepare('SELECT 1 FROM partitions_set_parts WHERE id = ? AND set_id = ?');
        $st->execute([$partId, $set['id']]);
        if (!$st->fetch()) {
            flash('Partie introuvable dans ce set.');
            redirect('/sets/' . $set['id']);
        }
        if (($song['visibility'] ?? 'public') === 'private') {
            $setOwner = !empty($set['created_by_member_id']) ? (int)$set['created_by_member_id'] : null;
            if ($set['visibility'] === 'shared') {
                flash('Partition privée : impossible de l’ajouter à un set partagé. '
                    . 'Rendez-la d’abord publique, ou ajoutez-la à un set privé.');
                redirect('/sets/' . $set['id']);
            }
            if ($setOwner === null || (int)($song['owner_member_id'] ?? 0) !== $setOwner) {
                flash('Partition privée d’un autre musicien : impossible de l’ajouter à ce set privé.');
                redirect('/sets/' . $set['id']);
            }
        }
        $st = db()->prepare('SELECT COALESCE(MAX(position), -1) + 1 AS p FROM partitions_set_items WHERE set_id = ? AND part_id = ?');
        $st->execute([$set['id'], $partId]);
        db()->prepare('INSERT INTO partitions_set_items (set_id, part_id, position, song_uuid) VALUES (?,?,?,?)')
            ->execute([$set['id'], $partId, (int)$st->fetch()['p'], $song['uuid']]);
        journal((int)$user['id'], 'set.item.add', 'set', $set['id'], ['song' => $song['title']]);
    } elseif ($m[2] === 'parts') {
        $st = db()->prepare('SELECT COALESCE(MAX(sort_order), -1) + 1 AS p FROM partitions_set_parts WHERE set_id = ?');
        $st->execute([$set['id']]);
        db()->prepare('INSERT INTO partitions_set_parts (set_id, label, sort_order) VALUES (?,?,?)')
            ->execute([$set['id'], trim($_POST['label'] ?: 'Partie'), (int)$st->fetch()['p']]);
        journal((int)$user['id'], 'set.part.add', 'set', $set['id'], ['label' => trim($_POST['label'] ?? '')]);
    } elseif ($m[2] === 'duplicate') {
        $newId = in_transaction(function () use ($set, $user): int {
            db()->prepare('INSERT INTO partitions_sets (name, event_date, place, visibility, status, parent_set_id, created_by, created_by_member_id, created_at, updated_at)
                           VALUES (?,?,?,?,?,?,?,?,?,?)')
                ->execute([$set['name'] . ' (copie)', $set['event_date'], $set['place'], $set['visibility'],
                           'draft', $set['id'], $user['id'], $user['member_id'], now(), now()]);
            $newId = (int)db()->lastInsertId();
            $partMap = [];
            $st = db()->prepare('SELECT * FROM partitions_set_parts WHERE set_id = ? ORDER BY sort_order');
            $st->execute([$set['id']]);
            foreach ($st->fetchAll() as $p) {
                db()->prepare('INSERT INTO partitions_set_parts (set_id, label, sort_order) VALUES (?,?,?)')
                    ->execute([$newId, $p['label'], $p['sort_order']]);
                $partMap[$p['id']] = (int)db()->lastInsertId();
            }
            $st = db()->prepare('SELECT i.*, s.owner_member_id, s.visibility AS song_visibility
                                   FROM partitions_set_items i
                                   JOIN partitions_songs s ON s.uuid = i.song_uuid
                                  WHERE i.set_id = ? AND s.deleted_at IS NULL ORDER BY i.position');
            $st->execute([$set['id']]);
            foreach ($st->fetchAll() as $it) {
                if (!can_view_song(['visibility' => $it['song_visibility'],
                        'owner_member_id' => $it['owner_member_id']], $user)) {
                    continue;
                }
                if (($it['song_visibility'] ?? 'public') === 'private'
                    && ($set['visibility'] === 'shared'
                        || (int)($it['owner_member_id'] ?? 0) !== (int)$user['member_id'])) {
                    continue;
                }
                db()->prepare('INSERT INTO partitions_set_items
                    (set_id, part_id, position, song_uuid, transpose_semitones, capo, note, choir_level, recording, duration_override_seconds)
                    VALUES (?,?,?,?,?,?,?,?,?,?)')
                    ->execute([$newId, $partMap[$it['part_id']] ?? null, $it['position'], $it['song_uuid'],
                               $it['transpose_semitones'], $it['capo'], $it['note'], $it['choir_level'],
                               $it['recording'], $it['duration_override_seconds']]);
                $newItem = (int)db()->lastInsertId();
                db()->prepare('INSERT INTO partitions_set_item_configs (set_item_id, member_id, config_option_id)
                               SELECT ?, member_id, config_option_id FROM partitions_set_item_configs WHERE set_item_id = ?')
                    ->execute([$newItem, $it['id']]);
            }
            journal((int)$user['id'], 'set.duplicate', 'set', $newId, ['from' => (int)$set['id']]);
            return $newId;
        });
        redirect('/sets/' . $newId);
    } elseif ($m[2] === 'toggle-status') {
        $new = $set['status'] === 'final' ? 'draft' : 'final';
        db()->prepare('UPDATE partitions_sets SET status = ?, updated_at = ? WHERE id = ?')
            ->execute([$new, now(), $set['id']]);
        journal((int)$user['id'], 'set.status', 'set', $set['id'], ['status' => $new]);
    } else {
        db()->prepare('UPDATE partitions_sets SET deleted_at = ? WHERE id = ?')->execute([now(), $set['id']]);
        journal((int)$user['id'], 'set.delete', 'set', $set['id'], ['name' => $set['name']]);
        redirect('/sets');
    }
    db()->prepare('UPDATE partitions_sets SET updated_at = ? WHERE id = ?')->execute([now(), $set['id']]);
    redirect('/sets/' . $set['id']);
}

if (preg_match('#^/sets/(\d+)/items/(\d+)(/(move|remove|override-config))?$#', $path, $m) && $method === 'POST') {
    $user = require_login();
    csrf_check();
    $set = set_or_404((int)$m[1], $user);
    if (!can_edit_set($set, $user) || $set['status'] === 'final') {
        http_response_code(403);
        exit('Set figé ou non modifiable.');
    }
    $itemId = (int)$m[2];
    $action = $m[4] ?? 'update';
    if ($action !== 'remove') {
        $st = db()->prepare('SELECT s.owner_member_id, s.visibility AS song_visibility
                               FROM partitions_set_items i
                               JOIN partitions_songs s ON s.uuid = i.song_uuid
                              WHERE i.id = ? AND i.set_id = ?');
        $st->execute([$itemId, $set['id']]);
        $row = $st->fetch();
        if (!$row || !can_view_song(['visibility' => $row['song_visibility'],
                'owner_member_id' => $row['owner_member_id']], $user)) {
            http_response_code(404);
            exit('Élément introuvable.');
        }
    }
    if ($action === 'update') {
        db()->prepare('UPDATE partitions_set_items SET transpose_semitones = ?, capo = ?, note = ?,
                       choir_level = ?, recording = ?, duration_override_seconds = ? WHERE id = ? AND set_id = ?')
            ->execute([(int)($_POST['transpose'] ?? 0),
                       ($_POST['capo'] ?? '') !== '' ? (int)$_POST['capo'] : null,
                       trim($_POST['note'] ?? ''), max(0, min(3, (int)($_POST['choir_level'] ?? 0))),
                       ($_POST['recording'] ?? '') ?: null,
                       parse_duration($_POST['duration_override'] ?? ''), $itemId, $set['id']]);
        journal((int)$user['id'], 'set.item.update', 'set', $set['id'], ['item' => $itemId]);
    } elseif ($action === 'remove') {
        // Les surcharges de variante partent avec l'élément (clé étrangère).
        db()->beginTransaction();
        db()->prepare('DELETE FROM partitions_set_item_configs WHERE set_item_id IN
                       (SELECT id FROM partitions_set_items WHERE id = ? AND set_id = ?)')
            ->execute([$itemId, $set['id']]);
        db()->prepare('DELETE FROM partitions_set_items WHERE id = ? AND set_id = ?')->execute([$itemId, $set['id']]);
        db()->commit();
        journal((int)$user['id'], 'set.item.remove', 'set', $set['id'], ['item' => $itemId]);
    } elseif ($action === 'move') {
        $st = db()->prepare('SELECT * FROM partitions_set_items WHERE id = ? AND set_id = ?');
        $st->execute([$itemId, $set['id']]);
        $item = $st->fetch();
        $dir = ($_POST['dir'] ?? '') === 'up' ? -1 : 1;
        $st = db()->prepare('SELECT * FROM partitions_set_items WHERE set_id = ? AND part_id = ?
                              AND position ' . ($dir < 0 ? '<' : '>') . ' ? ORDER BY position '
                            . ($dir < 0 ? 'DESC' : 'ASC') . ' LIMIT 1');
        $st->execute([$set['id'], $item['part_id'], $item['position']]);
        if ($other = $st->fetch()) {
            db()->prepare('UPDATE partitions_set_items SET position = ? WHERE id = ?')
                ->execute([$other['position'], $itemId]);
            db()->prepare('UPDATE partitions_set_items SET position = ? WHERE id = ?')
                ->execute([$item['position'], $other['id']]);
        }
        journal((int)$user['id'], 'set.item.move', 'set', $set['id'], ['item' => $itemId, 'dir' => $dir]);
    } else {
        $memberId = (int)($_POST['member_id'] ?? 0);
        $optionId = (int)($_POST['config_option_id'] ?? 0);
        $st = db()->prepare('SELECT id, display_name FROM partitions_members
                              WHERE id = ? AND deleted_at IS NULL AND active = 1');
        $st->execute([$memberId]);
        $member = $st->fetch();
        if (!$member) {
            flash('Membre introuvable.');
            redirect('/sets/' . $set['id']);
        }
        if ($optionId === 0) {
            db()->prepare('DELETE FROM partitions_set_item_configs WHERE set_item_id = ? AND member_id = ?')
                ->execute([$itemId, $memberId]);
            journal((int)$user['id'], 'set.item.override_variant', 'set', $set['id'],
                ['item' => $itemId, 'member_id' => $memberId, 'label' => null]);
        } elseif (!member_has_variant($memberId, $optionId)) {
            flash('Variante non cochée pour ' . $member['display_name']
                . ' : cochez-la d’abord dans son profil ou sa fiche admin.');
            redirect('/sets/' . $set['id']);
        } else {
            $upsert = is_sqlite()
                ? 'INSERT INTO partitions_set_item_configs (set_item_id, member_id, config_option_id) VALUES (?,?,?)
                   ON CONFLICT(set_item_id, member_id) DO UPDATE SET config_option_id=excluded.config_option_id'
                : 'INSERT INTO partitions_set_item_configs (set_item_id, member_id, config_option_id) VALUES (?,?,?)
                   ON DUPLICATE KEY UPDATE config_option_id=VALUES(config_option_id)';
            db()->prepare($upsert)->execute([$itemId, $memberId, $optionId]);
            $st = db()->prepare('SELECT label FROM partitions_config_options WHERE id = ?');
            $st->execute([$optionId]);
            journal((int)$user['id'], 'set.item.override_variant', 'set', $set['id'],
                ['item' => $itemId, 'member_id' => $memberId, 'label' => $st->fetchColumn()]);
        }
    }
    redirect('/sets/' . $set['id']);
}

if (preg_match('#^/sets/(\d+)/pdf$#', $path, $m)) {
    $user = require_login();
    $set = set_or_404((int)$m[1], $user);
    $items = set_items((int)$set['id'], $user);
    $sections = [];
    $summary = [$set['event_date'] ?? '', $set['place'] ?? '', ''];
    foreach ($items as $it) {
        $summary[] = ($it['part_label'] ? '[' . $it['part_label'] . '] ' : '')
            . $it['title'] . ' — ' . ($it['author'] ?? '') . ' · ' . fmt_duration($it['effective_duration'])
            . ($it['note'] ? ' · ' . $it['note'] : '');
    }
    $sections[] = ['title' => $set['name'], 'lines' => $summary];
    // Paroles et doigtés de tout le set chargés en une fois. Un morceau
    // absent de la liste (supprimé) garde le refus de song_or_404().
    $st = db()->prepare('SELECT uuid, title, author, lyrics FROM partitions_songs
                          WHERE deleted_at IS NULL AND uuid IN
                                (SELECT song_uuid FROM partitions_set_items WHERE set_id = ?)');
    $st->execute([$set['id']]);
    $songs = array_column($st->fetchAll(), null, 'uuid');
    preload_song_chord_fingerings(array_column($items, 'song_uuid'));
    foreach ($items as $it) {
        $song = $songs[$it['song_uuid']] ?? song_or_404($it['song_uuid'], $user);
        $lines = array_filter([
            ($song['author'] ?? '') . '  ' . fmt_duration($it['effective_duration']),
            $it['note'] ?? '',
            '',
        ]);
        $setLyrics = transpose_lyrics($song['lyrics'] ?? '', (int)$it['transpose_semitones']);
        $fingeringLine = pdf_chord_fingerings_line(
            $setLyrics, $song['uuid'], (int)$it['transpose_semitones']);
        if ($fingeringLine !== null) {
            $lines[] = $fingeringLine;
            $lines[] = '';
        }
        $lines = array_merge($lines, preg_split('/\r?\n/', $setLyrics));
        $sections[] = ['title' => $song['title'], 'lines' => $lines];
    }
    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="'
        . preg_replace('/[^\w -]+/u', '', $set['name']) . '.pdf"');
    echo build_pdf($sections);
    exit;
}

// ---------- Dépôts PDF/DOCX ----------
if ($path === '/deposits' && $method === 'GET') {
    $user = require_login();
    $isAdmin = $user['role'] === 'admin';
    // Le déposant voit ses dépôts (hors ceux retirés de sa liste une fois
    // finalisés) ; l'administrateur voit tous les dépôts, retirés compris.
    $sql = 'SELECT d.*, m.display_name AS depositor FROM partitions_deposits d
              LEFT JOIN partitions_users u ON u.id = d.user_id
              JOIN partitions_members m ON m.id = COALESCE(d.member_id, u.member_id)'
         . ($isAdmin ? '' : ' WHERE COALESCE(d.member_id, u.member_id) = ? + 0 AND d.dismissed_at IS NULL')
         . ' ORDER BY d.deposited_at DESC';
    $st = db()->prepare($sql);
    $st->execute($isAdmin ? [] : [$user['member_id']]);
    $deposits = $st->fetchAll();
    // Filtre activé par défaut : les dépôts finalisés (intégré/refusé/annulé)
    // sont masqués à l'arrivée ; ?finalises=1 les réaffiche (choix dans l'URL).
    $showFinalized = ($_GET['finalises'] ?? '') === '1';
    $hiddenFinalized = 0;
    if (!$showFinalized) {
        $visible = [];
        foreach ($deposits as $d) {
            if (in_array($d['status'], ['integre', 'refuse', 'annule'], true)) {
                $hiddenFinalized++;
            } else {
                $visible[] = $d;
            }
        }
        $deposits = $visible;
    }
    $fmtFr = function (?string $dt, bool $year = true): string {
        if (!$dt) return '';
        $ts = strtotime($dt);
        return $ts ? date($year ? 'd/m/Y' : 'd/m', $ts) . ' à ' . date('H:i', $ts) : $dt;
    };
    $trashSvg = '<svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor"'
        . ' stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
        . '<path d="M3 6h18"/><path d="M8 6V4a1 1 0 0 1 1-1h6a1 1 0 0 1 1 1v2"/>'
        . '<path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6"/>'
        . '<path d="M10 11v6"/><path d="M14 11v6"/></svg>';
    $rows = '';
    foreach ($deposits as $d) {
        // État court du dépôt, dates au format français.
        if ($d['status'] === 'annule') {
            $state = 'Annulé' . ($d['processed_at'] ? ' le ' . $fmtFr($d['processed_at'], false) : '');
            $why = 'Dépôt déjà annulé : rien à annuler.';
        } elseif ($d['status'] === 'integre') {
            $state = 'Intégré' . ($d['processed_at'] ? ' le ' . $fmtFr($d['processed_at'], false) : '');
            $why = 'Dépôt déjà intégré à la bibliothèque : annulation impossible.';
        } elseif ($d['status'] === 'refuse') {
            $state = 'Refusé' . ($d['processed_at'] ? ' le ' . $fmtFr($d['processed_at'], false) : '');
            $why = 'Dépôt déjà refusé : annulation impossible.';
        } elseif (!empty($d['retrieved_at'])) {
            $state = 'Récupéré le ' . $fmtFr($d['retrieved_at'], false) . ' — en relecture';
            $why = 'Déjà récupéré par Muse, en relecture : annulation impossible.';
        } else {
            $state = 'En attente de récupération';
            $why = '';
        }
        // Mise à jour déclarée : préfixe explicite devant l'état.
        if (!empty($d['declared_update'])) {
            $target = deposit_update_target_title($d);
            $state = 'Mise à jour de « ' . ($target ?? $d['title']) . ' » — '
                   . lcfirst($state);
        }
        $cancellable = $d['status'] === 'a_relire' && empty($d['retrieved_at']);
        $canDownload = $d['status'] !== 'annule'
            && ($isAdmin || owns_deposit($d, $user));
        $titleText = e($d['title']) . ' — ' . e($d['author']);
        $titleHtml = $canDownload
            ? '<a href="/deposits/' . (int)$d['id'] . '/download"'
              . ' title="Télécharger le fichier déposé"'
              . ' aria-label="Télécharger le fichier déposé : ' . $titleText . '">'
              . $titleText . '</a>'
            : $titleText;
        $trash = $cancellable
            ? '<form method="post" action="/deposits/' . (int)$d['id'] . '/cancel" class="inline"'
              . ' onsubmit="return confirm(\'Annuler ce dépôt ? Le fichier sera supprimé.\')">'
              . csrf_field()
              . '<button class="trash-btn" title="Annuler le dépôt" aria-label="Annuler le dépôt">'
              . $trashSvg . '</button></form>'
            : '<button type="button" class="trash-btn is-disabled" aria-disabled="true"'
              . ' title="Annuler le dépôt" aria-label="Annuler le dépôt (impossible)"'
              . ' onclick="alert(' . e(json_encode($why, JSON_UNESCAPED_UNICODE)) . ')">'
              . $trashSvg . '</button>';
        // Retrait de la liste du déposant, une fois le dépôt finalisé
        // (intégré/refusé/annulé) : masquage seul, rien n'est effacé.
        // À ne pas confondre avec l'annulation (poubelle, avant récupération).
        $finalized = in_array($d['status'], ['integre', 'refuse', 'annule'], true);
        $dismiss = '';
        if ($finalized && empty($d['dismissed_at']) && owns_deposit($d, $user)) {
            $dismiss = '<form method="post" action="/deposits/' . (int)$d['id'] . '/dismiss" class="inline"'
              . ' onsubmit="return confirm(\'Retirer ce dépôt finalisé de votre liste ?'
              . ' Il restera conservé dans l’historique du groupe.\')">'
              . csrf_field()
              . '<button class="dismiss-btn"'
              . ' title="Retirer de ma liste (dépôt finalisé, historique conservé)"'
              . ' aria-label="Retirer ce dépôt finalisé de ma liste">Retirer de ma liste</button></form>';
        }
        $rows .= '<li class="deposit-row"><div class="deposit-head">'
               . '<span class="deposit-title">' . $titleHtml . '</span>' . $dismiss . $trash . '</div>'
               . '<div class="deposit-meta"><span class="badge">' . e($state) . '</span> '
               . '<span class="badge' . (($d['visibility'] ?? 'private') === 'private' ? ' badge-private' : '')
               . '">' . (($d['visibility'] ?? 'private') === 'private' ? 'Privée' : 'Publique') . '</span> '
               . '<span class="muted">Déposé le ' . e($fmtFr($d['deposited_at'])) . '</span>'
               . ($isAdmin ? ' <span class="muted">par ' . e($d['depositor']) . '</span>' : '')
               . ($isAdmin && !empty($d['dismissed_at'])
                    ? ' <span class="muted">· retiré de la liste du déposant le '
                      . e($fmtFr($d['dismissed_at'], false)) . '</span>' : '')
               . ($d['status'] === 'integre' && $d['song_uuid']
                    ? ' · <a href="/songs/' . e($d['song_uuid']) . '">Voir la fiche</a>' : '')
               . '</div>'
               . ($d['status'] === 'refuse' && $d['refusal_reason']
                    ? '<div class="note">' . e($d['refusal_reason']) . '</div>' : '')
               . '</li>';
    }
    $hiddenLabel = $hiddenFinalized . ' dépôt' . ($hiddenFinalized > 1 ? 's' : '')
        . ' finalisé' . ($hiddenFinalized > 1 ? 's' : '')
        . ' masqué' . ($hiddenFinalized > 1 ? 's' : '');
    // Interrupteur du filtre : coché = finalisés masqués (défaut). Le champ
    // caché porte l'état inverse pour distinguer « décoché » de l'arrivée
    // sans paramètre, qui doit masquer.
    $filter = '<form method="get" action="/deposits" class="deposit-filter">'
        . '<input type="hidden" name="finalises" value="' . ($showFinalized ? '0' : '1') . '">'
        . '<label><input type="checkbox" onchange="this.form.submit()"'
        . ($showFinalized ? '' : ' checked') . '> Masquer les dépôts finalisés</label>'
        . '<noscript><button>Appliquer</button></noscript>'
        . (!$showFinalized && $hiddenFinalized > 0
            ? ' <span class="muted">' . $hiddenLabel . '.</span>' : '')
        . '</form>';
    $empty = !$showFinalized && $hiddenFinalized > 0
        ? 'Aucun dépôt en cours. ' . $hiddenLabel . '.'
        : 'Aucun dépôt.';
    layout($isAdmin ? 'Dépôts du groupe' : 'Mes dépôts',
        '<h1>' . ($isAdmin ? 'Dépôts du groupe' : 'Mes dépôts') . '</h1>'
        . '<p><a class="button primary" href="/deposits/new">Déposer une partition (PDF ou DOCX)</a></p>'
        . $filter
        . '<ul class="songs">' . ($rows ?: '<li class="muted">' . $empty . '</li>') . '</ul>', $user);
    exit;
}
// Téléchargement du fichier déposé : déposant ou administrateur uniquement.
if (preg_match('#^/deposits/(\d+)/download$#', $path, $m) && $method === 'GET') {
    $user = require_login();
    $st = db()->prepare('SELECT * FROM partitions_deposits WHERE id = ?');
    $st->execute([(int)$m[1]]);
    $d = $st->fetch();
    if (!$d || $d['status'] === 'annule') {
        http_response_code(404);
        exit('Dépôt introuvable.');
    }
    if (!owns_deposit($d, $user) && $user['role'] !== 'admin') {
        http_response_code(403);
        exit('Réservé au déposant et à l’administrateur.');
    }
    $full = config()['storage_dir'] . '/' . $d['storage_path'];
    if (!is_file($full)) {
        http_response_code(404);
        exit('Fichier introuvable.');
    }
    journal((int)$user['id'], 'deposit.download', 'deposit', $d['id'], ['title' => $d['title']]);
    header('Content-Type: ' . ($d['file_type'] === 'pdf'
        ? 'application/pdf'
        : 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'));
    header('Content-Disposition: attachment; filename="' . basename($d['filename']) . '"');
    header('Content-Length: ' . filesize($full));
    session_write_close(); // ne bloque pas les autres pages de l'utilisateur
    readfile($full);
    exit;
}
// Annulation d'un dépôt pas encore récupéré par Muse (déposant ou admin).
if (preg_match('#^/deposits/(\d+)/cancel$#', $path, $m) && $method === 'POST') {
    $user = require_login();
    csrf_check();
    $st = db()->prepare('SELECT * FROM partitions_deposits WHERE id = ?');
    $st->execute([(int)$m[1]]);
    $d = $st->fetch();
    if (!$d) {
        flash('Dépôt introuvable.');
        redirect('/deposits');
    }
    if (!owns_deposit($d, $user) && $user['role'] !== 'admin') {
        http_response_code(403);
        exit('Réservé au déposant et à l’administrateur.');
    }
    if ($d['status'] !== 'a_relire' || !empty($d['retrieved_at'])) {
        flash('Annulation impossible : ce dépôt a déjà été récupéré, il est en relecture.');
        redirect('/deposits');
    }
    $full = config()['storage_dir'] . '/' . $d['storage_path'];
    if (is_file($full)) {
        unlink($full);
    }
    db()->prepare("UPDATE partitions_deposits SET status = 'annule', processed_at = ? WHERE id = ?")
        ->execute([now(), $d['id']]);
    journal((int)$user['id'], 'deposit.cancel', 'deposit', $d['id'],
        ['title' => $d['title'], 'author' => $d['author']]);
    flash('Dépôt annulé, fichier supprimé.');
    redirect('/deposits');
}
// Retrait d'un dépôt finalisé de la liste du déposant (masquage seul :
// dépôt, fichier et historique conservés, l'admin continue de tout voir).
if (preg_match('#^/deposits/(\d+)/dismiss$#', $path, $m) && $method === 'POST') {
    $user = require_login();
    csrf_check();
    $st = db()->prepare('SELECT * FROM partitions_deposits WHERE id = ?');
    $st->execute([(int)$m[1]]);
    $d = $st->fetch();
    if (!$d) {
        flash('Dépôt introuvable.');
        redirect('/deposits');
    }
    // Seul le déposant retire de sa liste ; l'admin ne le fait pas à sa place.
    if (!owns_deposit($d, $user)) {
        http_response_code(403);
        exit('Réservé au déposant : chacun retire ses dépôts de sa propre liste.');
    }
    if (!in_array($d['status'], ['integre', 'refuse', 'annule'], true)) {
        flash('Retrait impossible : ce dépôt n’est pas encore finalisé.');
        redirect('/deposits');
    }
    if (!empty($d['dismissed_at'])) {
        flash('Ce dépôt est déjà retiré de votre liste.');
        redirect('/deposits');
    }
    db()->prepare('UPDATE partitions_deposits SET dismissed_at = ?, dismissed_by_member_id = ? WHERE id = ?')
        ->execute([now(), $user['member_id'] ?? null, $d['id']]);
    journal((int)$user['id'], 'deposit.dismiss', 'deposit', $d['id'],
        ['title' => $d['title'], 'author' => $d['author'], 'status' => $d['status']]);
    flash('Dépôt retiré de votre liste. Il reste dans l’historique du groupe.');
    redirect('/deposits');
}
if ($path === '/deposits/new') {
    $user = require_login();
    if ($method === 'GET') {
        $variantSelect = '<option value="">— aucune —</option>' . implode('', array_map(
            fn($o) => '<option value="' . e($o['label']) . '">' . e($o['label']) . '</option>',
            variant_catalogue()));
        layout('Déposer une partition', '<h1>Déposer une partition</h1>'
            . '<form method="post" action="/deposits/new" enctype="multipart/form-data">' . csrf_field()
            . '<div class="form-grid">'
            . '<label class="field-wide">Fichier PDF ou DOCX <input type="file" name="file" accept=".pdf,.docx" required id="deposit-file"></label>'
            . '<label>Titre (obligatoire) <input name="title" required id="deposit-title"></label>'
            . '<label>Auteur (obligatoire) <input name="author" required></label>'
            . '<label>Durée (optionnel) <input name="duration" placeholder="m:ss, ex. 3:30"></label>'
            . '<label>Variante de jeu (optionnel) '
            . hint_html('Variante de jeu',
                'Votre façon de jouer ce morceau, parmi la liste du groupe — guitare, Cajon, Shake…')
            . ' <select name="config_label">' . $variantSelect . '</select></label>'
            . '<label class="field-wide">Commentaires (optionnel) <textarea name="comments" rows="2"></textarea></label>'
            . '</div>'
            . '<fieldset><legend>Visibilité après publication '
            . hint_html('Visibilité après publication',
                'Privée par défaut : seul vous (et l’administrateur qui relit) '
                . 'verrez la partition. Vous pourrez la rendre publique ensuite depuis sa fiche.')
            . '</legend>'
            . '<label class="check"><input type="radio" name="visibility" value="private" checked> '
            . 'Privée (moi seul)</label>'
            . '<label class="check"><input type="radio" name="visibility" value="public"> '
            . 'Publique (tout le groupe)</label>'
            . '</fieldset>'
            . '<button class="primary">Déposer</button></form>'
            . '<script>document.getElementById("deposit-file").addEventListener("change",function(){'
            . 'var t=document.getElementById("deposit-title");'
            . 'if(!t.value&&this.files[0]){t.value=this.files[0].name.replace(/\.(pdf|docx)$/i,"").replace(/[-_]+/g," ");}});</script>',
            $user);
        exit;
    }
    csrf_check();
    $title = trim($_POST['title'] ?? '');
    $author = trim($_POST['author'] ?? '');
    if ($title === '' || $author === '' || empty($_FILES['file']['tmp_name'])) {
        flash('Titre, auteur et fichier sont obligatoires.');
        redirect('/deposits/new');
    }
    $file = $_FILES['file'];
    [$ext, $uploadError] = validate_partition_upload($file);
    if ($uploadError !== null) {
        flash($uploadError);
        redirect('/deposits/new');
    }
    $pending = [
        'filename' => basename($file['name']), 'ext' => $ext,
        'size' => (int)$file['size'], 'title' => $title, 'author' => $author,
        'duration_seconds' => parse_duration($_POST['duration'] ?? ''),
        'comments' => trim($_POST['comments'] ?? ''),
        'config_label' => in_array(trim($_POST['config_label'] ?? ''),
            array_column(variant_catalogue(), 'label'), true)
            ? trim($_POST['config_label']) : '',
        'visibility' => ($_POST['visibility'] ?? 'private') === 'public' ? 'public' : 'private',
    ];
    // Doublons/mises à jour (plan du 20/12/2026) : si un similaire existe
    // (bibliothèque publiée ou dépôt en attente/en relecture), écran de
    // choix avant enregistrement — jamais bloquant définitivement.
    $similars = find_similar_partitions($title, null, (int)$user['member_id'], $user['role'] === 'admin');
    cleanup_pending_deposits();
    $stored = bin2hex(random_bytes(16)) . '.' . $ext;
    if ($similars !== []) {
        $dir = config()['storage_dir'] . '/pending';
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        if (!move_uploaded_file($file['tmp_name'], $dir . '/' . $stored)) {
            flash('Échec de l’enregistrement du fichier.');
            redirect('/deposits/new');
        }
        $pending['stored_path'] = 'pending/' . $stored;
        start_session();
        $_SESSION['pending_deposit'] = $pending;
        $items = '';
        foreach ($similars as $s) {
            $origin = $s['origin'] === 'song'
                ? 'déjà dans la bibliothèque du groupe'
                : 'dépôt en attente de relecture'
                  . (!empty($s['depositor']) ? ' par ' . e($s['depositor']) : '');
            $value = $s['origin'] === 'song'
                ? 'song:' . $s['uuid'] : 'deposit:' . $s['deposit_id'];
            $items .= '<li class="deposit-row"><div class="deposit-head">'
                . '<span class="deposit-title">' . e($s['title'])
                . ($s['author'] !== '' ? ' — ' . e($s['author']) : '') . '</span></div>'
                . '<div class="deposit-meta"><span class="muted">' . $origin . '</span></div>'
                . '<form method="post" action="/deposits/confirm">' . csrf_field()
                . '<button class="primary" name="choice" value="' . e($value) . '">'
                . 'C’est une mise à jour de cette partition</button></form></li>';
        }
        layout('Partition similaire détectée',
            '<h1>Une partition similaire existe déjà</h1>'
            . '<p>Vous déposez « ' . e($title) . ' » de ' . e($author) . '. '
            . 'Est-ce une mise à jour d’une partition existante, ou une autre version ?</p>'
            . '<ul class="songs">' . $items . '</ul>'
            . '<form method="post" action="/deposits/confirm">' . csrf_field()
            . '<button class="primary" name="choice" value="independent">'
            . 'C’est une autre version / un autre morceau</button></form>'
            . '<form method="post" action="/deposits/confirm">' . csrf_field()
            . '<button name="choice" value="cancel">Annuler le dépôt</button></form>',
            $user);
        exit;
    }
    $dir = config()['storage_dir'] . '/deposits';
    if (!is_dir($dir)) {
        mkdir($dir, 0775, true);
    }
    if (!move_uploaded_file($file['tmp_name'], $dir . '/' . $stored)) {
        flash('Échec de l’enregistrement du fichier.');
        redirect('/deposits/new');
    }
    $pending['stored_path'] = 'deposits/' . $stored;
    finalize_deposit($user, $pending, null);
    flash('Dépôt enregistré, statut : à relire. Merci !');
    redirect('/deposits');
}
// Confirmation après l'écran « partition similaire » : mise à jour déclarée,
// autre version indépendante, ou annulation (fichier en attente supprimé).
if ($path === '/deposits/confirm' && $method === 'POST') {
    $user = require_login();
    csrf_check();
    start_session();
    $pending = $_SESSION['pending_deposit'] ?? null;
    unset($_SESSION['pending_deposit']);
    if (!$pending || empty($pending['stored_path'])) {
        flash('Dépôt en attente introuvable, recommencez le dépôt.');
        redirect('/deposits/new');
    }
    $fullPending = config()['storage_dir'] . '/' . $pending['stored_path'];
    $choice = $_POST['choice'] ?? '';
    if ($choice === 'cancel') {
        if (is_file($fullPending)) {
            unlink($fullPending);
        }
        flash('Dépôt annulé.');
        redirect('/deposits');
    }
    $target = null;
    if ($choice !== 'independent') {
        // Le choix doit viser un similaire encore détecté à cet instant.
        foreach (find_similar_partitions($pending['title'], null, (int)$user['member_id'], $user['role'] === 'admin') as $s) {
            $value = $s['origin'] === 'song'
                ? 'song:' . $s['uuid'] : 'deposit:' . $s['deposit_id'];
            if ($value === $choice) {
                $target = $s;
                break;
            }
        }
        if ($target === null) {
            if (is_file($fullPending)) {
                unlink($fullPending);
            }
            flash('Partition similaire introuvable, recommencez le dépôt.');
            redirect('/deposits/new');
        }
    }
    $dir = config()['storage_dir'] . '/deposits';
    if (!is_dir($dir)) {
        mkdir($dir, 0775, true);
    }
    $stored = basename($pending['stored_path']);
    if (!is_file($fullPending) || !rename($fullPending, $dir . '/' . $stored)) {
        flash('Échec de l’enregistrement du fichier.');
        redirect('/deposits/new');
    }
    $pending['stored_path'] = 'deposits/' . $stored;
    finalize_deposit($user, $pending, $target);
    flash($target
        ? 'Dépôt enregistré comme mise à jour de « ' . $target['title'] . ' », statut : à relire. Merci !'
        : 'Dépôt enregistré, statut : à relire. Merci !');
    redirect('/deposits');
}

// ---------- Administration (administrateur seul) ----------

if ($path === '/admin' && $method === 'GET') {
    $user = require_admin();
    $q = trim($_GET['q'] ?? '');
    $st = db()->prepare(
        'SELECT m.*, u.email, u.role, u.disabled_at, u.id AS user_id, u.last_login_at
           FROM partitions_members m LEFT JOIN partitions_users u ON u.member_id = m.id
          WHERE m.deleted_at IS NULL AND m.display_name LIKE ?
          ORDER BY m.display_name');
    $st->execute(["%$q%"]);
    $rows = '';
    foreach ($st->fetchAll() as $mm) {
        $badges = $mm['user_id']
            ? '<span class="badge">compte ' . e($mm['role'] === 'admin' ? 'admin' : 'membre') . '</span>'
              . ($mm['disabled_at'] ? ' <span class="badge danger">désactivé</span>' : '')
            : '<span class="badge">sans compte</span>';
        if (!$mm['active']) {
            $badges .= ' <span class="badge danger">inactif</span>';
        }
        $rows .= '<li class="member-row"><div class="member-head">' . avatar_html($mm, 'md')
            . '<strong>' . e($mm['display_name']) . '</strong> '
            . $badges . '</div>'
            . '<div class="muted">' . e($mm['instruments'] ?? '')
            . ($mm['email'] ? ' · ' . e($mm['email']) : '')
            . ($mm['last_login_at'] ? ' · dernière connexion ' . e($mm['last_login_at']) : '')
            . '</div>'
            . '<div class="actions compact">'
            . '<a class="button small" href="/admin/members/' . (int)$mm['id'] . '/edit">Éditer</a>'
            . ($mm['user_id']
                ? '<form method="post" action="/admin/users/' . (int)$mm['user_id'] . '/toggle" class="inline">'
                  . csrf_field() . '<button class="small">' . ($mm['disabled_at'] ? 'Réactiver' : 'Désactiver') . '</button></form>'
                : '<form method="post" action="/admin/members/' . (int)$mm['id'] . '/invite" class="inline invite-inline">'
                  . csrf_field() . '<input type="email" name="email" placeholder="e-mail" required>'
                  . '<button class="small">Inviter</button></form>')
            . '</div></li>';
    }
    $inv = db()->query('SELECT i.*, m.display_name FROM partitions_invitations i
                          JOIN partitions_members m ON m.id = i.member_id
                         ORDER BY i.created_at DESC LIMIT 20')->fetchAll();
    $invRows = '';
    foreach ($inv as $i) {
        $state = $i['accepted_at'] ? 'acceptée'
            : (!empty($i['revoked_at']) ? 'révoquée'
            : ($i['expires_at'] < now() ? 'expirée' : 'en attente'));
        $invRows .= '<li class="member-row"><div class="member-head">' . e($i['display_name'])
                  . ' <span class="badge">' . $state . '</span></div>'
                  . '<div class="muted">' . e($i['email']) . ' · expire ' . e($i['expires_at']) . '</div>';
        if ($state === 'en attente' || $state === 'expirée') {
            $invRows .= '<div class="actions compact">'
                . '<form method="post" action="/admin/invitations/' . (int)$i['id'] . '/resend" class="inline">'
                . csrf_field() . '<button class="small">Renvoyer</button></form>';
            if ($state === 'en attente') {
                $invRows .= '<form method="post" action="/admin/invitations/' . (int)$i['id'] . '/revoke" class="inline">'
                    . csrf_field() . '<button class="small">Révoquer</button></form>';
            }
            $invRows .= '</div>';
        }
        $invRows .= '</li>';
    }
    $variantBubbles = '';
    foreach (variant_catalogue() as $opt) {
        $st = db()->prepare('SELECT (SELECT COUNT(*) FROM partitions_song_member_configs WHERE config_option_id = ?)
                                   + (SELECT COUNT(*) FROM partitions_set_item_configs WHERE config_option_id = ?)
                                   + (SELECT COUNT(*) FROM partitions_member_variants WHERE config_option_id = ?) AS c');
        $st->execute([$opt['id'], $opt['id'], $opt['id']]);
        $used = (int)$st->fetch()['c'];
        $color = e($opt['color'] ?: '#444');
        $variantBubbles .= '<span class="variant-bubble" data-variant-label="' . e($opt['label'])
            . '" data-variant-usages="' . $used . '" style="background:' . $color . '">'
            . '<button type="button" class="variant-bubble-name" data-variant-edit'
            . ' data-variant-id="' . (int)$opt['id'] . '" data-variant-label="' . e($opt['label'])
            . '" data-variant-color="' . $color . '" data-variant-usages="' . $used
            . '" title="Modifier « ' . e($opt['label']) . ' »">' . e($opt['label']) . '</button>'
            . '<span class="variant-bubble-usages">(' . $used . ')</span>'
            . '<form method="post" action="/admin/variants/' . (int)$opt['id'] . '/delete" class="inline variant-delete-form"'
            . ' data-confirm="Supprimer « ' . e($opt['label']) . ' » ?"'
            . ' onsubmit="return confirm(this.dataset.confirm)">' . csrf_field()
            . '<button class="variant-bubble-x" aria-label="Supprimer ' . e($opt['label']) . '"'
            . ($used > 0
                ? ' disabled title="Utilisée ' . $used . ' fois : suppression impossible"'
                : ' title="Supprimer « ' . e($opt['label']) . ' »"')
            . '>×</button></form></span>';
    }
    $variantSection = '<h2>Variantes de jeu '
        . hint_html('Variantes de jeu',
            'Liste globale du groupe, par ordre alphabétique : guitare Normal, Slide, 12 Cordes, '
            . 'Cajon, Shake… Chaque membre coche les siennes dans son profil ; seules les cochées '
            . 'lui sont proposées sur les partitions et dans les sets. Cliquer un nom pour modifier '
            . 'le libellé ou la couleur ; renommer change le libellé partout. Le × supprime '
            . 'uniquement une variante sans aucun usage.')
        . '</h2><div class="variant-bubbles">' . $variantBubbles . '</div>'
        . '<form method="post" action="/admin/variants" class="config-row variant-add-row">' . csrf_field()
        . '<input name="label" required placeholder="Nouvelle variante (ex. Slide, Cajon)" aria-label="Nouvelle variante">'
        . '<input type="color" name="color" value="#3a5f2a" aria-label="Couleur">'
        . '<button class="small">Ajouter</button></form>'
        . '<dialog id="variant-edit-dialog" class="variant-dialog" aria-labelledby="variant-edit-title">'
        . '<form method="post" id="variant-edit-form">' . csrf_field()
        . '<h3 id="variant-edit-title">Modifier la variante</h3>'
        . '<label for="variant-edit-label">Nom</label>'
        . '<input id="variant-edit-label" name="label" required>'
        . '<label for="variant-edit-color">Couleur</label>'
        . '<input id="variant-edit-color" type="color" name="color">'
        . '<div class="variant-preview"><span class="variant-bubble" id="variant-edit-preview">'
        . '<span class="variant-bubble-name" id="variant-edit-preview-name"></span>'
        . '<span class="variant-bubble-usages" id="variant-edit-preview-usages"></span>'
        . '<span class="variant-bubble-x" aria-hidden="true">×</span></span></div>'
        . '<div class="variant-dialog-actions">'
        . '<button type="button" id="variant-edit-cancel">Annuler</button>'
        . '<button class="primary">Enregistrer</button></div></form></dialog>'
        . '<script>(function(){'
        . 'var d=document.getElementById("variant-edit-dialog"),f=document.getElementById("variant-edit-form"),'
        . 'label=document.getElementById("variant-edit-label"),color=document.getElementById("variant-edit-color"),'
        . 'preview=document.getElementById("variant-edit-preview"),previewName=document.getElementById("variant-edit-preview-name"),'
        . 'previewUsages=document.getElementById("variant-edit-preview-usages");'
        . 'function refresh(){preview.style.background=color.value;'
        . 'previewName.textContent=label.value.trim()||"Sans nom";}'
        . 'document.querySelectorAll("[data-variant-edit]").forEach(function(b){'
        . 'b.addEventListener("click",function(){'
        . 'f.action="/admin/variants/"+b.dataset.variantId+"/edit";'
        . 'label.value=b.dataset.variantLabel;color.value=b.dataset.variantColor;'
        . 'previewUsages.textContent="("+b.dataset.variantUsages+")";refresh();'
        . 'if(d.showModal)d.showModal();else d.setAttribute("open","");label.select();});});'
        . 'label.addEventListener("input",refresh);color.addEventListener("input",refresh);'
        . 'document.getElementById("variant-edit-cancel").addEventListener("click",function(){d.close();});'
        . '})();</script>';
    layout('Administration', '<h1>Membres du groupe</h1>'
        . '<form method="get" action="/admin" class="transpose"><label for="q">Rechercher</label>'
        . '<input id="q" name="q" value="' . e($q) . '" placeholder="Nom…">'
        . '<button>Filtrer</button>'
        . ($q !== '' ? '<a class="button" href="/admin">Tout afficher</a>' : '') . '</form>'
        . '<ul class="songs">' . ($rows ?: '<li class="muted">Aucun membre ne correspond.</li>') . '</ul>'
        . $variantSection
        . '<h2>Ajouter un membre (avec ou sans compte) '
        . hint_html('Ajouter un membre',
            'Un membre sans compte apparaît dans les annotations et les sets, '
            . 'sans pouvoir se connecter. L’invitation, quand vous la lancerez, se rattachera à sa fiche.')
        . '</h2>'
        . '<form method="post" action="/admin/members">' . csrf_field()
        . '<label class="field-medium">Nom affiché <input name="display_name" required></label>'
        . instruments_fields('')
        . '<button>Ajouter le membre</button></form>'
        . '<h2>Invitations récentes</h2><ul class="songs">' . ($invRows ?: '<li class="muted">Aucune.</li>') . '</ul>',
        $user);
    exit;
}
if ($path === '/admin/members' && $method === 'POST') {
    $user = require_admin();
    csrf_check();
    $name = trim($_POST['display_name'] ?? '');
    if ($name === '') {
        flash('Nom affiché obligatoire.');
        redirect('/admin');
    }
    db()->prepare('INSERT INTO partitions_members (display_name, instruments, active, created_at) VALUES (?,?,1,?)')
        ->execute([$name, instruments_from_post(), now()]);
    journal((int)$user['id'], 'member.create', 'member', (int)db()->lastInsertId(), ['name' => $name]);
    flash('Membre ajouté.');
    redirect('/admin');
}
if (preg_match('#^/admin/members/(\d+)/impersonate$#', $path, $m) && $method === 'POST') {
    // require_admin refuse déjà pendant une impersonation (rôle membre) :
    // pas d'impersonation en chaîne.
    $admin = require_admin();
    csrf_check();
    $member = member_or_404((int)$m[1]);
    if ((int)$member['id'] === (int)$admin['member_id']) {
        flash('C’est déjà votre compte.');
        redirect('/admin/members/' . $member['id'] . '/edit');
    }
    if (empty($member['active']) || !empty($member['disabled_at'])) {
        flash('Navigation en tant que ' . $member['display_name']
              . ' refusée : membre inactif ou compte désactivé.');
        redirect('/admin/members/' . $member['id'] . '/edit');
    }
    start_session();
    session_regenerate_id(true);
    $_SESSION['impersonated_member_id'] = (int)$member['id'];
    $_SESSION['impersonator_name'] = $admin['display_name'];
    $_SESSION['impersonated_name'] = $member['display_name'];
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
    journal((int)$admin['id'], 'admin.impersonate_start', 'member', $member['id'],
            ['member_name' => $member['display_name'],
             'has_account' => !empty($member['user_id'])]);
    flash('Vous naviguez en tant que ' . $member['display_name']
          . '. « Sortir (retour admin) » vous ramène à votre compte.');
    redirect('/songs');
}
if (preg_match('#^/admin/members/(\d+)/edit$#', $path, $m) && $method === 'GET') {
    $user = require_admin();
    $member = member_or_404((int)$m[1]);
    $body = '<p><a href="/admin">← Membres</a></p><h1>Éditer ' . e($member['display_name']) . '</h1>';
    // Navigation en tant que ce musicien (compte ou non) : tout le site
    // bascule à ses droits, « Sortir (retour admin) » ramène ici.
    if ((int)$member['id'] === (int)$user['member_id']) {
        $body .= '<p class="muted">C’est votre propre fiche.</p>';
    } elseif (empty($member['active']) || !empty($member['disabled_at'])) {
        $body .= '<p class="muted">Navigation en tant que ' . e($member['display_name'])
               . ' indisponible : membre inactif ou compte désactivé.</p>';
    } else {
        $body .= '<form method="post" action="/admin/members/' . (int)$member['id'] . '/impersonate"'
               // Nom libre du membre : jamais dans du JavaScript, l'échappement
               // HTML n'y protège pas. Il passe par data-confirm.
               . ' data-confirm="' . e('Naviguer sur tout le site en tant que '
                   . $member['display_name'] . ', avec ses seuls droits de musicien ?'
                   . ' Le bouton Sortir vous ramènera à votre compte admin.') . '"'
               . ' onsubmit="return confirm(this.dataset.confirm)">'
               . csrf_field()
               . '<p><button class="primary">Se connecter en tant que '
               . e($member['display_name']) . '</button>'
               . hint_html('Se connecter en tant que ' . $member['display_name'],
                   'Vous verrez le site exactement comme '
                   . $member['display_name'] . ' : ses sets privés, ses dépôts, son profil'
                   . ($member['user_id'] ? '.' : ' (sans compte ni e-mail).')
                   . ' Aucun droit admin pendant ce temps ; clés d’accès et mot de passe bloqués.')
               . '</p></form>';
    }
    $body .= '<h2>Avatar</h2>' . avatar_form($member, '/admin/members/' . (int)$member['id'] . '/avatar')
        . avatar_style_form($member, '/admin/members/' . (int)$member['id'] . '/avatar-style')
        . '<form method="post" action="/admin/members/' . (int)$member['id'] . '/edit">' . csrf_field()
        . '<label class="field-medium">Nom affiché <input name="display_name" required value="' . e($member['display_name']) . '"></label>'
        . instruments_fields($member['instruments'])
        . '<label class="check"><input type="checkbox" name="active" value="1"'
        . ($member['active'] ? ' checked' : '') . '> Membre actif du groupe</label>'
        . '<p><button class="primary">Enregistrer le membre</button></p></form>';

    if ($member['user_id']) {
        $body .= '<h2>Compte de connexion</h2>'
            . '<p class="muted">Dernière connexion : ' . e($member['last_login_at'] ?? 'jamais')
            . ($member['disabled_at'] ? ' · compte désactivé le ' . e($member['disabled_at']) : '') . '</p>'
            . '<form method="post" action="/admin/users/' . (int)$member['user_id'] . '/edit">' . csrf_field()
            . '<div class="form-grid form-grid-main-side">'
            . '<label>E-mail <input type="email" name="email" required value="' . e($member['email']) . '"></label>'
            . '<label>Rôle <select name="role">'
            . '<option value="member"' . ($member['role'] === 'member' ? ' selected' : '') . '>Membre</option>'
            . '<option value="admin"' . ($member['role'] === 'admin' ? ' selected' : '') . '>Administrateur</option>'
            . '</select></label></div>'
            . '<p><button>Enregistrer le compte</button></p></form>'
            . '<div class="actions compact">'
            . '<form method="post" action="/admin/users/' . (int)$member['user_id'] . '/toggle" class="inline">'
            . csrf_field() . '<button class="small">' . ($member['disabled_at'] ? 'Réactiver le compte' : 'Désactiver le compte') . '</button></form>'
            . '<form method="post" action="/admin/users/' . (int)$member['user_id'] . '/reset-password" class="inline">'
            . csrf_field() . '<button class="small">Envoyer un lien de réinitialisation</button></form></div>';
    } else {
        $body .= '<h2>Compte de connexion</h2><p class="muted">Sans compte pour le moment.</p>'
            . '<form method="post" action="/admin/members/' . (int)$member['id'] . '/invite" class="transpose">'
            . csrf_field() . '<label for="invite-email">Inviter par e-mail</label>'
            . '<input id="invite-email" type="email" name="email" required placeholder="e-mail">'
            . '<button>Inviter</button></form>';
        $st = db()->prepare('SELECT * FROM partitions_invitations WHERE member_id = ?
                              ORDER BY created_at DESC LIMIT 5');
        $st->execute([$member['id']]);
        foreach ($st->fetchAll() as $i) {
            $state = $i['accepted_at'] ? 'acceptée'
                : (!empty($i['revoked_at']) ? 'révoquée'
                : ($i['expires_at'] < now() ? 'expirée' : 'en attente'));
            $body .= '<p class="muted">Invitation ' . $state . ' pour ' . e($i['email'])
                   . ' (expire ' . e($i['expires_at']) . ')';
            if ($state === 'en attente' || $state === 'expirée') {
                $body .= ' <form method="post" action="/admin/invitations/' . (int)$i['id'] . '/resend" class="inline">'
                       . csrf_field() . '<button class="small">Renvoyer</button></form>';
            }
            if ($state === 'en attente') {
                $body .= ' <form method="post" action="/admin/invitations/' . (int)$i['id'] . '/revoke" class="inline">'
                       . csrf_field() . '<button class="small">Révoquer</button></form>';
            }
            $body .= '</p>';
        }
    }

    $body .= passkeys_admin_html($member, $user);

    // Variantes cochées du membre (catalogue global, aussi sans compte).
    $body .= '<h2>Variantes de jeu par morceau</h2>'
        . '<form method="post" action="/admin/members/' . (int)$member['id'] . '/variants">'
        . csrf_field() . variant_fields((int)$member['id'])
        . '<p><button class="primary">Enregistrer les variantes de '
        . e($member['display_name']) . '</button></p></form>';

    // Suppression logique (membres sans compte et sans usage uniquement).
    $blockers = member_delete_blockers($member);
    $body .= '<h2>Supprimer ce membre</h2>';
    if ($blockers) {
        $body .= '<p class="muted">Suppression impossible : ' . e(implode(' ; ', $blockers)) . '.</p>';
    } else {
        $body .= '<form method="post" action="/admin/members/' . (int)$member['id'] . '/delete">'
            . csrf_field()
            . '<label class="check"><input type="checkbox" name="confirm" value="1" required> '
            . 'Je confirme la suppression de ' . e($member['display_name']) . ' de l’annuaire</label>'
            . '<p><button class="danger-btn">Supprimer le membre</button></p></form>';
    }
    layout('Éditer un membre', $body, $user);
    exit;
}
if (preg_match('#^/admin/members/(\d+)/edit$#', $path, $m) && $method === 'POST') {
    $user = require_admin();
    csrf_check();
    $member = member_or_404((int)$m[1]);
    $name = trim($_POST['display_name'] ?? '');
    if ($name === '') {
        flash('Nom affiché obligatoire.');
        redirect('/admin/members/' . $member['id'] . '/edit');
    }
    $active = isset($_POST['active']) ? 1 : 0;
    if (!$active && (int)$member['id'] === (int)$user['member_id']) {
        flash('Vous ne pouvez pas vous marquer inactif vous-même.');
        redirect('/admin/members/' . $member['id'] . '/edit');
    }
    $instruments = instruments_from_post();
    db()->prepare('UPDATE partitions_members SET display_name = ?, instruments = ?, active = ? WHERE id = ?')
        ->execute([$name, $instruments, $active, $member['id']]);
    journal((int)$user['id'], 'member.update', 'member', $member['id'],
        ['name' => $name, 'instruments' => $instruments, 'active' => $active]);
    flash('Membre enregistré.');
    redirect('/admin/members/' . $member['id'] . '/edit');
}

if (preg_match('#^/admin/members/(\d+)/avatar-style$#', $path, $m) && $method === 'POST') {
    $user = require_admin();
    csrf_check();
    $member = member_or_404((int)$m[1]);
    $error = save_avatar_style($member, $user);
    flash($error ?? 'Lettres et couleur de l’avatar enregistrées.');
    redirect('/admin/members/' . $member['id'] . '/edit');
}
if (preg_match('#^/admin/members/(\d+)/avatar(/delete)?$#', $path, $m) && $method === 'POST') {
    $user = require_admin();
    csrf_check();
    $member = member_or_404((int)$m[1]);
    if (($m[2] ?? '') === '/delete') {
        remove_avatar($member, $user);
        flash('Photo supprimée.');
    } else {
        $error = store_avatar($member, $user);
        flash($error ?? 'Photo enregistrée.');
    }
    redirect('/admin/members/' . $member['id'] . '/edit');
}
if (preg_match('#^/admin/users/(\d+)/edit$#', $path, $m) && $method === 'POST') {
    $user = require_admin();
    csrf_check();
    $st = db()->prepare('SELECT * FROM partitions_users WHERE id = ?');
    $st->execute([(int)$m[1]]);
    $target = $st->fetch();
    if (!$target) {
        http_response_code(404);
        exit('Compte introuvable.');
    }
    $back = '/admin/members/' . (int)$target['member_id'] . '/edit';
    $email = mb_strtolower(trim($_POST['email'] ?? ''));
    $role = ($_POST['role'] ?? 'member') === 'admin' ? 'admin' : 'member';
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        flash('E-mail invalide.');
        redirect($back);
    }
    $st = db()->prepare('SELECT id FROM partitions_users WHERE email = ? AND id <> ?');
    $st->execute([$email, $target['id']]);
    if ($st->fetch()) {
        flash('Cet e-mail est déjà utilisé par un autre compte.');
        redirect($back);
    }
    if ($target['role'] === 'admin' && $role === 'member') {
        if ((int)$target['id'] === (int)$user['id']) {
            flash('Vous ne pouvez pas vous rétrograder vous-même.');
            redirect($back);
        }
        if (!$target['disabled_at'] && active_admin_count() <= 1) {
            flash('Impossible : c’est le dernier administrateur actif.');
            redirect($back);
        }
    }
    db()->prepare('UPDATE partitions_users SET email = ?, role = ? WHERE id = ?')
        ->execute([$email, $role, $target['id']]);
    journal((int)$user['id'], 'user.update', 'user', $target['id'],
        ['email' => $email, 'role' => $role]);
    flash('Compte enregistré.');
    redirect($back);
}
if (preg_match('#^/admin/users/(\d+)/reset-password$#', $path, $m) && $method === 'POST') {
    $user = require_admin();
    csrf_check();
    $st = db()->prepare('SELECT u.*, m.display_name FROM partitions_users u
                           JOIN partitions_members m ON m.id = u.member_id WHERE u.id = ?');
    $st->execute([(int)$m[1]]);
    $target = $st->fetch();
    if (!$target) {
        http_response_code(404);
        exit('Compte introuvable.');
    }
    $back = '/admin/members/' . (int)$target['member_id'] . '/edit';
    if ($target['disabled_at']) {
        flash('Compte désactivé : réactivez-le avant d’envoyer un lien.');
        redirect($back);
    }
    db()->prepare('UPDATE partitions_password_resets SET used_at = ? WHERE user_id = ? AND used_at IS NULL')
        ->execute([now(), $target['id']]);
    $token = issue_password_reset((int)$target['id']);
    send_mail($target['email'], 'Réinitialisation de votre mot de passe',
        "Bonjour " . $target['display_name'] . ",\n\n"
        . "L'administrateur vous envoie un lien pour choisir un nouveau mot de passe.\n"
        . "Lien valable 1 heure :\n" . config()['base_url'] . "/reset?token=$token\n");
    journal((int)$user['id'], 'user.reset_password', 'user', $target['id'], ['email' => $target['email']]);
    flash('Lien de réinitialisation envoyé à ' . $target['email'] . '.');
    redirect($back);
}
if (preg_match('#^/admin/members/(\d+)/variants$#', $path, $m) && $method === 'POST') {
    $user = require_admin();
    csrf_check();
    $member = member_or_404((int)$m[1]);
    save_member_variants((int)$member['id'],
        array_map('intval', (array)($_POST['variants'] ?? [])), $user, 'admin');
    flash('Variantes de ' . $member['display_name'] . ' enregistrées.');
    redirect('/admin/members/' . $member['id'] . '/edit');
}
if ($path === '/admin/variants' && $method === 'POST') {
    $user = require_admin();
    csrf_check();
    $label = trim($_POST['label'] ?? '');
    $color = preg_match('/^#[0-9a-fA-F]{6}$/', $_POST['color'] ?? '') ? $_POST['color'] : '#3a5f2a';
    if ($label === '') {
        flash('Libellé de variante obligatoire.');
        redirect('/admin');
    }
    $st = db()->prepare('SELECT * FROM partitions_config_options WHERE LOWER(label) = LOWER(?)');
    $st->execute([$label]);
    $existing = $st->fetch();
    if ($existing && empty($existing['deleted_at'])) {
        flash('Cette variante existe déjà dans la liste du groupe.');
        redirect('/admin');
    }
    if ($existing) {
        db()->prepare('UPDATE partitions_config_options SET label = ?, color = ?, sort_order = 0,
                       member_id = NULL, deleted_at = NULL WHERE id = ?')
            ->execute([$label, $color, $existing['id']]);
    } else {
        db()->prepare('INSERT INTO partitions_config_options (member_id, label, color, sort_order)
                       VALUES (NULL,?,?,0)')
            ->execute([$label, $color]);
    }
    journal((int)$user['id'], 'variant.catalogue_create', 'variant', $label, ['label' => $label]);
    flash('Variante ajoutée à la liste du groupe.');
    redirect('/admin');
}
if (preg_match('#^/admin/variants/(\d+)/(edit|delete)$#', $path, $m) && $method === 'POST') {
    $user = require_admin();
    csrf_check();
    $st = db()->prepare('SELECT * FROM partitions_config_options WHERE id = ? AND deleted_at IS NULL');
    $st->execute([(int)$m[1]]);
    $opt = $st->fetch();
    if (!$opt) {
        http_response_code(404);
        exit('Variante introuvable.');
    }
    if ($m[2] === 'delete') {
        $counts = [];
        foreach ([
            'partition(s)' => 'SELECT COUNT(*) c FROM partitions_song_member_configs WHERE config_option_id = ?',
            'surcharge(s) de set' => 'SELECT COUNT(*) c FROM partitions_set_item_configs WHERE config_option_id = ?',
            'profil(s) où elle est cochée' => 'SELECT COUNT(*) c FROM partitions_member_variants WHERE config_option_id = ?',
        ] as $label => $sql) {
            $st = db()->prepare($sql);
            $st->execute([$opt['id']]);
            $n = (int)$st->fetch()['c'];
            if ($n > 0) $counts[] = "$n $label";
        }
        if ($counts !== []) {
            flash('Suppression refusée : « ' . $opt['label'] . ' » est utilisée dans '
                . implode(', ', $counts) . '. Retirez-la d’abord de ces endroits.');
            redirect('/admin');
        }
        db()->prepare('UPDATE partitions_config_options SET deleted_at = ? WHERE id = ?')
            ->execute([now(), $opt['id']]);
        journal((int)$user['id'], 'variant.catalogue_delete', 'variant', $opt['id'],
            ['label' => $opt['label']]);
        flash('Variante supprimée de la liste du groupe.');
        redirect('/admin');
    }
    $label = trim($_POST['label'] ?? '');
    $color = preg_match('/^#[0-9a-fA-F]{6}$/', $_POST['color'] ?? '') ? $_POST['color'] : ($opt['color'] ?: '#3a5f2a');
    if ($label === '') {
        flash('Libellé de variante obligatoire.');
        redirect('/admin');
    }
    $st = db()->prepare('SELECT id FROM partitions_config_options
                          WHERE LOWER(label) = LOWER(?) AND deleted_at IS NULL AND id <> ?');
    $st->execute([$label, $opt['id']]);
    if ($st->fetch()) {
        flash('Une autre variante porte déjà ce libellé dans la liste du groupe.');
        redirect('/admin');
    }
    db()->prepare('UPDATE partitions_config_options SET label = ?, color = ? WHERE id = ?')
        ->execute([$label, $color, $opt['id']]);
    journal((int)$user['id'], 'variant.catalogue_update', 'variant', $opt['id'],
        ['label' => $label, 'color' => $color]);
    flash('Variante enregistrée.');
    redirect('/admin');
}
if (preg_match('#^/admin/members/(\d+)/invite$#', $path, $m) && $method === 'POST') {
    $user = require_admin();
    csrf_check();
    $email = mb_strtolower(trim($_POST['email'] ?? ''));
    $member = member_or_404((int)$m[1]);
    if ($member['user_id']) {
        flash('Ce membre a déjà un compte.');
        redirect('/admin');
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        flash('E-mail invalide.');
        redirect('/admin');
    }
    $st = db()->prepare('SELECT id FROM partitions_users WHERE email = ?');
    $st->execute([$email]);
    if ($st->fetch()) {
        flash('Cet e-mail est déjà utilisé par un autre compte.');
        redirect('/admin');
    }
    send_invitation($user, $member, $email);
    journal((int)$user['id'], 'invitation.send', 'member', $member['id'], ['email' => $email]);
    flash('Invitation envoyée à ' . $email . '.');
    redirect('/admin');
}
if (preg_match('#^/admin/invitations/(\d+)/(resend|revoke)$#', $path, $m) && $method === 'POST') {
    $user = require_admin();
    csrf_check();
    $st = db()->prepare('SELECT i.*, m.display_name FROM partitions_invitations i
                           JOIN partitions_members m ON m.id = i.member_id
                          WHERE i.id = ? AND m.deleted_at IS NULL');
    $st->execute([(int)$m[1]]);
    $inv = $st->fetch();
    if (!$inv || $inv['accepted_at']) {
        flash('Invitation introuvable ou déjà acceptée.');
        redirect('/admin');
    }
    if ($m[2] === 'revoke') {
        if (!empty($inv['revoked_at'])) {
            flash('Invitation déjà révoquée.');
            redirect('/admin');
        }
        db()->prepare('UPDATE partitions_invitations SET revoked_at = ? WHERE id = ?')
            ->execute([now(), $inv['id']]);
        journal((int)$user['id'], 'invitation.revoke', 'member', $inv['member_id'], ['email' => $inv['email']]);
        flash('Invitation révoquée : le lien ne fonctionne plus.');
        redirect('/admin');
    }
    $member = member_or_404((int)$inv['member_id']);
    if ($member['user_id']) {
        flash('Ce membre a déjà un compte.');
        redirect('/admin');
    }
    send_invitation($user, $member, $inv['email']);
    journal((int)$user['id'], 'invitation.resend', 'member', $inv['member_id'], ['email' => $inv['email']]);
    flash('Nouvelle invitation envoyée à ' . $inv['email'] . ' (ancien lien invalidé).');
    redirect('/admin');
}
if (preg_match('#^/admin/members/(\d+)/delete$#', $path, $m) && $method === 'POST') {
    $user = require_admin();
    csrf_check();
    $member = member_or_404((int)$m[1]);
    $back = '/admin/members/' . $member['id'] . '/edit';
    if (($_POST['confirm'] ?? '') !== '1') {
        flash('Cochez la confirmation pour supprimer ce membre.');
        redirect($back);
    }
    $blockers = member_delete_blockers($member);
    if ($blockers) {
        flash('Suppression refusée : ' . implode(' ; ', $blockers) . '.');
        redirect($back);
    }
    // La photo part avec le membre (fichier nettoyé).
    if (!empty($member['avatar_path'])
        && is_file(config()['storage_dir'] . '/' . $member['avatar_path'])) {
        unlink(config()['storage_dir'] . '/' . $member['avatar_path']);
    }
    // Les variantes cochées partent avec le membre ; le catalogue global reste.
    db()->prepare('DELETE FROM partitions_member_variants WHERE member_id = ?')
        ->execute([$member['id']]);
    db()->prepare('UPDATE partitions_members SET deleted_at = ? WHERE id = ?')
        ->execute([now(), $member['id']]);
    journal((int)$user['id'], 'member.delete', 'member', $member['id'], ['name' => $member['display_name']]);
    flash('Membre supprimé de l’annuaire.');
    redirect('/admin');
}
if (preg_match('#^/admin/users/(\d+)/toggle$#', $path, $m) && $method === 'POST') {
    $user = require_admin();
    csrf_check();
    $st = db()->prepare('SELECT * FROM partitions_users WHERE id = ?');
    $st->execute([(int)$m[1]]);
    $target = $st->fetch();
    if ($target) {
        if ((int)$target['id'] === (int)$user['id'] && !$target['disabled_at']) {
            flash('Vous ne pouvez pas désactiver votre propre compte.');
        } elseif (!$target['disabled_at'] && $target['role'] === 'admin' && active_admin_count() <= 1) {
            flash('Impossible : c’est le dernier administrateur actif.');
        } else {
            db()->prepare('UPDATE partitions_users SET disabled_at = ? WHERE id = ?')
                ->execute([$target['disabled_at'] ? null : now(), $target['id']]);
            if (!$target['disabled_at']) {
                revoke_all_remember_tokens((int)$target['id'], 'account_disabled');
            }
            journal((int)$user['id'], 'user.toggle', 'user', $target['id'],
                ['disabled' => !$target['disabled_at']]);
            flash($target['disabled_at'] ? 'Compte réactivé.' : 'Compte désactivé.');
        }
    }
    redirect('/admin');
}

// ---------- Journal ----------
if ($path === '/journal' && $method === 'GET') {
    $user = require_login();
    // Journal réservé à l'administrateur (décision 21/12/2026).
    if ($user['role'] !== 'admin') {
        http_response_code(403);
        exit('Journal réservé à l’administrateur.');
    }
    $rows = db()->query('SELECT j.*, m.display_name FROM partitions_journal j
                           LEFT JOIN partitions_users u ON u.id = j.user_id
                           LEFT JOIN partitions_members m ON m.id = u.member_id
                          ORDER BY j.id DESC LIMIT 200')->fetchAll();
    $html = '';
    foreach ($rows as $r) {
        $detail = json_decode($r['detail'] ?? '', true) ?: [];
        $actor = $r['display_name'] ?? ($detail['impersonated_member_name'] ?? 'système');
        $via = !empty($detail['impersonated_by_name'])
            ? ' (en tant que, par admin ' . $detail['impersonated_by_name'] . ')' : '';
        $html .= '<li><span class="muted">' . e($r['created_at']) . '</span> '
               . e($actor . $via) . ' — ' . e($r['action'])
               . ' <span class="muted">' . e($r['entity_type'] . ' ' . ($r['entity_id'] ?? '')) . '</span></li>';
    }
    layout('Journal', '<h1>Journal des modifications</h1><ul class="songs">' . $html . '</ul>', $user);
    exit;
}

// ---------- API de synchronisation Muse <-> OVH (jeton secret) ----------
if (str_starts_with($path, '/api/')) {
    header('Content-Type: application/json; charset=utf-8');
    $token = $_SERVER['HTTP_X_SYNC_TOKEN'] ?? '';
    if (!hash_equals((string)config()['sync_token'], $token) || config()['sync_token'] === 'CHANGER_CE_JETON') {
        http_response_code(401);
        echo json_encode(['error' => 'jeton invalide']);
        exit;
    }
    $json = json_decode(file_get_contents('php://input') ?: '', true) ?: [];

    // Lecture complète d'UNE fiche du site pour le côte à côte du nouvel
    // espace de traitement (dissociation, 21/12/2026). Lecture seule.
    if (preg_match('#^/api/sync/songs/([0-9a-f-]{36})$#', $path, $m)
        && $method === 'GET') {
        $song = sync_song_payload($m[1]);
        if ($song === null) {
            http_response_code(404);
            echo json_encode(['error' => 'partition introuvable']);
            exit;
        }
        echo json_encode(['song' => $song], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // Republication d'UNE fiche issue d'un dépôt traité (nouvel espace,
    // dissociation 21/12/2026). Jamais de réécriture globale :
    // - mode create : nouvelle fiche, propriétaire/visibilité du dépôt ;
    //   UUID déjà présent = conflit, sauf contenu strictement identique
    //   (rejeu idempotent après réponse perdue).
    // - mode replace : remplacement ciblé décidé par Guillaume après
    //   côte à côte ; identité, propriétaire d'origine, visibilité
    //   actuelle, annotations et sets conservés ; expected_revision
    //   obligatoire, 409 si la fiche a été éditée sur le site depuis la
    //   relecture ; contenu d'avant versé à l'historique des versions.
    if ($path === '/api/sync/republish' && $method === 'POST') {
        $mode = $json['mode'] ?? '';
        if (!in_array($mode, ['create', 'replace'], true)) {
            http_response_code(422);
            echo json_encode(['error' => 'mode attendu : create ou replace']);
            exit;
        }
        $uuid = (string)($mode === 'replace'
            ? ($json['target_uuid'] ?? '') : ($json['uuid'] ?? ''));
        if (!preg_match('/^[0-9a-f-]{36}$/', $uuid)) {
            http_response_code(422);
            echo json_encode(['error' => 'uuid de fiche invalide']);
            exit;
        }
        $title = trim((string)($json['title'] ?? ''));
        if ($title === '') {
            http_response_code(422);
            echo json_encode(['error' => 'title obligatoire']);
            exit;
        }
        [$capo, $okCapo] = sync_nullable_int($json['capo'] ?? null, 0, 12);
        [$tempo, $okTempo] = sync_nullable_int($json['tempo'] ?? null, 20, 300);
        [$difficulty, $okDiff] = sync_nullable_int($json['difficulty'] ?? null, 1, 5);
        $hasDuration = array_key_exists('duration_seconds', $json);
        [$duration, $okDuration] = sync_nullable_int(
            $json['duration_seconds'] ?? null, 0, 36000);
        if (!$okCapo || !$okTempo || !$okDiff || !$okDuration) {
            http_response_code(422);
            echo json_encode(['error' => 'capo, tempo, difficulty ou duration_seconds hors limites']);
            exit;
        }
        [$readyFiles, $fileError] = sync_prepare_files($json['files'] ?? null);
        if ($fileError !== null) {
            http_response_code(422);
            echo json_encode(['error' => $fileError], JSON_UNESCAPED_UNICODE);
            exit;
        }
        // Garde-fou du décodeur (22/12/2026) : une suite d'accords
        // collée du contenu entrant ([C G]mot, [C] [G]mot) est
        // normalisée en crochets adjacents [C][G]mot avant écriture,
        // dans l'ordre source, parties valides seulement. Ne touche
        // jamais aux fiches existantes ni aux éditions du site : en
        // replace, seul le contenu décidé après côte à côte entre,
        // expected_revision et historique inchangés. Rejeu du même
        // payload = même normalisation, donc unchanged.
        [$lyrics, $normalizedSequences] =
            editor_normalize_chord_sequences((string)($json['lyrics'] ?? ''));
        $chords = $json['chords'] ?? null;
        if (is_array($chords)) {
            $chords = implode(' ', array_map('strval', $chords));
        }
        $chords = sync_nullable_text($chords) ?? sync_nullable_text(editor_chords_list($lyrics));
        if ($chords !== null) {
            // Un composite « C G » dans la liste fournie contribue C et G.
            $chords = implode(' ', editor_expand_chord_names(
                preg_split('/\s+/u', $chords) ?: []));
        }
        $fields = [
            'uuid' => $uuid, 'title' => $title,
            'author' => sync_nullable_text($json['author'] ?? null),
            'song_key' => sync_nullable_text($json['song_key'] ?? null),
            'capo' => $capo, 'tempo' => $tempo, 'difficulty' => $difficulty,
            'rhythm' => sync_nullable_text($json['rhythm'] ?? null),
            'chords' => $chords, 'lyrics' => $lyrics,
            'tablature' => sync_nullable_text($json['tablature'] ?? null),
            'video_url' => sync_nullable_text($json['video_url'] ?? null),
        ];
        $depositId = isset($json['deposit_id']) && is_numeric($json['deposit_id'])
            ? (int)$json['deposit_id'] : null;

        db()->beginTransaction();
        try {
            $st = db()->prepare('SELECT * FROM partitions_songs WHERE uuid = ?');
            $st->execute([$uuid]);
            $existing = $st->fetch() ?: null;
            $current = ($existing && empty($existing['deleted_at']))
                ? sync_song_payload($uuid) : null;

            if ($mode === 'create') {
                $ownerId = isset($json['owner_member_id'])
                    && $json['owner_member_id'] !== null
                    ? (int)$json['owner_member_id'] : null;
                if ($ownerId !== null) {
                    $chk = db()->prepare(
                        'SELECT id FROM partitions_members WHERE id = ? AND deleted_at IS NULL');
                    $chk->execute([$ownerId]);
                    if (!$chk->fetch()) {
                        db()->rollBack();
                        http_response_code(422);
                        echo json_encode(['error' => 'owner_member_id inconnu']);
                        exit;
                    }
                }
                $visibility = ($json['visibility'] ?? 'private') === 'public'
                    ? 'public' : 'private';
                $desired = sync_song_canonical(
                    $fields + ['owner_member_id' => $ownerId,
                               'visibility' => $visibility],
                    $hasDuration ? $duration : null,
                    array_column($readyFiles, 'hash'));
                if ($existing !== null) {
                    if ($current !== null
                        && sync_song_revision($desired) === $current['revision']) {
                        db()->commit();
                        echo json_encode(['ok' => true, 'action' => 'unchanged',
                            'song_uuid' => $uuid, 'revision' => $current['revision'],
                            'owner_member_id' => $current['owner_member_id'],
                            'visibility' => $current['visibility'],
                            'normalized_chord_sequences' => $normalizedSequences],
                            JSON_UNESCAPED_UNICODE);
                        exit;
                    }
                    db()->rollBack();
                    http_response_code(409);
                    echo json_encode(['error' => 'uuid déjà présent sur le site',
                        'song_uuid' => $uuid], JSON_UNESCAPED_UNICODE);
                    exit;
                }
                db()->prepare(
                    'INSERT INTO partitions_songs
                        (uuid, title, author, song_key, capo, tempo, difficulty,
                         rhythm, chords, lyrics, tablature, video_url,
                         content_hash, published_at, owner_member_id, visibility)
                     VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
                    ->execute([$uuid, $fields['title'], $fields['author'],
                        $fields['song_key'], $fields['capo'], $fields['tempo'],
                        $fields['difficulty'], $fields['rhythm'], $fields['chords'],
                        $fields['lyrics'], $fields['tablature'], $fields['video_url'],
                        sync_song_revision($desired), now(), $ownerId, $visibility]);
                sync_set_song_duration($uuid, $hasDuration ? $duration : null);
                sync_attach_files($uuid, $readyFiles);
                journal(null, 'song.republish_create', 'song', $uuid,
                        ['title' => $title, 'deposit_id' => $depositId]
                        + ($normalizedSequences !== []
                            ? ['normalized_chord_sequences' => $normalizedSequences]
                            : []));
                $action = 'created';
            } else {
                if ($current === null) {
                    db()->rollBack();
                    http_response_code(404);
                    echo json_encode(['error' => 'fiche cible introuvable']);
                    exit;
                }
                $expected = (string)($json['expected_revision'] ?? '');
                if (!preg_match('/^[0-9a-f]{64}$/', $expected)) {
                    db()->rollBack();
                    http_response_code(422);
                    echo json_encode(['error' => 'expected_revision obligatoire (révision relue du site)']);
                    exit;
                }
                // Propriétaire d'origine et visibilité actuelle conservés :
                // le remplacement ne privatise ni ne publie jamais en douce.
                $desired = sync_song_canonical(
                    $fields + ['owner_member_id' => $current['owner_member_id'],
                               'visibility' => $current['visibility']],
                    $hasDuration ? $duration : $current['duration_seconds'],
                    array_merge(array_column($current['files'], 'content_hash'),
                                array_column($readyFiles, 'hash')));
                if (sync_song_revision($desired) === $current['revision']) {
                    db()->commit();
                    echo json_encode(['ok' => true, 'action' => 'unchanged',
                        'song_uuid' => $uuid, 'revision' => $current['revision'],
                        'owner_member_id' => $current['owner_member_id'],
                        'visibility' => $current['visibility'],
                        'normalized_chord_sequences' => $normalizedSequences],
                        JSON_UNESCAPED_UNICODE);
                    exit;
                }
                if (!hash_equals($current['revision'], $expected)) {
                    db()->rollBack();
                    http_response_code(409);
                    echo json_encode([
                        'error' => 'la fiche a changé sur le site depuis la relecture',
                        'song_uuid' => $uuid,
                        'current_revision' => $current['revision']], JSON_UNESCAPED_UNICODE);
                    exit;
                }
                snapshot_song_version($existing, [
                    'id' => null, 'member_id' => null,
                    'display_name' => 'Traitement des dépôts (Muse)']);
                // content_hash historique conservé, comme l'éditeur du
                // site ; l'ancienne publication globale est désactivée
                // (410) et ne peut plus écraser ce remplacement.
                db()->prepare(
                    'UPDATE partitions_songs SET title=?, author=?, song_key=?,
                            capo=?, tempo=?, difficulty=?, rhythm=?, chords=?,
                            lyrics=?, tablature=?, video_url=?, published_at=?
                      WHERE uuid=?')
                    ->execute([$fields['title'], $fields['author'],
                        $fields['song_key'], $fields['capo'], $fields['tempo'],
                        $fields['difficulty'], $fields['rhythm'], $fields['chords'],
                        $fields['lyrics'], $fields['tablature'], $fields['video_url'],
                        now(), $uuid]);
                if ($hasDuration) {
                    sync_set_song_duration($uuid, $duration);
                }
                sync_attach_files($uuid, $readyFiles);
                journal(null, 'song.republish_replace', 'song', $uuid,
                        ['title' => $title, 'deposit_id' => $depositId]
                        + ($normalizedSequences !== []
                            ? ['normalized_chord_sequences' => $normalizedSequences]
                            : []));
                $action = 'replaced';
            }
            db()->prepare(
                'INSERT INTO partitions_sync_log (direction, started_at, finished_at, item_count)
                 VALUES (?,?,?,?)')
                ->execute(['republication', now(), now(), 1]);
            db()->commit();
        } catch (Throwable $e) {
            if (db()->inTransaction()) {
                db()->rollBack();
            }
            throw $e;
        }
        $after = sync_song_payload($uuid);
        echo json_encode(['ok' => true, 'action' => $action,
            'song_uuid' => $uuid, 'revision' => $after['revision'],
            'owner_member_id' => $after['owner_member_id'],
            'visibility' => $after['visibility'],
            'normalized_chord_sequences' => $normalizedSequences],
            JSON_UNESCAPED_UNICODE);
        exit;
    }

    // Ancienne publication globale depuis l'espace personnel : désactivée
    // définitivement (dissociation finale, 21/12/2026). Le site fait foi
    // pour le contenu ; seules les fiches issues de dépôts traités sont
    // republiées une par une via /api/sync/republish. Aucune écriture ici.
    if ($path === '/api/sync/songs' && $method === 'POST') {
        http_response_code(410);
        echo json_encode([
            'error' => 'publication globale désactivée : utiliser le traitement des dépôts',
            'replacement' => '/api/sync/republish',
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // Récupération des dépôts à relire.
    if ($path === '/api/sync/deposits' && $method === 'GET') {
        $rows = db()->query(
            "SELECT d.id, d.filename, d.file_type, d.size_bytes, d.title, d.author,
                    d.duration_seconds, d.comments, d.config_label,
                    d.deposited_at, d.retrieved_at, d.update_of_song_uuid,
                    d.update_of_deposit_id, d.declared_update, d.visibility,
                    COALESCE(d.member_id, u.member_id) AS owner_member_id,
                    m.display_name AS depositor, m.display_name AS owner_name
               FROM partitions_deposits d
               LEFT JOIN partitions_users u ON u.id = d.user_id
               JOIN partitions_members m ON m.id = COALESCE(d.member_id, u.member_id)
              WHERE d.status = 'a_relire' ORDER BY d.deposited_at")->fetchAll();
        foreach ($rows as &$row) {
            $row['declared_update'] = (bool)$row['declared_update'];
            $row['update_of_deposit_id'] = $row['update_of_deposit_id'] !== null
                ? (int)$row['update_of_deposit_id'] : null;
            // Similaires détectés à cet instant (hors le dépôt lui-même) :
            // l'espace marque « doublon probable » ou « mise à jour de… ».
            $row['owner_member_id'] = $row['owner_member_id'] !== null ? (int)$row['owner_member_id'] : null;
            $row['visibility'] = ($row['visibility'] ?? 'private') === 'public' ? 'public' : 'private';
            $row['similars'] = find_similar_partitions(
                $row['title'], (int)$row['id'], $row['owner_member_id']);
            // Cible de mise à jour supprimée/introuvable : l'espace retombe
            // en fiche indépendante avec mention explicite.
            $row['update_target_missing'] = false;
            $row['update_target_title'] = null;
            if (!empty($row['update_of_song_uuid'])) {
                $st = db()->prepare('SELECT title, deleted_at, owner_member_id, visibility
                                       FROM partitions_songs WHERE uuid = ?');
                $st->execute([$row['update_of_song_uuid']]);
                $song = $st->fetch();
                // Cible devenue privée d'autrui : inaccessible, sans révéler.
                $inaccessible = $song && ($song['visibility'] ?? 'public') === 'private'
                    && (int)($song['owner_member_id'] ?? 0) !== (int)$row['owner_member_id'];
                $row['update_target_missing'] = !$song || !empty($song['deleted_at']) || $inaccessible;
                $row['update_target_title'] = $row['update_target_missing'] ? null : $song['title'];
            } elseif (!empty($row['update_of_deposit_id'])) {
                $st = db()->prepare('SELECT d.title, d.status, COALESCE(d.member_id, u.member_id) AS mid
                                       FROM partitions_deposits d
                                       LEFT JOIN partitions_users u ON u.id = d.user_id
                                      WHERE d.id = ?');
                $st->execute([$row['update_of_deposit_id']]);
                $dep = $st->fetch();
                $row['update_target_missing'] = !$dep || $dep['status'] === 'annule'
                    || (int)($dep['mid'] ?? 0) !== (int)$row['owner_member_id'];
                $row['update_target_title'] = $row['update_target_missing'] ? null : $dep['title'];
            }
        }
        unset($row);
        echo json_encode(['deposits' => $rows], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if (preg_match('#^/api/sync/deposits/(\d+)/file$#', $path, $m) && $method === 'GET') {
        $st = db()->prepare('SELECT * FROM partitions_deposits WHERE id = ?');
        $st->execute([(int)$m[1]]);
        $d = $st->fetch();
        $full = config()['storage_dir'] . '/' . ($d['storage_path'] ?? '');
        if (!$d || $d['status'] === 'annule' || !is_file($full)) {
            http_response_code(404);
            echo json_encode(['error' => 'dépôt introuvable']);
            exit;
        }
        // Première récupération par Muse : datée, idempotente ensuite.
        // Dès cet instant, le déposant ne peut plus annuler son dépôt.
        if (empty($d['retrieved_at'])) {
            db()->prepare('UPDATE partitions_deposits SET retrieved_at = ? WHERE id = ?')
                ->execute([now(), $d['id']]);
            journal(null, 'deposit.retrieved', 'deposit', $d['id'], ['title' => $d['title']]);
        }
        header_remove('Content-Type');
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="' . basename($d['filename']) . '"');
        readfile($full);
        exit;
    }
    // Renvoi du statut après relecture dans Muse.
    if (preg_match('#^/api/sync/deposits/(\d+)/status$#', $path, $m) && $method === 'POST') {
        $status = $json['status'] ?? '';
        if (!in_array($status, ['integre', 'refuse'], true)) {
            http_response_code(422);
            echo json_encode(['error' => 'statut attendu : integre ou refuse']);
            exit;
        }
        $st = db()->prepare('SELECT d.*, u.email FROM partitions_deposits d
                               LEFT JOIN partitions_users u ON u.id = d.user_id WHERE d.id = ?');
        $st->execute([(int)$m[1]]);
        $d = $st->fetch();
        if (!$d) {
            http_response_code(404);
            echo json_encode(['error' => 'dépôt introuvable']);
            exit;
        }
        db()->prepare('UPDATE partitions_deposits SET status = ?, song_uuid = ?, refusal_reason = ?,
                       processed_at = ? WHERE id = ?')
            ->execute([$status, $json['song_uuid'] ?? null, $json['refusal_reason'] ?? null,
                       now(), $d['id']]);
        journal(null, 'deposit.' . $status, 'deposit', $d['id'], ['title' => $d['title']]);
        if (!empty($d['email'])) send_mail($d['email'],
            $status === 'integre' ? 'Votre partition est en ligne' : 'Votre dépôt de partition',
            $status === 'integre'
                ? "« {$d['title']} » a été relue et publiée dans la bibliothèque du groupe.\n"
                : "« {$d['title']} » n'a pas été retenue." . (!empty($json['refusal_reason'])
                    ? "\nMotif : " . $json['refusal_reason'] : '') . "\n");
        echo json_encode(['ok' => true]);
        exit;
    }

    // Ancien miroir de l'espace personnel : désactivé définitivement
    // (dissociation finale, 21/12/2026). Le nouvel espace de traitement
    // lit une fiche précise via GET /api/sync/songs/{uuid} ; aucun flux
    // actif ne dépend du miroir global. Aucune donnée exposée ici.
    if ($path === '/api/sync/mirror' && $method === 'GET') {
        http_response_code(410);
        echo json_encode([
            'error' => 'miroir global désactivé : lire une fiche via /api/sync/songs/{uuid}',
            'replacement' => '/api/sync/songs/{uuid}',
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    http_response_code(404);
    echo json_encode(['error' => 'route API inconnue']);
    exit;
}

http_response_code(404);
layout('Introuvable', '<h1>Page introuvable</h1>', current_user());
