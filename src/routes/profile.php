<?php
declare(strict_types=1);

// Routes : avatars et profil du membre connecté. Inclus par public/index.php.

// ---------- Avatar d'un membre (servi aux seuls connectés) ----------
if (preg_match('#^/members/(\d+)/avatar$#', $path, $m) && $method === 'GET') {
    require_login();
    $st = db()->prepare('SELECT * FROM partitions_members WHERE id = ? AND deleted_at IS NULL');
    $st->execute([(int)$m[1]]);
    $member = $st->fetch();
    $full = config()['storage_dir'] . '/' . ($member['avatar_path'] ?? '');
    if (!$member || empty($member['avatar_path']) || !is_file($full)) {
        http_response_code(404);
        exit(t('Pas de photo pour ce membre.'));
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
    $language = member_language((int)$member['id']);
    $checked = count(member_variant_ids((int)$member['id']));
    $rows = app_identity_html($member, $user['role'] === 'admin' ? t('Administrateur') : t('Membre du groupe'))
        . app_settings_html(t('Moi'), [
            ['icone' => 'moi', 'nom' => t('Nom'), 'valeur' => $member['display_name'], 'panneau' => 'panneau-nom'],
            ['icone' => 'cercle', 'nom' => t('Avatar'), 'panneau' => 'panneau-avatar'],
            ['icone' => 'note', 'nom' => t('Instruments'), 'valeur' => instruments_text($member['instruments']), 'panneau' => 'panneau-instruments'],
            ['icone' => 'langue', 'nom' => t('Langue'), 'valeur' => LANGUAGES[$language], 'panneau' => 'panneau-langue'],
        ])
        . app_settings_html(t('Jouer'), [
            ['icone' => 'regle', 'nom' => t('Variantes de jeu'), 'valeur' => $checked . ($checked > 1 ? ' ' . t('cochées') : ' ' . t('cochée')),
             'panneau' => 'panneau-variantes'],
            ['icone' => 'joue', 'nom' => t('Mode Jouer'), 'valeur' => (play_scroll_mode($member) === 'speed' ? t('Vitesse') : t('Durée')) . ', '
                . (int)($member['play_text_size'] ?? 100) . ' %', 'panneau' => 'panneau-jouer'],
        ])
        . app_settings_html(t('Connexion'), [
            ['icone' => 'cle', 'nom' => t('Clés d’accès'), 'valeur' => !empty($user['impersonating']) ? ''
                : (string)count(passkeys_for_user((int)$user['id'])), 'panneau' => 'panneau-cles'],
            empty($user['impersonating'])
                ? ['icone' => 'sortie', 'nom' => t('Se déconnecter'), 'danger' => true, 'post' => '/logout',
                   'confirm' => t('Se déconnecter ? Les pages gardées hors-ligne sur ce téléphone seront effacées.')]
                : ['icone' => 'sortie', 'nom' => t('Revenir à mon compte admin'), 'post' => '/logout'],
        ]);
    $body = '<h1>' . t('Mon profil') . ' '
        . hint_html(t('Mon profil'),
            t('E-mail et rôle sont gérés par l’administrateur.'))
        . '</h1>' . $rows
        . '<form method="post" action="/profile">' . csrf_field()
        . app_panel_html('panneau-nom', t('Nom'), '<label class="field-medium">' . t('Nom affiché') . ' <input name="display_name" required value="'
            . e($member['display_name']) . '"></label>' . app_save_button())
        . app_panel_html('panneau-langue', t('Langue'), '<label class="field-medium">' . t('Langue du site et des e-mails') . ' '
            . language_select_html($language) . '</label>' . app_save_button())
        . app_panel_html('panneau-instruments', t('Instruments'), instruments_fields($member['instruments']) . app_save_button())
        . app_panel_html('panneau-variantes', t('Variantes de jeu'), variant_fields((int)$member['id']) . app_save_button())
        . app_panel_html('panneau-jouer', t('Mode Jouer'), play_settings_fields($member) . app_save_button())
        . '<p class="hors-app"><button class="primary">' . t('Enregistrer mon profil') . '</button></p></form>'
        . app_panel_html('panneau-avatar', t('Avatar'), '<h2>' . t('Mon avatar') . '</h2>' . avatar_form($member, '/profile/avatar')
            . avatar_style_form($member, '/profile/avatar-style'))
        . app_panel_html('panneau-cles', t('Clés d’accès'), passkeys_profile_html($user));
    layout(t('Mon profil'), $body, $user, ['titre' => t('Profil'), 'fixe' => true, 'classe' => 'sans-h1']);
    exit;
}
if ($path === '/profile' && $method === 'POST') {
    $user = require_login();
    csrf_check();
    $name = trim($_POST['display_name'] ?? '');
    if ($name === '') {
        flash(t('Nom affiché obligatoire.'));
        redirect('/profile');
    }
    // Rôle et e-mail volontairement ignorés : seul l'admin les modifie.
    $instruments = instruments_from_post();
    db()->prepare('UPDATE partitions_members SET display_name = ?, instruments = ? WHERE id = ?')
        ->execute([$name, $instruments, $user['member_id']]);
    $textSize = play_text_size_from_post($_POST['play_text_size'] ?? null);
    if ($textSize !== null) {
        save_play_text_size((int)$user['member_id'], $textSize);
    }
    $scrollMode = play_scroll_mode_from_post($_POST['play_scroll_mode'] ?? null);
    if ($scrollMode !== null) {
        save_play_scroll_mode((int)$user['member_id'], $scrollMode);
    }
    $annotationStyle = $_POST['play_annotation_style'] ?? null;
    if (is_string($annotationStyle) && isset(PLAY_ANNOTATION_STYLES[$annotationStyle])) {
        save_play_annotation_style((int)$user['member_id'], $annotationStyle);
    }
    $language = language_or_null($_POST['language'] ?? null) ?? language();
    if ($language !== language()) {
        save_member_language((int)$user['member_id'], $language);
        language($language); // la confirmation s'affiche déjà dans la langue choisie
    }
    if (empty($user['impersonating'])) {
        save_language_cookie($language); // garde la langue après « Sortir »
    }
    journal((int)$user['id'], 'profile.update', 'member', $user['member_id'],
        ['name' => $name, 'instruments' => $instruments, 'language' => $language]);
    save_member_variants((int)$user['member_id'],
        array_map('intval', (array)($_POST['variants'] ?? [])), $user, 'profile');
    flash(t('Profil enregistré.'));
    redirect('/profile');
}

// Réglages faits pendant le mode Jouer (assets/play-setting.js). L'heure
// rendue sert à reconnaître une page hors-ligne plus ancienne que ce réglage.
if ($path === '/profile/play-text-size' && $method === 'POST') {
    $user = require_login();
    csrf_check();
    $size = play_text_size_from_post($_POST['size'] ?? null);
    if ($size === null) {
        json_out(['error' => t('Taille de texte invalide.')], 422);
    }
    save_play_text_size((int)$user['member_id'], $size);
    json_out(['size' => $size, 'time' => time()]);
}
if ($path === '/profile/play-scroll-mode' && $method === 'POST') {
    $user = require_login();
    csrf_check();
    $mode = play_scroll_mode_from_post($_POST['mode'] ?? null);
    if ($mode === null) {
        json_out(['error' => t('Mode de défilement invalide.')], 422);
    }
    save_play_scroll_mode((int)$user['member_id'], $mode);
    json_out(['mode' => $mode, 'time' => time()]);
}

if ($path === '/profile/play-display' && $method === 'POST') {
    $user = require_login();
    csrf_check();
    $display = $_POST['display'] ?? null;
    if (!is_string($display) || !isset(PLAY_DISPLAYS[$display])) {
        json_out(['error' => t('Affichage inconnu.')], 422);
    }
    save_play_display((int)$user['member_id'], $display);
    json_out(['display' => $display, 'time' => time()]);
}

if ($path === '/profile/play-annotation-style' && $method === 'POST') {
    $user = require_login();
    csrf_check();
    $style = $_POST['style'] ?? null;
    if (!is_string($style) || !isset(PLAY_ANNOTATION_STYLES[$style])) {
        json_out(['error' => t('Présentation inconnue.')], 422);
    }
    save_play_annotation_style((int)$user['member_id'], $style);
    json_out(['style' => $style, 'time' => time()]);
}

if ($path === '/profile/avatar-style' && $method === 'POST') {
    $user = require_login();
    csrf_check();
    $member = member_or_404((int)$user['member_id']);
    $error = save_avatar_style($member, $user);
    flash($error ?? t('Lettres et couleur de l’avatar enregistrées.'));
    redirect('/profile');
}
if (preg_match('#^/profile/avatar(/delete)?$#', $path, $m) && $method === 'POST') {
    $user = require_login();
    csrf_check();
    $member = member_or_404((int)$user['member_id']);
    if (($m[1] ?? '') === '/delete') {
        remove_avatar($member, $user);
        flash(t('Photo supprimée.'));
    } else {
        $error = store_avatar($member, $user);
        flash($error ?? t('Photo enregistrée.'));
    }
    redirect('/profile');
}
