<?php
declare(strict_types=1);

// Clés d'accès : script navigateur et blocs HTML (cryptographie : webauthn.php).

// ---------- Clés d'accès (passkeys) : présentation + endpoints JSON ----------

/** Script navigateur commun : base64url, appels JSON, messages en français. */
function passkey_js(): string
{
    return '<script>(function(){'
      // Bug 20/12/2026 23:47 : pkSupported était appelé sans être défini,
      // le ReferenceError tuait le script avant l'attachement du clic
      // (« il ne se passe rien quand je clique »). Définition en premier.
      . 'window.pkSupported=function(){return !!window.PublicKeyCredential&&!!(navigator.credentials&&navigator.credentials.create&&navigator.credentials.get);};'
      . 'window.pkB64=function(buf){var b=new Uint8Array(buf),s="";for(var i=0;i<b.length;i++)s+=String.fromCharCode(b[i]);return btoa(s).replace(/\+/g,"-").replace(/\//g,"_").replace(/=+$/,"");};'
      . 'window.pkBuf=function(s){s=s.replace(/-/g,"+").replace(/_/g,"/");while(s.length%4)s+="=";var bin=atob(s),b=new Uint8Array(bin.length);for(var i=0;i<bin.length;i++)b[i]=bin.charCodeAt(i);return b.buffer;};'
      // 22/12/2026 : Chrome desktop, « Préparation… » bloqué sans erreur ni
      // journal — la cérémonie restait en attente dans le navigateur (seule
      // clé active : Pixel hybrid/internal, aucune clé locale sur l'ordinateur,
      // extension gestionnaire de mots de passe présente). Plus jamais
      // d'attente infinie : fetch borné à 15 s, cérémonie bornée par
      // AbortController à 65 s (options timeout 60 s), message exact ensuite.
      . 'window.pkPost=async function(url,body){var ctl=new AbortController();var t=setTimeout(function(){ctl.abort();},15000);try{var r=await fetch(url,{method:"POST",headers:{"Content-Type":"application/json"},body:JSON.stringify(body),signal:ctl.signal});}catch(e){if(e&&e.name==="AbortError"){var te=new Error(T("Le serveur ne répond pas (délai de 15 secondes dépassé)."));te.name="TimeoutError";throw te;}throw e;}finally{clearTimeout(t);}var d=await r.json().catch(function(){return{};});if(!r.ok)throw new Error(d.error||T("Erreur du serveur, réessayez."));return d;};'
      . 'window.pkCeremony=async function(fn){var ctl=new AbortController();var t=setTimeout(function(){ctl.abort();},65000);try{return await fn(ctl.signal);}catch(e){if(ctl.signal.aborted){var te=new Error(T("Aucune réponse de l’appareil après 65 secondes : aucune clé n’a été proposée ou la fenêtre de choix ne s’est pas affichée."));te.name="TimeoutError";throw te;}throw e;}finally{clearTimeout(t);}};'
      . 'window.pkError=function(e){var n=(e&&e.name)||"Erreur";var m=String((e&&e.message)||"");'
      // 20/12/2026 23:58 : journal passkey.client_error, message Chrome exact
      // « WebAuthn is not supported on sites with TLS certificate errors. »
      // alors que le certificat servi est valide (SSL Labs A-, IPv4+IPv6) :
      // Chrome a mémorisé un avertissement de certificat contourné (premier
      // accès avant l'émission du certificat) et bloque WebAuthn. Le message
      // doit guider vers la purge de cet état, pas vers l'appareil.
      . 'if(m.indexOf("TLS certificate")>=0)return T("Chrome considère le certificat de ce site comme invalide et bloque les clés d’accès, alors que le certificat est valide. Fermez complètement Chrome puis rouvrez-le ; si cela persiste, effacez les données du site (cadenas dans la barre d’adresse, puis effacer les données) et vérifiez que la date et l’heure du téléphone sont en automatique. Réessayez ensuite, ou connectez-vous avec votre mot de passe.");'
      . 'if(n==="TimeoutError")return m+" (TimeoutError) "+T("Sur un ordinateur, votre clé peut n’exister que sur votre téléphone : choisissez l’option téléphone / QR code si Chrome la propose, vérifiez que le téléphone est déverrouillé et proche, et désactivez temporairement l’extension de gestionnaire de mots de passe si elle intercepte la fenêtre. Sinon connectez-vous avec votre mot de passe, puis créez aussi une clé pour cet ordinateur dans Mon profil.");'
      . 'if(n==="NotAllowedError")return T("L’appareil a refusé ou annulé la clé d’accès (NotAllowedError), ou aucune clé n’est disponible sur cet appareil. Sur un ordinateur, choisissez l’option téléphone / QR code si Chrome la propose ; désactivez temporairement l’extension de gestionnaire de mots de passe si elle intercepte la fenêtre. Sinon connectez-vous avec votre mot de passe, puis créez aussi une clé pour cet ordinateur dans Mon profil.");'
      . 'if(n==="InvalidStateError")return T("Cette clé est déjà enregistrée sur cet appareil (InvalidStateError).");'
      . 'if(n==="NotSupportedError"||n==="ConstraintError")return T("Ce navigateur ou cet appareil ne prend pas en charge ce type de clé d’accès (%s). Utilisez votre mot de passe.",n);'
      . 'if(n==="SecurityError")return T("Contexte non sécurisé pour les clés d’accès (SecurityError) : ouvrez le site en HTTPS directement dans Chrome.");'
      . 'if(n==="AbortError")return T("Opération interrompue (AbortError). Réessayez, ou connectez-vous avec votre mot de passe.");'
      . 'return ((e&&e.message)||T("Échec de la clé d’accès."))+" ("+n+") "+T("Utilisez votre mot de passe.");};'
      . 'window.pkReport=function(csrf,context,e){try{fetch("/passkeys/client-error",{method:"POST",headers:{"Content-Type":"application/json"},keepalive:true,body:JSON.stringify({csrf:csrf,context:context,name:(e&&e.name)||"Erreur",message:String((e&&e.message)||"").slice(0,200)})});}catch(_){}};'
      // Création avec repli Android : si le premier essai (residentKey required)
      // est refusé par l'appareil (NotAllowedError générique fréquent en
      // navigateur intégré / Credential Manager), second essai en mode
      // compatible : residentKey preferred, authenticator de l'appareil.
      . 'window.pkCreate=async function(csrf,msg){var attempt=async function(level){'
      . 'var opts=await pkPost("/passkeys/register/options",{csrf:csrf});'
      . 'opts.challenge=pkBuf(opts.challenge);opts.user.id=pkBuf(opts.user.id);'
      . 'opts.excludeCredentials=(opts.excludeCredentials||[]).map(function(c){return{id:pkBuf(c.id),type:c.type,transports:c.transports};});'
      . 'if(level===1){opts.authenticatorSelection={residentKey:"preferred",requireResidentKey:false,userVerification:"preferred",authenticatorAttachment:"platform"};opts.hints=["client-device"];}' 
      // 3e niveau ultra-minimal : ES256 seul, aucun attachment ni hint.
      . 'if(level===2){opts.pubKeyCredParams=[{type:"public-key",alg:-7}];opts.authenticatorSelection={residentKey:"preferred",requireResidentKey:false,userVerification:"preferred"};delete opts.hints;}'
      . 'if(msg)msg.textContent=T("Choisissez ou créez votre clé dans la fenêtre de l’appareil…");return await pkCeremony(function(signal){return navigator.credentials.create({publicKey:opts,signal:signal});});};'
      . 'var retryable=function(e){return e&&(e.name==="NotAllowedError"||e.name==="NotSupportedError"||e.name==="ConstraintError")&&String(e.message||"").indexOf("TLS certificate")<0;};'
      . 'try{return await attempt(0);}catch(e){'
      . 'if(!retryable(e))throw e;'
      . 'pkReport(csrf,"register-first",e);'
      . 'if(msg)msg.textContent=T("Premier essai refusé par l’appareil, nouvel essai en mode compatible…");'
      . 'try{return await attempt(1);}catch(e2){'
      . 'if(!retryable(e2))throw e2;'
      . 'pkReport(csrf,"register-second",e2);'
      . 'if(msg)msg.textContent=T("Deuxième essai refusé, dernier essai en mode minimal…");'
      . 'return await attempt(2);}}};'
      . '})();</script>';
}

/** « 26/12/2026 à 21:30 ». */
function date_time_text(string $date): string
{
    $ts = (int)strtotime($date);
    return date('d/m/Y', $ts) . ' ' . t('à') . ' ' . date('H:i', $ts);
}

/** Date courte française pour les cartes de clés (jamais le format ISO). */
function passkey_date_fr(?string $dt, bool $withTime = false): string
{
    if (!$dt) {
        return '';
    }
    $ts = strtotime($dt);
    if ($ts === false) {
        return $dt;
    }
    return date('d/m/Y', $ts) . ($withTime ? ' ' . t('à') . ' ' . date('H:i', $ts) : '');
}

/**
 * Carte compacte d'une clé d'accès, commune au profil et à la fiche membre
 * admin. Le renommage (profil seulement) est replié dans un <details> :
 * aucun champ permanent, et tout fonctionne sans JavaScript.
 */
function passkey_card_html(array $c, string $revokeAction, string $revokeConfirm,
                           ?string $renameAction = null, string $cancelHref = '/profile'): string
{
    $keySvg = '<svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor"'
      . ' stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
      . '<circle cx="7.5" cy="15.5" r="4.5"/><path d="m11 12 9.5-9.5"/><path d="m15.5 7.5 3 3"/></svg>';
    $pencilSvg = '<svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor"'
      . ' stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
      . '<path d="M17 3a2.8 2.8 0 1 1 4 4L7.5 20.5 2 22l1.5-5.5Z"/></svg>';
    $meta = t('Créée le') . ' ' . passkey_date_fr($c['created_at'] ?? null)
      . (!empty($c['last_used_at'])
          ? ' · ' . t('dernier usage le') . ' ' . passkey_date_fr($c['last_used_at'], true)
          : ' · ' . t('jamais utilisée'));
    $html = '<article class="passkey-card">'
      . '<div class="passkey-card-head"><span class="passkey-icon">' . $keySvg . '</span>'
      . '<div class="passkey-card-main"><strong class="passkey-name">' . e($c['name']) . '</strong>'
      . '<span class="passkey-meta muted">' . e($meta) . '</span></div>'
      . '<form method="post" action="' . e($revokeAction) . '" class="passkey-revoke"'
      . app_confirm_attr($revokeConfirm) . '>'
      . csrf_field() . '<button class="passkey-revoke-btn">' . t('Révoquer') . '</button></form></div>';
    if ($renameAction !== null) {
        $html .= '<details class="passkey-rename"><summary>' . $pencilSvg . ' ' . t('Renommer') . '</summary>'
          . '<form method="post" action="' . e($renameAction) . '" class="passkey-rename-form">'
          . csrf_field()
          . '<input name="name" value="' . e($c['name']) . '" maxlength="120" required aria-label="' . t('Nom de la clé') . '">'
          . '<button class="primary">' . t('Valider') . '</button>'
          . '<a class="button" href="' . e($cancelHref) . '">' . t('Annuler') . '</a>'
          . '</form></details>';
    }
    return $html . '</article>';
}

/** Section « Mes clés d'accès » du profil (enregistrement, liste, révocation). */
function passkeys_profile_html(array $user): string
{
    if (!empty($user['impersonating'])) {
        return '<h2>' . t('Mes clés d’accès') . ' '
          . hint_html(t('Mes clés d’accès'),
              t('Gestion des clés d’accès indisponible pendant une navigation en tant qu’autre musicien : seul le membre peut créer, renommer ou révoquer ses clés, depuis son propre compte.'))
          . '</h2>';
    }
    $html = '<h2>' . t('Mes clés d’accès') . ' '
      . hint_html(t('Mes clés d’accès'),
          t('Connectez-vous sans mot de passe ni e-mail, avec l’empreinte ou le code de votre téléphone (ou Windows Hello). La clé privée reste sur votre appareil. Le mot de passe reste valable en secours.'))
      . '</h2>';
    $creds = passkeys_for_user((int)$user['id']);
    if ($creds === []) {
        $html .= '<p class="muted">' . t('Aucune clé enregistrée pour le moment.') . '</p>';
    }
    foreach ($creds as $c) {
        $html .= passkey_card_html(
            $c,
            '/profile/passkeys/' . (int)$c['id'] . '/revoke',
            t('Révoquer cette clé ? Elle ne permettra plus de se connecter.'),
            '/profile/passkeys/' . (int)$c['id'] . '/rename',
            '/profile'
        );
    }
    $html .= '<div class="passkey-add"><h3>' . t('Ajouter une clé') . '</h3>'
      . '<p><label class="field-medium">' . t('Nom de la nouvelle clé') . ' <input id="passkey-name" maxlength="120" placeholder="' . t('Ex. Mon téléphone') . '"></label></p>'
      . '<p><button type="button" class="primary" id="passkey-add">' . t('Ajouter une clé d’accès') . '</button></p>'
      . '<p class="muted" id="passkey-msg" role="status"></p></div>'
      . passkey_js()
      . '<script>(function(){var btn=document.getElementById("passkey-add"),msg=document.getElementById("passkey-msg");try{'
      . 'if(!pkSupported()){btn.disabled=true;msg.textContent=T("Ce navigateur ne prend pas en charge les clés d’accès. Essayez sur votre téléphone ou un navigateur récent.");return;}'
      . 'btn.addEventListener("click",async function(){btn.disabled=true;msg.textContent=T("Préparation… suivez ensuite les instructions de votre appareil.");'
      . 'try{var name=document.getElementById("passkey-name").value.trim();'
      . 'var cred=await pkCreate(' . json_encode(csrf_token()) . ',msg);'
      . 'await pkPost("/passkeys/register",{csrf:' . json_encode(csrf_token()) . ',name:name,credential:{'
      . 'id:cred.id,type:cred.type,response:{clientDataJSON:pkB64(cred.response.clientDataJSON),'
      . 'attestationObject:pkB64(cred.response.attestationObject),'
      . 'transports:(cred.response.getTransports?cred.response.getTransports():[])}}});'
      . 'msg.textContent=T("Clé enregistrée. Rechargement…");location.reload();'
      . '}catch(e){pkReport(' . json_encode(csrf_token()) . ',"register",e);msg.textContent=pkError(e);btn.disabled=false;}});' . '}catch(e){if(msg)msg.textContent=T("Erreur d’initialisation de la clé d’accès (%s).",(e&&e.name)||"Erreur")+" "+T("Rechargez la page, ou utilisez votre mot de passe.");}})();</script>';
    return $html;
}

/** Liste admin des clés d'un membre : révocation seulement, jamais création. */
function passkeys_admin_html(array $member, array $admin): string
{
    if (empty($member['user_id'])) {
        return '';
    }
    $creds = passkeys_for_user((int)$member['user_id']);
    $html = '<h2>' . t('Clés d’accès du membre') . '</h2>';
    if ($creds === []) {
        return '<h2>' . t('Clés d’accès du membre') . ' '
            . hint_html(t('Clés d’accès du membre'),
                t('Seul le membre peut en créer, depuis Mon profil.'))
            . '</h2><p class="muted">' . t('Aucune clé enregistrée.') . '</p>';
    }
    foreach ($creds as $c) {
        $html .= passkey_card_html(
            $c,
            '/admin/members/' . (int)$member['id'] . '/passkeys/' . (int)$c['id'] . '/revoke',
            t('Révoquer la clé de ce membre ?')
        );
    }
    return $html;
}
