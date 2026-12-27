<?php
declare(strict_types=1);

// Routes : clés d'accès. Inclus par public/index.php.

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
        json_out(['error' => t('Création de clé indisponible en navigation en tant qu’autre musicien.')], 403);
    }
    json_csrf_check(json_body());
    $exclude = [];
    foreach (passkeys_for_user((int)$user['id']) as $c) {
        $exclude[] = ['id' => $c['credential_id'], 'type' => 'public-key',
                      'transports' => json_decode($c['transports'] ?? '[]', true) ?: []];
    }
    json_out([
        'challenge' => passkey_issue_challenge('register', (int)$user['id']),
        'rp' => ['id' => passkey_rp_id(), 'name' => t('Partitions du groupe')],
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
        json_out(['error' => t('Création de clé indisponible en navigation en tant qu’autre musicien.')], 403);
    }
    $body = json_body();
    json_csrf_check($body);
    try {
        $stored = passkey_consume_challenge('register');
        if (($stored['user_id'] ?? null) !== (int)$user['id']) {
            throw new RuntimeException(t('Défi émis pour un autre compte'));
        }
        $cred = $body['credential'] ?? [];
        $clientData = b64url_decode((string)($cred['response']['clientDataJSON'] ?? ''));
        $attestation = b64url_decode((string)($cred['response']['attestationObject'] ?? ''));
        if ($clientData === null || $attestation === null) {
            throw new RuntimeException(t('Réponse de l’appareil illisible'));
        }
        verify_client_data($clientData, 'webauthn.create', $stored['challenge']);
        [$att] = cbor_decode($attestation);
        if (!is_array($att) || ($att['fmt'] ?? '') !== 'none' || !isset($att['authData'])) {
            throw new RuntimeException(t('Attestation non prise en charge (seule « none » est acceptée)'));
        }
        $parsed = parse_authenticator_data($att['authData']);
        verify_auth_data_common($parsed);
        if ($parsed['credential_id'] === null || $parsed['cose_key'] === null) {
            throw new RuntimeException(t('Clé publique absente de la réponse'));
        }
        $credentialId = b64url_encode($parsed['credential_id']);
        if (($cred['id'] ?? '') !== '' && !hash_equals($credentialId, (string)$cred['id'])) {
            throw new RuntimeException(t('Identifiant de clé incohérent'));
        }
        [$pem, $alg] = cose_key_to_pem($parsed['cose_key']);
        $transports = array_values(array_intersect(
            (array)($cred['response']['transports'] ?? []),
            ['internal', 'hybrid', 'usb', 'nfc', 'ble', 'smart-card']));
        $name = mb_substr(trim((string)($body['name'] ?? '')), 0, 120);
        if ($name === '') {
            $name = t('Clé d’accès du') . ' ' . date('d/m/Y');
        }
        $existing = passkey_by_credential_id($credentialId);
        if ($existing !== null && (int)$existing['user_id'] !== (int)$user['id']) {
            throw new RuntimeException(t('Cette clé appartient déjà à un autre compte'));
        }
        if ($existing !== null && empty($existing['revoked_at'])) {
            throw new RuntimeException(t('Cette clé est déjà enregistrée'));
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
            throw new RuntimeException(t('Réponse de l’appareil illisible'));
        }
        verify_client_data($clientData, 'webauthn.get', $stored['challenge']);
        $parsed = parse_authenticator_data($authData);
        verify_auth_data_common($parsed);
        $row = passkey_by_credential_id($credentialId);
        if ($row === null || !empty($row['revoked_at'])) {
            throw new RuntimeException(t('Clé inconnue ou révoquée. Connectez-vous avec votre mot de passe, puis enregistrez une nouvelle clé dans Mon profil.'));
        }
        $userHandle = $cred['response']['userHandle'] ?? null;
        if ($userHandle !== null && $userHandle !== '') {
            $handle = b64url_decode((string)$userHandle);
            if ($handle === null || !hash_equals(passkey_user_handle((int)$row['user_id']), $handle)) {
                throw new RuntimeException(t('Clé rattachée à un autre compte'));
            }
        }
        $message = $authData . hash('sha256', $clientData, true);
        if (!passkey_verify_signature((int)$row['alg'], $row['public_key_pem'], $message, $signature)) {
            throw new RuntimeException(t('Signature invalide'));
        }
        // Compteur anti-clonage : il ne doit jamais reculer ni stagner
        // (sauf authenticators qui le laissent toujours à 0).
        $newCount = $parsed['sign_count'];
        if (($newCount > 0 || (int)$row['sign_count'] > 0) && $newCount <= (int)$row['sign_count']) {
            journal((int)$row['user_id'], 'passkey.login_failed', 'user', $row['user_id'],
                ['reason' => 'counter_regression', 'name' => $row['name']]);
            throw new RuntimeException(t('Compteur de clé incohérent (clone possible) : connexion refusée, prévenez l\'administrateur.'));
        }
        $st = db()->prepare('SELECT * FROM partitions_users WHERE id = ? AND disabled_at IS NULL');
        $st->execute([$row['user_id']]);
        $user = $st->fetch();
        if (!$user) {
            journal((int)$row['user_id'], 'passkey.login_failed', 'user', $row['user_id'],
                ['reason' => 'account_disabled', 'name' => $row['name']]);
            throw new RuntimeException(t('Compte désactivé : connexion refusée.'));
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
        exit(t('Gestion des clés indisponible en navigation en tant qu’autre musicien.'));
    }
    csrf_check();
    $st = db()->prepare('SELECT * FROM partitions_passkey_credentials WHERE id = ? AND user_id = ?');
    $st->execute([(int)$m[1], $user['id']]);
    $cred = $st->fetch();
    if ($cred) {
        if ($m[2] === 'revoke') {
            revoke_passkey($cred, (int)$user['id']);
            flash(t('Clé « %s » révoquée.', $cred['name']));
        } else {
            $name = mb_substr(trim($_POST['name'] ?? ''), 0, 120);
            if ($name !== '') {
                db()->prepare('UPDATE partitions_passkey_credentials SET name = ? WHERE id = ?')
                    ->execute([$name, $cred['id']]);
                flash(t('Clé renommée.'));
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
        flash(t('Clé du membre révoquée.'));
    }
    redirect('/admin/members/' . $member['id'] . '/edit');
}


// Étape facultative après activation du compte : créer sa clé d'accès.
if ($path === '/welcome-passkey' && $method === 'GET') {
    $user = require_login();
    if (passkeys_for_user((int)$user['id']) !== []) {
        redirect('/songs'); // déjà une clé : rien à proposer
    }
    $body = '<h1>' . t('Crée ta clé d’accès pour te connecter sans mot de passe') . ' '
        . hint_html(t('Clé d’accès'),
            t('Avec une clé d’accès, tu te connecteras ensuite d’un toucher (empreinte ou code de ton téléphone), sans e-mail ni mot de passe à retenir. Ton mot de passe reste valable en secours, et tu pourras toujours créer ta clé plus tard depuis Mon profil.'))
        . '</h1>'
        . '<p><label class="field-medium">' . t('Nom de la clé') . ' <input id="passkey-name" maxlength="120" value="' . t('Mon téléphone') . '"></label></p>'
        . '<p><button type="button" class="primary" id="passkey-add">' . t('Créer ma clé d’accès') . '</button> '
        . '<a class="button" href="/songs">' . t('Plus tard') . '</a></p>'
        . '<p class="muted" id="passkey-msg" role="status"></p>'
        . passkey_js()
        . '<script>(function(){var btn=document.getElementById("passkey-add"),msg=document.getElementById("passkey-msg");try{'
        . 'if(!pkSupported()){btn.disabled=true;msg.textContent=T("Ce navigateur ne prend pas en charge les clés d’accès : clique sur « Plus tard », tu pourras la créer depuis Mon profil sur ton téléphone.");return;}'
        . 'btn.addEventListener("click",async function(){btn.disabled=true;msg.textContent=T("Préparation… suivez ensuite les instructions de votre appareil.");'
        . 'try{var name=document.getElementById("passkey-name").value.trim();'
        . 'var cred=await pkCreate(' . json_encode(csrf_token()) . ',msg);'
        . 'await pkPost("/passkeys/register",{csrf:' . json_encode(csrf_token()) . ',name:name,credential:{'
        . 'id:cred.id,type:cred.type,response:{clientDataJSON:pkB64(cred.response.clientDataJSON),'
        . 'attestationObject:pkB64(cred.response.attestationObject),'
        . 'transports:(cred.response.getTransports?cred.response.getTransports():[])}}});'
        . 'msg.textContent=T("Clé créée ! À la prochaine connexion, touche « Se connecter avec une clé d’accès ».");'
        . 'setTimeout(function(){location.href="/songs";},1200);'
        . '}catch(e){pkReport(' . json_encode(csrf_token()) . ',"register",e);msg.textContent=pkError(e)+" "+T("Tu peux aussi cliquer sur « Plus tard ».");btn.disabled=false;}});' . '}catch(e){if(msg)msg.textContent=T("Erreur d’initialisation de la clé d’accès (%s).",(e&&e.name)||"Erreur")+" "+T("Clique sur « Plus tard », tu pourras la créer depuis Mon profil.");}})();</script>';
    layout(t('Bienvenue'), $body, $user, ['modale' => true, 'classe' => 'bienvenue']);
    exit;
}
