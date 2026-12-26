<?php
declare(strict_types=1);

// Instruments d'une partition : cordes, accordage et dictionnaire d'accords.
// Ajouter un instrument à cordes commence ici.

/** Cordes de gauche à droite sur le diagramme ; midi : hauteur de la corde à vide. */
const INSTRUMENTS = [
    'guitar' => ['label' => 'Guitare', 'midi' => [40, 45, 50, 55, 59, 64],
                 'strings' => ['Mi', 'La', 'Ré', 'Sol', 'Si', 'mi']],
    // Sol aigu : la première corde n'est pas la plus grave.
    'ukulele' => ['label' => 'Ukulélé', 'midi' => [67, 60, 64, 69],
                  'strings' => ['Sol', 'Do', 'Mi', 'La']],
];

/** Doigtés de ukulélé par type d'accord, de C à B par demi-tons. */
const UKULELE_CHORDS = [
    '' => '0003 1114 2220 0331 4442 2010 3121 0232 5343 2100 3211 4322',
    'm' => '0333 1104 2210 3321 0432 1013 2120 0231 4342 2000 3111 4222',
    '7' => '0001 1112 2223 3334 1202 2313 3424 0212 1323 0100 1211 2322',
    'm7' => '3333 1102 2213 3324 0202 1313 2424 0211 1322 0000 1111 2222',
    'maj7' => '0002 1113 2224 3335 1302 2413 3524 0222 1333 1100 3210 4321',
    '6' => '0000 1111 2222 3333 1102 2213 3324 0202 1313 2424 0211 1322',
    'm6' => '2333 1101 2212 3323 0102 1213 2324 0201 1312 2423 0111 1222',
    'sus2' => '0233 1344 2200 3311 4422 0013 1124 0230 1341 4400 3011 4122',
    'sus4' => '0013 1124 0230 1341 4400 3011 4122 0233 1344 2200 3311 4422',
    '7sus4' => '0011 1122 2233 3344 2202 3313 4424 0213 1324 0200 1311 2422',
    'add9' => '0203 1314 2425 0311 1422 0010 1121 2232 3343 2102 3213 4324',
    '9' => '0201 1312 2423 0111 1222 2333 1101 2212 3323 0102 1213 2324',
    'm9' => '3335 1302 2413 3524 0222 1333 1100 2211 3322 0002 1113 2224',
    'maj9' => '0202 1313 2424 0211 1322 0000 1111 2222 3333 1102 2213 3324',
    'dim' => '5323 0104 7545 2320 0401 4542 2020 0131 4242 5350 3101 4212',
    'dim7' => '2323 0101 1212 2323 0101 1212 2323 0101 1212 2323 0101 1212',
    'm7b5' => '3323 0102 1213 2324 0201 1312 2423 0111 1222 2333 1101 2212',
    'aug' => '1003 2110 3221 0332 1003 2110 3221 0332 1003 2110 3221 0332',
    'mMaj7' => '4333 1103 2214 3325 0302 1413 2524 0221 1332 1000 2111 3222',
    '5' => '0033 1144 2250 3366 4402 x013 x124 023x 134x 2400 356x 467x',
];

/** Nom d'instrument connu ; tout autre valeur, ou une colonne absente, vaut guitare. */
function instrument_name(mixed $value): string
{
    return is_string($value) && isset(INSTRUMENTS[$value]) ? $value : 'guitar';
}

function song_instrument(array $song): string
{
    return instrument_name($song['instrument'] ?? null);
}

/** Doigté standard d'un accord pour un instrument, ou null s'il n'est pas au dictionnaire. */
function standard_chord_fingering(string $chord, string $instrument): ?string
{
    return $instrument === 'ukulele' ? ukulele_chord_fingering($chord) : chord_fingering($chord);
}

/** Le ukulélé n'a pas de corde grave : D/F# se joue comme D. */
function ukulele_chord_fingering(string $chord): ?string
{
    static $roots = ['C' => 0, 'D' => 2, 'E' => 4, 'F' => 5, 'G' => 7, 'A' => 9, 'B' => 11];
    static $same = ['maj' => '', 'min' => 'm', 'min7' => 'm7', 'min6' => 'm6', 'min9' => 'm9', 'm(maj7)' => 'mMaj7',
                    'sus' => 'sus4', '7sus' => '7sus4', '°' => 'dim', '°7' => 'dim7', 'ø' => 'm7b5', 'ø7' => 'm7b5'];
    if (!preg_match('~^([A-G])([#b]?)(.*?)(?:/[A-G][#b]?)?$~u', $chord, $m)) {
        return null;
    }
    $shapes = UKULELE_CHORDS[$same[$m[3]] ?? $m[3]] ?? null;
    $note = $roots[$m[1]] + ['' => 0, '#' => 1, 'b' => 11][$m[2]];
    return $shapes === null ? null : explode(' ', $shapes)[$note % 12];
}

/** Options d'une liste déroulante d'instruments. */
function instrument_options(string $selected): string
{
    $html = '';
    foreach (INSTRUMENTS as $name => $i) {
        $html .= '<option value="' . $name . '"' . ($name === $selected ? ' selected' : '') . '>' . e($i['label']) . '</option>';
    }
    return $html;
}

/** Badge d'une partition qui n'est pas pour la guitare, instrument habituel du groupe. */
function instrument_badge_html(array $song): string
{
    $instrument = song_instrument($song);
    return $instrument === 'guitar' ? '' : '<span class="badge badge-instrument">' . e(INSTRUMENTS[$instrument]['label']) . '</span> ';
}

/** Instrument qu'un membre a choisi d'afficher pour un morceau, sinon celui de la partition. */
function shown_instrument(int $memberId, array $song): string
{
    $st = db()->prepare('SELECT instrument FROM partitions_member_instruments WHERE member_id = ? AND song_uuid = ?');
    $st->execute([$memberId, $song['uuid']]);
    $choice = $st->fetchColumn();
    return $choice === false ? song_instrument($song) : instrument_name($choice);
}

/** Instrument de la partition : rien à retenir, l'affichage la suivra si elle en change. */
function save_shown_instrument(int $memberId, array $song, string $instrument): void
{
    db()->prepare('DELETE FROM partitions_member_instruments WHERE member_id = ? AND song_uuid = ?')
        ->execute([$memberId, $song['uuid']]);
    if ($instrument !== song_instrument($song)) {
        db()->prepare('INSERT INTO partitions_member_instruments (member_id, song_uuid, instrument, updated_at) VALUES (?,?,?,?)')
            ->execute([$memberId, $song['uuid'], $instrument, now()]);
    }
}

/**
 * Capo de départ d'un instrument. Le capo écrit (partition ou set) est celui
 * de l'instrument de la partition ; l'autre part sans capo et joue les
 * accords qui s'entendent.
 */
function instrument_capo(array $song, string $instrument, int $writtenCapo): int
{
    return $instrument === song_instrument($song) ? $writtenCapo : 0;
}

/** Bouton de l'en-tête du mode Jouer et choix de l'instrument qu'il ouvre (play-capo.js). */
function instrument_button_html(array $song, int $itemId, int $sounding, int $writtenCapo, int $memberId, string $shown): string
{
    $rows = '';
    foreach (INSTRUMENTS as $name => $i) {
        $capo = member_capo($memberId, $song['uuid'], $itemId, $name) ?? instrument_capo($song, $name, $writtenCapo);
        $chords = editor_song_chords(transpose_lyrics((string)$song['lyrics'], $sounding - $capo, $song['song_key']));
        $rows .= '<li><button type="submit" name="instrument" value="' . $name . '"'
            . ($name === $shown ? ' aria-current="true"' : '') . '><span class="t"><strong>' . e($i['label']) . '</strong> '
            . ($name === song_instrument($song) ? '<small class="badge">instrument de la partition</small>' : '')
            . '<br>' . ($capo === 0 ? 'Sans capo' : 'Capo ' . $capo) . ($chords === [] ? '' : ' : ' . e(implode(' ', $chords)))
            . '</span></button></li>';
    }
    return '<button id="instrument-btn" class="badge' . ($shown !== song_instrument($song) ? ' mine' : '') . '" type="button"'
        . ' data-choice="instrument-dialog" aria-haspopup="dialog" title="Choisir mon instrument">'
        . e(INSTRUMENTS[$shown]['label']) . ' <span aria-hidden="true">▾</span></button>'
        . '<dialog id="instrument-dialog" class="play-list play-choice" aria-labelledby="instrument-title">'
        . '<div class="play-list-head"><h2 id="instrument-title">Mon instrument</h2>'
        . '<button class="play-icon-btn choice-close" type="button" aria-label="Fermer">✕</button></div>'
        . '<form class="play-list-body" method="post" action="/songs/' . e($song['uuid']) . '/instrument"'
        . ' data-error="Instrument non enregistré : vérifiez le réseau, puis réessayez.">' . csrf_field()
        . '<input type="hidden" name="item" value="' . $itemId . '">'
        . '<p class="muted">Les diagrammes et les accords s’adaptent pour que le morceau sonne pareil avec le groupe. '
        . 'Ce choix n’est que pour vous, pour ce morceau.</p>'
        . '<p class="flash flash-error" role="alert" hidden></p><ol>' . $rows . '</ol></form></dialog>';
}

/** Choix de l'instrument sur la fiche d'une partition. */
function instrument_switch_html(array $song, string $shown, int $transpose): string
{
    $buttons = '';
    foreach (INSTRUMENTS as $name => $i) {
        $buttons .= '<button name="instrument" value="' . $name . '" aria-pressed="' . ($name === $shown ? 'true' : 'false') . '"'
            . ($name === $shown ? ' class="on"' : '') . '>' . e($i['label']) . '</button>';
    }
    return '<form method="post" class="instrument-switch" action="/songs/' . e($song['uuid']) . '/instrument">' . csrf_field()
        . '<input type="hidden" name="from" value="fiche"><input type="hidden" name="transpose" value="' . $transpose . '">'
        . '<div class="edit-mode" role="group" aria-label="Afficher pour">' . $buttons . '</div></form>'
        . ($shown === song_instrument($song) ? '' : '<p class="muted">Partition écrite pour '
            . e(mb_strtolower(INSTRUMENTS[song_instrument($song)]['label'])) . ', affichée pour '
            . e(mb_strtolower(INSTRUMENTS[$shown]['label'])) . '&nbsp;: accords à jouer sans capo.</p>');
}
