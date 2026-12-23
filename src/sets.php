<?php
declare(strict_types=1);

// Sets de concert : droits, contenu résolu et bloc hors-ligne.

function owns_set(array $set, array $user): bool
{
    // Propriété par membre (un musicien sans compte peut avoir ses sets,
    // créés en impersonation) ; repli sur le compte pour l'historique.
    if (!empty($set['created_by_member_id'])) {
        return (int)$set['created_by_member_id'] === (int)$user['member_id'];
    }
    return $user['id'] !== null && (int)($set['created_by'] ?? 0) === (int)$user['id'];
}

function set_or_404(int $id, array $user): array
{
    $st = db()->prepare('SELECT * FROM partitions_sets WHERE id = ? AND deleted_at IS NULL');
    $st->execute([$id]);
    $set = $st->fetch();
    // Set privé : propriétaire seul, admin compris (décision 21/12/2026).
    if (!$set || ($set['visibility'] === 'private' && !owns_set($set, $user))) {
        http_response_code(404);
        exit('Set introuvable.');
    }
    return $set;
}

/**
 * Bouton « Préparer le set hors-ligne » (public/assets/set-offline.js) :
 * la page du set, la liste des sets, et pour chaque morceau le mode Jouer
 * du set et la fiche, où mène la croix du mode Jouer.
 */
function set_offline_html(array $set, array $items, array $user): string
{
    $songs = [];
    foreach ($items as $it) {
        $songs[] = ['titre' => $it['title'], 'urls' => [
            '/songs/' . $it['song_uuid'] . '/play?set=' . (int)$set['id'] . '&item=' . (int)$it['id'],
            '/songs/' . $it['song_uuid'],
        ]];
    }
    $data = ['compte' => offline_account_key($user),
             'pages' => ['/sets/' . (int)$set['id'], '/sets'], 'morceaux' => $songs];
    return '<div class="set-offline" id="set-offline" data-set="'
        . e(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)) . '" hidden>'
        . '<button type="button" id="set-offline-btn">Préparer le set hors-ligne</button> '
        . '<span class="muted" id="set-offline-msg" role="status"></span></div>'
        . '<script src="/assets/set-offline.js?v=57" defer></script>';
}

function can_edit_set(array $set, array $user): bool
{
    // Sets partagés : éditables par tous ; privés : propriétaire seul,
    // admin compris (décision 21/12/2026).
    return $set['visibility'] === 'shared' || owns_set($set, $user);
}

/** Éléments d'un set avec durée effective et annotations résolues. */
function set_items(int $setId, ?array $user = null): array
{
    $st = db()->prepare(
        'SELECT i.*, s.title, s.author, s.song_key, s.capo AS song_capo, s.tempo,
                s.owner_member_id, s.visibility AS song_visibility,
                g.duration_seconds AS ref_duration, p.label AS part_label, p.sort_order AS part_order
           FROM partitions_set_items i
           JOIN partitions_songs s ON s.uuid = i.song_uuid
           LEFT JOIN partitions_song_group g ON g.song_uuid = i.song_uuid
           LEFT JOIN partitions_set_parts p ON p.id = i.part_id
          WHERE i.set_id = ?
          ORDER BY COALESCE(p.sort_order, 0), i.position, i.id'
    );
    $st->execute([$setId]);
    $items = $st->fetchAll();
    if ($user !== null) {
        // Ne jamais inclure une privée non visible du lecteur.
        $items = array_values(array_filter($items, fn($it) => can_view_song(
            ['visibility' => $it['song_visibility'], 'owner_member_id' => $it['owner_member_id']], $user)));
    }
    // Variantes : habituelles du morceau, puis surcharges du set, une par
    // membre. Deux requêtes pour tout le set, quel que soit son nombre de
    // morceaux.
    $configs = function (string $sql) use ($setId): array {
        $q = db()->prepare(
            'SELECT c.*, m.display_name, m.avatar_path, m.avatar_updated_at,
                    m.avatar_initials, m.avatar_color, o.label, o.color ' . $sql . '
              ORDER BY c.member_id');
        $q->execute([$setId]);
        return $q->fetchAll();
    };
    $usual = $overrides = [];
    if ($items !== []) {
        foreach ($configs('FROM partitions_song_member_configs c
               JOIN partitions_members m ON m.id = c.member_id
               JOIN partitions_config_options o ON o.id = c.config_option_id
              WHERE c.song_uuid IN
                    (SELECT song_uuid FROM partitions_set_items WHERE set_id = ?)') as $r) {
            $usual[$r['song_uuid']][(int)$r['member_id']] = $r;
        }
        foreach ($configs('FROM partitions_set_item_configs c
               JOIN partitions_set_items i ON i.id = c.set_item_id
               JOIN partitions_members m ON m.id = c.member_id
               JOIN partitions_config_options o ON o.id = c.config_option_id
              WHERE i.set_id = ?') as $r) {
            $r['override'] = true;
            $overrides[(int)$r['set_item_id']][(int)$r['member_id']] = $r;
        }
    }
    foreach ($items as &$it) {
        $it['effective_duration'] = $it['duration_override_seconds'] !== null
            ? (int)$it['duration_override_seconds']
            : ($it['ref_duration'] !== null ? (int)$it['ref_duration'] : null);
        $it['configs'] = array_values(array_replace(
            $usual[$it['song_uuid']] ?? [], $overrides[(int)$it['id']] ?? []));
    }
    unset($it);
    return $items;
}
