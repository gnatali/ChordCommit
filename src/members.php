<?php
declare(strict_types=1);

// Membres : instruments, suppression et invitations.

// Instruments courants du groupe (cases à cocher, champ libre en plus).
const KNOWN_INSTRUMENTS = ['Guitare', 'Ukulélé', 'Chant', 'Basse', 'Batterie', 'Percussions',
                           'Clavier', 'Harmonica', 'Slide', '12 cordes'];

// Taille du texte en mode Jouer, en pourcentage de la taille d'origine.
const PLAY_TEXT_SIZE_MIN = 70;
const PLAY_TEXT_SIZE_MAX = 200;
const PLAY_TEXT_SIZE_STEP = 10;

/** Taille envoyée par le navigateur, ou null si ce n'est pas un cran du réglage. */
function play_text_size_from_post(mixed $value): ?int
{
    $size = filter_var($value, FILTER_VALIDATE_INT,
        ['options' => ['min_range' => PLAY_TEXT_SIZE_MIN, 'max_range' => PLAY_TEXT_SIZE_MAX]]);
    return $size !== false && $size % PLAY_TEXT_SIZE_STEP === 0 ? $size : null;
}

function save_play_text_size(int $memberId, int $size): void
{
    db()->prepare('UPDATE partitions_members SET play_text_size = ? WHERE id = ?')->execute([$size, $memberId]);
}

// Défilement automatique en mode Jouer : à vitesse réglable, ou selon la durée
// du morceau quand elle est renseignée.
const PLAY_SCROLL_MODES = ['speed' => 'À vitesse réglable', 'duration' => 'Selon la durée du morceau'];

function play_scroll_mode(array $member): string
{
    return $member['play_scroll_mode'] ?? 'speed'; // colonne absente avant la migration 021
}

/** Mode envoyé par le navigateur, ou null s'il n'existe pas. */
function play_scroll_mode_from_post(mixed $value): ?string
{
    return is_string($value) && isset(PLAY_SCROLL_MODES[$value]) ? $value : null;
}

function save_play_scroll_mode(int $memberId, string $mode): void
{
    db()->prepare('UPDATE partitions_members SET play_scroll_mode = ? WHERE id = ?')->execute([$mode, $memberId]);
}

// Ce que le mode Jouer montre au-dessus des paroles => classes de la page.
const PLAY_DISPLAYS = ['all' => '', 'no-chords' => ' no-chords', 'no-annotations' => ' no-annotations',
    'lyrics' => ' no-chords no-annotations'];

function play_display(array $member): string
{
    return $member['play_display'] ?? 'all'; // colonne absente avant la migration 026
}

function save_play_display(int $memberId, string $display): void
{
    db()->prepare('UPDATE partitions_members SET play_display = ? WHERE id = ?')->execute([$display, $memberId]);
}

// Présentation des annotations sur la partition.
const PLAY_ANNOTATION_STYLES = ['labels' => 'Étiquettes reliées au mot', 'inline' => 'Texte dans la ligne'];

function play_annotation_style(array $member): string
{
    return $member['play_annotation_style'] ?? 'labels'; // colonne absente avant la migration 027
}

function save_play_annotation_style(int $memberId, string $style): void
{
    db()->prepare('UPDATE partitions_members SET play_annotation_style = ? WHERE id = ?')->execute([$style, $memberId]);
}

/** Curseur de taille, commun au mode Jouer et à Mon profil. */
function play_text_size_range(int $size, string $attributes): string
{
    return '<input type="range" min="' . PLAY_TEXT_SIZE_MIN . '" max="' . PLAY_TEXT_SIZE_MAX
        . '" step="' . PLAY_TEXT_SIZE_STEP . '" value="' . $size . '" ' . $attributes . '>';
}

/** Réglages du mode Jouer dans Mon profil, avec un exemple à la taille choisie. */
function play_settings_fields(array $member): string
{
    $size = (int)($member['play_text_size'] ?? 100);
    $modes = '';
    foreach (PLAY_SCROLL_MODES as $mode => $label) {
        $modes .= '<label class="check"><input type="radio" name="play_scroll_mode" value="' . $mode . '"'
            . ($mode === play_scroll_mode($member) ? ' checked' : '') . '> ' . e(t($label)) . '</label>';
    }
    $styles = '';
    foreach (PLAY_ANNOTATION_STYLES as $style => $label) {
        $styles .= '<label class="check"><input type="radio" name="play_annotation_style" value="' . $style . '"'
            . ($style === play_annotation_style($member) ? ' checked' : '') . '> ' . e(t($label)) . '</label>';
    }
    return '<fieldset class="instruments"><legend>' . t('Mode Jouer') . ' '
        . hint_html(t('Mode Jouer'),
            t('Défilement automatique, annotations et taille du texte, sur tous vos appareils. 100 % est la taille normale. Se règlent aussi pendant le mode Jouer.'))
        . '</legend><div class="scroll-choice" role="radiogroup" aria-labelledby="scroll-choice-title">'
        . '<p id="scroll-choice-title">' . t('Défilement automatique :') . '</p><div class="choix">' . $modes . '</div>'
        . '<p class="muted">' . t('Un morceau sans durée défile à vitesse réglable.') . '</p></div>'
        . '<div class="scroll-choice" role="radiogroup" aria-labelledby="annotation-style-title">'
        . '<p id="annotation-style-title">' . t('Annotations sur la partition :') . '</p><div class="choix">' . $styles . '</div>'
        . '<p class="muted">' . t('Les étiquettes laissent les paroles en place. Le texte dans la ligne les écarte.') . '</p></div>'
        . '<label for="play-text-size">' . t('Taille du texte des partitions :') . ' <output id="play-text-size-value" for="play-text-size">'
        . $size . ' %</output></label>'
        . play_text_size_range($size, 'id="play-text-size" name="play_text_size"')
        . '<div class="sheet play-sample" id="play-sample" style="--text-size:' . $size / 100 . '" aria-hidden="true">'
        . render_lyrics(t('[G]Au clair de la [D]lune')) . '</div></fieldset>'
        . '<script>(function(){var r=document.getElementById("play-text-size");'
        . 'r.addEventListener("input",function(){'
        . 'document.getElementById("play-text-size-value").textContent=r.value+" %";'
        . 'document.getElementById("play-sample").style.setProperty("--text-size",r.value/100);});})();</script>';
}

/** Cases à cocher instruments + champ libre, pré-cochées depuis la valeur stockée. */
function instruments_fields(?string $current): string
{
    $parts = array_filter(array_map('trim', explode(',', (string)$current)));
    $knownLower = array_map(fn($i) => mb_strtolower($i), KNOWN_INSTRUMENTS);
    $free = [];
    $html = '<fieldset class="instruments"><legend>' . t('Instruments du membre') . ' '
        . hint_html(t('Instruments du membre'),
            t('Profil général : de quoi joue ce membre dans le groupe. Descriptif, sans effet sur les partitions ni les sets.'))
        . '</legend>';
    foreach (KNOWN_INSTRUMENTS as $inst) {
        $checked = in_array(mb_strtolower($inst), array_map(fn($p) => mb_strtolower($p), $parts), true);
        $html .= '<label class="check"><input type="checkbox" name="instruments[]" value="'
               . e($inst) . '"' . ($checked ? ' checked' : '') . '> ' . e(t($inst)) . '</label>';
    }
    foreach ($parts as $p) {
        if (!in_array(mb_strtolower($p), $knownLower, true)) {
            $free[] = $p;
        }
    }
    $html .= '<label>' . t('Autre(s) instrument(s), séparés par des virgules') . ' '
           . '<input name="instruments_free" value="' . e(implode(', ', $free)) . '" '
           . 'placeholder="' . t('Violon, trompette…') . '"></label></fieldset>';
    return $html;
}

/** Instruments d'un membre, gardés en français dans la base, dans la langue de la page. */
function instruments_text(?string $stored): string
{
    return implode(', ', array_map(t(...), array_filter(array_map('trim', explode(',', (string)$stored)))));
}

function instruments_from_post(): string
{
    $selected = array_values(array_intersect(KNOWN_INSTRUMENTS, (array)($_POST['instruments'] ?? [])));
    $free = array_filter(array_map('trim', explode(',', $_POST['instruments_free'] ?? '')));
    return implode(', ', array_unique(array_merge($selected, $free)));
}

function member_or_404(int $id): array
{
    $st = db()->prepare('SELECT m.*, u.id AS user_id, u.email, u.role, u.disabled_at, u.last_login_at
                           FROM partitions_members m
                           LEFT JOIN partitions_users u ON u.member_id = m.id
                          WHERE m.id = ? AND m.deleted_at IS NULL');
    $st->execute([$id]);
    $member = $st->fetch();
    if (!$member) {
        http_response_code(404);
        exit(t('Membre introuvable.'));
    }
    return $member;
}

function active_admin_count(): int
{
    return (int)db()->query("SELECT COUNT(*) c FROM partitions_users
                              WHERE role = 'admin' AND disabled_at IS NULL")->fetch()['c'];
}

/** Raisons empêchant la suppression logique d'un membre (vide = supprimable). */
function member_delete_blockers(array $member): array
{
    $reasons = [];
    if ($member['user_id']) {
        $reasons[] = t('ce membre a un compte de connexion (utilisez la désactivation)');
    }
    $checks = [
        ['SELECT COUNT(*) c FROM partitions_song_member_configs WHERE member_id = ?',
         t('variante(s) habituelle(s) sur des partitions')],
        ['SELECT COUNT(*) c FROM partitions_set_item_configs WHERE member_id = ?',
         t('surcharge(s) de variante dans des sets')],
        ['SELECT COUNT(*) c FROM partitions_invitations
           WHERE member_id = ? AND accepted_at IS NULL AND revoked_at IS NULL AND expires_at >= ?',
         t('invitation en attente (révoquez-la d’abord)')],
    ];
    foreach ($checks as [$sql, $label]) {
        $st = db()->prepare($sql);
        $st->execute(str_contains($sql, 'expires_at') ? [$member['id'], now()] : [$member['id']]);
        $n = (int)$st->fetch()['c'];
        if ($n > 0) {
            $reasons[] = "$n $label";
        }
    }
    return $reasons;
}

function send_invitation(array $admin, array $member, string $email): void
{
    // Toute invitation en attente précédente est invalidée.
    db()->prepare('UPDATE partitions_invitations SET revoked_at = ?
                    WHERE member_id = ? AND accepted_at IS NULL AND revoked_at IS NULL')
        ->execute([now(), $member['id']]);
    $token = bin2hex(random_bytes(32));
    db()->prepare('INSERT INTO partitions_invitations (member_id, email, token_hash, expires_at, created_by, created_at)
                   VALUES (?,?,?,?,?,?)')
        ->execute([$member['id'], $email, hash('sha256', $token),
                   date('Y-m-d H:i:s', time() + 7 * 86400), $admin['id'], now()]);
    in_language(member_language((int)$member['id']), fn() => send_mail($email, t('Invitation — Partitions du groupe'),
        t("Bonjour %s,\n\nVous êtes invité sur le site des partitions du groupe.\nLien valable 7 jours pour créer votre compte :", $member['display_name']) . "\n"
        . config()['base_url'] . "/invite?token=$token\n"));
}
