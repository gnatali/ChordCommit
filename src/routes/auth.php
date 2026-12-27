<?php
declare(strict_types=1);

// Routes : connexion, déconnexion, mot de passe oublié et invitation. Inclus par public/index.php.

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
    layout(t('Connexion'), '<h1>' . t('Partitions du groupe') . '</h1>' . $effacer
        . '<p><button type="button" class="primary" id="passkey-login">' . t('Se connecter avec une clé d’accès') . '</button></p>'
        . '<p class="muted" id="passkey-msg" role="status"></p>'
        . '<p class="muted">' . t('ou avec votre mot de passe :') . '</p>'
        . '<form method="post" action="/login" class="auth-form">' . csrf_field()
        . '<label>E-mail <input type="email" name="email" required autocomplete="username webauthn"></label>'
        . '<label>' . t('Mot de passe') . ' <input type="password" name="password" required autocomplete="current-password"></label>'
        . '<div class="form-actions-row"><label class="check bascule"><input type="checkbox" name="remember" value="1" id="remember-check"> ' . t('Rester connecté') . '</label>'
        . '<button class="primary">' . t('Se connecter') . '</button></div></form>'
        . '<p class="lien"><a href="/forgot">' . t('Mot de passe oublié') . '</a></p>'
        . passkey_js()
        . '<script>(function(){var btn=document.getElementById("passkey-login"),msg=document.getElementById("passkey-msg");try{'
        . 'if(!pkSupported()){btn.disabled=true;msg.textContent=T("Clés d’accès non prises en charge par ce navigateur : utilisez votre mot de passe ci-dessous.");return;}'
        . 'btn.addEventListener("click",async function(){btn.disabled=true;msg.textContent=T("Préparation… suivez ensuite les instructions de votre appareil.");'
        . 'try{var opts=await pkPost("/passkeys/login/options",{csrf:' . json_encode(csrf_token()) . '});'
        . 'opts.challenge=pkBuf(opts.challenge);opts.allowCredentials=[];'
        . 'msg.textContent=T("Choisissez votre clé dans la fenêtre de Chrome (sur ordinateur : téléphone / QR code si votre clé est sur votre téléphone)…");'
        . 'var cred=await pkCeremony(function(signal){return navigator.credentials.get({publicKey:opts,signal:signal});});'
        . 'var remember=document.getElementById("remember-check").checked;'
        . 'await pkPost("/passkeys/login",{csrf:' . json_encode(csrf_token()) . ',remember:remember,credential:{'
        . 'id:cred.id,type:cred.type,response:{clientDataJSON:pkB64(cred.response.clientDataJSON),'
        . 'authenticatorData:pkB64(cred.response.authenticatorData),signature:pkB64(cred.response.signature),'
        . 'userHandle:cred.response.userHandle?pkB64(cred.response.userHandle):null}}});'
        . 'location.href="/songs";'
        . '}catch(e){pkReport(' . json_encode(csrf_token()) . ',"login",e);msg.textContent=pkError(e);btn.disabled=false;}});' . '}catch(e){if(msg)msg.textContent=T("Erreur d’initialisation de la clé d’accès (%s).",(e&&e.name)||"Erreur")+" "+T("Rechargez la page, ou utilisez votre mot de passe ci-dessous.");}})();</script>');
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
        exit(t('Trop de tentatives, réessayez dans 15 minutes.'));
    }
    $st = db()->prepare('SELECT * FROM partitions_users WHERE email = ? AND disabled_at IS NULL');
    $st->execute([$email]);
    $user = $st->fetch();
    $ok = $user && password_verify($_POST['password'] ?? '', $user['password_hash']);
    db()->prepare('INSERT INTO partitions_login_attempts (email, ip, attempted_at, success) VALUES (?,?,?,?)')
        ->execute([$email, $_SERVER['REMOTE_ADDR'] ?? '', now(), $ok ? 1 : 0]);
    if (!$ok) {
        flash(t('E-mail ou mot de passe incorrect.'));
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
        flash(t('Retour à votre compte administrateur.'));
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
    layout(t('Mot de passe oublié'), '<h1>' . t('Mot de passe oublié') . '</h1>'
        . '<form method="post" action="/forgot" class="auth-form">' . csrf_field()
        . '<label>E-mail <input type="email" name="email" required></label>'
        . '<button class="primary">' . t('Recevoir un lien') . '</button></form>'
        . '<p class="lien app-only"><a href="/login">' . t('Retour à la connexion') . '</a></p>');
    exit;
}
if ($path === '/forgot' && $method === 'POST') {
    if (is_impersonating()) { http_response_code(403); exit(t('Indisponible en navigation en tant qu’autre musicien.')); }
    csrf_check();
    $email = mb_strtolower(trim($_POST['email'] ?? ''));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        flash(t('E-mail invalide.'));
        redirect('/forgot');
    }
    if (!allow_reset_request($email, $_SERVER['REMOTE_ADDR'] ?? '')) {
        http_response_code(429);
        exit(t('Trop de demandes, réessayez dans une heure. Les liens déjà reçus restent valables 1 heure.'));
    }
    $st = db()->prepare('SELECT * FROM partitions_users WHERE email = ? AND disabled_at IS NULL');
    $st->execute([$email]);
    if ($user = $st->fetch()) {
        $token = issue_password_reset((int)$user['id']);
        in_language(member_language((int)$user['member_id']), fn() => send_mail($email, t('Réinitialisation de votre mot de passe'),
            t("Bonjour,\n\nLien valable 1 heure :") . "\n" . config()['base_url'] . "/reset?token=$token\n"));
    }
    flash(t('Si un compte existe pour cet e-mail, un lien vient d’être envoyé.'));
    redirect('/login');
}
if ($path === '/reset') {
    if (is_impersonating()) { http_response_code(403); exit(t('Indisponible en navigation en tant qu’autre musicien.')); }
    $token = $_GET['token'] ?? ($_POST['token'] ?? '');
    $st = db()->prepare('SELECT * FROM partitions_password_resets
                          WHERE token_hash = ? AND used_at IS NULL AND expires_at >= ?');
    $st->execute([hash('sha256', $token), now()]);
    $reset = $st->fetch();
    if (!$reset) {
        http_response_code(410);
        exit(t('Lien invalide ou expiré.'));
    }
    if ($method === 'GET') {
        layout(t('Nouveau mot de passe'), '<h1>' . t('Nouveau mot de passe') . '</h1>'
            . '<form method="post" action="/reset" class="auth-form">' . csrf_field()
            . '<input type="hidden" name="token" value="' . e($token) . '">'
            . '<label>' . t('Mot de passe (10 caractères min.)') . ' <input type="password" name="password" required minlength="10"></label>'
            . '<button class="primary">' . t('Enregistrer') . '</button></form>');
        exit;
    }
    csrf_check();
    if (mb_strlen($_POST['password'] ?? '') < 10) {
        flash(t('Mot de passe trop court.'));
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
    flash(t('Mot de passe modifié, connectez-vous.'));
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
        exit(t('Invitation invalide ou expirée (7 jours). Demandez-en une nouvelle à l\'administrateur.'));
    }
    language(request_language(member_language((int)$inv['member_id'])));
    if ($method === 'GET') {
        layout(t('Invitation'), '<h1>' . t('Bienvenue') . ' ' . e($inv['display_name']) . ' '
            . hint_html(t('Invitation'),
                t('Créez votre mot de passe pour %s.', $inv['email']))
            . '</h1>'
            . '<form method="post" action="/invite" class="auth-form">' . csrf_field()
            . '<input type="hidden" name="token" value="' . e($token) . '">'
            . '<label>' . t('Mot de passe (10 caractères min.)') . ' <input type="password" name="password" required minlength="10"></label>'
            . '<button class="primary">' . t('Créer mon compte') . '</button></form>');
        exit;
    }
    csrf_check();
    if (mb_strlen($_POST['password'] ?? '') < 10) {
        flash(t('Mot de passe trop court.'));
        redirect('/invite?token=' . urlencode($token));
    }
    $passwordHash = password_hash($_POST['password'], PASSWORD_ARGON2ID);
    db()->prepare('INSERT INTO partitions_users (member_id, email, password_hash, role, created_at)
                   VALUES (?,?,?,?,?)')
        ->execute([$inv['member_id'], $inv['email'], $passwordHash, 'member', now()]);
    $newUserId = (int)db()->lastInsertId();
    save_member_language((int)$inv['member_id'], language()); // celle de la page d'invitation
    db()->prepare('UPDATE partitions_invitations SET accepted_at = ? WHERE id = ?')
        ->execute([now(), $inv['id']]);
    journal($newUserId, 'invitation.accept', 'member', $inv['member_id'], ['email' => $inv['email']]);
    // Connexion directe, puis proposition facultative de créer une clé
    // d'accès tout de suite (jamais bloquant : « Plus tard » mène à l'accueil,
    // la clé reste créable depuis Mon profil).
    open_user_session($newUserId, $passwordHash);
    db()->prepare('UPDATE partitions_users SET last_login_at = ? WHERE id = ?')
        ->execute([now(), $newUserId]);
    flash(t('Compte créé, bienvenue !'));
    redirect('/welcome-passkey');
}
