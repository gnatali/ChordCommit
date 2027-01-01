<?php
declare(strict_types=1);

// Photos de partition : les mots lus dans le navigateur (assets/photo-read.js)
// deviennent un brouillon, par le même analyseur que les PDF et DOCX.

/** État d'un brouillon dont les photos n'ont pas encore été lues. */
const PHOTO_TO_READ = 'Les photos de ce dépôt n’ont pas encore été lues.';

/** Encart de lecture, en haut de la page de relecture. */
function photo_reading_html(int $id, int $pages): string
{
    return '<div class="photo-read" id="photo-read" data-url="/deposits/' . $id . '" data-pages="' . $pages . '">'
        . '<p role="status">' . t('Lecture des photos…') . '</p><progress></progress>'
        . '<button type="button" hidden>' . t('Réessayer') . '</button></div>'
        . '<script src="/assets/photo-read.js?v=82" defer></script>';
}

/** Contrôle les mots reçus du navigateur. Null si la forme n'est pas la bonne. */
function photo_pages_check(mixed $pages): ?array
{
    if (!is_array($pages) || !array_is_list($pages) || count($pages) > DEPOSIT_PHOTOS_MAX) {
        return null;
    }
    $number = fn(mixed $v): bool => is_int($v) && abs($v) <= 20000;
    $total = 0;
    foreach ($pages as $page) {
        if (!is_array($page) || !$number($page['width'] ?? null) || !$number($page['height'] ?? null)
            || min($page['width'], $page['height']) < 50 || !is_array($page['lines'] ?? null)) {
            return null;
        }
        foreach ($page['lines'] as $line) {
            if (!is_array($line) || !$number($line['y'] ?? null) || !$number($line['h'] ?? null) || !is_array($line['words'] ?? null)) {
                return null;
            }
            foreach ($line['words'] as $word) {
                if (!is_array($word) || !is_string($word['t'] ?? null) || trim($word['t']) === '' || mb_strlen($word['t']) > 200
                    || !$number($word['c'] ?? null) || !$number($word['x0'] ?? null) || !$number($word['x1'] ?? null)
                    || $word['x1'] < $word['x0'] || ++$total > 10000) {
                    return null;
                }
            }
        }
    }
    return $pages;
}

/**
 * Analyse les mots lus sur des photos. Même résultat qu'analyse_pdf().
 *
 * @param array $pages pages contrôlées par photo_pages_check()
 */
function analyse_photos(array $pages, string $title = '', string $author = ''): array
{
    $glyphs = [];
    $notes = [];
    foreach ($pages as $n => $page) {
        $scale = 595 / $page['width']; // en points, comme un PDF au format A4
        $doubts = $dropped = [];
        $size = photo_text_size($page['lines']) * $scale;
        foreach ($page['lines'] as $row => $line) {
            if ($n === 0 && $row < 6 && $title !== '') {
                [$line['words'], $around] = photo_title_words($line['words'], $title);
                array_push($dropped, ...$around);
            }
            $chords = photo_chord_words($line['words'], $notes);
            $words = $chords ?? photo_text_words($line['words']);
            if ($words === null) {
                $dropped[] = implode(' ', array_column($line['words'], 't'));
                continue;
            }
            foreach ($words as $word) {
                if ($chords === null && $word['c'] < 60 && preg_match('/[\p{L}\d]/u', $word['t'])) {
                    $doubts[] = t('« %s »', $word['t']);
                }
                // Seule la place du mot est sûre : ses lettres y sont réparties
                // selon leurs largeurs dans une police courante.
                $chars = mb_str_split($word['t']);
                $widths = pdf_standard_widths('Helvetica', $chars);
                $unit = ($word['x1'] - $word['x0']) * $scale / max(0.1, array_sum($widths));
                $x = $word['x0'] * $scale;
                foreach ([...$chars, ' '] as $i => $char) {
                    $width = $unit * ($widths[$i] ?? 0);
                    $glyphs[] = ['page' => $n, 'x' => $x, 'y' => ($page['height'] - $line['y']) * $scale,
                                 'w' => $width, 'size' => $size, 'text' => $char, 'red' => false];
                    $x += $width;
                }
            }
        }
        if ($doubts !== []) {
            $notes[] = t('Page %s, mots peu sûrs : %s.', ($n + 1), implode(', ', array_slice(array_unique($doubts), 0, 15)));
        }
        if ($dropped !== []) {
            $notes[] = t('Page %s, non repris car illisible (écriture à la main ?) : « %s ».', ($n + 1), mb_strimwidth(implode(' / ', $dropped), 0, 160, '…'));
        }
    }
    $lines = array_map(fn($line) => $line + ['photo' => true, 'snap' => 0.6], sheet_lines($glyphs, $notes));
    return sheet_analyse_lines($lines, $title, $author, $notes);
}

/**
 * Titre entouré de notes à la main : ne garder que le titre saisi au dépôt.
 *
 * @return array{0: array, 1: list<string>} mots gardés, textes écartés
 */
function photo_title_words(array $words, string $title): array
{
    $key = fn(string $s): string => (string)preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($s));
    for ($from = 0; $from < count($words); $from++) {
        for ($length = count($words) - $from; $length > 0; $length--) {
            $part = array_slice($words, $from, $length);
            if ($length < count($words) && $key(implode('', array_column($part, 't'))) === $key($title)) {
                $around = [...array_slice($words, 0, $from), ...array_slice($words, $from + $length)];
                // Des mots sûrs autour : le titre est cité dans une phrase.
                return max(array_column($around, 'c')) >= 80 && count($around) > 1 && min(array_column($around, 'c')) >= 60
                    ? [$words, []] : [$part, [implode(' ', array_column($around, 't'))]];
            }
        }
    }
    return [$words, []];
}

/** Taille du texte d'une page, en pixels : une lettre fait en moyenne un demi-cadratin. */
function photo_text_size(array $lines): float
{
    $widths = [];
    foreach ($lines as $line) {
        foreach ($line['words'] as $word) {
            if (preg_match('/^\p{L}{4,}$/u', $word['t'])) {
                $widths[] = ($word['x1'] - $word['x0']) / mb_strlen($word['t']);
            }
        }
    }
    sort($widths);
    return $widths === [] ? 36.0 : 2.0 * max(4, $widths[intdiv(count($widths), 2)]);
}

/** Accord mal lu -> accord probable. Utilisé seulement dans une ligne d'accords. */
function photo_chord(string $text): string
{
    $text = strtr($text, ['’' => '', '‘' => '', '♯' => '#', '♭' => 'b']);
    $text = (string)preg_replace([
        '/^([A-G])c$/',                             // « Cc »
        '/^EG(?=\d)/',                              // « EG6 »
        '/^([A-G])(?:[ilf]?t|[il]#|#t|##)(?=$|sus|m|\d|\/|-)/', // « Fi# », « Fit », « F## »
        '/^([A-G])p(?=\d)/',                        // « Ep7 »
        '/^([A-G]#?sus)bb(?=\d)/',                  // « susbb6 »
        '~(?<=[\w#])[Il|](?=[A-G][#b]?$)~',         // « GIB » : basse
    ], ['$1', 'E', '$1#', '$1b', '$1b', '/'], $text);
    return $text;
}

/**
 * Mots d'une ligne d'accords, corrigés, ou null si ce n'en est pas une.
 * Les traits de stylo mêlés aux accords sont retirés.
 */
function photo_chord_words(array $words, array &$notes): ?array
{
    $kept = [];
    $fixed = [];
    foreach ($words as $word) {
        $last = count($kept) - 1;
        // « E6 sus » : fin d'accord détachée par la lecture.
        if ($last >= 0 && preg_match('/^(?:sus[24]?|maj7?|add\d+|dim|m7?|7)$/', $word['t'])
            && $word['x0'] - $kept[$last]['x1'] < 1.2 * ($word['x1'] - $word['x0'])
            && sheet_chord($kept[$last]['t'] . $word['t']) !== null) {
            $kept[$last]['t'] .= $word['t'];
            $kept[$last]['x1'] = $word['x1'];
            continue;
        }
        // Doigté écrit après l'accord, collé ou non : « C(0003) ».
        preg_match('/^(.*?)(' . SHEET_FINGERING . ')?$/u', $word['t'], $m);
        $frets = $m[2] ?? '';
        if ($last >= 0 && $m[1] === '' && $frets !== '') {
            $kept[] = $word;
            continue;
        }
        $parts = array_map(photo_chord(...), explode('-', $m[1]));
        $isChord = array_filter($parts, fn($p) => sheet_chord($p) === null) === [];
        if ($isChord) {
            $text = implode('-', $parts) . $frets;
            if ($text !== $word['t']) {
                $fixed[] = t('Accord lu « %s », compris %s : à vérifier.', $word['t'], $text);
            }
            $kept[] = ['t' => $text] + $word;
        } elseif (sheet_is_separator($word['t'])) {
            $kept[] = $word;
        } elseif (preg_match('/[\p{L}\d]/u', $word['t']) && ($word['c'] >= 40 || mb_strlen($word['t']) > 3)) {
            return null; // un vrai mot : pas une ligne d'accords, ou une section à analyser telle quelle
        }
    }
    $chords = array_filter($kept, fn($w) => !sheet_is_separator($w['t']));
    // Un « A » isolé et incertain est plus souvent un trait qu'un accord.
    if ($chords === [] || (count($chords) === 1 && end($chords)['c'] < 40)) {
        return null;
    }
    // Tirets au bord ou trop rares pour une grille « C - G - D » : traits de stylo.
    $dash = fn(array $w): bool => (bool)preg_match('/^[-–—|]+$/u', $w['t']);
    while ($dash($kept[0])) {
        array_shift($kept);
    }
    while ($dash($kept[count($kept) - 1])) {
        array_pop($kept);
    }
    if (count(array_filter($kept, $dash)) < count($chords) - 1) {
        $kept = array_values(array_filter($kept, fn($w) => !$dash($w)));
    }
    array_push($notes, ...$fixed);
    return $kept;
}

/** Mots d'une ligne de texte, nettoyés, ou null si la ligne est illisible. */
function photo_text_words(array $words): ?array
{
    $kept = [];
    $sure = $letters = 0;
    foreach ($words as $i => $word) {
        $count = preg_match_all('/[\p{L}\d]/u', $word['t']);
        if ($word['t'] === '|') {
            // « when | see you », mais un trait seul après la fin d'une phrase.
            if ($word['c'] < 30 || (!isset($words[$i + 1]) && preg_match('/[.?!]$/', $words[$i - 1]['t'] ?? ''))) {
                continue;
            }
            $word['t'] = 'I';
        } elseif ($count === 0 && $word['c'] < 40) {
            continue; // trait de stylo
        }
        // « ê » souvent lu « é » : seulement dans des formes qui n'existent pas.
        $word['t'] = (string)preg_replace(
            ['/^([Mm])éme(s?)(?!\p{L})/u', '/(?<!\p{L})([Ff]|[Tt]|[Bb]|[Aa]rr|[Pp]eut-)éte(s?)(?!\p{L})/u',
             '/(?<!\p{L})(|[Pp]eut-)étre(?!\p{L})/u', '/(?<!\p{L})([Rr])éve(s?)(?!\p{L})/u', '/([Ff]en)étre/u'],
            ['$1ême$2', '$1ête$2', '$1être', '$1êve$2', '$1être'], $word['t']);
        $sure += $word['c'] * $count;
        $letters += $count;
        $kept[] = $word;
    }
    return $letters === 0 || $sure / $letters < 55 ? null : $kept;
}
