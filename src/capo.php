<?php
declare(strict_types=1);

// Capo personnel en mode Jouer. Les accords écrits sont les positions à
// jouer avec le capo du groupe : ce qui s'entend est l'accord écrit monté
// d'autant de demi-tons. Avec un autre capo, les positions changent pour que
// ce qui s'entend reste identique. Un capo choisi ne vaut que pour l'instrument
// affiché (instruments.php).

const CAPO_MAX = 11;

/** Choix du membre pour ce morceau dans ce set, sinon pour le morceau ; null : capo du groupe. */
function member_capo(int $memberId, string $songUuid, int $itemId, string $instrument): ?int
{
    $st = db()->prepare('SELECT capo FROM partitions_member_capos
                          WHERE member_id = ? AND song_uuid = ? AND instrument = ? AND set_item_id IN (0, ?)
                          ORDER BY set_item_id DESC');
    $st->execute([$memberId, $songUuid, $instrument, $itemId]);
    $capo = $st->fetchColumn();
    return $capo === false ? null : (int)$capo;
}

function save_member_capo(int $memberId, string $songUuid, int $itemId, int $capo, string $instrument): void
{
    db()->prepare(is_sqlite()
        ? 'INSERT INTO partitions_member_capos (member_id, song_uuid, instrument, set_item_id, capo, updated_at) VALUES (?,?,?,?,?,?)
           ON CONFLICT(member_id, song_uuid, instrument, set_item_id) DO UPDATE SET capo=excluded.capo, updated_at=excluded.updated_at'
        : 'INSERT INTO partitions_member_capos (member_id, song_uuid, instrument, set_item_id, capo, updated_at) VALUES (?,?,?,?,?,?)
           ON DUPLICATE KEY UPDATE capo=VALUES(capo), updated_at=VALUES(updated_at)')
        ->execute([$memberId, $songUuid, $instrument, $itemId, $capo, now()]);
}

/** Retour au capo du groupe pour ce morceau (0) ou cette ligne de set. */
function delete_member_capo(int $memberId, string $songUuid, int $itemId, string $instrument): void
{
    db()->prepare('DELETE FROM partitions_member_capos WHERE member_id = ? AND song_uuid = ? AND instrument = ? AND set_item_id = ?')
        ->execute([$memberId, $songUuid, $instrument, $itemId]);
}

/** Accords à vide, faciles au début du manche : au moins une corde à vide, rien au-delà de la case 3. */
function is_open_chord(string $chord, string $instrument = 'guitar'): bool
{
    $tokens = fingering_tokens(standard_chord_fingering($chord, $instrument) ?? '', $instrument) ?? [];
    return in_array('0', $tokens, true) && max(array_map('intval', $tokens)) <= 3;
}

/**
 * Les capos possibles et les accords à jouer avec chacun.
 * $sounding : demi-tons entre l'accord écrit et ce qui s'entend.
 *
 * @return array<int, array{chords: string[], easy: bool}> easy : le plus d'accords à vide
 */
function capo_choices(string $lyrics, ?string $key, int $sounding, string $instrument = 'guitar'): array
{
    $written = editor_song_chords($lyrics);
    $choices = $open = [];
    for ($capo = 0; $capo <= CAPO_MAX; $capo++) {
        $chords = array_values(array_unique(array_map(
            fn(string $c): string => transpose_chord($c, $sounding - $capo, $key), $written)));
        $choices[$capo] = ['chords' => $chords, 'easy' => false];
        $open[$capo] = count(array_filter($chords, fn(string $c): bool => is_open_chord($c, $instrument)));
    }
    foreach ($open as $capo => $count) {
        $choices[$capo]['easy'] = $count > 0 && $count === max($open);
    }
    return $choices;
}

/** Bouton « Capo » de l'en-tête et liste des choix qu'il ouvre (play-capo.js). */
function capo_button_html(array $song, int $itemId, int $sounding, int $bandCapo, int $capo, string $instrument): string
{
    $key = (string)$song['song_key'];
    $sound = $key !== '' ? 'sonne en ' . transpose_chord($key, $sounding, $key) : '';
    $rows = '';
    foreach (capo_choices((string)$song['lyrics'], $song['song_key'], $sounding, $instrument) as $value => $choice) {
        $tags = ($value === $bandCapo && $instrument === song_instrument($song) ? '<small class="badge">capo du groupe</small>' : '')
            . ($choice['easy'] ? '<small class="badge capo-easy">accords à vide</small>' : '');
        $rows .= '<li><button type="submit" name="capo" value="' . $value . '"'
            . ($value === $capo ? ' aria-current="true"' : '') . '>'
            . '<span class="capo-fret">' . ($value === 0 ? 'Sans' : $value) . '</span>'
            . '<span class="t">' . e(implode(' ', $choice['chords'])) . ' ' . $tags . '</span></button></li>';
    }
    return '<button id="capo-btn" class="badge' . ($capo !== $bandCapo ? ' mine' : '') . '" type="button"'
        . ' data-choice="capo-dialog" aria-haspopup="dialog" title="Choisir mon capo">'
        . ($capo === 0 ? ($bandCapo === 0 ? 'Capo' : 'Sans capo') : 'Capo ' . $capo)
        . ($capo !== $bandCapo && $sound !== '' ? ' · ' . e($sound) : '') . ' <span aria-hidden="true">▾</span></button>'
        . '<dialog id="capo-dialog" class="play-list play-choice" aria-labelledby="capo-title">'
        . '<div class="play-list-head"><h2 id="capo-title">Mon capo</h2>'
        . '<button id="capo-close" class="play-icon-btn choice-close" type="button" aria-label="Fermer">✕</button></div>'
        . '<form class="play-list-body" method="post" action="/songs/' . e($song['uuid']) . '/capo"'
        . ' data-error="Capo non enregistré : vérifiez le réseau, puis réessayez.">' . csrf_field()
        . '<input type="hidden" name="item" value="' . $itemId . '">'
        . '<input type="hidden" name="instrument" value="' . $instrument . '">'
        . '<p class="muted">Les accords changent pour que le morceau '
        . ($sound !== '' ? '<strong>' . e($sound) . '</strong>' : 'sonne pareil') . ' avec le groupe. '
        . 'Ce choix n’est que pour vous' . ($itemId > 0 ? ', dans ce set' : '') . '.</p>'
        . '<p id="capo-error" class="flash flash-error" role="alert" hidden></p>'
        . '<ol>' . $rows . '</ol></form></dialog>';
}
