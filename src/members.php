<?php
declare(strict_types=1);

// Membres : instruments, suppression et invitations.

// Instruments courants du groupe (cases à cocher, champ libre en plus).
const KNOWN_INSTRUMENTS = ['Guitare', 'Chant', 'Basse', 'Batterie', 'Percussions',
                           'Clavier', 'Harmonica', 'Slide', '12 cordes'];

/** Cases à cocher instruments + champ libre, pré-cochées depuis la valeur stockée. */
function instruments_fields(?string $current): string
{
    $parts = array_filter(array_map('trim', explode(',', (string)$current)));
    $knownLower = array_map(fn($i) => mb_strtolower($i), KNOWN_INSTRUMENTS);
    $free = [];
    $html = '<fieldset class="instruments"><legend>Instruments du membre '
        . hint_html('Instruments du membre',
            'Profil général : de quoi joue ce membre dans le groupe. Descriptif, sans effet sur les partitions ni les sets.')
        . '</legend>';
    foreach (KNOWN_INSTRUMENTS as $inst) {
        $checked = in_array(mb_strtolower($inst), array_map(fn($p) => mb_strtolower($p), $parts), true);
        $html .= '<label class="check"><input type="checkbox" name="instruments[]" value="'
               . e($inst) . '"' . ($checked ? ' checked' : '') . '> ' . e($inst) . '</label>';
    }
    foreach ($parts as $p) {
        if (!in_array(mb_strtolower($p), $knownLower, true)) {
            $free[] = $p;
        }
    }
    $html .= '<label>Autre(s) instrument(s), séparés par des virgules '
           . '<input name="instruments_free" value="' . e(implode(', ', $free)) . '" '
           . 'placeholder="Violon, trompette…"></label></fieldset>';
    return $html;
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
        exit('Membre introuvable.');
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
        $reasons[] = 'ce membre a un compte de connexion (utilisez la désactivation)';
    }
    $checks = [
        ['SELECT COUNT(*) c FROM partitions_song_member_configs WHERE member_id = ?',
         'variante(s) habituelle(s) sur des partitions'],
        ['SELECT COUNT(*) c FROM partitions_set_item_configs WHERE member_id = ?',
         'surcharge(s) de variante dans des sets'],
        ['SELECT COUNT(*) c FROM partitions_invitations
           WHERE member_id = ? AND accepted_at IS NULL AND revoked_at IS NULL AND expires_at >= ?',
         'invitation en attente (révoquez-la d’abord)'],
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
    send_mail($email, 'Invitation — Partitions du groupe',
        "Bonjour " . $member['display_name'] . ",\n\n"
        . "Vous êtes invité sur le site des partitions du groupe.\n"
        . "Lien valable 7 jours pour créer votre compte :\n"
        . config()['base_url'] . "/invite?token=$token\n");
}
