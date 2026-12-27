<?php
declare(strict_types=1);

// Textes en deux langues : chaque texte passé à t() ou T() a sa traduction
// anglaise, avec les mêmes %s et les mêmes balises, et aucune traduction ne
// reste après la disparition de son texte. Sans base ni serveur.

$root = dirname(__DIR__);
require $root . '/src/i18n.php';
$failures = 0;
$check = function (string $name, array $problems) use (&$failures): void {
    echo ($problems === [] ? 'OK   ' : 'ÉCHEC ') . $name . "\n";
    foreach ($problems as $problem) {
        echo '     ' . $problem . "\n";
    }
    $failures += $problems === [] ? 0 : 1;
};
$equal = fn(string $name, mixed $got, mixed $expected) => $check($name, $got === $expected ? []
    : ['obtenu ' . json_encode($got) . ', attendu ' . json_encode($expected)]);

$en = translations('en');
$passed = $written = $scripts = [];
foreach ([...glob($root . '/src/*.php'), ...glob($root . '/src/routes/*.php')] as $file) {
    $tokens = array_values(array_filter(token_get_all((string)file_get_contents($file)),
        fn($t) => !is_array($t) || !in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)));
    foreach ($tokens as $i => $token) {
        if (is_array($token) && $token[0] === T_ENCAPSED_AND_WHITESPACE) {
            $scripts[] = $token[1]; // JavaScript écrit dans un bloc heredoc
        }
        if (!is_array($token) || $token[0] !== T_CONSTANT_ENCAPSED_STRING) {
            continue;
        }
        $text = eval('return ' . $token[1] . ';');
        $written[$text] = true;
        $scripts[] = $text;
        if ($i > 1 && $tokens[$i - 1] === '(' && is_array($tokens[$i - 2]) && $tokens[$i - 2][1] === 't') {
            $passed[$text] = substr($file, strlen($root) + 1) . ':' . $token[2];
        }
    }
}
$check('chaque texte de t() est traduit', array_values(array_map(
    fn($text, $where) => $where . ' : ' . $text, array_keys($missing = array_diff_key($passed, $en)), $missing)));

// Textes gardés dans une constante, traduits à l'affichage.
foreach (['instruments', 'members', 'app_shell', 'set_print', 'editor_page', 'photo_reading', 'bootstrap', 'capo', 'annotations'] as $file) {
    require_once $root . "/src/$file.php";
}
$constants = [...array_column(INSTRUMENTS, 'label'), ...KNOWN_INSTRUMENTS, ...PLAY_SCROLL_MODES,
    ...PLAY_ANNOTATION_STYLES, ...SET_PRINT_OPTIONS, ...array_column(SET_PRINT_FORMATS, 0),
    ...array_column(SET_PRINT_FORMATS, 1), ...array_column(APP_JOURNAL, 1), EDITOR_BASE_CHANGED, PHOTO_TO_READ];
$check('chaque texte de constante est traduit',
    array_values(array_filter($constants, fn($text) => !isset($en[$text]))));
$written += array_fill_keys($constants, true);
$check('aucune traduction inutilisée', array_map(strval(...), array_keys(array_diff_key($en, $written))));

// Une traduction finit dans du HTML ou un attribut : elle n'apporte ni balise
// ni guillemet droit que le texte français n'a pas.
$parts = function (string $text): array {
    preg_match_all('/%(?:\d\$)?[sd]|%%|%02d/', $text, $marks);
    preg_match_all('/<[^>]*>|["\'<>]/', $text, $tags);
    // %1$s peut servir plusieurs fois (accords du pluriel français).
    $marks = array_filter($marks[0], fn($m) => !str_contains($m, '$'))
        + array_unique(array_filter($marks[0], fn($m) => str_contains($m, '$')));
    sort($marks);
    sort($tags[0]);
    return [$marks, $tags[0]];
};
$bad = [];
foreach ($en as $french => $english) {
    [$marksFr, $tagsFr] = $parts((string)$french);
    [$marksEn, $tagsEn] = $parts($english);
    if ($marksFr !== $marksEn || array_diff($tagsEn, $tagsFr) !== []
        || count(array_filter($tagsFr, fn($t) => strlen($t) > 1)) !== count(array_filter($tagsEn, fn($t) => strlen($t) > 1))) {
        $bad[] = $french . ' => ' . $english;
    }
}
$check('mêmes %s et mêmes balises des deux côtés', $bad);

// Scripts : T('…') dans les fichiers et dans le JavaScript écrit par PHP.
$assets = '';
foreach (glob($root . '/public/assets/*.js') as $file) {
    $assets .= basename($file) === 'lang.js' ? '' : file_get_contents($file) . "\n";
}
preg_match_all('/(?<![\w.$])T\(\s*(\'(?:[^\'\\\\]|\\\\.)*\'|"(?:[^"\\\\]|\\\\.)*")/u', $assets . implode("\n", $scripts), $m);
$used = array_unique(array_map(fn($literal) => stripslashes(substr($literal, 1, -1)), $m[1]));
$enJs = json_decode((string)shell_exec('node -e ' . escapeshellarg(
    'console.log(JSON.stringify(require(' . json_encode($root . '/public/assets/lang.js') . ').EN))')), true);
if (is_array($enJs)) {
    $check('chaque texte de T() est traduit', array_values(array_filter($used, fn($text) => !isset($enJs[$text]))));
    $check('scripts : mêmes %s des deux côtés', array_values(array_filter(array_keys($enJs),
        fn($text) => substr_count($text, '%s') !== substr_count($enJs[$text], '%s'))));
    $check('scripts : aucune traduction inutilisée', array_values(array_filter(array_keys($enJs),
        fn($text) => !in_array($text, $used, true) && !str_contains($assets . implode("\n", $scripts), $text))));
} else {
    echo "IGNORÉ textes des scripts (Node absent)\n";
}

// JavaScript écrit par PHP : pas de texte français en dehors de T().
$outside = [];
foreach ($scripts as $script) {
    if (!preg_match('/function\s*\(|\bT\(/', $script)) {
        continue;
    }
    $script = preg_replace('~\bT\(\s*(?:"(?:[^"\\\\]|\\\\.)*"|\'(?:[^\'\\\\]|\\\\.)*\')~u', 'T(', $script);
    $script = preg_replace(['~^\s*//.*$~mu', '~/\*.*?\*/~su'], '', $script);
    foreach (explode("\n", $script) as $line) {
        if (preg_match('/[éèêàçùîôœ«»]|\b(?:la|les?|des?|du|et|une?|pour|dans|sur|pas|vous|suite|accords?|corde)\b/ui', $line)
            && !str_contains($line, '"Do","Do#"')) { // noms des notes, déjà dans les deux langues
            $outside[] = trim($line);
        }
    }
}
$check('scripts écrits par PHP : aucun texte français hors de T()', $outside);

// Choix de la langue du navigateur.
$equal('navigateur français', browser_language('fr-FR,fr;q=0.9,en;q=0.8'), 'fr');
$equal('navigateur anglais', browser_language('en-GB,en;q=0.9,fr;q=0.5'), 'en');
$equal('navigateur : ordre des préférences', browser_language('de;q=1, fr;q=0.3, en;q=0.7'), 'en');
$equal('navigateur : autre langue', browser_language('de-DE,de;q=0.9'), null);
$equal('navigateur : langue refusée', browser_language('en;q=0'), null);
$equal('navigateur : en-tête illisible', browser_language('en;q=abc,<script>'), null);

$equal('français par défaut', t('Dépôts'), 'Dépôts');
$equal('valeurs placées', in_language('en', fn() => t('Capo %s', 3)), 'Capo 3');
$equal('retour à la langue de départ', language(), 'fr');
$equal('texte inconnu gardé en français', in_language('en', fn() => t('Texte jamais traduit')), 'Texte jamais traduit');
$equal('langue inconnue refusée', language_or_null('../en'), null);

echo $failures === 0 ? "Langues : tout est vert\n" : "Langues : $failures échec(s)\n";
exit($failures === 0 ? 0 : 1);
