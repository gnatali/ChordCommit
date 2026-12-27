<?php
declare(strict_types=1);

// Routes : administration. Inclus par public/index.php.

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
            ? '<span class="badge">' . t('compte') . ' ' . e($mm['role'] === 'admin' ? 'admin' : t('membre')) . '</span>'
              . ($mm['disabled_at'] ? ' <span class="badge danger">' . t('désactivé') . '</span>' : '')
            : '<span class="badge">' . t('sans compte') . '</span>';
        if (!$mm['active']) {
            $badges .= ' <span class="badge danger">' . t('inactif') . '</span>';
        }
        $rows .= '<li class="member-row" data-cherche="' . e($mm['display_name'] . ' ' . instruments_text($mm['instruments'])) . '">'
            . app_row_html(avatar_html($mm, 'md'), $mm['display_name'], instruments_text($mm['instruments']), '<span class="f">'
                . (!$mm['active'] ? t('Inactif') : (!$mm['user_id'] ? t('Sans compte') : ($mm['disabled_at'] ? t('Désactivé')
                    : ($mm['role'] === 'admin' ? 'Admin' : '')))) . '</span>' . app_icon('suite'),
                '/admin/members/' . (int)$mm['id'] . '/edit')
            . '<div class="hors-app"><div class="member-head">' . avatar_html($mm, 'md')
            . '<strong>' . e($mm['display_name']) . '</strong> '
            . $badges . '</div>'
            . '<div class="muted">' . e(instruments_text($mm['instruments']))
            . ($mm['email'] ? ' · ' . e($mm['email']) : '')
            . ($mm['last_login_at'] ? ' · ' . t('dernière connexion') . ' ' . e($mm['last_login_at']) : '')
            . '</div>'
            . '<div class="actions compact">'
            . '<a class="button small" href="/admin/members/' . (int)$mm['id'] . '/edit">' . t('Éditer') . '</a>'
            . ($mm['user_id']
                ? '<form method="post" action="/admin/users/' . (int)$mm['user_id'] . '/toggle" class="inline">'
                  . csrf_field() . '<button class="small">' . ($mm['disabled_at'] ? t('Réactiver') : t('Désactiver')) . '</button></form>'
                : '<form method="post" action="/admin/members/' . (int)$mm['id'] . '/invite" class="inline invite-inline">'
                  . csrf_field() . '<input type="email" name="email" placeholder="e-mail" required>'
                  . '<button class="small">' . t('Inviter') . '</button></form>')
            . '</div></div></li>';
    }
    $inv = db()->query('SELECT i.*, m.display_name FROM partitions_invitations i
                          JOIN partitions_members m ON m.id = i.member_id
                         ORDER BY i.created_at DESC LIMIT 20')->fetchAll();
    $invRows = '';
    foreach ($inv as $i) {
        $state = $i['accepted_at'] ? t('acceptée')
            : (!empty($i['revoked_at']) ? t('révoquée')
            : ($i['expires_at'] < now() ? t('expirée') : t('en attente')));
        $open = $state === t('en attente');
        $menu = !$open && $state !== t('expirée') ? '' : app_menu_button('invitation-' . (int)$i['id'], t('Invitation de') . ' ' . $i['display_name'], [
            ['icone' => 'mail', 'nom' => t('Renvoyer'), 'sous' => t('Un nouveau lien, l’ancien ne marche plus'),
             'post' => '/admin/invitations/' . (int)$i['id'] . '/resend'],
            $open ? ['icone' => 'croix', 'nom' => t('Révoquer'), 'danger' => true,
             'post' => '/admin/invitations/' . (int)$i['id'] . '/revoke'] : null,
        ], t('Actions pour l’invitation de') . ' ' . $i['display_name']);
        $invRows .= '<li class="member-row">' . app_row_html(app_badge_icon('mail'), $i['display_name'], $i['email'] . ' · ' . $state, $menu)
                  . '<div class="hors-app"><div class="member-head">' . e($i['display_name'])
                  . ' <span class="badge">' . $state . '</span></div>'
                  . '<div class="muted">' . e($i['email']) . ' · ' . t('expire') . ' ' . e($i['expires_at']) . '</div>';
        if ($state === t('en attente') || $state === t('expirée')) {
            $invRows .= '<div class="actions compact">'
                . '<form method="post" action="/admin/invitations/' . (int)$i['id'] . '/resend" class="inline">'
                . csrf_field() . '<button class="small">' . t('Renvoyer') . '</button></form>';
            if ($state === t('en attente')) {
                $invRows .= '<form method="post" action="/admin/invitations/' . (int)$i['id'] . '/revoke" class="inline">'
                    . csrf_field() . '<button class="small">' . t('Révoquer') . '</button></form>';
            }
            $invRows .= '</div>';
        }
        $invRows .= '</div></li>';
    }
    $variantBubbles = '';
    foreach (variant_catalogue() as $opt) {
        $st = db()->prepare('SELECT (SELECT COUNT(*) FROM partitions_song_member_configs WHERE config_option_id = ?)
                                   + (SELECT COUNT(*) FROM partitions_set_item_configs WHERE config_option_id = ?)
                                   + (SELECT COUNT(*) FROM partitions_member_variants WHERE config_option_id = ?) AS c');
        $st->execute([$opt['id'], $opt['id'], $opt['id']]);
        $used = (int)$st->fetch()['c'];
        $color = e($opt['color'] ?: '#444');
        $variantBubbles .= '<span class="variant-bubble' . variant_text_class($opt['color']) . '" data-variant-label="' . e($opt['label'])
            . '" data-variant-usages="' . $used . '" style="background:' . $color . '">'
            . '<button type="button" class="variant-bubble-name" data-variant-edit'
            . ' data-variant-id="' . (int)$opt['id'] . '" data-variant-label="' . e($opt['label'])
            . '" data-variant-color="' . $color . '" data-variant-usages="' . $used
            . '" title="' . t('Modifier « %s »', e($opt['label'])) . '">' . e($opt['label']) . '</button>'
            . '<span class="variant-bubble-usages">(' . $used . ')</span>'
            . '<form method="post" action="/admin/variants/' . (int)$opt['id'] . '/delete" class="inline variant-delete-form"'
            . ' data-confirm="' . t('Supprimer « %s » ?', e($opt['label'])) . '"'
            . ' onsubmit="return confirm(this.dataset.confirm)">' . csrf_field()
            . '<button class="variant-bubble-x" aria-label="' . t('Supprimer') . ' ' . e($opt['label']) . '"'
            . ($used > 0
                ? ' disabled title="' . t('Utilisée %s fois : suppression impossible', $used) . '"'
                : ' title="' . t('Supprimer « %s »', e($opt['label'])) . '"')
            . '>×</button></form></span>';
    }
    $variantSection = '<p class="muted app-only">' . t('Touchez une variante pour changer son nom ou sa couleur.') . '</p><h2 class="hors-app">' . t('Variantes de jeu') . ' '
        . hint_html(t('Variantes de jeu'),
            t('Liste globale du groupe, par ordre alphabétique : guitare Normal, Slide, 12 Cordes, Cajon, Shake… Chaque membre coche les siennes dans son profil ; seules les cochées lui sont proposées sur les partitions et dans les sets. Cliquer un nom pour modifier le libellé ou la couleur ; renommer change le libellé partout. Le × supprime uniquement une variante sans aucun usage.'))
        . '</h2><div class="variant-bubbles">' . $variantBubbles . '</div>'
        . '<form method="post" action="/admin/variants" class="config-row variant-add-row">' . csrf_field()
        . '<input name="label" required placeholder="' . t('Nouvelle variante (ex. Slide, Cajon)') . '" aria-label="' . t('Nouvelle variante') . '">'
        . '<input type="color" name="color" value="#3a5f2a" aria-label="' . t('Couleur') . '">'
        . '<button class="small">' . t('Ajouter') . '</button></form>'
        . '<dialog id="variant-edit-dialog" class="variant-dialog" aria-labelledby="variant-edit-title">'
        . '<form method="post" id="variant-edit-form">' . csrf_field()
        . '<h3 id="variant-edit-title">' . t('Modifier la variante') . '</h3>'
        . '<label for="variant-edit-label">' . t('Nom') . '</label>'
        . '<input id="variant-edit-label" name="label" required>'
        . '<label for="variant-edit-color">' . t('Couleur') . '</label>'
        . '<input id="variant-edit-color" type="color" name="color">'
        . '<div class="variant-preview"><span class="variant-bubble" id="variant-edit-preview">'
        . '<span class="variant-bubble-name" id="variant-edit-preview-name"></span>'
        . '<span class="variant-bubble-usages" id="variant-edit-preview-usages"></span>'
        . '<span class="variant-bubble-x" aria-hidden="true">×</span></span></div>'
        . '<div class="variant-dialog-actions">'
        . '<button type="button" id="variant-edit-cancel">' . t('Annuler') . '</button>'
        . '<button class="primary">' . t('Enregistrer') . '</button></div></form></dialog>'
        . '<script>(function(){'
        . 'var d=document.getElementById("variant-edit-dialog"),f=document.getElementById("variant-edit-form"),'
        . 'label=document.getElementById("variant-edit-label"),color=document.getElementById("variant-edit-color"),'
        . 'preview=document.getElementById("variant-edit-preview"),previewName=document.getElementById("variant-edit-preview-name"),'
        . 'previewUsages=document.getElementById("variant-edit-preview-usages");'
        // Même calcul que variant_text_class().
        . 'function clair(hex){var l=[1,3,5].map(function(i){var c=parseInt(hex.substr(i,2),16)/255;'
        . 'return c<=0.04045?c/12.92:Math.pow((c+0.055)/1.055,2.4);});'
        . 'return 0.2126*l[0]+0.7152*l[1]+0.0722*l[2]>0.179;}'
        . 'function refresh(){preview.style.background=color.value;'
        . 'preview.classList.toggle("fond-clair",clair(color.value));'
        . 'previewName.textContent=label.value.trim()||T("Sans nom");}'
        . 'document.querySelectorAll("[data-variant-edit]").forEach(function(b){'
        . 'b.addEventListener("click",function(){'
        . 'f.action="/admin/variants/"+b.dataset.variantId+"/edit";'
        . 'label.value=b.dataset.variantLabel;color.value=b.dataset.variantColor;'
        . 'previewUsages.textContent="("+b.dataset.variantUsages+")";refresh();'
        . 'if(d.showModal)d.showModal();else d.setAttribute("open","");label.select();});});'
        . 'label.addEventListener("input",refresh);color.addEventListener("input",refresh);'
        . 'document.getElementById("variant-edit-cancel").addEventListener("click",function(){d.close();});'
        . '})();</script>';
    layout(t('Administration'), '<h1 class="app-only">' . t('Gestion') . '</h1><h1 class="hors-app">' . t('Membres du groupe') . '</h1>'
        . app_segments_html(['partie-membres' => t('Membres'), 'partie-variantes' => t('Variantes'), 'partie-invitations' => t('Invitations')],
            t('Partie de la gestion'))
        . '<div id="partie-membres">'
        . ($q !== '' ? '' : '<label class="cherche app-only">' . app_icon('loupe')
            . '<input type="search" data-filtre="#membres" placeholder="' . t('Nom ou instrument') . '" aria-label="' . t('Rechercher un membre') . '"></label>')
        . '<form method="get" action="/admin" class="transpose hors-app"><label for="q">' . t('Rechercher') . '</label>'
        . '<input id="q" name="q" value="' . e($q) . '" placeholder="' . t('Nom…') . '">'
        . '<button>' . t('Filtrer') . '</button>'
        . ($q !== '' ? '<a class="button" href="/admin">' . t('Tout afficher') . '</a>' : '') . '</form>'
        . '<ul class="songs" id="membres">' . ($rows ?: '<li class="muted">' . t('Aucun membre ne correspond.') . '</li>') . '</ul>'
        . app_fab_html(t('Ajouter un membre'), '#panneau-ajout', 'data-panneau="panneau-ajout"') . '</div>'
        . '<div id="partie-variantes" class="partie-cachee">' . $variantSection . '</div>'
        . app_panel_html('panneau-ajout', t('Ajouter un membre'), '<h2>' . t('Ajouter un membre (avec ou sans compte)') . ' '
        . hint_html(t('Ajouter un membre'),
            t('Un membre sans compte apparaît dans les annotations et les sets, sans pouvoir se connecter. L’invitation, quand vous la lancerez, se rattachera à sa fiche.'))
        . '</h2>'
        . '<form method="post" action="/admin/members">' . csrf_field()
        . '<label class="field-medium">' . t('Nom affiché') . ' <input name="display_name" required></label>'
        . '<label class="field-medium">' . t('Langue') . ' ' . language_select_html(language()) . '</label>'
        . instruments_fields('')
        . '<button>' . t('Ajouter le membre') . '</button></form>')
        . '<div id="partie-invitations" class="partie-cachee"><h2 class="hors-app">' . t('Invitations récentes') . '</h2><ul class="songs">'
        . ($invRows ?: '<li class="muted">' . t('Aucune.') . '</li>') . '</ul></div>',
        $user, ['titre' => t('Gestion'), 'actions' => app_icon_button('horloge', t('Journal'), '/journal')]);
    exit;
}
if ($path === '/admin/members' && $method === 'POST') {
    $user = require_admin();
    csrf_check();
    $name = trim($_POST['display_name'] ?? '');
    if ($name === '') {
        flash(t('Nom affiché obligatoire.'));
        redirect('/admin');
    }
    db()->prepare('INSERT INTO partitions_members (display_name, instruments, active, created_at) VALUES (?,?,1,?)')
        ->execute([$name, instruments_from_post(), now()]);
    $memberId = (int)db()->lastInsertId();
    save_member_language($memberId, language_or_null($_POST['language'] ?? null) ?? 'fr');
    journal((int)$user['id'], 'member.create', 'member', $memberId, ['name' => $name]);
    flash(t('Membre ajouté.'));
    redirect('/admin');
}
if (preg_match('#^/admin/members/(\d+)/impersonate$#', $path, $m) && $method === 'POST') {
    // require_admin refuse déjà pendant une impersonation (rôle membre) :
    // pas d'impersonation en chaîne.
    $admin = require_admin();
    csrf_check();
    $member = member_or_404((int)$m[1]);
    if ((int)$member['id'] === (int)$admin['member_id']) {
        flash(t('C’est déjà votre compte.'));
        redirect('/admin/members/' . $member['id'] . '/edit');
    }
    if (empty($member['active']) || !empty($member['disabled_at'])) {
        flash(t('Navigation en tant que %s refusée : membre inactif ou compte désactivé.', $member['display_name']));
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
    flash(t('Vous naviguez en tant que %s. « Sortir (retour admin) » vous ramène à votre compte.', $member['display_name']));
    redirect('/songs');
}
if (preg_match('#^/admin/members/(\d+)/edit$#', $path, $m) && $method === 'GET') {
    $user = require_admin();
    $member = member_or_404((int)$m[1]);
    $url = '/admin/members/' . (int)$member['id'];
    $language = member_language((int)$member['id']);
    $body = '<p class="hors-app"><a href="/admin">' . t('← Membres') . '</a></p><h1>' . t('Éditer') . ' ' . e($member['display_name']) . '</h1>'
        . app_identity_html($member, $member['user_id'] ? (string)$member['email'] : t('Sans compte'));
    // Navigation en tant que ce musicien (compte ou non) : tout le site
    // bascule à ses droits, « Sortir (retour admin) » ramène ici.
    if ((int)$member['id'] === (int)$user['member_id']) {
        $body .= '<p class="muted">' . t('C’est votre propre fiche.') . '</p>';
    } elseif (empty($member['active']) || !empty($member['disabled_at'])) {
        $body .= '<p class="muted">' . t('Navigation en tant que %s indisponible : membre inactif ou compte désactivé.', e($member['display_name'])) . '</p>';
    } else {
        // Nom libre du membre : jamais dans du JavaScript, l'échappement
        // HTML n'y protège pas. Il passe par data-confirm.
        $confirm = t('Naviguer sur tout le site en tant que %s, avec ses seuls droits de musicien ? Le bouton', $member['display_name']) . ' ';
        $body .= app_settings_html('', [['icone' => 'oeil', 'nom' => t('Naviguer en tant que') . ' ' . $member['display_name'],
                'post' => $url . '/impersonate', 'confirm' => $confirm . t('Quitter vous ramènera à votre compte admin.')]])
               . '<form method="post" class="hors-app" action="' . $url . '/impersonate"'
               . app_confirm_attr($confirm . t('Sortir vous ramènera à votre compte admin.')) . '>'
               . csrf_field()
               . '<p><button class="primary">' . t('Se connecter en tant que') . ' '
               . e($member['display_name']) . '</button>'
               . hint_html(t('Se connecter en tant que') . ' ' . $member['display_name'],
                   t('Vous verrez le site exactement comme %s : ses sets privés, ses dépôts, son profil%s Aucun droit admin pendant ce temps ; clés d’accès et mot de passe bloqués.', $member['display_name'], ($member['user_id'] ? '.' : ' (' . t('sans compte ni e-mail).'))))
               . '</p></form>';
    }
    $checked = count(member_variant_ids((int)$member['id']));
    $body .= app_settings_html(t('Fiche'), [
            ['icone' => 'moi', 'nom' => t('Nom'), 'valeur' => $member['display_name'], 'panneau' => 'panneau-nom'],
            ['icone' => 'cercle', 'nom' => t('Avatar'), 'panneau' => 'panneau-avatar'],
            ['icone' => 'note', 'nom' => t('Instruments'), 'valeur' => instruments_text($member['instruments']), 'panneau' => 'panneau-instruments'],
            ['icone' => 'langue', 'nom' => t('Langue'), 'valeur' => LANGUAGES[$language], 'panneau' => 'panneau-langue'],
            ['icone' => 'regle', 'nom' => t('Variantes de jeu'), 'valeur' => $checked . ($checked > 1 ? ' ' . t('cochées') : ' ' . t('cochée')),
             'panneau' => 'panneau-variantes'],
            ['icone' => 'coche', 'nom' => t('Activité'), 'valeur' => $member['active'] ? t('Actif') : t('Inactif'), 'panneau' => 'panneau-actif'],
        ])
        . app_settings_html(t('Accès'), [
            ['icone' => 'mail', 'nom' => $member['user_id'] ? t('Compte') : t('Inviter'), 'panneau' => 'panneau-compte',
             'valeur' => !$member['user_id'] ? t('Sans compte') : ($member['disabled_at'] ? t('Désactivé')
                : ($member['role'] === 'admin' ? t('Administrateur') : t('Membre')))],
            $member['user_id'] ? ['icone' => 'cle', 'nom' => t('Clés d’accès'), 'panneau' => 'panneau-cles',
             'valeur' => (string)count(passkeys_for_user((int)$member['user_id']))] : null,
        ])
        . app_settings_html('', [['icone' => 'jeter', 'nom' => t('Supprimer ce membre'), 'danger' => true, 'panneau' => 'panneau-supprimer']])
        . app_panel_html('panneau-avatar', t('Avatar'), '<h2>' . t('Avatar') . '</h2>' . avatar_form($member, $url . '/avatar')
            . avatar_style_form($member, $url . '/avatar-style'))
        . '<form method="post" action="' . $url . '/edit">' . csrf_field()
        . app_panel_html('panneau-nom', t('Nom'), '<label class="field-medium">' . t('Nom affiché') . ' <input name="display_name" required value="'
            . e($member['display_name']) . '"></label>' . app_save_button())
        . app_panel_html('panneau-langue', t('Langue'), '<label class="field-medium">' . t('Langue du site et des e-mails') . ' '
            . language_select_html($language) . '</label>' . app_save_button())
        . app_panel_html('panneau-instruments', t('Instruments'), instruments_fields($member['instruments']) . app_save_button())
        . app_panel_html('panneau-actif', t('Activité'), '<label class="check bascule"><input type="checkbox" name="active" value="1"'
            . ($member['active'] ? ' checked' : '') . '> ' . t('Membre actif du groupe') . '</label>' . app_save_button())
        . '<p class="hors-app"><button class="primary">' . t('Enregistrer le membre') . '</button></p></form>';

    $account = '';
    if ($member['user_id']) {
        $account .= '<h2>' . t('Compte de connexion') . '</h2>'
            . '<p class="muted">' . t('Dernière connexion :') . ' ' . e($member['last_login_at'] ?? t('jamais'))
            . ($member['disabled_at'] ? ' · ' . t('compte désactivé le') . ' ' . e($member['disabled_at']) : '') . '</p>'
            . '<form method="post" action="/admin/users/' . (int)$member['user_id'] . '/edit">' . csrf_field()
            . '<div class="form-grid form-grid-main-side">'
            . '<label>E-mail <input type="email" name="email" required value="' . e($member['email']) . '"></label>'
            . '<label>' . t('Rôle') . ' <select name="role">'
            . '<option value="member"' . ($member['role'] === 'member' ? ' selected' : '') . '>' . t('Membre') . '</option>'
            . '<option value="admin"' . ($member['role'] === 'admin' ? ' selected' : '') . '>' . t('Administrateur') . '</option>'
            . '</select></label></div>'
            . '<p><button>' . t('Enregistrer le compte') . '</button></p></form>'
            . '<div class="actions compact">'
            . '<form method="post" action="/admin/users/' . (int)$member['user_id'] . '/toggle" class="inline">'
            . csrf_field() . '<button class="small">' . ($member['disabled_at'] ? t('Réactiver le compte') : t('Désactiver le compte')) . '</button></form>'
            . '<form method="post" action="/admin/users/' . (int)$member['user_id'] . '/reset-password" class="inline">'
            . csrf_field() . '<button class="small">' . t('Envoyer un lien de réinitialisation') . '</button></form></div>';
    } else {
        $account .= '<h2>' . t('Compte de connexion') . '</h2><p class="muted">' . t('Sans compte pour le moment.') . '</p>'
            . '<form method="post" action="/admin/members/' . (int)$member['id'] . '/invite" class="transpose">'
            . csrf_field() . '<label for="invite-email">' . t('Inviter par e-mail') . '</label>'
            . '<input id="invite-email" type="email" name="email" required placeholder="e-mail">'
            . '<button>' . t('Inviter') . '</button></form>';
        $st = db()->prepare('SELECT * FROM partitions_invitations WHERE member_id = ?
                              ORDER BY created_at DESC LIMIT 5');
        $st->execute([$member['id']]);
        foreach ($st->fetchAll() as $i) {
            $state = $i['accepted_at'] ? t('acceptée')
                : (!empty($i['revoked_at']) ? t('révoquée')
                : ($i['expires_at'] < now() ? t('expirée') : t('en attente')));
            $account .= '<p class="muted">' . t('Invitation %s pour %s (expire %s)', $state, e($i['email']), e($i['expires_at']));
            if ($state === t('en attente') || $state === t('expirée')) {
                $account .= ' <form method="post" action="/admin/invitations/' . (int)$i['id'] . '/resend" class="inline">'
                       . csrf_field() . '<button class="small">' . t('Renvoyer') . '</button></form>';
            }
            if ($state === t('en attente')) {
                $account .= ' <form method="post" action="/admin/invitations/' . (int)$i['id'] . '/revoke" class="inline">'
                       . csrf_field() . '<button class="small">' . t('Révoquer') . '</button></form>';
            }
            $account .= '</p>';
        }
    }

    $body .= app_panel_html('panneau-compte', $member['user_id'] ? t('Compte') : t('Inviter'), $account);
    if ($member['user_id']) {
        $body .= app_panel_html('panneau-cles', t('Clés d’accès'), passkeys_admin_html($member, $user));
    }

    // Variantes cochées du membre (catalogue global, aussi sans compte).
    $body .= app_panel_html('panneau-variantes', t('Variantes de jeu'), '<h2>' . t('Variantes de jeu par morceau') . '</h2>'
        . '<form method="post" action="/admin/members/' . (int)$member['id'] . '/variants">'
        . csrf_field() . variant_fields((int)$member['id'])
        . '<p><button class="primary">' . t('Enregistrer les variantes de') . ' '
        . e($member['display_name']) . '</button></p></form>');

    // Suppression logique (membres sans compte et sans usage uniquement).
    $blockers = member_delete_blockers($member);
    $delete = '<h2>' . t('Supprimer ce membre') . '</h2>';
    if ($blockers) {
        $delete .= '<p class="muted">' . t('Suppression impossible : %s.', e(implode(' ; ', $blockers))) . '</p>';
    } else {
        $delete .= '<form method="post" action="/admin/members/' . (int)$member['id'] . '/delete">'
            . csrf_field()
            . '<label class="check"><input type="checkbox" name="confirm" value="1" required> '
            . t('Je confirme la suppression de %s de l’annuaire', e($member['display_name'])) . '</label>'
            . '<p><button class="danger-btn">' . t('Supprimer le membre') . '</button></p></form>';
    }
    $body .= app_panel_html('panneau-supprimer', t('Supprimer'), $delete);
    layout(t('Éditer un membre'), $body, $user, ['titre' => $member['display_name'], 'retour' => '/admin', 'classe' => 'sans-h1']);
    exit;
}
if (preg_match('#^/admin/members/(\d+)/edit$#', $path, $m) && $method === 'POST') {
    $user = require_admin();
    csrf_check();
    $member = member_or_404((int)$m[1]);
    $name = trim($_POST['display_name'] ?? '');
    if ($name === '') {
        flash(t('Nom affiché obligatoire.'));
        redirect('/admin/members/' . $member['id'] . '/edit');
    }
    $active = isset($_POST['active']) ? 1 : 0;
    if (!$active && (int)$member['id'] === (int)$user['member_id']) {
        flash(t('Vous ne pouvez pas vous marquer inactif vous-même.'));
        redirect('/admin/members/' . $member['id'] . '/edit');
    }
    $instruments = instruments_from_post();
    db()->prepare('UPDATE partitions_members SET display_name = ?, instruments = ?, active = ? WHERE id = ?')
        ->execute([$name, $instruments, $active, $member['id']]);
    $language = language_or_null($_POST['language'] ?? null);
    if ($language !== null) {
        save_member_language((int)$member['id'], $language);
    }
    journal((int)$user['id'], 'member.update', 'member', $member['id'],
        ['name' => $name, 'instruments' => $instruments, 'active' => $active]);
    flash(t('Membre enregistré.'));
    redirect('/admin/members/' . $member['id'] . '/edit');
}

if (preg_match('#^/admin/members/(\d+)/avatar-style$#', $path, $m) && $method === 'POST') {
    $user = require_admin();
    csrf_check();
    $member = member_or_404((int)$m[1]);
    $error = save_avatar_style($member, $user);
    flash($error ?? t('Lettres et couleur de l’avatar enregistrées.'));
    redirect('/admin/members/' . $member['id'] . '/edit');
}
if (preg_match('#^/admin/members/(\d+)/avatar(/delete)?$#', $path, $m) && $method === 'POST') {
    $user = require_admin();
    csrf_check();
    $member = member_or_404((int)$m[1]);
    if (($m[2] ?? '') === '/delete') {
        remove_avatar($member, $user);
        flash(t('Photo supprimée.'));
    } else {
        $error = store_avatar($member, $user);
        flash($error ?? t('Photo enregistrée.'));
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
        exit(t('Compte introuvable.'));
    }
    $back = '/admin/members/' . (int)$target['member_id'] . '/edit';
    $email = mb_strtolower(trim($_POST['email'] ?? ''));
    $role = ($_POST['role'] ?? 'member') === 'admin' ? 'admin' : 'member';
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        flash(t('E-mail invalide.'));
        redirect($back);
    }
    $st = db()->prepare('SELECT id FROM partitions_users WHERE email = ? AND id <> ?');
    $st->execute([$email, $target['id']]);
    if ($st->fetch()) {
        flash(t('Cet e-mail est déjà utilisé par un autre compte.'));
        redirect($back);
    }
    if ($target['role'] === 'admin' && $role === 'member') {
        if ((int)$target['id'] === (int)$user['id']) {
            flash(t('Vous ne pouvez pas vous rétrograder vous-même.'));
            redirect($back);
        }
        if (!$target['disabled_at'] && active_admin_count() <= 1) {
            flash(t('Impossible : c’est le dernier administrateur actif.'));
            redirect($back);
        }
    }
    db()->prepare('UPDATE partitions_users SET email = ?, role = ? WHERE id = ?')
        ->execute([$email, $role, $target['id']]);
    journal((int)$user['id'], 'user.update', 'user', $target['id'],
        ['email' => $email, 'role' => $role]);
    flash(t('Compte enregistré.'));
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
        exit(t('Compte introuvable.'));
    }
    $back = '/admin/members/' . (int)$target['member_id'] . '/edit';
    if ($target['disabled_at']) {
        flash(t('Compte désactivé : réactivez-le avant d’envoyer un lien.'));
        redirect($back);
    }
    db()->prepare('UPDATE partitions_password_resets SET used_at = ? WHERE user_id = ? AND used_at IS NULL')
        ->execute([now(), $target['id']]);
    $token = issue_password_reset((int)$target['id']);
    in_language(email_language($target['email']), fn() => send_mail($target['email'], t('Réinitialisation de votre mot de passe'),
        t("Bonjour %s,\n\nL'administrateur vous envoie un lien pour choisir un nouveau mot de passe.\nLien valable 1 heure :", $target['display_name']) . "\n" . config()['base_url'] . "/reset?token=$token\n"));
    journal((int)$user['id'], 'user.reset_password', 'user', $target['id'], ['email' => $target['email']]);
    flash(t('Lien de réinitialisation envoyé à %s.', $target['email']));
    redirect($back);
}
if (preg_match('#^/admin/members/(\d+)/variants$#', $path, $m) && $method === 'POST') {
    $user = require_admin();
    csrf_check();
    $member = member_or_404((int)$m[1]);
    save_member_variants((int)$member['id'],
        array_map('intval', (array)($_POST['variants'] ?? [])), $user, 'admin');
    flash(t('Variantes de %s enregistrées.', $member['display_name']));
    redirect('/admin/members/' . $member['id'] . '/edit');
}
if ($path === '/admin/variants' && $method === 'POST') {
    $user = require_admin();
    csrf_check();
    $label = trim($_POST['label'] ?? '');
    $color = preg_match('/^#[0-9a-fA-F]{6}$/', $_POST['color'] ?? '') ? $_POST['color'] : '#3a5f2a';
    if ($label === '') {
        flash(t('Libellé de variante obligatoire.'));
        redirect('/admin');
    }
    $st = db()->prepare('SELECT * FROM partitions_config_options WHERE LOWER(label) = LOWER(?)');
    $st->execute([$label]);
    $existing = $st->fetch();
    if ($existing && empty($existing['deleted_at'])) {
        flash(t('Cette variante existe déjà dans la liste du groupe.'));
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
    flash(t('Variante ajoutée à la liste du groupe.'));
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
        exit(t('Variante introuvable.'));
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
            if ($n > 0) $counts[] = $n . ' ' . t($label);
        }
        if ($counts !== []) {
            flash(t('Suppression refusée : « %s » est utilisée dans %s. Retirez-la d’abord de ces endroits.', $opt['label'], implode(', ', $counts)));
            redirect('/admin');
        }
        db()->prepare('UPDATE partitions_config_options SET deleted_at = ? WHERE id = ?')
            ->execute([now(), $opt['id']]);
        journal((int)$user['id'], 'variant.catalogue_delete', 'variant', $opt['id'],
            ['label' => $opt['label']]);
        flash(t('Variante supprimée de la liste du groupe.'));
        redirect('/admin');
    }
    $label = trim($_POST['label'] ?? '');
    $color = preg_match('/^#[0-9a-fA-F]{6}$/', $_POST['color'] ?? '') ? $_POST['color'] : ($opt['color'] ?: '#3a5f2a');
    if ($label === '') {
        flash(t('Libellé de variante obligatoire.'));
        redirect('/admin');
    }
    $st = db()->prepare('SELECT id FROM partitions_config_options
                          WHERE LOWER(label) = LOWER(?) AND deleted_at IS NULL AND id <> ?');
    $st->execute([$label, $opt['id']]);
    if ($st->fetch()) {
        flash(t('Une autre variante porte déjà ce libellé dans la liste du groupe.'));
        redirect('/admin');
    }
    db()->prepare('UPDATE partitions_config_options SET label = ?, color = ? WHERE id = ?')
        ->execute([$label, $color, $opt['id']]);
    journal((int)$user['id'], 'variant.catalogue_update', 'variant', $opt['id'],
        ['label' => $label, 'color' => $color]);
    flash(t('Variante enregistrée.'));
    redirect('/admin');
}
if (preg_match('#^/admin/members/(\d+)/invite$#', $path, $m) && $method === 'POST') {
    $user = require_admin();
    csrf_check();
    $email = mb_strtolower(trim($_POST['email'] ?? ''));
    $member = member_or_404((int)$m[1]);
    if ($member['user_id']) {
        flash(t('Ce membre a déjà un compte.'));
        redirect('/admin');
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        flash(t('E-mail invalide.'));
        redirect('/admin');
    }
    $st = db()->prepare('SELECT id FROM partitions_users WHERE email = ?');
    $st->execute([$email]);
    if ($st->fetch()) {
        flash(t('Cet e-mail est déjà utilisé par un autre compte.'));
        redirect('/admin');
    }
    send_invitation($user, $member, $email);
    journal((int)$user['id'], 'invitation.send', 'member', $member['id'], ['email' => $email]);
    flash(t('Invitation envoyée à %s.', $email));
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
        flash(t('Invitation introuvable ou déjà acceptée.'));
        redirect('/admin');
    }
    if ($m[2] === 'revoke') {
        if (!empty($inv['revoked_at'])) {
            flash(t('Invitation déjà révoquée.'));
            redirect('/admin');
        }
        db()->prepare('UPDATE partitions_invitations SET revoked_at = ? WHERE id = ?')
            ->execute([now(), $inv['id']]);
        journal((int)$user['id'], 'invitation.revoke', 'member', $inv['member_id'], ['email' => $inv['email']]);
        flash(t('Invitation révoquée : le lien ne fonctionne plus.'));
        redirect('/admin');
    }
    $member = member_or_404((int)$inv['member_id']);
    if ($member['user_id']) {
        flash(t('Ce membre a déjà un compte.'));
        redirect('/admin');
    }
    send_invitation($user, $member, $inv['email']);
    journal((int)$user['id'], 'invitation.resend', 'member', $inv['member_id'], ['email' => $inv['email']]);
    flash(t('Nouvelle invitation envoyée à %s (ancien lien invalidé).', $inv['email']));
    redirect('/admin');
}
if (preg_match('#^/admin/members/(\d+)/delete$#', $path, $m) && $method === 'POST') {
    $user = require_admin();
    csrf_check();
    $member = member_or_404((int)$m[1]);
    $back = '/admin/members/' . $member['id'] . '/edit';
    if (($_POST['confirm'] ?? '') !== '1') {
        flash(t('Cochez la confirmation pour supprimer ce membre.'));
        redirect($back);
    }
    $blockers = member_delete_blockers($member);
    if ($blockers) {
        flash(t('Suppression refusée : %s.', implode(' ; ', $blockers)));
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
    flash(t('Membre supprimé de l’annuaire.'));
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
            flash(t('Vous ne pouvez pas désactiver votre propre compte.'));
        } elseif (!$target['disabled_at'] && $target['role'] === 'admin' && active_admin_count() <= 1) {
            flash(t('Impossible : c’est le dernier administrateur actif.'));
        } else {
            db()->prepare('UPDATE partitions_users SET disabled_at = ? WHERE id = ?')
                ->execute([$target['disabled_at'] ? null : now(), $target['id']]);
            if (!$target['disabled_at']) {
                revoke_all_remember_tokens((int)$target['id'], 'account_disabled');
            }
            journal((int)$user['id'], 'user.toggle', 'user', $target['id'],
                ['disabled' => !$target['disabled_at']]);
            flash($target['disabled_at'] ? t('Compte réactivé.') : t('Compte désactivé.'));
        }
    }
    redirect('/admin');
}
