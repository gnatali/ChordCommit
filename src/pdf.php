<?php
declare(strict_types=1);
require_once __DIR__ . '/editor.php'; // editor_valid_chord()

/**
 * Générateur PDF minimal sans dépendance (texte, A4).
 * Suffisant pour l'export d'un set complet et d'une fiche reconstruite.
 *
 * Les paroles au format [Accord]mot sont rendues avec l'accord AU-DESSUS
 * du mot où il tombe, jamais en ligne. Paroles et accords sont en Courier
 * (chasse fixe) : la colonne d'un accord est donc exactement celle du
 * premier caractère du mot, accents compris. Un accord plus long que le
 * segment de paroles qui le suit élargit ce segment, pour que l'accord
 * suivant ne le recouvre pas. Les lignes de section (Couplet, Refrain…)
 * sont en rouge, comme dans l'espace Muse.
 */
function pdf_escape(string $s): string
{
    $s = iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $s) ?: $s;
    return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $s);
}

/**
 * Un crochet est-il un accord (notation anglaise), et non un libellé ?
 * Tout accord accepté par l'éditeur en est un ; le motif propre au PDF
 * ajoute les formes importées (astérisque final, « 7sus4 »…).
 */
function pdf_is_chord(string $s): bool
{
    return editor_valid_chord($s) || (bool)preg_match(
        '/^[A-G](?:#|b)?(?:maj7|maj9|maj13|m7b5|m7|m9|m11|m6|m|dim7|dim|aug7|aug'
        . '|sus2|sus4|sus|add9|add11|7sus4|7|9|11|13|6|5|°|ø)?'
        . '(?:\/[A-G](?:#|b)?)?\*?$/u',
        $s
    );
}

/** Longueur en caractères (pas en octets) : une colonne = un caractère. */
function pdf_len(string $s): int
{
    return mb_strlen($s, 'UTF-8');
}

/**
 * Découpe une ligne de paroles en paires (ligne d'accords, ligne de
 * paroles) alignées en colonnes, repliées à $width colonnes sur les
 * espaces quand c'est possible.
 *
 * @return array<int, array{chords:string, lyrics:string}>
 */
function pdf_chord_rows(string $line, int $width = 84): array
{
    $parts = preg_split('/(\[[^\]]+\])/', $line, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
    $segments = []; // [accord|null, texte]
    $pending = null;
    foreach ($parts as $part) {
        if (preg_match('/^\[([^\]]+)\]$/', $part, $m) && pdf_is_chord($m[1])) {
            if ($pending !== null) {
                $segments[] = [$pending, ''];
            }
            $pending = $m[1];
            continue;
        }
        $segments[] = [$pending, $part];
        $pending = null;
    }
    if ($pending !== null) {
        $segments[] = [$pending, ''];
    }

    // Construit les deux rangées caractère par caractère.
    $chords = [];
    $lyrics = [];
    $last = count($segments) - 1;
    foreach ($segments as $i => [$chord, $text]) {
        $start = count($lyrics);
        if ($chord !== null) {
            foreach (mb_str_split($chord, 1, 'UTF-8') as $j => $c) {
                $chords[$start + $j] = $c;
            }
        }
        foreach (mb_str_split($text, 1, 'UTF-8') as $c) {
            $lyrics[] = $c;
        }
        // L'accord déborde sur le segment suivant : on élargit les paroles
        // pour laisser une colonne libre avant l'accord suivant.
        if ($chord !== null && $i < $last) {
            $need = $start + pdf_len($chord) + 1;
            while (count($lyrics) < $need) {
                $lyrics[] = ' ';
            }
        }
    }
    $total = max(count($lyrics), $chords === [] ? 0 : max(array_keys($chords)) + 1);
    $chordRow = '';
    $lyricRow = '';
    for ($i = 0; $i < $total; $i++) {
        $chordRow .= $chords[$i] ?? ' ';
        $lyricRow .= $lyrics[$i] ?? ' ';
    }

    // Repli : dernier espace dans la fenêtre, sinon coupe franche.
    $rows = [];
    while (pdf_len($lyricRow) > $width || pdf_len($chordRow) > $width) {
        $window = mb_substr($lyricRow, 0, $width + 1, 'UTF-8');
        $cut = mb_strrpos($window, ' ', 0, 'UTF-8');
        if ($cut === false || $cut < intdiv($width, 2)) {
            $cut = $width;
            $skip = 0;
        } else {
            $skip = 1; // l'espace de repli disparaît des deux rangées
        }
        $rows[] = [
            'chords' => rtrim(mb_substr($chordRow, 0, $cut, 'UTF-8')),
            'lyrics' => rtrim(mb_substr($lyricRow, 0, $cut, 'UTF-8')),
        ];
        $chordRow = mb_substr($chordRow, $cut + $skip, null, 'UTF-8');
        $lyricRow = mb_substr($lyricRow, $cut + $skip, null, 'UTF-8');
    }
    $rows[] = ['chords' => rtrim($chordRow), 'lyrics' => rtrim($lyricRow)];
    return $rows;
}

/** Repli d'une ligne sans accord, sur les mots, sans casser l'UTF-8. */
function pdf_wrap_plain(string $line, int $width = 92): array
{
    if (pdf_len($line) <= $width) {
        return [$line];
    }
    $rows = [];
    $rest = $line;
    while (pdf_len($rest) > $width) {
        $window = mb_substr($rest, 0, $width + 1, 'UTF-8');
        $cut = mb_strrpos($window, ' ', 0, 'UTF-8');
        if ($cut === false || $cut < intdiv($width, 2)) {
            $cut = $width;
            $skip = 0;
        } else {
            $skip = 1;
        }
        $rows[] = rtrim(mb_substr($rest, 0, $cut, 'UTF-8'));
        $rest = mb_substr($rest, $cut + $skip, null, 'UTF-8');
    }
    $rows[] = $rest;
    return $rows;
}

/**
 * Transforme les sections en lignes physiques typées.
 *
 * @return array<int, array{kind:string, text:string}>
 */
function pdf_physical_lines(array $sections): array
{
    $out = [];
    foreach ($sections as $section) {
        $out[] = ['kind' => 'title', 'text' => $section['title']];
        foreach ($section['lines'] as $line) {
            $line = rtrim((string)$line);
            if ($line === '') {
                $out[] = ['kind' => 'blank', 'text' => ''];
                continue;
            }
            $clean = trim(preg_replace('/^#{1,6}\s*/', '', trim($line)));
            if (preg_match('/^(intro|couplet|verse|refrain|chorus|bridge|pont|outro|interlude|pré-refrain|pre-refrain|solo|break)\b.*$/iu', $clean)
                && !str_contains($line, '[')) {
                $out[] = ['kind' => 'section', 'text' => $clean];
                continue;
            }
            $hasChord = false;
            if (preg_match_all('/\[([^\]]+)\]/', $line, $mm)) {
                foreach ($mm[1] as $candidate) {
                    if (pdf_is_chord($candidate)) {
                        $hasChord = true;
                        break;
                    }
                }
            }
            if (!$hasChord) {
                foreach (pdf_wrap_plain($line) as $row) {
                    $out[] = ['kind' => 'plain', 'text' => $row];
                }
                continue;
            }
            $withoutChords = preg_replace('/\[[^\]]+\]/', '', $line);
            if (preg_match('/^[\s\|\:\/x×%\-–—\.\(\)0-9]*$/u', $withoutChords)) {
                $tokens = preg_split('/(\[[^\]]+\])/', trim($line), -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
                $rowText = '';
                foreach ($tokens as $tok) {
                    if (preg_match('/^\[([^\]]+)\]$/', $tok, $mm)) {
                        $rowText .= ($rowText === '' ? '' : '   ') . $mm[1];
                    } elseif (trim($tok) !== '') {
                        $rowText .= '   ' . trim($tok);
                    }
                }
                $out[] = ['kind' => 'chord', 'text' => $rowText];
                continue;
            }
            foreach (pdf_chord_rows($line) as $row) {
                if (trim($row['chords']) !== '') {
                    $out[] = ['kind' => 'chord', 'text' => $row['chords']];
                }
                if (trim($row['lyrics']) !== '' || trim($row['chords']) === '') {
                    $out[] = ['kind' => 'lyric', 'text' => $row['lyrics']];
                }
            }
        }
        $out[] = ['kind' => 'blank', 'text' => ''];
    }
    return $out;
}

/** @param array<int, array{title:string, lines:string[]}> $sections sections logiques */
function build_pdf(array $sections): string
{
    $lines = pdf_physical_lines($sections);

    // Pagination par hauteur réelle ; un accord ne reste jamais seul en
    // bas de page, séparé des paroles qu'il surmonte.
    $heights = ['title' => 24, 'section' => 16, 'chord' => 11, 'lyric' => 14,
                'plain' => 14, 'blank' => 8];
    $pages = [];
    $current = [];
    $y = 800;
    foreach ($lines as $i => $line) {
        $need = $heights[$line['kind']];
        if ($line['kind'] === 'chord' && isset($lines[$i + 1])) {
            $need += $heights[$lines[$i + 1]['kind']];
        }
        if ($y - $need < 48 && $current !== []) {
            $pages[] = $current;
            $current = [];
            $y = 800;
        }
        $y -= $heights[$line['kind']];
        $current[] = ['kind' => $line['kind'], 'text' => $line['text'], 'y' => $y];
    }
    if ($current !== [] || $pages === []) {
        $pages[] = $current;
    }

    $objects = [];
    $pageIds = [];
    $nextId = 3;
    foreach ($pages as $pageLines) {
        $content = "BT\n";
        foreach ($pageLines as $line) {
            if ($line['kind'] === 'blank') {
                continue;
            }
            [$font, $size, $color] = match ($line['kind']) {
                'title'   => ['F1', 16, '0 0 0'],
                'section' => ['F1', 11, '0.75 0 0'],
                'chord'   => ['F3', 10, '0 0.2 0.6'],
                'lyric'   => ['F2', 10, '0 0 0'],
                default   => ['F1', 11, '0 0 0'],
            };
            $content .= "$color rg /$font $size Tf 1 0 0 1 42 {$line['y']} Tm ("
                      . pdf_escape($line['text']) . ") Tj\n";
        }
        $content .= "ET\n";
        $contentId = $nextId++;
        $pageId = $nextId++;
        $objects[$contentId] = "<< /Length " . strlen($content) . " >>\nstream\n$content" . "endstream";
        $objects[$pageId] = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] "
            . "/Resources << /Font << "
            . "/F1 << /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >> "
            . "/F2 << /Type /Font /Subtype /Type1 /BaseFont /Courier /Encoding /WinAnsiEncoding >> "
            . "/F3 << /Type /Font /Subtype /Type1 /BaseFont /Courier-Bold /Encoding /WinAnsiEncoding >> "
            . ">> >> /Contents $contentId 0 R >>";
        $pageIds[] = $pageId;
    }
    $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
    $objects[2] = '<< /Type /Pages /Kids [' . implode(' ', array_map(fn($i) => "$i 0 R", $pageIds))
                . '] /Count ' . count($pageIds) . ' >>';
    ksort($objects);

    $pdf = "%PDF-1.4\n";
    $offsets = [];
    foreach ($objects as $id => $body) {
        $offsets[$id] = strlen($pdf);
        $pdf .= "$id 0 obj\n$body\nendobj\n";
    }
    $xref = strlen($pdf);
    $count = max(array_keys($objects)) + 1;
    $pdf .= "xref\n0 $count\n0000000000 65535 f \n";
    for ($i = 1; $i < $count; $i++) {
        $pdf .= sprintf("%010d 00000 n \n", $offsets[$i] ?? 0);
    }
    $pdf .= "trailer\n<< /Size $count /Root 1 0 R >>\nstartxref\n$xref\n%%EOF\n";
    return $pdf;
}
