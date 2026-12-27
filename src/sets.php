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
        exit(t('Set introuvable.'));
    }
    return $set;
}

/**
 * Bouton « Préparer le set hors-ligne » (public/assets/set-offline.js) :
 * la page du set, son impression, la liste des sets, et pour chaque morceau le mode Jouer
 * du set et la fiche, accessible depuis la liste du mode Jouer.
 */
function set_offline_html(array $set, array $items, array $user): string
{
    $songs = [];
    foreach (set_playable($items) as $it) {
        $songs[] = ['titre' => $it['title'], 'urls' => [
            '/songs/' . $it['song_uuid'] . '/play?set=' . (int)$set['id'] . '&item=' . (int)$it['id'],
            '/songs/' . $it['song_uuid'],
        ]];
    }
    $data = ['compte' => offline_account_key($user),
             'pages' => ['/sets/' . (int)$set['id'], '/sets', '/sets/' . (int)$set['id'] . '/print'], 'morceaux' => $songs];
    return '<div class="set-offline" id="set-offline" data-set="'
        . e(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)) . '" hidden>'
        . '<button type="button" id="set-offline-btn" class="hors-app">' . t('Préparer le set hors-ligne') . '</button> '
        . '<span class="muted" id="set-offline-msg" role="status"></span></div>'
        . '<script src="/assets/set-offline.js?v=80" defer></script>';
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
        'SELECT i.*, s.title, s.author, s.song_key, s.capo AS song_capo, s.tempo, s.instrument, s.deleted_at AS song_deleted_at,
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

/**
 * Morceaux regroupés par partie, dans l'ordre de set_items(). Clé part_id
 * à 0 pour les morceaux sans partie.
 *
 * @return array<int, array{part_id:int, label:string, items:array}>
 */
function set_items_by_part(array $items): array
{
    $groups = [];
    foreach ($items as $it) {
        $id = (int)($it['part_label'] !== null ? $it['part_id'] : 0);
        $groups[$id] ??= ['part_id' => $id, 'label' => $it['part_label'] ?? t('Sans partie'), 'items' => []];
        $groups[$id]['items'][] = $it;
    }
    return array_values($groups);
}

/**
 * Le set dans l'ordre : parties, vides comprises, et pauses. Les morceaux
 * sans partie viennent en premier, sous l'identifiant 0.
 *
 * @return array<int, array{id:int, kind:string, label:string, duration:?int, items:array}>
 */
function set_sections(int $setId, array $items): array
{
    $byPart = array_column(set_items_by_part($items), null, 'part_id');
    $sections = [];
    if (isset($byPart[0])) {
        $sections[] = ['id' => 0, 'kind' => 'set', 'label' => $byPart[0]['label'],
                       'duration' => null, 'items' => $byPart[0]['items']];
    }
    $st = db()->prepare('SELECT * FROM partitions_set_parts WHERE set_id = ? ORDER BY sort_order, id');
    $st->execute([$setId]);
    foreach ($st->fetchAll() as $p) {
        $sections[] = ['id' => (int)$p['id'], 'kind' => $p['kind'], 'label' => $p['label'],
                       'duration' => $p['duration_seconds'] !== null ? (int)$p['duration_seconds'] : null,
                       'items' => $byPart[(int)$p['id']]['items'] ?? []];
    }
    return $sections;
}

/** « morceau » au singulier ou au pluriel : zéro est pluriel en anglais. */
function songs_word(int $count): string
{
    return $count > 1 || ($count === 0 && language() === 'en') ? t('morceaux') : t('morceau');
}

/** « 12 morceaux · 40:04 + 2 sans durée » : une durée manquante se voit. */
function set_count_text(int $count, int $seconds, int $missing): string
{
    $text = $count . ' ' . songs_word($count);
    $duration = set_duration_text($seconds, $count > 0 ? $missing : 0);
    return $text . ($duration !== '' ? ' · ' . $duration : '');
}

function set_duration_text(int $seconds, int $missing): string
{
    $parts = [];
    if ($seconds > 0) {
        $parts[] = $seconds >= 3600
            ? sprintf('%d h %02d', intdiv($seconds, 3600), intdiv($seconds % 3600, 60))
            : fmt_duration($seconds);
    }
    if ($missing > 0) {
        $parts[] = $missing . ' ' . t('sans durée');
    }
    return implode(' + ', $parts);
}

/** @return array{0:int, 1:int} durée connue en secondes, morceaux sans durée ; ceux de la corbeille ne comptent pas */
function set_durations(array $items): array
{
    $items = set_playable($items);
    $known = array_filter(array_column($items, 'effective_duration'), fn($d) => $d !== null);
    return [(int)array_sum($known), count($items) - count($known)];
}

/** « 2026-08-15 » -> « 15 août 2026 ». Sans l'extension intl. */
function set_date_text(?string $date): string
{
    $t = $date ? date_create_immutable($date) : false;
    if (!$t) {
        return '';
    }
    $months = [t('janvier'), t('février'), t('mars'), t('avril'), t('mai'), t('juin'), t('juillet'),
               t('août'), t('septembre'), t('octobre'), t('novembre'), t('décembre')];
    $day = (int)$t->format('j');
    return ($day === 1 ? t('1er') : $day) . ' ' . $months[(int)$t->format('n') - 1] . ' ' . $t->format('Y');
}

/** Pavé date de la liste des sets. */
function set_day_html(?string $date): string
{
    $text = set_date_text($date);
    if ($text === '') {
        return '<span class="set-day muted" aria-hidden="true">—</span>';
    }
    [$day, $month, $year] = explode(' ', $text);
    return '<span class="set-day"><strong>' . e($day) . '</strong> ' . e($month) . ' ' . e($year) . '</span>';
}

/**
 * Sets à venir (le plus proche d'abord), sans date, puis passés (le plus
 * récent d'abord). Les groupes vides sont absents.
 *
 * @return array<string, array>
 */
function set_groups(array $sets, string $today): array
{
    $groups = ['À venir' => [], 'Sans date' => [], 'Passés' => []]; // clés, traduites à l'affichage
    foreach ($sets as $s) {
        $date = (string)($s['event_date'] ?? '');
        $groups[$date === '' ? 'Sans date' : ($date >= $today ? 'À venir' : 'Passés')][] = $s;
    }
    usort($groups['À venir'], fn($a, $b) => $a['event_date'] <=> $b['event_date']);
    usort($groups['Passés'], fn($a, $b) => $b['event_date'] <=> $a['event_date']);
    return array_filter($groups, fn($g) => $g !== []);
}

function set_play_url(int $setId, array $item): string
{
    return '/songs/' . $item['song_uuid'] . '/play?set=' . $setId . '&item=' . (int)$item['id'];
}

/** Morceaux encore au répertoire : les autres n'ont plus de partition à ouvrir. */
function set_playable(array $items): array
{
    return array_values(array_filter($items, fn($it) => $it['song_deleted_at'] === null));
}

/** Repères du set pendant le jeu : position, précédent, titre suivant. */
function set_play_bar_html(int $setId, array $items, array $sections, array $current): string
{
    $playable = set_playable($items);
    $index = array_search((int)$current['id'], array_map(fn($it) => (int)$it['id'], $playable), true);
    $prev = $playable[$index - 1] ?? null;
    $next = $playable[$index + 1] ?? null;
    if ($next === null) {
        $announce = '<span class="play-next muted">' . t('Dernier morceau du set') . '</span>';
    } else {
        // Changement de partie : l'annoncer, avec la pause qui les sépare.
        $before = [];
        if ((int)$next['part_id'] !== (int)$current['part_id']) {
            $ids = array_column($sections, 'id');
            $from = (int)array_search((int)$current['part_id'], $ids, true);
            $to = (int)array_search((int)$next['part_id'], $ids, true);
            foreach (array_slice($sections, $from + 1, max(0, $to - $from - 1)) as $s) {
                if ($s['kind'] === 'pause') {
                    $before[] = $s['label'];
                }
            }
            $before[] = (string)$next['part_label'];
        }
        $announce = '<a class="button play-next" href="' . e(set_play_url($setId, $next)) . '" aria-label="' . t('Morceau suivant du set :') . ' '
            . e(implode(', ', [...$before, $next['title']])) . '"><span><small>'
            . e($before !== [] ? implode(' · ', array_filter($before)) : t('Suivant')) . '</small>' . e($next['title'])
            . '</span><span aria-hidden="true">⏭</span></a>';
    }
    return '<div class="play-set">'
        . '<button id="set-list-btn" class="play-list-btn" type="button" aria-haspopup="dialog" aria-label="' . t('Liste du set, morceau %s sur', ($index + 1)) . ' ' . count($playable) . '" title="' . t('Liste du set') . '"><span aria-hidden="true">☰</span> '
        . ($index + 1) . '/' . count($playable) . '</button>'
        . ($prev !== null ? '<a class="button play-icon-btn" href="' . e(set_play_url($setId, $prev))
            . '" aria-label="' . t('Morceau précédent du set') . '" title="' . t('Précédent :') . ' ' . e($prev['title']) . '">⏮</a>' : '')
        . $announce . '</div>';
}

/**
 * Précédent et suivant en plein écran, au-dessus de jouer/pause. play.js les
 * relie aux liens de la barre du set et change de morceau sans recharger la
 * page : une navigation ferait sortir du plein écran.
 */
function set_play_float_html(): string
{
    $button = fn(string $id, string $label, string $path) => '<button id="' . $id . '" class="float-nav" type="button" aria-label="'
        . $label . '" title="' . $label . '"><svg viewBox="0 0 24 24" fill="currentColor" stroke="currentColor" stroke-width="2" '
        . 'stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="' . $path . '"/></svg></button>';
    return '<div id="float-set" class="float-set">'
        . $button('float-prev', t('Morceau précédent du set'), 'M19 5v14L9 12ZM5 5v14')
        . $button('float-next', t('Morceau suivant du set'), 'M5 5v14l10-7ZM19 5v14')
        . '</div><p id="play-status" class="play-status" role="status"></p>';
}

/** Liste du set ouverte par-dessus la partition, qui continue de défiler. */
function set_play_list_html(array $set, array $sections, array $current): string
{
    $html = '';
    foreach ($sections as $s) {
        if ($s['kind'] === 'pause') {
            $html .= set_pause_html($s);
            continue;
        }
        if ($s['items'] === []) {
            continue;
        }
        $html .= '<h3>' . e($s['label']) . '</h3><ol>';
        foreach ($s['items'] as $n => $it) {
            $text = '<span class="pos">' . ($n + 1) . '</span><span class="t">' . e($it['title']) . '</span><span class="set-key">'
                . ($it['song_key'] ? e(transpose_chord($it['song_key'], (int)$it['transpose_semitones'], $it['song_key'])) : '') . '</span>';
            $html .= '<li>' . ($it['song_deleted_at'] !== null ? '<span class="muted">' . $text . '</span>'
                : '<a href="' . e(set_play_url((int)$set['id'], $it)) . '"'
                  . ((int)$it['id'] === (int)$current['id'] ? ' aria-current="page"' : '') . '>' . $text . '</a>') . '</li>';
        }
        $html .= '</ol>';
    }
    return '<dialog id="set-list" class="play-list" aria-labelledby="set-list-title"><div class="play-list-head"><h2 id="set-list-title">'
        . e($set['name']) . '</h2><button id="set-list-close" class="play-icon-btn" type="button" aria-label="' . t('Fermer la liste') . '">✕</button></div>'
        . '<div class="play-list-body">' . $html . '<p><a class="button" href="/songs/' . e($current['song_uuid'])
        . '">' . t('Fiche du morceau en cours') . '</a></p></div></dialog>';
}

/** @return array<int, string> adresse du mode Jouer sur le premier morceau visible de chaque set */
function set_first_items(array $user): array
{
    $rows = db()->query(
        'SELECT i.id, i.set_id, i.song_uuid, s.visibility, s.owner_member_id
           FROM partitions_set_items i
           JOIN partitions_songs s ON s.uuid = i.song_uuid AND s.deleted_at IS NULL
           LEFT JOIN partitions_set_parts p ON p.id = i.part_id
          ORDER BY i.set_id, COALESCE(p.sort_order, 0), i.position, i.id')->fetchAll();
    $first = [];
    foreach ($rows as $r) {
        if (!isset($first[(int)$r['set_id']]) && can_view_song($r, $user)) {
            $first[(int)$r['set_id']] = set_play_url((int)$r['set_id'], $r);
        }
    }
    return $first;
}

/** « 15 août 2026 · Calvignac · 12 morceaux · 40:04 · partagé · brouillon » */
function set_infos_text(array $set, array $items): string
{
    [$seconds, $missing] = set_durations($items);
    return implode(' · ', array_filter([
        set_date_text($set['event_date']),
        (string)($set['place'] ?? ''),
        set_count_text(count(set_playable($items)), $seconds, $missing),
        $set['visibility'] === 'shared' ? t('partagé') : t('privé'),
        $set['status'] === 'final' ? t('figé') : t('brouillon'),
    ], fn($x) => $x !== ''));
}

/** Titre et résumé, communs à la lecture et à l'édition. $live : résumé mis à jour par set-order.js. */
function set_header_html(array $set, array $items, bool $live = false): string
{
    return '<p class="set-back"><a href="/sets">‹ Sets</a></p><h1>' . e($set['name']) . '</h1>'
        . '<p class="muted' . ($live ? '' : ' hors-app') . '" id="set-summary">' . e(set_infos_text($set, $items)) . '</p>';
}

/** Lecture sur téléphone : date et lieu, puis les chiffres du set. */
function set_figures_html(array $set, array $items, array $sections): string
{
    [$seconds, $missing] = set_durations($items);
    $count = count(set_playable($items));
    $pause = array_sum(array_column(array_filter($sections, fn($s) => $s['kind'] === 'pause'), 'duration'));
    $figures = [[(string)$count, songs_word($count)], [$seconds > 0 ? set_duration_text($seconds, 0) : '—',
        $missing > 0 ? t('et %s sans durée', $missing) : t('de musique')]];
    if ($pause > 0) {
        $figures[] = [set_duration_text($pause, 0), t('de pause')];
    }
    return '<div class="app-only"><p class="muted">' . e(implode(' · ', array_filter([set_date_text($set['event_date']),
            (string)($set['place'] ?? ''), $set['visibility'] === 'shared' ? t('Partagé avec le groupe') : t('Privé'),
            $set['status'] === 'final' ? t('Figé') : ''], fn($x) => $x !== ''))) . '</p><div class="chiffres">'
        . implode('', array_map(fn($f) => '<div><b>' . e($f[0]) . '</b><small>' . e($f[1]) . '</small></div>', $figures)) . '</div></div>';
}

/** $partId : repère de l'édition, où la durée change sans recharger. */
function set_part_heading(string $label, array $items, ?int $partId = null): string
{
    return '<div class="set-part"><h2>' . e($label) . '</h2><span class="muted"'
        . ($partId !== null ? ' data-duration="' . $partId . '"' : '') . '>'
        . e(set_duration_text(...set_durations($items))) . '</span></div>';
}

function set_pause_html(array $section): string
{
    return '<div class="set-pause"><span>' . e($section['label']) . '</span>'
        . ($section['duration'] ? '<span class="muted">' . fmt_duration($section['duration']) . '</span>' : '') . '</div>';
}

/** Une ligne de morceau ; en édition, le titre n'est pas un lien. */
function set_item_html(array $set, array $it, int $number, array $user, bool $link = true): string
{
    $title = $it['highlight'] ? '<mark>' . e($it['title']) . '</mark>' : e($it['title']);
    $badges = array_filter([trim(instrument_badge_html($it))]);
    foreach ($it['configs'] as $c) {
        $badges[] = '<span class="badge badge-member' . variant_text_class($c['color']) . '" style="background:'
                  . e($c['color'] ?: '#444') . '">' . avatar_html($c)
                  . e($c['display_name'] . ' : ' . $c['label'] . (!empty($c['override']) ? ' *' : ''))
                  . '</span>';
    }
    if ($it['capo'] !== null) {
        $badges[] = '<span class="badge">Capo ' . (int)$it['capo'] . '</span>';
    }
    if ($it['choir_level'] > 0) {
        $badges[] = '<span class="badge">' . e(str_repeat('🧡', (int)$it['choir_level'])) . '</span>';
    }
    if ($it['recording']) {
        $badges[] = '<span class="badge">' . e($it['recording']) . '</span>';
    }
    return '<div class="set-line"><span class="pos">' . $number . '</span>'
        . ($link && $it['song_deleted_at'] === null ? '<a class="set-song" href="' . e(set_play_url((int)$set['id'], $it)) . '">' . $title . '</a> '
            : '<span class="set-song">' . $title . '</span> ')
        . song_visibility_badge(['visibility' => $it['song_visibility'],
              'owner_member_id' => $it['owner_member_id']], $user)
        . ($it['song_deleted_at'] !== null ? '<span class="badge">' . t('supprimé du répertoire') . '</span>' : '')
        . '<span class="muted set-time">' . ($it['effective_duration'] !== null
              ? fmt_duration((int)$it['effective_duration'])
                . ($it['duration_override_seconds'] !== null ? ' (' . t('adaptée') . ')' : '') : '') . '</span>'
        . '<span class="set-key">' . ($it['song_key']
              ? e(transpose_chord($it['song_key'], (int)$it['transpose_semitones'], $it['song_key'])) : '') . '</span></div>'
        . ($badges !== [] ? '<div class="set-badges">' . implode(' ', $badges) . '</div>' : '')
        . ($it['note'] ? '<div class="note">' . e($it['note']) . '</div>' : '');
}

/** Un morceau en édition : toucher sa ligne ouvre ses réglages. */
function set_item_edit_html(array $set, array $it, int $number, array $user): string
{
    $action = '/sets/' . (int)$set['id'] . '/items/' . (int)$it['id'];
    return '<li class="set-item" data-item="' . (int)$it['id'] . '" data-song="' . e($it['song_uuid']) . '" data-title="' . e($it['title']) . '">'
        . '<details><summary>' . set_item_html($set, $it, $number, $user, false) . '</summary>'
        . '<form method="post" action="' . $action . '">' . csrf_field()
        . '<div class="form-grid form-grid-compact">'
        . '<label>' . t('Transposition (demi-tons)') . ' <input type="number" name="transpose" value="' . (int)$it['transpose_semitones'] . '"></label>'
        . '<label>' . t('Capo du set') . ' <input type="number" name="capo" value="' . e((string)($it['capo'] ?? '')) . '"></label>'
        . '<label>' . t('Durée adaptée') . ' <input name="duration_override" placeholder="' . t('m:ss, vide = référence') . '" value="'
            . ($it['duration_override_seconds'] !== null ? fmt_duration((int)$it['duration_override_seconds']) : '') . '"></label>'
        . '<label>' . t('Chœurs (0-3)') . ' <input type="number" name="choir_level" min="0" max="3" value="' . (int)$it['choir_level'] . '"></label>'
        . '<label>' . t('Enregistrement') . ' <select name="recording"><option value="">—</option>'
        . '<option' . ($it['recording'] === 'record' ? ' selected' : '') . '>record</option>'
        . '<option' . ($it['recording'] === 'multitrack' ? ' selected' : '') . '>multitrack</option></select></label>'
        . '<label class="field-wide">' . t('Note libre') . ' <input name="note" value="' . e($it['note'] ?? '') . '"></label>'
        . '<label class="check field-wide"><input type="checkbox" name="highlight" value="1"'
        . ($it['highlight'] ? ' checked' : '') . '> ' . t('Surligner dans la liste et à l’impression') . '</label></div>'
        . '<button>' . t('Enregistrer') . '</button></form>'
        . '<form method="post" action="' . $action . '/override-config" class="variant-override-form">' . csrf_field()
        . '<div class="form-grid">'
        . '<label>' . t('Surcharge variante — membre') . ' <select name="member_id" class="variant-member"></select></label>'
        . '<label>' . t('Variante pour ce set') . ' '
            . hint_html(t('Variante pour ce set'),
                t('Remplace la variante habituelle de ce membre pour ce concert seulement, parmi celles cochées dans son profil. « Aucune » retire la surcharge.'))
        . ' <select name="config_option_id" class="variant-select"></select></label></div>'
        . '<button>' . t('Surcharge') . '</button></form>'
        . '<form method="post" action="' . $action . '/move" class="inline set-move">' . csrf_field()
        . '<button name="dir" value="up">↑</button><button name="dir" value="down">↓</button></form> '
        . '<form method="post" action="' . $action . '/remove" class="inline">' . csrf_field()
        . '<button class="danger-btn">' . t('Retirer du set') . '</button></form></details></li>';
}

/**
 * Le contenu du set change : toute page d'édition déjà ouverte est périmée.
 * Avec $revision, n'agit que si le set n'a pas changé depuis et n'est pas
 * figé ; faux sinon. En première écriture d'une transaction, verrouille le
 * set : deux envois simultanés ne peuvent pas passer tous les deux.
 */
function set_touch(int $setId, ?int $revision = null): bool
{
    $st = db()->prepare('UPDATE partitions_sets SET revision = revision + 1, updated_at = ? WHERE id = ?'
        . ($revision !== null ? " AND revision = ? AND status <> 'final' AND deleted_at IS NULL" : ''));
    $st->execute([now(), $setId, ...($revision !== null ? [$revision] : [])]);
    return $st->rowCount() === 1;
}

/** Textes de l'écran d'édition à rafraîchir après un changement sans rechargement. */
function set_edit_state(array $set, int $revision, array $user): array
{
    $items = set_items((int)$set['id'], $user);
    $durations = $confirms = [];
    foreach (set_sections((int)$set['id'], $items) as $s) {
        if ($s['kind'] === 'set') {
            $durations[$s['id']] = set_duration_text(...set_durations($s['items']));
            $confirms[$s['id']] = set_part_confirm($s);
        }
    }
    // Liste « sans partie » vidée : absente des parties, sa durée s'efface.
    $durations[0] ??= '';
    return ['revision' => $revision, 'infos' => set_infos_text($set, $items),
            'durations' => (object)$durations, 'confirms' => (object)$confirms];
}

/**
 * Enregistre l'ordre complet d'un set : parties (0 = sans partie) et leurs
 * morceaux. Refusé si le set a changé depuis la révision annoncée, ou si la
 * liste n'est pas exactement celle des morceaux visibles. Une partition
 * privée que le lecteur ne voit pas garde sa partie et son rang.
 *
 * @return array{0:int, 1:array} code HTTP et réponse JSON
 */
function save_set_order(array $set, array $body, array $user): array
{
    $setId = (int)$set['id'];
    $order = [];
    $sent = [];
    foreach (is_array($body['parts'] ?? null) ? $body['parts'] : [] as $part) {
        $partId = is_array($part) ? ($part['id'] ?? null) : null;
        $ids = is_array($part) ? ($part['items'] ?? null) : null;
        if (!is_int($partId) || isset($order[$partId]) || !is_array($ids)
            || array_filter($ids, fn($id) => !is_int($id)) !== []) {
            return [422, ['error' => t('Ordre du set illisible.')]];
        }
        $order[$partId] = array_values($ids);
        array_push($sent, ...$order[$partId]);
    }
    db()->beginTransaction();
    try {
        if (!set_touch($setId, is_int($body['revision'] ?? null) ? $body['revision'] : 0)) {
            db()->rollBack();
            return [409, ['error' => t('Ce set a été modifié ailleurs entre-temps.')]];
        }
        $st = db()->prepare("SELECT id FROM partitions_set_parts WHERE set_id = ? AND kind = 'set'");
        $st->execute([$setId]);
        $partIds = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
        $visible = array_map(fn($it) => (int)$it['id'], set_items($setId, $user));
        $expected = $visible;
        sort($expected);
        sort($sent);
        if ($sent !== $expected || array_diff(array_keys($order), $partIds, [0]) !== []) {
            db()->rollBack();
            return [422, ['error' => t('L’ordre envoyé ne correspond pas aux morceaux du set.')]];
        }
        foreach (set_items_by_part(set_items($setId)) as $group) {
            foreach ($group['items'] as $rank => $it) {
                if (!in_array((int)$it['id'], $visible, true)) {
                    $order[$group['part_id']] ??= [];
                    array_splice($order[$group['part_id']], $rank, 0, [(int)$it['id']]);
                }
            }
        }
        $st = db()->prepare('UPDATE partitions_set_items SET part_id = ?, position = ? WHERE id = ? AND set_id = ?');
        foreach ($order as $partId => $ids) {
            foreach ($ids as $position => $id) {
                $st->execute([$partId ?: null, $position, $id, $setId]);
            }
        }
        journal((int)$user['id'], 'set.order', 'set', $setId);
        db()->commit();
    } catch (Throwable $e) {
        if (db()->inTransaction()) {
            db()->rollBack();
        }
        throw $e;
    }
    return [200, set_edit_state($set, $body['revision'] + 1, $user)];
}

function set_part_confirm(array $section): string
{
    $songCount = count($section['items']);
    return t('Supprimer %s « %s »', ($section['kind'] === 'pause' ? t('la pause') : t('la partie')), $section['label'])
        . match (true) {
            $songCount === 0 => '',
            $songCount === 1 => ' ' . t('et retirer son morceau du set'),
            default => ' ' . t('et retirer ses %s morceaux du set', $songCount),
        } . t(' ?');
}

/** Renommer, déplacer ou supprimer une partie ou une pause. */
function set_part_form_html(string $url, array $section, bool $first, bool $last, bool $deletable): string
{
    $action = $url . '/parts/' . $section['id'];
    $pause = $section['kind'] === 'pause';
    $what = $pause ? t('la pause') : t('la partie');
    $move = fn(string $dir, string $text, bool $on): string => $on
        ? '<form method="post" action="' . $action . '/move" class="inline">' . csrf_field()
          . '<button class="small" name="dir" value="' . $dir . '">' . $text . '</button></form> ' : '';
    return '<details class="set-part-edit"><summary>' . t('Modifier') . ' ' . $what . '</summary>'
        . '<form method="post" action="' . $action . '">' . csrf_field()
        . '<label class="field-medium">' . t('Nom de') . ' ' . $what . ' <input name="label" required maxlength="255" value="'
        . e($section['label']) . '"></label>' . ($pause ? set_pause_minutes_field($section['duration']) : '')
        . '<button>' . ($pause ? t('Enregistrer la pause') : t('Renommer')) . '</button></form>'
        . '<div class="set-actions">'
        . $move('up', t('Placer avant'), !$first) . $move('down', t('Placer après'), !$last)
        . ($deletable
            ? '<form method="post" action="' . $action . '/delete" class="inline" data-part-delete="' . $section['id']
              . '" data-confirm="' . e(set_part_confirm($section))
              . '" onsubmit="return confirm(this.dataset.confirm)">' . csrf_field()
              . '<button class="small danger-btn">' . t('Supprimer') . ' ' . $what . '</button></form>' : '')
        . '</div></details>';
}

function set_pause_minutes_field(?int $seconds): string
{
    return '<label class="field-medium">' . t('Durée en minutes, facultative') . ' <input type="number" name="minutes" min="0" max="600" value="'
        . ($seconds ? intdiv($seconds, 60) : '') . '"></label>';
}

/** Durée d'une pause reçue en minutes ; vide, nulle ou illisible -> null. */
function set_pause_seconds(array $post): ?int
{
    $minutes = trim((string)($post['minutes'] ?? ''));
    return ctype_digit($minutes) && (int)$minutes > 0 ? min(600, (int)$minutes) * 60 : null;
}

function set_part_label(array $post, ?string $default = null): string
{
    $label = mb_substr(trim((string)($post['label'] ?? '')), 0, 255);
    return $label !== '' ? $label : $default;
}

/** Champs nom, date, lieu, visibilité ; $set null à la création. */
function set_infos_fields(?array $set, bool $withVisibility): string
{
    $private = ($set['visibility'] ?? 'shared') === 'private';
    return '<div class="form-grid">'
        . '<label class="field-wide">' . t('Nom') . ' <input name="name" required maxlength="255" placeholder="' . t('Concert du…') . '" value="'
        . e($set['name'] ?? '') . '"></label>'
        . '<label>Date <input type="date" name="event_date" value="' . e($set['event_date'] ?? '') . '"></label>'
        . '<label>' . t('Lieu') . ' <input name="place" maxlength="255" value="' . e($set['place'] ?? '') . '"></label>'
        . ($withVisibility
            ? '<label>' . t('Visibilité') . ' <select name="visibility"><option value="shared">' . t('Partagé avec le groupe') . '</option>'
              . '<option value="private"' . ($private ? ' selected' : '') . '>' . t('Privé') . '</option></select></label>' : '')
        . '</div>';
}

/**
 * Informations d'un set reçues d'un formulaire. Avec $set, la visibilité
 * absente reste inchangée ; seul le propriétaire peut la changer.
 *
 * @return array{0:array, 1:?string} valeurs et message d'erreur éventuel
 */
function set_infos_from_post(array $post, ?array $set = null, ?array $user = null): array
{
    $date = trim((string)($post['event_date'] ?? ''));
    $visibility = (string)($post['visibility'] ?? ($set['visibility'] ?? 'shared'));
    $infos = [
        'name' => mb_substr(trim((string)($post['name'] ?? '')), 0, 255),
        'event_date' => $date !== '' ? $date : null,
        'place' => mb_substr(trim((string)($post['place'] ?? '')), 0, 255),
        'visibility' => $visibility === 'private' ? 'private' : 'shared',
    ];
    if ($infos['name'] === '') {
        return [$infos, t('Donnez un nom au set.')];
    }
    if ($date !== '' && !(preg_match('/^(\d{4})-(\d\d)-(\d\d)$/', $date, $d)
            && checkdate((int)$d[2], (int)$d[3], (int)$d[1]))) {
        return [$infos, t('Date du set invalide.')];
    }
    if ($set !== null && $infos['visibility'] !== $set['visibility']) {
        if (!owns_set($set, $user)) {
            return [$infos, t('Seul le propriétaire du set peut changer sa visibilité.')];
        }
        if ($infos['visibility'] === 'shared') {
            // Même règle qu'à l'ajout : pas de partition privée dans un set partagé.
            $st = db()->prepare("SELECT COUNT(*) FROM partitions_set_items i
                                   JOIN partitions_songs s ON s.uuid = i.song_uuid
                                  WHERE i.set_id = ? AND s.visibility = 'private'");
            $st->execute([$set['id']]);
            if ((int)$st->fetchColumn() > 0) {
                return [$infos, t('Ce set contient une partition privée : rendez-la publique ou retirez-la avant de partager le set.')];
            }
        }
    }
    return [$infos, null];
}

/**
 * Copie un set (parties, morceaux, annotations, surcharges, capos personnels) en brouillon,
 * sous les informations données. Les partitions privées qui ne peuvent pas
 * figurer dans la copie sont laissées de côté.
 */
function duplicate_set(array $set, array $infos, array $user): int
{
    return in_transaction(function () use ($set, $infos, $user): int {
        db()->prepare('INSERT INTO partitions_sets (name, event_date, place, visibility, status, parent_set_id, created_by, created_by_member_id, created_at, updated_at)
                       VALUES (?,?,?,?,?,?,?,?,?,?)')
            ->execute([$infos['name'], $infos['event_date'], $infos['place'], $infos['visibility'],
                       'draft', $set['id'], $user['id'], $user['member_id'], now(), now()]);
        $newId = (int)db()->lastInsertId();
        $partMap = [];
        $st = db()->prepare('SELECT * FROM partitions_set_parts WHERE set_id = ? ORDER BY sort_order');
        $st->execute([$set['id']]);
        foreach ($st->fetchAll() as $p) {
            db()->prepare('INSERT INTO partitions_set_parts (set_id, label, sort_order, kind, duration_seconds) VALUES (?,?,?,?,?)')
                ->execute([$newId, $p['label'], $p['sort_order'], $p['kind'], $p['duration_seconds']]);
            $partMap[$p['id']] = (int)db()->lastInsertId();
        }
        $st = db()->prepare('SELECT i.*, s.owner_member_id, s.visibility AS song_visibility
                               FROM partitions_set_items i
                               JOIN partitions_songs s ON s.uuid = i.song_uuid
                              WHERE i.set_id = ? AND s.deleted_at IS NULL ORDER BY i.position');
        $st->execute([$set['id']]);
        foreach ($st->fetchAll() as $it) {
            if (!can_view_song(['visibility' => $it['song_visibility'],
                    'owner_member_id' => $it['owner_member_id']], $user)) {
                continue;
            }
            if (($it['song_visibility'] ?? 'public') === 'private'
                && ($infos['visibility'] === 'shared'
                    || (int)($it['owner_member_id'] ?? 0) !== (int)$user['member_id'])) {
                continue;
            }
            db()->prepare('INSERT INTO partitions_set_items
                (set_id, part_id, position, song_uuid, transpose_semitones, capo, note, choir_level, recording, duration_override_seconds, highlight)
                VALUES (?,?,?,?,?,?,?,?,?,?,?)')
                ->execute([$newId, $partMap[$it['part_id']] ?? null, $it['position'], $it['song_uuid'],
                           $it['transpose_semitones'], $it['capo'], $it['note'], $it['choir_level'],
                           $it['recording'], $it['duration_override_seconds'], $it['highlight']]);
            $newItem = (int)db()->lastInsertId();
            db()->prepare('INSERT INTO partitions_set_item_configs (set_item_id, member_id, config_option_id)
                           SELECT ?, member_id, config_option_id FROM partitions_set_item_configs WHERE set_item_id = ?')
                ->execute([$newItem, $it['id']]);
            db()->prepare('INSERT INTO partitions_member_capos (member_id, song_uuid, instrument, set_item_id, capo, updated_at)
                           SELECT member_id, song_uuid, instrument, ?, capo, updated_at FROM partitions_member_capos WHERE set_item_id = ?')
                ->execute([$newItem, $it['id']]);
        }
        journal((int)$user['id'], 'set.duplicate', 'set', $newId, ['from' => (int)$set['id']]);
        return $newId;
    });
}
