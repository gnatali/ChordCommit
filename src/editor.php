<?php
declare(strict_types=1);
require_once __DIR__ . '/i18n.php';

// Éditeur visuel mot à mot (approche B, dissociation site/espace étape 1).
// Le contenu stocké reste le format actuel : paroles avec [Accord]mot,
// sections ##, lignes d'accords seules avec barres.
// Principe sans perte : on ne reconstruit jamais le texte. Chaque mot
// (ou fragment intra-mot) et chaque accord d'une ligne d'accords seule
// est une « ancre » repérée par ses positions exactes dans la chaîne
// d'origine. L'enregistrement n'applique que les ancres modifiées, par
// remplacements localisés ; ouvrir puis enregistrer sans toucher donne
// donc un contenu strictement identique (accords intra-mot, barres,
// suites d'accords, espacements et sections préservés).

/** Accord saisissable : racine A-G, altérations/extensions, basse /X. */
function editor_valid_chord(string $chord): bool
{
    return (bool)preg_match(
        '/^[A-G](?:#|b)?(?:maj|min|dim|aug|sus|add|m|°|ø)?\d{0,2}'
        . '(?:[#b+\-]\d{1,2})?(?:sus[24]?)?(?:add\d{1,2})?'
        . '(?:\([^()\s]{1,12}\))?(?:\/[A-G](?:#|b)?)?$/u',
        $chord);
}

/**
 * Parties d'un accord collé séparable, ou null.
 * « C G » -> ['C','G'], « C G D » -> ['C','G','D'] seulement si chaque
 * partie est un accord valide reconnu. Un nom avec espace dont une
 * partie est invalide (« C add9 », « C Zz ») n'est jamais proposé à la
 * séparation : aucun accord valide ne contient d'espace, donc il n'y a
 * pas d'accord légitime à espace à préserver.
 */
function editor_chord_split_parts(string $chord): ?array
{
    $parts = preg_split('/\s+/u', trim($chord)) ?: [];
    if (count($parts) < 2) {
        return null;
    }
    foreach ($parts as $part) {
        if (!editor_valid_chord($part)) {
            return null;
        }
    }
    return $parts;
}

/**
 * Titre de section d'une ligne, sans ses #, ou null. Règle commune à
 * l'éditeur, à l'affichage et au PDF : « ## Titre » quel que soit le titre,
 * ou une ligne commençant par un mot de section connu.
 */
function lyrics_section_title(string $line): ?string
{
    if (str_contains($line, '[')) {
        return null;
    }
    $text = trim($line);
    $marked = preg_match('/^#{1,6}\s/', $text);
    $title = trim((string)preg_replace('/^#{1,6}\s*/', '', $text));
    $known = preg_match(
        '/^(intro|couplet|verse|refrain|chorus|bridge|pont|outro|interlude|pré-refrain|pre-refrain|solo|break)\b.*$/iu',
        $title);
    return $title !== '' && ($marked || $known) ? $title : null;
}

function editor_is_section_line(string $line): bool
{
    return lyrics_section_title($line) !== null;
}

/** Ligne d'accords sans paroles (même règle que render_lyrics). */
function editor_is_chord_only_line(string $line): bool
{
    if (!str_contains($line, '[')) {
        return false;
    }
    $without = preg_replace('/\[[^\]]+\]/', '', $line);
    return (bool)preg_match('/^[\s\|\:\/\\\\xX×%–—\.\(\)0-9-]*$/u', (string)$without);
}

/** Crochets en attente collés les uns aux autres, sans espace ? */
function editor_spans_adjacent(array $pending): bool
{
    for ($i = 1; $i < count($pending); $i++) {
        if ($pending[$i][0] !== $pending[$i - 1][1]) {
            return false;
        }
    }
    return true;
}

/**
 * Analyse les paroles en ancres éditables.
 * Retourne ['anchors' => [id => ancre], 'lines' => [...]] où chaque ligne
 * est ['type' => section|chords|words|blank, 'text' => …, 'items' => […]].
 * Item mot : ['kind'=>'word','anchor'=>id,'text'=>fragment,'cont'=>bool]
 * Item barre/texte : ['kind'=>'bar','text'=>…]
 * Ancre : ['id','kind'=>word|chordonly,'label','chord'=>initial,
 *          'spans'=>[[début,fin],…] des crochets existants,
 *          'insert'=>position d'insertion si aucun crochet]
 * Positions en octets dans la chaîne d'origine.
 */
function editor_parse_lyrics(string $lyrics): array
{
    $anchors = [];
    $lines = [];
    $nextId = 0;
    $offset = 0;
    foreach (explode("\n", $lyrics) as $rawLine) {
        $line = rtrim($rawLine, "\r");
        $lineStart = $offset;
        $offset += strlen($rawLine) + 1; // + le \n
        if (trim($line) === '') {
            $lines[] = ['type' => 'blank', 'items' => []];
            continue;
        }
        if (editor_is_section_line($line)) {
            $clean = trim((string)preg_replace('/^#{1,6}\s*/', '', trim($line)));
            $lines[] = ['type' => 'section', 'text' => $clean, 'items' => []];
            continue;
        }
        if (editor_is_chord_only_line($line)) {
            $items = [];
            if (preg_match_all('/\[([^\]]+)\]|([^\[\]]+)/u', $line, $mm,
                    PREG_OFFSET_CAPTURE)) {
                foreach ($mm[0] as $i => [$tok, $pos]) {
                    if ($mm[1][$i][0] !== '' && $mm[1][$i][1] >= 0
                        && str_starts_with($tok, '[')) {
                        $id = $nextId++;
                        $anchors[$id] = [
                            'id' => $id, 'kind' => 'chordonly',
                            'label' => t('accord de la ligne d’accords'),
                            'chord' => trim($mm[1][$i][0]),
                            'chords' => [trim($mm[1][$i][0])],
                            'adjacent' => true,
                            'spans' => [[$lineStart + $pos,
                                         $lineStart + $pos + strlen($tok)]],
                            'insert' => $lineStart + $pos,
                        ];
                        $items[] = ['kind' => 'chordonly', 'anchor' => $id];
                    } elseif (trim($tok) !== '') {
                        $items[] = ['kind' => 'bar', 'text' => trim($tok)];
                    }
                }
            }
            $lines[] = ['type' => 'chords', 'items' => $items];
            continue;
        }
        // Ligne de paroles : accords en attente attachés au fragment suivant.
        $items = [];
        $pending = []; // [ [début,fin,accord], … ]
        $prevWasWord = false;
        if (preg_match_all('/\[([^\]]+)\]|([^\s\[\]]+)|(\s+)/u', $line, $mm,
                PREG_OFFSET_CAPTURE)) {
            foreach ($mm[0] as $i => [$tok, $pos]) {
                if (str_starts_with($tok, '[') && $mm[1][$i][1] >= 0) {
                    $pending[] = [$lineStart + $pos,
                                  $lineStart + $pos + strlen($tok),
                                  trim($mm[1][$i][0])];
                    continue;
                }
                if (trim($tok) === '') {
                    $items[] = ['kind' => 'space'];
                    $prevWasWord = false;
                    continue;
                }
                $id = $nextId++;
                $anchors[$id] = [
                    'id' => $id, 'kind' => 'word', 'label' => $tok,
                    'chord' => implode(' ', array_column($pending, 2)),
                    'chords' => array_column($pending, 2),
                    'adjacent' => editor_spans_adjacent($pending),
                    'spans' => array_map(fn($p) => [$p[0], $p[1]], $pending),
                    'insert' => $lineStart + $pos,
                ];
                // Fragment collé au précédent (accord intra-mot) : pas d'espace.
                $items[] = ['kind' => 'word', 'anchor' => $id, 'text' => $tok,
                            'cont' => $prevWasWord
                                || ($pending !== [] && $items !== []
                                    && end($items)['kind'] === 'word')];
                $pending = [];
                $prevWasWord = true;
            }
        }
        if ($pending !== []) {
            // Accords en fin de ligne sans mot : ancre sur un blanc.
            $id = $nextId++;
            $anchors[$id] = [
                'id' => $id, 'kind' => 'word', 'label' => '(' . t('fin de ligne') . ')',
                'chord' => implode(' ', array_column($pending, 2)),
                'chords' => array_column($pending, 2),
                'adjacent' => editor_spans_adjacent($pending),
                'spans' => array_map(fn($p) => [$p[0], $p[1]], $pending),
                'insert' => $lineStart + strlen($line),
            ];
            $items[] = ['kind' => 'word', 'anchor' => $id, 'text' => "\u{00a0}",
                        'cont' => false];
        }
        $lines[] = ['type' => 'words', 'items' => $items];
    }
    return ['anchors' => $anchors, 'lines' => $lines];
}

/**
 * Valeur d'éditeur d'une ancre. Une suite déjà séparée [C][G]mot est
 * codée « C|G » pour la distinguer sans ambiguïté d'un accord collé
 * [C G]mot ou de crochets espacés [C] [G]mot, codés « C G » et encore
 * proposés à la séparation. L'ordre des clics est celui de la suite.
 */
function editor_anchor_value(array $anchor): string
{
    $chords = $anchor['chords'] ?? [];
    if (count($chords) > 1 && !empty($anchor['adjacent'])) {
        foreach ($chords as $chord) {
            if (!editor_valid_chord($chord)) {
                return $anchor['chord'];
            }
        }
        return implode('|', $chords);
    }
    return $anchor['chord'];
}

/**
 * Accords d'une valeur soumise : '' = retrait, « C » = un accord,
 * « C|G|D » = suite dans l'ordre des clics. Null si un élément est
 * invalide. Un nom collé « C G » n'est pas une suite soumise : il
 * n'est accepté que inchangé, par editor_apply_chords().
 */
function editor_submitted_chords(string $value): ?array
{
    $value = trim($value);
    if ($value === '') {
        return [];
    }
    $parts = [];
    foreach (explode('|', $value) as $part) {
        if (editor_valid_chord($part)) {
            $parts[] = $part;
        } elseif (($split = editor_chord_split_parts($part)) !== null) {
            // Suite construite depuis un accord encore collé :
            // « G Em|D » persiste [G][Em][D], dans l'ordre.
            array_push($parts, ...$split);
        } else {
            return null;
        }
    }
    return $parts;
}

/**
 * Applique les accords soumis (id d'ancre => accord ou suite « C|G »,
 * '' = retrait) au texte d'origine. Seules les ancres différentes de
 * l'initial touchent la chaîne ; une suite devient des crochets collés
 * [C][G] à la même position d'ancrage. Retourne le nouveau texte, ou
 * null si un accord est invalide ou une ancre inconnue.
 */
function editor_apply_chords(string $lyrics, array $submitted): ?string
{
    $parsed = editor_parse_lyrics($lyrics);
    $ops = []; // [début, fin, remplacement]
    foreach ($submitted as $id => $chord) {
        $id = (int)$id;
        if (!isset($parsed['anchors'][$id]) || !is_string($chord)) {
            return null;
        }
        $anchor = $parsed['anchors'][$id];
        $chord = trim($chord);
        if ($chord === editor_anchor_value($anchor)
            || $chord === $anchor['chord']) {
            continue; // inchangée : aucun remplacement, perte impossible
        }
        $parts = editor_submitted_chords($chord);
        if ($parts === null) {
            return null;
        }
        $replacement = implode('', array_map(
            fn($part) => '[' . $part . ']', $parts));
        if ($anchor['spans'] !== []) {
            foreach ($anchor['spans'] as $k => [$start, $end]) {
                $ops[] = [$start, $end, $k === 0 ? $replacement : ''];
            }
        } elseif ($replacement !== '') {
            $ops[] = [$anchor['insert'], $anchor['insert'], $replacement];
        }
    }
    usort($ops, fn($a, $b) => $b[0] <=> $a[0]);
    foreach ($ops as [$start, $end, $replacement]) {
        $lyrics = substr_replace($lyrics, $replacement, $start, $end - $start);
    }
    return $lyrics;
}

/**
 * Parties aplaties des crochets d'une ancre, ou null si l'une d'elles
 * n'est ni un accord valide ni un accord collé séparable.
 * [C G] -> ['C','G'] ; [C] [G] -> ['C','G'] ; [C G][D] -> ['C','G','D'].
 */
function editor_anchor_flat_parts(array $anchor): ?array
{
    $flat = [];
    foreach ($anchor['chords'] ?? [] as $chord) {
        if (editor_valid_chord($chord)) {
            $flat[] = $chord;
        } elseif (($parts = editor_chord_split_parts($chord)) !== null) {
            array_push($flat, ...$parts);
        } else {
            return null;
        }
    }
    return count($flat) >= 2 ? $flat : null;
}

/**
 * Une ancre porte-t-elle un accord collé encore à séparer ?
 * Formes concernées, à la même position d'ancrage :
 *  - un seul crochet collé : [C G]mot, [C G] en ligne d'accords ;
 *  - des crochets espacés avant un même mot : [C] [G]mot (forme réelle
 *    de Brown Eyed Girl, que l'éditeur regroupe en tuile « C G »).
 * La forme séparée est [C][G]mot : crochets collés, accords définis
 * distincts dans la grille et la palette, rendu inchangé (les deux
 * accords restent au-dessus du même mot, dans le même ordre).
 */
function editor_anchor_splittable(array $anchor, string $lyrics): ?array
{
    $flat = editor_anchor_flat_parts($anchor);
    if ($flat === null || $anchor['spans'] === []) {
        return null;
    }
    // Déjà séparé : un crochet par accord, collés les uns aux autres.
    if (($anchor['chords'] ?? []) === $flat && !empty($anchor['adjacent'])) {
        return null;
    }
    // Entre les crochets, seuls des espaces peuvent disparaître.
    $spans = $anchor['spans'];
    for ($i = 1; $i < count($spans); $i++) {
        $between = substr($lyrics, $spans[$i - 1][1],
                          $spans[$i][0] - $spans[$i - 1][1]);
        if (trim($between) !== '') {
            return null;
        }
    }
    return $flat;
}

/**
 * Accords collés séparables présents dans les paroles :
 * nom collé => ['parts'=>[…], 'occurrences'=>n, 'before'=>exemple].
 */
function editor_chord_split_info(string $lyrics): array
{
    $info = [];
    foreach (editor_parse_lyrics($lyrics)['anchors'] as $anchor) {
        $flat = editor_anchor_splittable($anchor, $lyrics);
        if ($flat === null) {
            continue;
        }
        $name = $anchor['chord'];
        if (!isset($info[$name])) {
            $spans = $anchor['spans'];
            $info[$name] = [
                'parts' => $flat,
                'occurrences' => 0,
                'before' => substr($lyrics, $spans[0][0],
                                   $spans[count($spans) - 1][1] - $spans[0][0]),
            ];
        }
        $info[$name]['occurrences']++;
    }
    return $info;
}

/**
 * Sépare toutes les occurrences d'un accord collé, à la même position
 * d'ancrage : [C G]mot et [C] [G]mot deviennent [C][G]mot, le second
 * accord suit immédiatement le premier, paroles et ordre inchangés.
 * Retourne [nouveau texte, occurrences, exemple avant], ou null si le
 * nom n'est pas séparable (partie invalide).
 */
function editor_split_chord(string $lyrics, string $composite): ?array
{
    $parts = editor_chord_split_parts($composite);
    if ($parts === null) {
        return null;
    }
    $ops = [];
    $before = null;
    foreach (editor_parse_lyrics($lyrics)['anchors'] as $anchor) {
        if ($anchor['chord'] !== $composite) {
            continue;
        }
        $flat = editor_anchor_splittable($anchor, $lyrics);
        if ($flat === null || $flat !== $parts) {
            continue;
        }
        $spans = $anchor['spans'];
        $start = $spans[0][0];
        $end = $spans[count($spans) - 1][1];
        $before ??= substr($lyrics, $start, $end - $start);
        $ops[] = [$start, $end,
                  implode('', array_map(fn($p) => '[' . $p . ']', $parts))];
    }
    usort($ops, fn($a, $b) => $b[0] <=> $a[0]);
    foreach ($ops as [$start, $end, $replacement]) {
        $lyrics = substr_replace($lyrics, $replacement, $start, $end - $start);
    }
    return [$lyrics, count($ops), $before];
}


/**
 * Texte reçu d'un formulaire. Les navigateurs envoient les fins de ligne en
 * CRLF : si rien d'autre ne diffère, le texte enregistré est rendu tel quel.
 */
function editor_posted_text(string $posted, ?string $stored): ?string
{
    $lf = fn(string $text): string => str_replace(["\r\n", "\r"], "\n", $text);
    $text = $lf($posted);
    return $text === $lf((string)$stored) ? $stored : $text;
}

/**
 * Contrôle des paroles saisies en mode texte. Retourne le message d'erreur,
 * ou null. Ce qui figure déjà dans la fiche (accord au nom exotique, crochet
 * isolé) est toléré : le mode texte ne doit pas bloquer une ancienne partition.
 */
function editor_text_error(string $lyrics, string $stored): ?string
{
    if (!mb_check_encoding($lyrics, 'UTF-8')) {
        return t('Texte illisible.');
    }
    if (strlen($lyrics) > 65000) { // colonne TEXT de MySQL
        return t('Paroles trop longues.');
    }
    $known = array_flip(preg_split('/\r\n|\r|\n/', $stored) ?: []);
    preg_match_all('/\[([^\[\]]+)\]/', $stored, $m);
    $names = array_flip(array_map('trim', $m[1]));
    foreach (preg_split('/\r\n|\r|\n/', $lyrics) ?: [] as $i => $line) {
        if (isset($known[$line])) {
            continue;
        }
        preg_match_all('/\[([^\[\]]+)\]/', $line, $m);
        foreach (array_map('trim', $m[1]) as $name) {
            if (!isset($names[$name]) && !editor_valid_chord($name)
                && editor_chord_split_parts($name) === null) {
                return t('Ligne %s : accord non reconnu « %s » (ex. G, Em7, D/F#). Un titre de section s’écrit « ## Refrain », sans crochets.', ($i + 1), $name);
            }
        }
        if (strpbrk((string)preg_replace('/\[[^\[\]]+\]/', '', $line), '[]') !== false) {
            return t('Ligne %s : crochet ouvert ou fermé sans son pendant, ou crochets vides.', ($i + 1));
        }
    }
    return null;
}

/** Empreinte des paroles sur lesquelles les ancres d'une page sont numérotées. */
function editor_base_hash(?string $lyrics): string
{
    return hash('sha256', (string)$lyrics);
}

/**
 * Ancres dont la séparation change la numérotation : sur une ligne
 * d'accords seule, [C G] est une ancre et [C][G] en fait deux (devant un
 * mot, la suite reste une seule ancre). La page ouverte s'en sert pour
 * renuméroter ses ancres après une séparation en arrière-plan.
 */
function editor_split_expanded_anchors(string $lyrics, string $composite): array
{
    $parts = editor_chord_split_parts($composite);
    $ids = [];
    foreach (editor_parse_lyrics($lyrics)['anchors'] as $anchor) {
        if ($anchor['kind'] === 'chordonly' && $anchor['chord'] === $composite
            && $parts !== null
            && editor_anchor_splittable($anchor, $lyrics) === $parts) {
            $ids[] = $anchor['id'];
        }
    }
    return $ids;
}

/**
 * Normalise les suites d'accords collées d'un contenu entrant
 * (décodage d'un dépôt, avant republication) : [C G]mot et
 * [C] [G]mot deviennent [C][G]mot, dans l'ordre source, à la même
 * position d'ancrage ; un crochet collé [C G] d'une ligne d'accords
 * seule devient [C][G], barres et espacements autour intacts.
 * Seules les suites dont chaque partie est un accord valide sont
 * touchées ; un nom exotique non séparable, des accords sur des mots
 * distincts et des crochets espacés d'une ligne d'accords seule
 * restent strictement inchangés. Retourne [nouveau texte, info] où
 * info est nom collé => ['parts'=>[…], 'occurrences'=>n], vide si
 * rien n'a été normalisé. Idempotent : normaliser le résultat ne
 * change plus rien. Ne jamais appliquer aux fiches existantes ni
 * aux éditions du site : c'est un garde-fou d'import, pas une
 * réécriture du contenu publié.
 */
function editor_normalize_chord_sequences(string $lyrics): array
{
    $ops = [];
    $info = [];
    foreach (editor_parse_lyrics($lyrics)['anchors'] as $anchor) {
        $flat = editor_anchor_splittable($anchor, $lyrics);
        if ($flat === null) {
            continue;
        }
        $spans = $anchor['spans'];
        $ops[] = [$spans[0][0], $spans[count($spans) - 1][1],
                  implode('', array_map(fn($p) => '[' . $p . ']', $flat))];
        $name = implode(' ', $flat);
        $info[$name] ??= ['parts' => $flat, 'occurrences' => 0];
        $info[$name]['occurrences']++;
    }
    usort($ops, fn($a, $b) => $b[0] <=> $a[0]);
    foreach ($ops as [$start, $end, $replacement]) {
        $lyrics = substr_replace($lyrics, $replacement, $start, $end - $start);
    }
    return [$lyrics, $info];
}

/**
 * Éclate une liste de noms en accords individuels, dédupliqués dans
 * l'ordre d'apparition : une suite codée « C|G » et un accord collé
 * séparable « C G » contribuent C puis G, jamais le composite. Un nom
 * exotique non séparable (« C Zz », accord inconnu) reste tel quel :
 * c'est un accord du morceau à compléter, pas une correction.
 */
function editor_expand_chord_names(array $names): array
{
    $out = [];
    foreach ($names as $name) {
        foreach (explode('|', trim((string)$name)) as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }
            foreach (editor_chord_split_parts($part) ?? [$part] as $chord) {
                if (!in_array($chord, $out, true)) {
                    $out[] = $chord;
                }
            }
        }
    }
    return $out;
}

/**
 * Accords du morceau : extraction canonique unique, partagée par la
 * lecture de la fiche, le mode Jouer, l'édition et l'export PDF.
 * Accords individuels entre crochets, dédupliqués dans l'ordre
 * d'apparition ; un crochet collé [G Em] ou des crochets espacés
 * [G] [Em] avant un même mot contribuent G et Em distincts, même
 * avant séparation (la suite collée relève de « À corriger » en
 * édition, pas du compteur des accords).
 */
function editor_song_chords(string $lyrics): array
{
    $names = [];
    if (preg_match_all('/\[([^\]]+)\]/', $lyrics, $m)) {
        $names = $m[1];
    }
    return editor_expand_chord_names($names);
}

/**
 * Accords présents dans les paroles, dans l'ordre d'apparition.
 * La palette de l'éditeur B ne propose que des accords définis :
 * aucun accord courant générique n'est ajouté d'office.
 */
function editor_palette(string $lyrics): array
{
    return editor_song_chords($lyrics);
}

/** Liste dédupliquée des accords d'un texte (colonne chords). */
function editor_chords_list(string $lyrics): string
{
    return implode(' ', editor_song_chords($lyrics));
}
