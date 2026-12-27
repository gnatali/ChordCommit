<?php
declare(strict_types=1);

// Avatars des membres : initiales, couleurs et images.

/** Palette d'avatar : couleurs assez soutenues pour des lettres blanches. */
const AVATAR_PALETTE = ['#7a2d2d', '#8a3b00', '#7a4a12', '#3a5f2a', '#1f6b4a',
                        '#2a6b6b', '#274b73', '#5b4a8a', '#6b2d5b', '#444c5c'];

/** Lettres par défaut : initiales des deux premiers mots du nom. */
function avatar_default_initials(string $name): string
{
    $initials = '';
    foreach (array_slice(preg_split('/\s+/u', trim($name)) ?: [], 0, 2) as $w) {
        if ($w !== '') {
            $initials .= mb_strtoupper(mb_substr($w, 0, 1));
        }
    }
    return $initials !== '' ? $initials : '?';
}

/** Couleur par défaut : stable, déduite du nom. */
function avatar_default_color(string $name): string
{
    return AVATAR_PALETTE[abs(crc32($name)) % count(AVATAR_PALETTE)];
}

/** Lettres effectives (personnalisées si valides, sinon défaut). */
function avatar_initials(array $member): string
{
    $custom = trim((string)($member['avatar_initials'] ?? ''));
    if ($custom !== '' && preg_match('/^[\p{L}\p{N}]{1,3}$/u', $custom)) {
        return mb_strtoupper($custom);
    }
    return avatar_default_initials((string)($member['display_name'] ?? ''));
}

/** Couleur effective du cercle (personnalisée si valide, sinon défaut). */
function avatar_color(array $member): string
{
    $custom = strtolower(trim((string)($member['avatar_color'] ?? '')));
    if (preg_match('/^#[0-9a-f]{6}$/', $custom)) {
        return $custom;
    }
    return avatar_default_color((string)($member['display_name'] ?? ''));
}

/** Texte noir ou blanc selon la luminance du fond (contraste maximal). */
function avatar_text_color(string $bg): string
{
    $r = hexdec(substr($bg, 1, 2)) / 255;
    $g = hexdec(substr($bg, 3, 2)) / 255;
    $b = hexdec(substr($bg, 5, 2)) / 255;
    $lum = 0.2126 * $r + 0.7152 * $g + 0.0722 * $b;
    return $lum > 0.55 ? '#1a1a1a' : '#ffffff';
}

/**
 * Avatar d'un membre de l'annuaire, toujours en cercle : photo si présente,
 * sinon lettres (personnalisables) sur fond coloré (personnalisable).
 * $member porte id (ou member_id), display_name et, si disponibles,
 * avatar_path / avatar_updated_at / avatar_initials / avatar_color.
 */
function avatar_html(array $member, string $size = 'sm'): string
{
    $id = (int)($member['id'] ?? $member['member_id'] ?? 0);
    if ($id > 0 && !empty($member['avatar_path'])) {
        $v = !empty($member['avatar_updated_at'])
            ? '?v=' . urlencode((string)$member['avatar_updated_at']) : '';
        return '<span class="avatar avatar-' . $size . '"><img src="/members/' . $id
             . '/avatar' . $v . '" alt="" loading="lazy"></span>';
    }
    $initials = avatar_initials($member);
    $color = avatar_color($member);
    $len = min(3, max(1, mb_strlen($initials)));
    return '<span class="avatar avatar-' . $size . ' avatar-initials avatar-len-' . $len
         . '" style="background:' . $color . ';color:' . avatar_text_color($color)
         . '" aria-hidden="true">' . e($initials) . '</span>';
}

/**
 * Formulaire lettres + couleur du cercle (utilisé sans photo, ou en repli
 * si la photo est supprimée) : aperçu en direct, palette + couleur libre.
 */
function avatar_style_form(array $member, string $action): string
{
    $defaultInitials = avatar_default_initials((string)$member['display_name']);
    $defaultColor = avatar_default_color((string)$member['display_name']);
    $initials = trim((string)($member['avatar_initials'] ?? ''));
    $color = strtolower(trim((string)($member['avatar_color'] ?? '')));
    $isCustomColor = $color !== '' && !in_array($color, AVATAR_PALETTE, true);
    $swatches = '<label class="swatch"><input type="radio" name="avatar_color_preset" value=""'
        . ($color === '' ? ' checked' : '') . '>'
        . '<span class="swatch-dot" style="background:' . $defaultColor . '" title="' . t('Couleur par défaut') . '"></span>'
        . '<span>' . t('Défaut') . '</span></label>';
    foreach (AVATAR_PALETTE as $c) {
        $swatches .= '<label class="swatch"><input type="radio" name="avatar_color_preset" value="' . $c . '"'
            . ($color === $c ? ' checked' : '') . '>'
            . '<span class="swatch-dot" style="background:' . $c . '"></span></label>';
    }
    $preview = ['display_name' => $member['display_name'],
                'avatar_initials' => $member['avatar_initials'] ?? null,
                'avatar_color' => $member['avatar_color'] ?? null];
    return '<form method="post" action="' . e($action) . '" class="avatar-style"'
        . ' data-default-initials="' . e($defaultInitials) . '"'
        . ' data-default-color="' . $defaultColor . '">'
        . csrf_field()
        . '<div class="avatar-style-head"><span class="avatar-preview">'
        . avatar_html($preview, 'lg') . '</span>'
        . '<label>' . t('Lettres de l’avatar (1 à 3, vide = « %s »)', e($defaultInitials)) . ' '
        . hint_html(t('Lettres et couleur de l’avatar'),
            t('Affichées quand il n’y a pas de photo. La couleur du texte s’adapte pour rester lisible.'))
        . '<input name="avatar_initials" maxlength="3" autocomplete="off"'
        . ' placeholder="' . e($defaultInitials) . '" value="' . e($initials) . '"></label></div>'
        . '<fieldset class="swatches"><legend>' . t('Couleur du cercle') . '</legend>' . $swatches
        . '<label class="swatch"><input type="radio" name="avatar_color_preset" value="custom"'
        . ($isCustomColor ? ' checked' : '') . '>'
        . '<input type="color" name="avatar_color_custom" value="'
        . e($isCustomColor ? $color : avatar_color($member)) . '" aria-label="' . t('Couleur personnalisée') . '">'
        . '<span>' . t('Libre') . '</span></label></fieldset>'
        . '<button class="small">' . t('Enregistrer lettres et couleur') . '</button></form>'
        . '<script>(function(){var f=document.currentScript.previousElementSibling;'
        . 'if(!f||!f.classList.contains("avatar-style"))return;'
        . 'var prev=f.querySelector(".avatar-preview .avatar"),ini=f.querySelector("[name=avatar_initials]"),'
        . 'cus=f.querySelector("[name=avatar_color_custom]");'
        . 'function lum(h){var r=parseInt(h.substr(1,2),16)/255,g=parseInt(h.substr(3,2),16)/255,'
        . 'b=parseInt(h.substr(5,2),16)/255;return .2126*r+.7152*g+.0722*b;}'
        . 'function upd(){var v=ini.value.trim().toUpperCase();'
        . 'prev.textContent=v||f.dataset.defaultInitials;'
        . 'prev.className=prev.className.replace(/avatar-len-\d/,"avatar-len-"+Math.min(3,Math.max(1,prev.textContent.length)));'
        . 'var sel=f.querySelector("[name=avatar_color_preset]:checked"),c=f.dataset.defaultColor;'
        . 'if(sel&&sel.value==="custom")c=cus.value;else if(sel&&sel.value)c=sel.value;'
        . 'prev.style.background=c;prev.style.color=lum(c)>.55?"#1a1a1a":"#ffffff";}'
        . 'ini.addEventListener("input",upd);cus.addEventListener("input",function(){'
        . 'f.querySelector("[name=avatar_color_preset][value=custom]").checked=true;upd();});'
        . 'f.querySelectorAll("[name=avatar_color_preset]").forEach(function(r){r.addEventListener("change",upd);});'
        . 'upd();})();</script>';
}

/**
 * Valide et enregistre lettres + couleur depuis $_POST, journalisé.
 * Retourne un message d'erreur, ou null si OK.
 */
function save_avatar_style(array $member, array $actor): ?string
{
    $initials = mb_strtoupper(trim($_POST['avatar_initials'] ?? ''));
    if ($initials !== '' && !preg_match('/^[\p{L}\p{N}]{1,3}$/u', $initials)) {
        return t('Lettres d’avatar invalides : 1 à 3 lettres ou chiffres, sans espace ni symbole.');
    }
    $preset = strtolower(trim($_POST['avatar_color_preset'] ?? ''));
    if ($preset === '') {
        $color = null;
    } elseif ($preset === 'custom') {
        $color = strtolower(trim($_POST['avatar_color_custom'] ?? ''));
        if (!preg_match('/^#[0-9a-f]{6}$/', $color)) {
            return t('Couleur d’avatar invalide.');
        }
    } elseif (in_array($preset, AVATAR_PALETTE, true)) {
        $color = $preset;
    } else {
        return t('Couleur d’avatar invalide.');
    }
    db()->prepare('UPDATE partitions_members SET avatar_initials = ?, avatar_color = ? WHERE id = ?')
        ->execute([$initials !== '' ? $initials : null, $color, $member['id']]);
    journal((int)$actor['id'], 'avatar.style', 'member', $member['id'],
        ['name' => $member['display_name'],
         'initials' => $initials !== '' ? $initials : avatar_default_initials((string)$member['display_name']),
         'color' => $color ?? avatar_default_color((string)$member['display_name']),
         'custom' => $initials !== '' || $color !== null]);
    return null;
}

/** Formulaire d'envoi / remplacement / suppression d'avatar (admin ou profil). */
function avatar_form(array $member, string $action): string
{
    $html = '<div class="avatar-edit">' . avatar_html($member, 'lg')
        . '<form method="post" action="' . e($action) . '" enctype="multipart/form-data">'
        . csrf_field()
        . '<label>' . t('Photo (JPEG, PNG ou WebP, 5 Mo max, recadrée en carré)') . ' '
        . '<input type="file" name="avatar" accept="image/jpeg,image/png,image/webp" required></label>'
        . '<button class="small">' . (!empty($member['avatar_path']) ? t('Remplacer la photo') : t('Ajouter la photo'))
        . '</button></form>';
    if (!empty($member['avatar_path'])) {
        $html .= '<form method="post" action="' . e($action) . '/delete" class="inline">'
               . csrf_field() . '<button class="small danger-btn">' . t('Supprimer la photo') . '</button></form>';
    }
    return $html . '</div>';
}

/**
 * Traite l'envoi d'un avatar pour un membre : type réel vérifié (finfo +
 * dimensions), recadrage carré 256 px en JPEG si GD est disponible, sinon
 * stockage tel quel (affichage CSS carré). Ancien fichier nettoyé.
 * Retourne un message d'erreur, ou null si OK.
 */
function store_avatar(array $member, array $actor): ?string
{
    $file = $_FILES['avatar'] ?? null;
    if (!$file || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK
        || !is_uploaded_file($file['tmp_name'] ?? '')) {
        return t('Aucune image reçue (fichier trop gros pour le serveur ?).');
    }
    $max = (int)(config()['max_avatar_bytes'] ?? 5 * 1024 * 1024);
    if ((int)$file['size'] > $max) {
        return t('Image trop lourde : 5 Mo maximum.');
    }
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
    $exts = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
    if (!isset($exts[$mime])) {
        return t('Format d’image non accepté : JPEG, PNG ou WebP uniquement.');
    }
    $info = @getimagesize($file['tmp_name']);
    if ($info === false || $info[0] < 1 || $info[1] < 1 || $info[0] * $info[1] > 40_000_000) {
        return t('Image illisible ou démesurée.');
    }
    $dir = config()['storage_dir'] . '/avatars';
    if (!is_dir($dir)) {
        mkdir($dir, 0775, true);
    }
    $base = (int)$member['id'] . '-' . bin2hex(random_bytes(8));
    $rel = null;
    $outMime = $mime;
    if (extension_loaded('gd')) {
        $src = match ($mime) {
            'image/jpeg' => @imagecreatefromjpeg($file['tmp_name']),
            'image/png'  => @imagecreatefrompng($file['tmp_name']),
            'image/webp' => @imagecreatefromwebp($file['tmp_name']),
        };
        if ($src === false) {
            return t('Image illisible.');
        }
        // Orientation EXIF (photos de téléphone) avant recadrage.
        if ($mime === 'image/jpeg' && function_exists('exif_read_data')) {
            $exif = @exif_read_data($file['tmp_name']);
            $angle = match ((int)($exif['Orientation'] ?? 1)) {
                3 => 180, 6 => -90, 8 => 90, default => 0,
            };
            if ($angle !== 0) {
                $rotated = imagerotate($src, $angle, 0);
                if ($rotated !== false) {
                    imagedestroy($src);
                    $src = $rotated;
                }
            }
        }
        $side = min(imagesx($src), imagesy($src));
        $crop = imagecrop($src, ['x' => intdiv(imagesx($src) - $side, 2),
                                 'y' => intdiv(imagesy($src) - $side, 2),
                                 'width' => $side, 'height' => $side]);
        $out = imagecreatetruecolor(256, 256);
        imagecopyresampled($out, $crop ?: $src, 0, 0, 0, 0, 256, 256, $side, $side);
        $rel = 'avatars/' . $base . '.jpg';
        $ok = imagejpeg($out, config()['storage_dir'] . '/' . $rel, 85);
        imagedestroy($src);
        imagedestroy($out);
        if (!$ok) {
            return t('Échec d’écriture de la photo.');
        }
        $outMime = 'image/jpeg';
    } else {
        $rel = 'avatars/' . $base . '.' . $exts[$mime];
        if (!move_uploaded_file($file['tmp_name'], config()['storage_dir'] . '/' . $rel)) {
            return t('Échec d’écriture de la photo.');
        }
    }
    $old = $member['avatar_path'] ?? null;
    db()->prepare('UPDATE partitions_members SET avatar_path = ?, avatar_mime = ?,
                   avatar_updated_at = ? WHERE id = ?')
        ->execute([$rel, $outMime, now(), $member['id']]);
    if ($old && $old !== $rel && is_file(config()['storage_dir'] . '/' . $old)) {
        unlink(config()['storage_dir'] . '/' . $old);
    }
    journal((int)$actor['id'], 'avatar.set', 'member', $member['id'],
        ['name' => $member['display_name'], 'mime' => $outMime]);
    return null;
}

/** Supprime l'avatar d'un membre (fichier + colonnes), journalisé. */
function remove_avatar(array $member, array $actor): void
{
    if (!empty($member['avatar_path'])
        && is_file(config()['storage_dir'] . '/' . $member['avatar_path'])) {
        unlink(config()['storage_dir'] . '/' . $member['avatar_path']);
    }
    db()->prepare('UPDATE partitions_members SET avatar_path = NULL, avatar_mime = NULL,
                   avatar_updated_at = ? WHERE id = ?')
        ->execute([now(), $member['id']]);
    journal((int)$actor['id'], 'avatar.remove', 'member', $member['id'],
        ['name' => $member['display_name']]);
}
