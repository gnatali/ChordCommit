<?php
declare(strict_types=1);
require_once __DIR__ . '/i18n.php';
require_once __DIR__ . '/editor.php'; // editor_valid_chord()

/** Doigté écrit entre parenthèses : 6 cordes de guitare ou 4 de ukulélé. */
const SHEET_FINGERING = '\\((?:[0-9xX]{6}|[0-9xX]{4})\\)';
require_once __DIR__ . '/pdf_fonts.php';
require_once __DIR__ . '/pdf_reader.php';
require_once __DIR__ . '/docx_reader.php';

// Analyse d'une partition déposée : caractères positionnés -> brouillon au
// format du site ([Accord]mot, sections ##, tablature, métadonnées).
// Règles : rien n'est inventé, aucun accord n'est perdu, et tout ce qui est
// incertain est signalé dans les notes. Le résultat est toujours à relire.
//
// Vocabulaire : une « ligne » regroupe des « mots » ; un mot porte son texte,
// son début x, sa fin et la position de chacun de ses caractères ('at').

/** Analyse un PDF. Lève SheetUnreadable si le fichier ne contient rien d'analysable. */
function analyse_pdf(string $data, string $title = '', string $author = ''): array
{
    $read = PdfReader::read($data);
    $count = count($read['glyphs']);
    if ($count < 10) {
        throw new SheetUnreadable($read['unknown'] > 20
            ? t('Les polices de ce PDF ne permettent pas de retrouver le texte.')
            : t('Ce PDF ne contient pas de texte : c’est sans doute un scan ou une photo.'));
    }
    $notes = [];
    if ($read['unknown'] > 0.02 * $count) {
        $notes[] = t('%s caractères de ce PDF n’ont pas pu être lus : comparez avec l’original.', $read['unknown']);
    }
    return sheet_analyse_lines(sheet_lines($read['glyphs'], $notes), $title, $author, $notes);
}

/** Analyse un DOCX. Lève SheetUnreadable si le fichier ne contient rien d'analysable. */
function analyse_docx(string $data, string $title = '', string $author = ''): array
{
    $reader = new DocxReader($data);
    $notes = [];
    $space = 0.278;
    $unknown = $reader->unknownFonts();
    if ($unknown !== []) {
        $found = sheet_guess_space($reader);
        $space = $found ?? $space;
        $notes[] = t('Police%s sans table de largeurs (%s) :', (count($unknown) > 1 ? 's' : ''), implode(', ', array_slice($unknown, 0, 4))) . ' '
            . ($found !== null ? t('la position des accords est calculée d’après l’ensemble du morceau.')
                : t('la position des accords est approximative, comparez avec l’original.'));
    }
    // Positions estimées : à une lettre près, on retient le début du mot.
    $snap = $unknown === [] ? 0.1 : 0.6;
    $lines = array_values(array_filter(
        array_map(fn($line) => sheet_line_words($line) + ['snap' => $snap], $reader->lines($space)),
        fn($line) => $line['words'] !== []));
    if ($lines === []) {
        throw new SheetUnreadable(t('Ce document ne contient pas de texte : c’est sans doute une image.'));
    }
    return sheet_analyse_lines($lines, $title, $author, $notes);
}

/** Analyse un texte collé, accords alignés par des espaces ou déjà entre crochets. */
function analyse_text(string $text, string $title = '', string $author = ''): array
{
    if (!mb_check_encoding($text, 'UTF-8') || mb_strlen($text) > 60000) {
        throw new SheetUnreadable(t('Ce texte est trop long ou illisible.'));
    }
    $lines = [];
    $blank = false;
    foreach (preg_split('/\r\n|\r|\n/', $text) ?: [] as $n => $row) {
        $glyphs = [];
        $column = 0;
        // Tabulations tous les 8 caractères, comme dans un terminal.
        while (str_contains($row, "\t")) {
            [$before, $after] = explode("\t", $row, 2);
            $row = $before . str_repeat(' ', 8 - mb_strlen($before) % 8) . $after;
        }
        foreach (mb_str_split(rtrim($row)) as $char) {
            $glyphs[] = ['page' => 0, 'x' => 6.0 * $column++, 'y' => 0.0, 'w' => 6.0, 'size' => 10.0,
                         'text' => $char, 'red' => false];
        }
        $line = sheet_line_words(['page' => 0, 'column' => 0, 'y' => -(float)$n, 'size' => 10.0,
            'glyphs' => $glyphs, 'blank' => $blank, 'typed' => true]);
        $blank = $line['words'] === [];
        if (!$blank) {
            $lines[] = $line;
        }
    }
    if ($lines === []) {
        throw new SheetUnreadable(t('Collez d’abord le texte d’une partition.'));
    }
    return sheet_analyse_lines($lines, $title, $author);
}

/**
 * Largeur de l'espace dans une police inconnue, déduite du morceau : la bonne
 * valeur est celle qui amène le plus d'accords au début d'un mot. Null si le
 * morceau a trop peu d'accords ou si aucune valeur ne se détache.
 */
function sheet_guess_space(DocxReader $reader): ?float
{
    $scores = [];
    for ($space = 200; $space <= 450; $space += 8) {
        $sum = 0.0;
        $count = 0;
        $chords = null;
        foreach ($reader->lines($space / 1000) as $line) {
            $line = sheet_line_words($line);
            $tokens = sheet_chord_tokens($line['words']);
            if ($tokens !== null) {
                $chords = $tokens;
                continue;
            }
            foreach ($line['blank'] ? [] : $chords ?? [] as $token) {
                // Près de la marge, toutes les largeurs se valent.
                if ($token['chord'] !== null && $token['x'] > 2 * $line['size']) {
                    $distances = array_map(fn($w) => abs($w['x'] - $token['x']), $line['words']);
                    $sum += min(0.6, min($distances) / $line['size']);
                    $count++;
                }
            }
            $chords = null;
        }
        if ($count >= 8) {
            $scores[$space] = $sum / $count;
        }
    }
    if (count($scores) < 10) {
        return null;
    }
    $sorted = $scores;
    sort($sorted);
    return $sorted[0] <= 0.75 * $sorted[intdiv(count($sorted), 2)]
        ? array_search($sorted[0], $scores, true) / 1000 : null;
}

// ---------- Lignes et mots ----------

/** Regroupe les caractères en lignes, de haut en bas, colonne par colonne. */
function sheet_lines(array $glyphs, array &$notes): array
{
    $pages = [];
    foreach ($glyphs as $g) {
        $pages[$g['page']][] = $g;
    }
    ksort($pages);
    $lines = [];
    foreach ($pages as $page => $pageGlyphs) {
        $pageLines = sheet_page_lines($pageGlyphs);
        $gutter = sheet_gutter($pageLines);
        if ($gutter !== null) {
            $notes[] = t('Page %s lue en deux colonnes : vérifiez l’ordre des parties.', ($page + 1));
            $first = $second = [];
            foreach ($pageLines as $line) {
                $left = array_filter($line['glyphs'], fn($g) => $g['x'] < $gutter);
                $right = array_filter($line['glyphs'], fn($g) => $g['x'] >= $gutter);
                if ($left !== []) {
                    $first[] = ['glyphs' => $left, 'column' => 0] + $line;
                }
                if ($right !== []) {
                    $second[] = ['glyphs' => $right, 'column' => 1] + $line;
                }
            }
            $pageLines = [...$first, ...$second];
        }
        foreach ($pageLines as $line) {
            $line = sheet_line_words($line);
            if ($line['words'] !== []) {
                $lines[] = $line;
            }
        }
    }
    return $lines;
}

/** Lignes d'une page : même hauteur, à un exposant ou un indice près. */
function sheet_page_lines(array $glyphs): array
{
    usort($glyphs, fn($a, $b) => $b['y'] <=> $a['y'] ?: $a['x'] <=> $b['x']);
    $lines = [];
    foreach ($glyphs as $g) {
        $found = null;
        for ($i = count($lines) - 1; $i >= max(0, count($lines) - 4); $i--) {
            $gap = abs($lines[$i]['y'] - $g['y']);
            if ($gap <= max(2, 0.38 * max($lines[$i]['size'], $g['size']))
                && ($found === null || $gap < abs($lines[$found]['y'] - $g['y']))) {
                $found = $i;
            }
        }
        if ($found === null) {
            $lines[] = ['page' => $g['page'], 'column' => 0, 'y' => $g['y'], 'size' => $g['size'], 'glyphs' => [$g]];
            continue;
        }
        $lines[$found]['glyphs'][] = $g;
        if ($g['size'] > $lines[$found]['size']) {
            $lines[$found]['size'] = $g['size'];
            $lines[$found]['y'] = $g['y'];
        }
    }
    usort($lines, fn($a, $b) => $b['y'] <=> $a['y']);
    return $lines;
}

/**
 * Milieu de la gouttière d'une page en deux colonnes, sinon null.
 * Les blancs entre accords ne suffisent pas : la bande doit être vide sur
 * presque toute la page et la colonne de droite doit être alignée.
 */
function sheet_gutter(array $lines): ?float
{
    $spans = [];
    foreach ($lines as $i => $line) {
        foreach ($line['glyphs'] as $g) {
            if (trim($g['text']) !== '') {
                $spans[] = [$g['x'], $g['x'] + $g['w'], $i];
            }
        }
    }
    if (count($lines) < 10 || $spans === []) {
        return null;
    }
    $min = min(array_column($spans, 0));
    $width = max(array_column($spans, 1)) - $min;
    if ($width < 200) {
        return null;
    }
    $bins = [];
    foreach ($spans as [$from, $to, $i]) {
        for ($b = (int)(($from - $min) / 4), $end = (int)(($to - $min) / 4); $b <= $end; $b++) {
            $bins[$b][$i] = true;
        }
    }
    $allowed = max(2, (int)(0.08 * count($lines)));
    $best = [0, 0];
    $start = null;
    for ($b = (int)(0.25 * $width / 4), $end = (int)(0.75 * $width / 4); $b <= $end + 1; $b++) {
        if ($b <= $end && count($bins[$b] ?? []) <= $allowed) {
            $start ??= $b;
        } elseif ($start !== null) {
            $best = $b - $start > $best[1] - $best[0] ? [$start, $b] : $best;
            $start = null;
        }
    }
    if ($best[1] - $best[0] < 3) {
        return null;
    }
    $gutter = $min + 4 * $best[1] - 4;
    $starts = [];
    $left = 0;
    foreach ($lines as $line) {
        $visible = array_filter($line['glyphs'], fn($g) => trim($g['text']) !== '');
        $right = array_filter($visible, fn($g) => $g['x'] >= $gutter);
        $left += count($visible) > count($right) ? 1 : 0;
        if ($right !== []) {
            $key = (int)round(min(array_column($right, 'x')) / 4);
            $starts[$key] = ($starts[$key] ?? 0) + 1;
        }
    }
    $total = array_sum($starts);
    return $total >= 6 && $left >= 6 && max($starts) >= 0.4 * $total ? $gutter : null;
}

/** Découpe une ligne en mots d'après les espaces et les blancs réels. */
function sheet_line_words(array $line): array
{
    $glyphs = array_values($line['glyphs']);
    usort($glyphs, fn($a, $b) => $a['x'] <=> $b['x']);
    $words = [];
    $raw = '';
    $previous = null;
    $open = false;
    $red = $visible = 0;
    foreach ($glyphs as $g) {
        $text = strtr($g['text'], ["\u{A0}" => ' ', "\u{AD}" => '', 'ﬀ' => 'ff', 'ﬁ' => 'fi', 'ﬂ' => 'fl',
            'ﬃ' => 'ffi', 'ﬄ' => 'ffl', '♯' => '#', '♭' => 'b']);
        if (trim($text) === '') {
            $raw .= $text;
            $open = false;
            continue;
        }
        if ($previous !== null && $previous['text'] === $g['text']
            && abs($previous['x'] - $g['x']) < 0.08 * $g['size']) {
            continue; // caractère dessiné deux fois pour simuler le gras
        }
        if ($open && preg_match('/^\p{M}+$/u', $text)) {
            // Accent séparé de sa lettre (PDF produits sur Mac).
            $last = count($words) - 1;
            $words[$last]['text'] = sheet_compose($words[$last]['text'] . $text);
            $words[$last]['at'] = array_slice($words[$last]['at'], 0, mb_strlen($words[$last]['text']));
            continue;
        }
        if (!$open || $g['x'] - ($previous['x'] + $previous['w']) > 0.18 * $g['size']) {
            $words[] = ['text' => '', 'x' => $g['x'], 'end' => 0.0, 'at' => []];
            $raw .= $open ? ' ' : '';
            $open = true;
        }
        $last = count($words) - 1;
        $chars = mb_str_split($text);
        foreach ($chars as $j => $_) {
            $words[$last]['at'][] = $g['x'] + $g['w'] * $j / count($chars);
        }
        $words[$last]['text'] .= $text;
        $words[$last]['end'] = $g['x'] + $g['w'];
        $raw .= $text;
        $previous = $g;
        $visible++;
        $red += $g['red'] ? 1 : 0;
    }
    unset($line['glyphs']);
    $line['words'] = $words;
    $line['text'] = implode(' ', array_column($words, 'text'));
    $line['raw'] = rtrim($raw); // espaces d'origine, pour la tablature
    $line['red'] = $red * 2 >= max(1, $visible);
    return $line;
}

/** Lettre suivie d'un accent combinant -> lettre accentuée. */
function sheet_compose(string $text): string
{
    static $table = null;
    if ($table === null) {
        $table = [];
        foreach (["\u{301}" => ['aeiouyAEIOUY', 'áéíóúýÁÉÍÓÚÝ'], "\u{300}" => ['aeiouAEIOU', 'àèìòùÀÈÌÒÙ'],
                  "\u{302}" => ['aeiouAEIOU', 'âêîôûÂÊÎÔÛ'], "\u{308}" => ['aeiouyAEIOU', 'äëïöüÿÄËÏÖÜ'],
                  "\u{327}" => ['cC', 'çÇ'], "\u{303}" => ['anoANO', 'ãñõÃÑÕ']] as $mark => [$from, $to]) {
            foreach (array_combine(str_split($from), mb_str_split($to)) as $letter => $composed) {
                $table[$letter . $mark] = $composed;
            }
        }
    }
    return strtr($text, $table);
}

// ---------- Reconnaissance ----------

/** Nom d'accord en notation anglaise, ou null si le texte n'est pas un accord. */
function sheet_chord(string $text): ?string
{
    $text = (string)preg_replace('/^\[(.+)\]$/u', '$1', trim($text));
    $text = rtrim($text, '.,;:');
    if (preg_match('/^\(([^()]+)\)$/u', $text, $m)) {
        $text = $m[1];
    }
    // « F(2010) » : un accord et son doigté, à séparer ; « F(#11) » reste un accord.
    if ($text === '' || mb_strlen($text) > 16 || preg_match('/' . SHEET_FINGERING . '$/', $text)) {
        return null;
    }
    static $french = ['Do' => 'C', 'Ré' => 'D', 'Re' => 'D', 'Mi' => 'E', 'Fa' => 'F',
                      'Sol' => 'G', 'La' => 'A', 'Si' => 'B'];
    $text = (string)preg_replace_callback(
        '~(^|/)(Do|R[ée]|Mi|Fa|Sol|La|Si)(?=$|[#b/(°ø\dm]|sus|add|dim|aug|maj|min)~u',
        fn($m) => $m[1] . $french[$m[2]], $text);
    return editor_valid_chord($text) ? $text : null;
}

/** Barre, tiret, répétition ou « N.C. » : accompagne des accords sans en être un. */
function sheet_is_separator(string $text): bool
{
    return (bool)preg_match('~^(?:[-–—|/\\\\:.%]+|\(?(?:\d{1,2}\s?[x×]|[x×]\s?\d{1,2})\)?|\((?:bis|ter)\)|N\.?C\.?)$~iu', $text);
}

/**
 * Éléments d'une ligne d'accords, ou null si la ligne n'en est pas une.
 * Chaque élément : ['chord' => nom ou null, 'text', 'x', 'end'].
 * @param array<string, string> $fingerings doigtés écrits après un accord : « Am/G(3X2210) », « C (0003) »
 */
function sheet_chord_tokens(array $words, array &$fingerings = []): ?array
{
    $tokens = [];
    $chords = 0;
    $found = [];
    foreach ($words as $word) {
        // « G-D-Em » ou « |G|D| » : plusieurs éléments dans un même mot.
        $parts = [[$word['text'], 0]];
        if (sheet_chord($word['text']) === null && !sheet_is_separator($word['text'])) {
            preg_match_all('/' . SHEET_FINGERING . '|[-–—|]+|(?:(?!' . SHEET_FINGERING . ')\([^()]*\)|[^-–—|(])+/u', $word['text'], $m, PREG_OFFSET_CAPTURE);
            $parts = array_map(fn($p) => [$p[0], mb_strlen(substr($word['text'], 0, $p[1]))], $m[0]);
        }
        foreach ($parts as [$text, $offset]) {
            $length = mb_strlen($text);
            if (preg_match('/^' . SHEET_FINGERING . '$/', $text)) {
                $previous = end($tokens);
                if ($previous === false || $previous['chord'] === null) {
                    return null;
                }
                $found[$previous['chord']] = strtolower(trim($text, '()'));
                continue;
            }
            $chord = sheet_chord($text);
            if ($chord === null && !sheet_is_separator($text)) {
                return null;
            }
            $chords += $chord === null ? 0 : 1;
            $tokens[] = ['chord' => $chord, 'text' => $text, 'x' => $word['at'][$offset] ?? $word['x'],
                         'end' => $word['at'][$offset + $length] ?? $word['end']];
        }
    }
    // « La La La » : un refrain chanté, pas trois accords.
    $names = array_unique(array_column($words, 'text'));
    if ($chords === 0 || (count($words) > 1 && count($names) === 1
        && preg_match('/^(?:Do|Ré|Re|Mi|Fa|Sol|La|Si)[,.!]?$/u', $names[0]))) {
        return null;
    }
    $fingerings += $found;
    return $tokens;
}

/** Titre de section écrit en toutes lettres, normalisé, ou null. */
function sheet_section_title(string $text): ?string
{
    $text = trim((string)preg_replace('/^#{1,6}\s*|^\[(.+)\]$/u', '$1', trim($text)));
    if (!preg_match('/^(?:intro|introduction|couplet|refrain|pr[ée][- ]?refrain|pont|bridge|interlude|outro|coda'
        . '|verse|chorus|pre[- ]?chorus|solo|instrumental|finale?|fin|strophe|break|hook|partie|section)'
        . '(?:\s+(?:\d{1,2}|[IVX]{1,4}|[A-H]))?(?:\s*\(?(?:\d{1,2}\s?[x×]|[x×]\s?\d{1,2}|bis)\)?)?\s*[:.;\-–—]*$/iu', $text)) {
        return null;
    }
    return sheet_clean_title($text);
}

function sheet_clean_title(string $text): string
{
    $text = trim((string)preg_replace('/\s+/u', ' ', rtrim($text, " :;.-–—\u{2026}")));
    return mb_strtoupper(mb_substr($text, 0, 1)) . mb_substr($text, 1);
}

/** Ligne de tablature (« e|--0--2--| »). */
function sheet_is_tab(string $text): bool
{
    $text = trim($text);
    return mb_strlen($text) >= 6
        && (bool)preg_match('/^(?:[eEBGDAdCgca]\s*[|:]|\|?-{2})[-\d|hpbrt\/\\\\~xX():<>=\s*.]*$/u', $text)
        && substr_count($text, '-') >= 3;
}

/** Ligne sans intérêt musical : pointillés, numéro de page, « Suite p2 ». */
function sheet_is_noise(string $text): bool
{
    return (bool)preg_match('~^(?:[.…·•_\s]+|\d{1,3}|(?:page|p\.?)\s*\d{1,3}(?:\s*(?:/|sur)\s*\d{1,3})?|suite\s+p\.?\s*\d+)$~iu', trim($text));
}

/**
 * Lit les métadonnées d'une ligne. Retourne [] si la ligne n'en est pas une.
 * La valeur peut être null : « Capo : Aucun ».
 */
function sheet_meta(string $text): array
{
    static $label = '(?:difficulté|capo(?:dastre)?|tonalité|key|tempo|accordage|tuning|rythme(?:\s+suggéré)?)';
    if (!preg_match("/^$label\b/iu", $text)) {
        return [];
    }
    $meta = [];
    if (preg_match('/difficulté\s*:?\s*([1-5])\s*\/\s*5/iu', $text, $m)) {
        $meta['difficulty'] = (int)$m[1];
    }
    if (preg_match('/capo(?:dastre)?\s*(?::|=|à|en|sur|case|la|\s)*\s*(\d{1,2})(?!\d)/iu', $text, $m) && (int)$m[1] <= 12) {
        $meta['capo'] = (int)$m[1];
    } elseif (preg_match('/capo(?:dastre)?\s*:?\s*(?:aucun|non|sans|no)\b/iu', $text)) {
        $meta['capo'] = null;
    }
    if (preg_match('/(?:tonalité|key)\s*[:=]\s*(\S+)/iu', $text, $m) && sheet_chord($m[1]) !== null) {
        $meta['song_key'] = sheet_chord($m[1]);
    }
    if (preg_match('/tempo\s*[:=]?\s*(\d{2,3})(?!\d)/iu', $text, $m) && $m[1] >= 20 && $m[1] <= 300) {
        $meta['tempo'] = (int)$m[1];
    }
    // Six cordes, ou quatre pour un ukulélé.
    if (preg_match('/(?:accordage|tuning)\s*[:=]?\s*([A-G][#b]?(?:[\s-]*[A-G][#b]?){3}(?:(?:[\s-]*[A-G][#b]?){2})?|sol[\s-]*do[\s-]*mi[\s-]*la)(?!\p{L})/iu', $text, $m)) {
        $meta['tuning'] = $m[1];
    }
    if (preg_match("/rythme(?:\s+suggéré)?\s*:\s*(.+?)(?=\.\s|\s+$label\s*:|\.?$)/iu", $text, $m)) {
        $rhythm = trim((string)preg_replace('/^rythme\s+/iu', '', $m[1]));
        $meta['rhythm'] = mb_substr(mb_strtoupper(mb_substr($rhythm, 0, 1)) . mb_substr($rhythm, 1), 0, 120);
    }
    return $meta;
}

// ---------- Accords au-dessus des paroles ----------

/** Ligne d'accords seuls : « [C] | [G] [D] (2X) ». */
function sheet_progression(array $tokens): string
{
    return implode(' ', array_map(
        fn($t) => $t['chord'] === null ? $t['text'] : '[' . $t['chord'] . ']', $tokens));
}

/**
 * Pose chaque accord devant la lettre située sous son bord gauche, y compris
 * au milieu d'un mot. Un accord placé après la fin des paroles reste à la fin.
 */
function sheet_merge(array $tokens, array $line, array &$notes): string
{
    $words = $line['words'];
    $size = $line['size'];
    $lyricEnd = $words[count($words) - 1]['end'];
    $placed = [];
    $tail = [];
    $previous = null;
    foreach ($tokens as $token) {
        if ($token['chord'] === null) {
            if (preg_match('/\d|bis|ter|^N/i', $token['text'])) {
                $tail[] = $token['text']; // répétition ou « N.C. » : gardé en fin de ligne
            } else {
                $notes[] = t('Barres ou tirets écrits au-dessus des paroles : non repris.');
            }
            continue;
        }
        if ($token['x'] > $lyricEnd + 0.2 * $size) {
            $tail[] = '[' . $token['chord'] . ']';
            continue;
        }
        $best = [INF, 0, 0];
        foreach ($words as $i => $word) {
            foreach ($word['at'] as $j => $x) {
                // À égalité ou presque, le début d'un mot l'emporte.
                $distance = max(0, abs($x - $token['x']) - ($j === 0 ? ($line['snap'] ?? 0.1) * $size : 0));
                if ($distance < $best[0] - 0.001) {
                    $best = [$distance, $i, $j];
                }
            }
        }
        [, $i, $j] = $best;
        // Accords serrés au début d'un mot : le second n'a été décalé que
        // faute de place, tous deux tombent sur le même mot.
        if ($previous !== null && $previous['word'] === $i && $previous['char'] === 0 && $j > 0
            && $token['x'] - $previous['end'] < 0.65 * $size) {
            $j = 0;
            $notes[] = t('Accords serrés posés ensemble devant « %s » :', $words[$i]['text']) . ' '
                . "{$previous['chord']} {$token['chord']}.";
        }
        $placed[$i][$j][] = '[' . $token['chord'] . ']';
        $previous = ['word' => $i, 'char' => $j, 'end' => $token['end'], 'chord' => $token['chord']];
    }
    $out = [];
    foreach ($words as $i => $word) {
        $text = '';
        foreach (mb_str_split($word['text']) as $j => $char) {
            $text .= implode('', $placed[$i][$j] ?? []) . $char;
        }
        $out[] = $text;
    }
    return implode(' ', [...$out, ...$tail]);
}

// ---------- Assemblage du brouillon ----------

/**
 * Instrument pour lequel la partition est écrite, ou null sans indice net.
 *
 * @param array<string, string> $fingerings
 * @param string[] $tabs blocs de tablature
 */
function sheet_instrument(array $fingerings, ?string $tuning, array $tabs, bool $named): ?string
{
    $guitar = $ukulele = 0;
    foreach ($fingerings as $frets) {
        strlen($frets) === 6 ? $guitar++ : $ukulele++;
    }
    if ($tuning !== null) {
        preg_match('/^(?:g[\s-]*c[\s-]*e[\s-]*a|sol[\s-]*do[\s-]*mi[\s-]*la)$/iu', $tuning) ? $ukulele++ : $guitar++;
    }
    foreach ($tabs as $tab) {
        // Du haut vers le bas : la, mi, do, sol. Une basse n'a pas de corde de do.
        preg_match_all('/^\s*([A-Ga-g])\s*[|:]/m', $tab, $m);
        $strings = array_unique(array_map(strtoupper(...), $m[1]));
        sort($strings);
        if ($strings !== []) {
            $strings === ['A', 'C', 'E', 'G'] ? $ukulele++ : $guitar++;
        }
    }
    return match (true) {
        $guitar > $ukulele => 'guitar',
        $ukulele > $guitar || $named => 'ukulele',
        default => null,
    };
}

/** @return array brouillon : title, author, lyrics, tablature, métadonnées, fingerings, instrument (ou null), notes */
function sheet_analyse_lines(array $lines, string $title, string $author, array $notes = []): array
{
    $meta = [];
    $fingerings = [];
    $capos = [];
    $named = false; // le mot « ukulélé » est écrit quelque part
    $items = [];
    $sizes = [];
    foreach ($lines as $line) {
        // « Suite p2 » peut partager la dernière ligne de paroles.
        while (count($line['words']) > 2
            && preg_match('/^suite p\.?\s?\d+$/iu', implode(' ', array_column(array_slice($line['words'], -2), 'text')))) {
            array_splice($line['words'], -2);
            $line['text'] = implode(' ', array_column($line['words'], 'text'));
        }
        if (sheet_is_noise($line['text'])) {
            continue;
        }
        $named = $named || preg_match('/\bukul[ée]l[ée]\b/iu', $line['text']);
        $found = sheet_meta($line['text']);
        if ($found !== []) {
            if (array_key_exists('capo', $found)) {
                $capos[] = $found['capo'];
            }
            $meta += $found;
            continue;
        }
        $line['tokens'] = null;
        $line['section'] = null;
        $line['tab'] = sheet_is_tab($line['raw']);
        if (!$line['tab']) {
            $line['tokens'] = sheet_chord_tokens($line['words'], $fingerings);
            $line['section'] = $line['tokens'] === null ? sheet_section_title($line['text']) : null;
            if ($line['tokens'] === null && $line['section'] === null) {
                [$line['section'], $line['tokens']] = sheet_section_progression($line['words'], $fingerings);
            }
        }
        if ($line['tokens'] === null && $line['section'] === null && !$line['tab'] && count($line['words']) >= 3) {
            $sizes[] = $line['size'];
        }
        $items[] = $line;
    }
    if (count(array_unique($capos, SORT_REGULAR)) > 1) {
        $meta['capo'] = null;
        $notes[] = t('Plusieurs positions de capo sont indiquées : le champ est laissé vide.');
    }
    sort($sizes);
    $body = $sizes === [] ? 12.0 : $sizes[intdiv(count($sizes), 2)];

    // Titre de section propre à la partition : court, rouge et plus grand.
    foreach ($items as &$line) {
        if ($line['red'] && $line['tokens'] === null && $line['section'] === null && !$line['tab']
            && count($line['words']) <= 5 && $line['size'] >= 1.05 * $body) {
            $line['section'] = sheet_clean_title($line['text']);
        }
    }
    unset($line);
    $header = sheet_header($items, $body, $title, $author);

    $rows = [];
    $tabs = [];
    $gap = sheet_usual_gap($items);
    $previous = null;
    for ($i = 0; $i < count($items); $i++) {
        $line = $items[$i];
        if ($line['tab']) {
            for ($block = []; $i < count($items) && $items[$i]['tab']; $i++) {
                $block[] = $items[$i]['raw'];
            }
            $i--;
            if (count($block) > 1) {
                $tabs[] = implode("\n", $block);
            } else {
                $rows[] = $block[0]; // ligne isolée : trop ambiguë pour être retirée
            }
            $previous = null;
            continue;
        }
        $blank = $line['blank'] ?? $previous !== null && $gap !== null && $previous['page'] === $line['page']
            && $previous['column'] === $line['column'] && $previous['y'] - $line['y'] > 1.4 * $gap;
        if ($rows !== [] && ($line['section'] !== null || $blank) && end($rows) !== '') {
            $rows[] = '';
        }
        $previous = $line;
        if ($line['section'] !== null) {
            $rows[] = '## ' . $line['section'];
            if ($line['tokens'] !== null) {
                $rows[] = sheet_progression($line['tokens']);
            }
            continue;
        }
        if ($line['tokens'] === null) {
            $rows[] = $line['text'];
            continue;
        }
        $next = $items[$i + 1] ?? null;
        if ($next !== null && $next['tokens'] === null && $next['section'] === null && !$next['tab']
            && sheet_is_above($line, $next) && !sheet_is_dashed($line['tokens'])) {
            $rows[] = sheet_merge($line['tokens'], $next, $notes);
            $previous = $next;
            $i++;
            continue;
        }
        if ($next !== null && $next['tokens'] !== null && $next['section'] === null
            && !in_array(null, array_column($line['tokens'], 'chord'), true)
            && isset($items[$i + 2]) && $items[$i + 2]['tokens'] === null && $items[$i + 2]['section'] === null
            && !$items[$i + 2]['tab'] && sheet_is_above($next, $items[$i + 2])) {
            $notes[] = t('Deux lignes d’accords se suivent avant « %s » : la première est gardée à part, vérifiez si elle n’est pas repliée.', mb_strimwidth($items[$i + 2]['text'], 0, 40, '…'));
        }
        $rows[] = sheet_progression($line['tokens']);
    }
    $lyrics = trim(implode("\n", $rows));
    if (!str_contains($lyrics, '[')) {
        $notes[] = t('Aucun accord reconnu dans ce fichier.');
    }
    $instrument = sheet_instrument($fingerings, $meta['tuning'] ?? null, $tabs, $named);
    if ($instrument === 'ukulele') {
        $notes[] = t('Partition reconnue comme écrite pour le ukulélé : vérifiez l’instrument.');
    }
    if (count(array_unique(array_map(strlen(...), $fingerings))) > 1) {
        $notes[] = t('Doigtés de guitare et de ukulélé dans le même fichier : vérifiez l’instrument.');
    }
    return [
        'title' => $header['title'], 'author' => $header['author'],
        'lyrics' => $lyrics, 'tablature' => implode("\n\n", $tabs),
        'song_key' => $meta['song_key'] ?? null, 'capo' => $meta['capo'] ?? null,
        'tempo' => $meta['tempo'] ?? null, 'difficulty' => $meta['difficulty'] ?? null,
        'rhythm' => $meta['rhythm'] ?? null, 'tuning' => $meta['tuning'] ?? null,
        'fingerings' => $fingerings, 'instrument' => $instrument, 'notes' => array_values(array_unique($notes)),
    ];
}

/** « Intro : G - D (2X) » -> [titre, accords] ; sinon [null, null]. */
function sheet_section_progression(array $words, array &$fingerings): array
{
    for ($k = 1; $k <= min(4, count($words) - 1); $k++) {
        $title = implode(' ', array_column(array_slice($words, 0, $k), 'text'));
        $rest = array_slice($words, $k);
        if ($rest[0]['text'] === ':') {
            $title .= ':';
            $rest = array_slice($rest, 1);
        }
        $section = sheet_section_title($title);
        if ($section === null || $rest === []) {
            continue;
        }
        $found = [];
        $tokens = sheet_chord_tokens($rest, $found);
        // Sans deux-points, « Refrain A » est un titre et non un accord.
        if ($tokens !== null && (str_ends_with($title, ':') || count($tokens) > 1)) {
            $fingerings += $found;
            return [$section, $tokens];
        }
    }
    return [null, null];
}

/** « C - G - D » : grille d'accords à lire telle quelle, pas des accords placés. */
function sheet_is_dashed(array $tokens): bool
{
    $chords = count(array_filter($tokens, fn($t) => $t['chord'] !== null));
    $dashes = count(array_filter($tokens, fn($t) => $t['chord'] === null && preg_match('/^[-–—]+$/u', $t['text'])));
    return $chords > 1 && $dashes >= $chords - 1;
}

/** La ligne d'accords surmonte-t-elle directement cette ligne de paroles ? */
function sheet_is_above(array $chords, array $lyric): bool
{
    if (isset($lyric['blank'])) { // DOCX et texte collé : lignes connues, pas de hauteurs
        return !$lyric['blank'] && (!isset($lyric['typed']) || sheet_is_spread($chords, $lyric));
    }
    if ($chords['page'] === $lyric['page'] && $chords['column'] === $lyric['column']) {
        return $chords['y'] - $lyric['y'] <= 2.8 * $chords['size'];
    }
    // Paroles en haut de la colonne ou de la page suivante. Entre deux photos,
    // le bas de l'une n'annonce pas le haut de l'autre.
    return $chords['page'] === $lyric['page'] || !isset($chords['photo']);
}

/** Texte collé : accords étalés au-dessus des paroles, et non grille compacte. */
function sheet_is_spread(array $chords, array $lyric): bool
{
    $last = $chords['tokens'][count($chords['tokens']) - 1];
    return count($chords['tokens']) === 1
        || $last['x'] >= 0.4 * $lyric['words'][count($lyric['words']) - 1]['end']
        || (bool)preg_match('/\S {2,}\S/', $chords['raw']);
}

/** Écart habituel entre le bas d'un vers et le suivant, ou null. */
function sheet_usual_gap(array $items): ?float
{
    $gaps = [];
    foreach ($items as $i => $line) {
        $before = $items[$i - 1] ?? null;
        if ($before !== null && $before['tokens'] === null && $before['section'] === null && $line['section'] === null
            && !$before['tab'] && !$line['tab']
            && $before['page'] === $line['page'] && $before['column'] === $line['column']) {
            $gaps[] = $before['y'] - $line['y'];
        }
    }
    sort($gaps);
    return $gaps === [] ? null : $gaps[intdiv(count($gaps) - 1, 2)];
}

/**
 * Titre et auteur : lignes d'en-tête, avant la première section ou les
 * premiers accords, plus grandes que le texte ou identiques à ce qu'a saisi
 * le déposant. Elles sont retirées de $items ; les autres restent en place.
 */
function sheet_header(array &$items, float $body, string $title, string $author): array
{
    $key = fn(string $s) => (string)preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($s));
    $found = ['title' => null, 'author' => null];
    foreach ($items as $i => $line) {
        if ($line['tokens'] !== null || $line['section'] !== null || $line['tab']) {
            break;
        }
        $text = $key($line['text']);
        $slot = match (true) {
            $title !== '' && $text === $key($title) => 'title',
            $author !== '' && $text === $key($author) => 'author',
            $line['size'] > 1.12 * $body && count($line['words']) <= 8 =>
                $found['title'] === null ? 'title' : ($found['author'] === null ? 'author' : null),
            default => null,
        };
        if ($slot !== null && $found[$slot] === null) {
            $found[$slot] = $line['text'];
            unset($items[$i]);
        }
    }
    $items = array_values($items);
    return $found;
}
