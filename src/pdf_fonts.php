<?php
declare(strict_types=1);

// Tables utiles au lecteur PDF quand le fichier ne décrit pas ses polices :
// largeurs des polices standard et noms des caractères.

/**
 * Largeurs (en cadratins) d'une police standard, par code.
 * @param array<int, string> $text code -> caractère
 * @return array<int, float>
 */
function pdf_standard_widths(string $baseFont, array $text): array
{
    // Codes 32 à 126, en millièmes de cadratin (métriques Adobe ;
    // Calibri d'après Carlito, police libre de mêmes largeurs).
    static $tables = [
        'sans' => [
            278, 278, 355, 556, 556, 889, 667, 191, 333, 333, 389, 584, 278, 333, 278, 278,
            556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 278, 278, 584, 584, 584, 556,
            1015, 667, 667, 722, 722, 667, 611, 778, 722, 278, 500, 667, 556, 833, 722, 778,
            667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 278, 278, 278, 469, 556,
            333, 556, 556, 500, 556, 556, 278, 556, 556, 222, 222, 500, 222, 833, 556, 556,
            556, 556, 333, 500, 278, 556, 500, 722, 500, 500, 500, 334, 260, 334, 584,
        ],
        'sans-bold' => [
            278, 333, 474, 556, 556, 889, 722, 238, 333, 333, 389, 584, 278, 333, 278, 278,
            556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 333, 333, 584, 584, 584, 611,
            975, 722, 722, 722, 722, 667, 611, 778, 722, 278, 556, 722, 611, 833, 722, 778,
            667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 333, 278, 333, 584, 556,
            333, 556, 611, 556, 611, 556, 333, 611, 611, 278, 278, 556, 278, 889, 611, 611,
            611, 611, 389, 556, 333, 611, 556, 778, 556, 556, 500, 389, 280, 389, 584,
        ],
        'serif' => [
            250, 333, 408, 500, 500, 833, 778, 180, 333, 333, 500, 564, 250, 333, 250, 278,
            500, 500, 500, 500, 500, 500, 500, 500, 500, 500, 278, 278, 564, 564, 564, 444,
            921, 722, 667, 667, 722, 611, 556, 722, 722, 333, 389, 722, 611, 889, 722, 722,
            556, 722, 667, 556, 611, 722, 722, 944, 722, 722, 611, 333, 278, 333, 469, 500,
            333, 444, 500, 444, 500, 444, 333, 500, 500, 278, 278, 500, 278, 778, 500, 500,
            500, 500, 333, 389, 278, 500, 500, 722, 500, 500, 444, 480, 200, 480, 541,
        ],
        'serif-bold' => [
            250, 333, 555, 500, 500, 1000, 833, 278, 333, 333, 500, 570, 250, 333, 250, 278,
            500, 500, 500, 500, 500, 500, 500, 500, 500, 500, 333, 333, 570, 570, 570, 500,
            930, 722, 667, 722, 722, 667, 611, 778, 778, 389, 500, 778, 667, 944, 722, 778,
            611, 778, 722, 556, 667, 722, 722, 1000, 722, 722, 667, 333, 278, 333, 581, 500,
            333, 500, 556, 444, 556, 444, 333, 500, 556, 278, 333, 556, 278, 833, 556, 500,
            556, 556, 444, 389, 333, 556, 500, 722, 500, 500, 444, 394, 220, 394, 520,
        ],
        'calibri' => [
            226, 326, 401, 498, 507, 715, 682, 221, 303, 303, 498, 498, 250, 306, 252, 386,
            507, 507, 507, 507, 507, 507, 507, 507, 507, 507, 268, 268, 498, 498, 498, 463,
            894, 579, 544, 533, 615, 488, 459, 631, 623, 252, 319, 520, 420, 855, 646, 662,
            517, 673, 543, 459, 487, 642, 567, 890, 519, 487, 468, 307, 386, 307, 498, 498,
            291, 479, 525, 423, 525, 498, 305, 471, 525, 229, 239, 455, 229, 799, 525, 527,
            525, 525, 349, 391, 335, 525, 452, 715, 433, 453, 395, 314, 460, 314, 498,
        ],
        'calibri-bold' => [
            226, 326, 438, 498, 507, 729, 705, 233, 312, 312, 498, 498, 258, 306, 267, 430,
            507, 507, 507, 507, 507, 507, 507, 507, 507, 507, 276, 276, 498, 498, 498, 463,
            898, 606, 561, 529, 630, 488, 459, 637, 631, 267, 331, 547, 423, 874, 659, 676,
            532, 686, 563, 473, 495, 653, 591, 906, 551, 520, 478, 325, 430, 325, 498, 498,
            300, 494, 537, 418, 537, 503, 316, 474, 537, 246, 255, 480, 246, 813, 537, 538,
            537, 537, 355, 399, 347, 537, 473, 745, 459, 474, 397, 344, 475, 344, 498,
        ],
    ];
    // Lettre de base d'un caractère accentué : même largeur ou presque.
    static $plain = null;
    $plain ??= array_combine(
        mb_str_split('ÀÁÂÃÄÇÈÉÊËÌÍÎÏÑÒÓÔÖÙÚÛÜŸàáâãäçèéêëìíîïñòóôöùúûüÿ’‘–«»'),
        str_split("AAAAACEEEEIIIINOOOOUUUUYaaaaaceeeeiiiinoooouuuuy''0oo"));
    $table = null;
    $fixed = stripos($baseFont, 'consolas') !== false ? 0.55 : 0.6;
    if (!preg_match('/cour|mono|cousine|consolas|lucida console|menlo/i', $baseFont)) {
        $family = match (true) {
            (bool)preg_match('/calibri|carlito/i', $baseFont) => 'calibri',
            (bool)preg_match('/times|tinos|roman|(?<!sans )(?<!sans)serif/i', $baseFont) => 'serif',
            default => 'sans',
        };
        $table = $tables[$family
            . (preg_match('/bold/i', $baseFont) ? '-bold' : '')];
    }
    $widths = [];
    foreach ($text as $code => $char) {
        $char = $plain[$char] ?? $char;
        $index = strlen($char) === 1 ? ord($char) - 32 : -1;
        $widths[$code] = $table === null ? $fixed : ($table[$index] ?? 556) / 1000;
    }
    return $widths;
}

/** Texte d'un caractère nommé (« eacute »), ou null si le nom est inconnu. */
function pdf_glyph_text(string $name): ?string
{
    static $names = [
        'Aacute' => 'Á', 'Agrave' => 'À', 'Acircumflex' => 'Â', 'Adieresis' => 'Ä', 'Atilde' => 'Ã',
        'Acaron' => 'Ǎ', 'Eacute' => 'É', 'Egrave' => 'È', 'Ecircumflex' => 'Ê', 'Edieresis' => 'Ë',
        'Ecedilla' => 'Ȩ', 'Etilde' => 'Ẽ', 'Ecaron' => 'Ě', 'Iacute' => 'Í', 'Igrave' => 'Ì',
        'Icircumflex' => 'Î', 'Idieresis' => 'Ï', 'Itilde' => 'Ĩ', 'Icaron' => 'Ǐ', 'Oacute' => 'Ó',
        'Ograve' => 'Ò', 'Ocircumflex' => 'Ô', 'Odieresis' => 'Ö', 'Otilde' => 'Õ', 'Ocaron' => 'Ǒ',
        'Uacute' => 'Ú', 'Ugrave' => 'Ù', 'Ucircumflex' => 'Û', 'Udieresis' => 'Ü', 'Utilde' => 'Ũ',
        'Ucaron' => 'Ǔ', 'Yacute' => 'Ý', 'Ygrave' => 'Ỳ', 'Ycircumflex' => 'Ŷ', 'Ydieresis' => 'Ÿ',
        'Ytilde' => 'Ỹ', 'Cacute' => 'Ć', 'Ccircumflex' => 'Ĉ', 'Ccedilla' => 'Ç', 'Ccaron' => 'Č',
        'Nacute' => 'Ń', 'Ngrave' => 'Ǹ', 'Ncedilla' => 'Ņ', 'Ntilde' => 'Ñ', 'Ncaron' => 'Ň',
        'aacute' => 'á', 'agrave' => 'à', 'acircumflex' => 'â', 'adieresis' => 'ä', 'atilde' => 'ã',
        'acaron' => 'ǎ', 'eacute' => 'é', 'egrave' => 'è', 'ecircumflex' => 'ê', 'edieresis' => 'ë',
        'ecedilla' => 'ȩ', 'etilde' => 'ẽ', 'ecaron' => 'ě', 'iacute' => 'í', 'igrave' => 'ì',
        'icircumflex' => 'î', 'idieresis' => 'ï', 'itilde' => 'ĩ', 'icaron' => 'ǐ', 'oacute' => 'ó',
        'ograve' => 'ò', 'ocircumflex' => 'ô', 'odieresis' => 'ö', 'otilde' => 'õ', 'ocaron' => 'ǒ',
        'uacute' => 'ú', 'ugrave' => 'ù', 'ucircumflex' => 'û', 'udieresis' => 'ü', 'utilde' => 'ũ',
        'ucaron' => 'ǔ', 'yacute' => 'ý', 'ygrave' => 'ỳ', 'ycircumflex' => 'ŷ', 'ydieresis' => 'ÿ',
        'ytilde' => 'ỹ', 'cacute' => 'ć', 'ccircumflex' => 'ĉ', 'ccedilla' => 'ç', 'ccaron' => 'č',
        'nacute' => 'ń', 'ngrave' => 'ǹ', 'ncedilla' => 'ņ', 'ntilde' => 'ñ', 'ncaron' => 'ň',
        'Sacute' => 'Ś', 'Scircumflex' => 'Ŝ', 'Scedilla' => 'Ş', 'Scaron' => 'Š', 'Zacute' => 'Ź',
        'Zcircumflex' => 'Ẑ', 'Zcaron' => 'Ž', 'sacute' => 'ś', 'scircumflex' => 'ŝ', 'scedilla' => 'ş',
        'scaron' => 'š', 'zacute' => 'ź', 'zcircumflex' => 'ẑ', 'zcaron' => 'ž', 'AE' => 'Æ', 'ae' => 'æ',
        'OE' => 'Œ', 'oe' => 'œ', 'space' => ' ', 'nbspace' => ' ', 'exclam' => '!', 'quotedbl' => '"',
        'numbersign' => '#', 'dollar' => '$', 'percent' => '%', 'ampersand' => '&', 'quotesingle' => '\'',
        'parenleft' => '(', 'parenright' => ')', 'asterisk' => '*', 'plus' => '+', 'comma' => ',',
        'hyphen' => '-', 'minus' => '-', 'period' => '.', 'slash' => '/', 'colon' => ':',
        'semicolon' => ';', 'less' => '<', 'equal' => '=', 'greater' => '>', 'question' => '?',
        'at' => '@', 'bracketleft' => '[', 'backslash' => '\\', 'bracketright' => ']',
        'asciicircum' => '^', 'underscore' => '_', 'grave' => '`', 'braceleft' => '{', 'bar' => '|',
        'braceright' => '}', 'asciitilde' => '~', 'quoteleft' => '‘', 'quoteright' => '’',
        'quotedblleft' => '“', 'quotedblright' => '”', 'guillemotleft' => '«', 'guillemotright' => '»',
        'guilsinglleft' => '‹', 'guilsinglright' => '›', 'endash' => '–', 'emdash' => '—',
        'ellipsis' => '…', 'bullet' => '•', 'periodcentered' => '·', 'degree' => '°', 'oslash' => 'ø',
        'Oslash' => 'Ø', 'multiply' => '×', 'Euro' => '€', 'musicalsharpsign' => '♯',
        'musicalflatsign' => '♭', 'fi' => 'fi', 'fl' => 'fl', 'ff' => 'ff', 'ffi' => 'ffi', 'ffl' => 'ffl',
        'germandbls' => 'ß', 'zero' => '0', 'one' => '1', 'two' => '2', 'three' => '3', 'four' => '4',
        'five' => '5', 'six' => '6', 'seven' => '7', 'eight' => '8', 'nine' => '9',
    ];
    if (preg_match('/^(?:uni|u)([0-9A-F]{4,6})$/', $name, $m)) {
        return mb_chr((int)hexdec($m[1]), 'UTF-8') ?: null;
    }
    $name = explode('.', $name)[0]; // « a.alt » : variante de « a »
    return $names[$name] ?? (preg_match('/^[A-Za-z]$/', $name) ? $name : null);
}
