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
        . play_settings_fields($member)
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
    $textSize = play_text_size_from_post($_POST['play_text_size'] ?? null);
    if ($textSize !== null) {
        save_play_text_size((int)$user['member_id'], $textSize);
    }
    $scrollMode = play_scroll_mode_from_post($_POST['play_scroll_mode'] ?? null);
    if ($scrollMode !== null) {
        save_play_scroll_mode((int)$user['member_id'], $scrollMode);
    }
    journal((int)$user['id'], 'profile.update', 'member', $user['member_id'],
        ['name' => $name, 'instruments' => $instruments]);
    save_member_variants((int)$user['member_id'],
        array_map('intval', (array)($_POST['variants'] ?? [])), $user, 'profile');
    flash('Profil enregistré.');
    redirect('/profile');
}

// Réglages faits pendant le mode Jouer (assets/play-setting.js). L'heure
// rendue sert à reconnaître une page hors-ligne plus ancienne que ce réglage.
if ($path === '/profile/play-text-size' && $method === 'POST') {
    $user = require_login();
    csrf_check();
    $size = play_text_size_from_post($_POST['size'] ?? null);
    if ($size === null) {
        json_out(['error' => 'Taille de texte invalide.'], 422);
    }
    save_play_text_size((int)$user['member_id'], $size);
    json_out(['size' => $size, 'time' => time()]);
}
if ($path === '/profile/play-scroll-mode' && $method === 'POST') {
    $user = require_login();
    csrf_check();
    $mode = play_scroll_mode_from_post($_POST['mode'] ?? null);
    if ($mode === null) {
        json_out(['error' => 'Mode de défilement invalide.'], 422);
    }
    save_play_scroll_mode((int)$user['member_id'], $mode);
    json_out(['mode' => $mode, 'time' => time()]);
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
