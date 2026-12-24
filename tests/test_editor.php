<?php
declare(strict_types=1);
// Tests unitaires de l'éditeur mot à mot : aller-retour sans perte et
// remplacements localisés. Sortie : une ligne par contrôle, code retour.
require dirname(__DIR__) . '/src/editor.php';

$pass = 0; $fail = 0;
function check(string $name, bool $ok): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "OK   $name\n"; }
    else { $fail++; echo "ÉCHEC $name\n"; }
}
function initials(string $lyrics): array {
    $out = [];
    foreach (editor_parse_lyrics($lyrics)['anchors'] as $a) {
        $out[$a['id']] = $a['chord'];
    }
    return $out;
}
function anchor_of(string $lyrics, string $label): ?array {
    foreach (editor_parse_lyrics($lyrics)['anchors'] as $a) {
        if ($a['label'] === $label) return $a;
    }
    return null;
}

$samples = [
    "## Intro\n[Em7] [D/F#] [G] | [C] [G] [D] | [Em7] [D/F#] [G]\nCouplet 1\n[G]Livin on Tulsa [D]time again",
    "[G]Le vent du matin [C]souffle sur la [G]plaine\n[Em]Je prends la route [D]sans me re[G]tourner",
    "## Refrain\n[C]Chante, [G]chante encore\n[Am]Jusqu’au bout du [D]jour",
    "[G][C]Deux accords avant un mot et [Fmaj7(#11)/E]un doigté spécial",
    "Ligne sans aucun accord\n\n## Solo\n[G] | [C] | x2\nFin [G]",
    "[Am/G]Accord basse et [Bm7b5]demi-diminué [C#m7]ici",
];
foreach ($samples as $i => $s) {
    check("aller-retour sans modification échantillon " . ($i + 1),
          editor_apply_chords($s, initials($s)) === $s);
    check("aucune soumission échantillon " . ($i + 1),
          editor_apply_chords($s, []) === $s);
}

// Placement sur un mot sans accord, retrait, remplacement.
$s = "[G]Le vent souffle";
$a = anchor_of($s, 'souffle');
$sub = initials($s); $sub[$a['id']] = 'C';
check("placement d'accord", editor_apply_chords($s, $sub) === "[G]Le vent [C]souffle");
$a = anchor_of($s, 'Le');
$sub = initials($s); $sub[$a['id']] = '';
check("retrait d'accord", editor_apply_chords($s, $sub) === "Le vent souffle");
$sub[$a['id']] = 'Em7';
check("remplacement d'accord", editor_apply_chords($s, $sub) === "[Em7]Le vent souffle");

// Intra-mot : l'accord reste collé au fragment.
$s = "sans me re[G]tourner";
$a = anchor_of($s, 'tourner');
$sub = initials($s); $sub[$a['id']] = 'D';
check("accord intra-mot remplacé", editor_apply_chords($s, $sub) === "sans me re[D]tourner");
$a = anchor_of($s, 're');
$sub = initials($s); $sub[$a['id']] = 'C';
check("accord intra-mot ajouté", editor_apply_chords($s, $sub) === "sans me [C]re[G]tourner");

// Ligne d'accords seule : remplacement et retrait, barres intactes.
$s = "[Em7] [D/F#] [G] | [C]";
$anchors = array_values(editor_parse_lyrics($s)['anchors']);
$sub = initials($s); $sub[$anchors[1]['id']] = 'A7';
check("ligne d'accords : remplacement",
      editor_apply_chords($s, $sub) === "[Em7] [A7] [G] | [C]");
$sub = initials($s); $sub[$anchors[3]['id']] = '';
check("ligne d'accords : retrait, barre conservée",
      editor_apply_chords($s, $sub) === "[Em7] [D/F#] [G] | ");

// Suites d'accords avant un mot : valeur d'éditeur « G|C », distincte
// d'un accord collé « G C ». Chaque clic de palette ajoute à la suite
// dans l'ordre des clics ; persistance en crochets collés.
$s = "[G][C]mot";
$a = anchor_of($s, 'mot');
check("suite d'accords : valeur d'éditeur distincte du collé",
      editor_anchor_value($a) === 'G|C'
      && editor_anchor_value(anchor_of("[G C]mot", 'mot')) === 'G C'
      && editor_anchor_value(anchor_of("[G] [C]mot", 'mot')) === 'G C');
check("suite d'accords préservée", editor_apply_chords($s, initials($s)) === $s);
$sub = initials($s); $sub[$a['id']] = 'G|C';
check("suite d'accords : valeur codée inchangée préservée",
      editor_apply_chords($s, $sub) === $s);
$sub[$a['id']] = 'G|C|D';
check("suite d'accords : ajout dans l'ordre des clics",
      editor_apply_chords($s, $sub) === "[G][C][D]mot");
$sub[$a['id']] = 'C|G|C';
check("suite de trois accords : ordre et doublon non consécutif",
      editor_apply_chords($s, $sub) === "[C][G][C]mot");
$sub[$a['id']] = 'C';
check("suite d'accords : retrait d'un seul accord",
      editor_apply_chords($s, $sub) === "[C]mot");
$sub[$a['id']] = '';
check("suite d'accords retirée en entier", editor_apply_chords($s, $sub) === "mot");
check("suite d'accords : élément invalide refusé",
      editor_apply_chords($s, [$a['id'] => 'G|Zz9']) === null
      && editor_apply_chords($s, [$a['id'] => 'G|']) === null);
check("suite depuis un collé : élément collé expansé dans l'ordre",
      editor_apply_chords("[G Em]mot", [anchor_of("[G Em]mot", 'mot')['id'] => 'G Em|D'])
          === "[G][Em][D]mot");

// Construire une suite depuis zéro, un accord seul, un collé et un
// fragment intra-mot ; aller-retour après rechargement identique.
$s = "mot [C]autre [C G]colle re[G]tourner";
$sub = initials($s);
$sub[anchor_of($s, 'mot')['id']] = 'C|G';
$sub[anchor_of($s, 'autre')['id']] = 'C|G|D';
$sub[anchor_of($s, 'colle')['id']] = 'C|G|D';
$sub[anchor_of($s, 'tourner')['id']] = 'G|D';
$built = editor_apply_chords($s, $sub);
check("suite construite : mot, accord seul, collé, intra-mot",
      $built === "[C][G]mot [C][G][D]autre [C][G][D]colle re[G][D]tourner");
check("suite construite : aller-retour rechargement identique",
      editor_apply_chords($built, array_map(
          fn($a) => editor_anchor_value($a),
          editor_parse_lyrics($built)['anchors'])) === $built);

// Ligne d'accords seule : ajouter une suite à une position conserve
// les autres accords et les barres.
$s = "[Em7] [G] | [C]";
$anchors = array_values(editor_parse_lyrics($s)['anchors']);
$sub = initials($s); $sub[$anchors[1]['id']] = 'G|D';
check("ligne d'accords : suite ajoutée, barre conservée",
      editor_apply_chords($s, $sub) === "[Em7] [G][D] | [C]");

// Validation des accords.
foreach (['G','Em7','D/F#','Fmaj7(#11)/E','Bm7b5','C#m7','Am/G','Gsus4',
          'Cadd9','Bb','Ebdim7','A7#5','Dmaj7'] as $c) {
    check("accord valide $c", editor_valid_chord($c));
}
foreach (['H','Zz9','G]','[G','G C','','123','g','G<script>'] as $c) {
    check("accord invalide « $c »", !editor_valid_chord($c));
}
$s = "[G]mot";
$a = anchor_of($s, 'mot');
check("soumission accord invalide refusée",
      editor_apply_chords($s, [$a['id'] => 'Zz9']) === null);
check("soumission ancre inconnue refusée",
      editor_apply_chords($s, [999 => 'C']) === null);

// Palette : uniquement les accords définis par les paroles, aucun
// accord courant générique ajouté d'office, aucun plafond arbitraire.
check("palette : accords des paroles seulement",
      editor_palette("[G]mot [D]autre [G]encore") === ['G', 'D']);
check("palette : aucun générique sans accord dans les paroles",
      editor_palette("paroles sans accord") === []);
$many = implode(' ', array_map(fn($i) => "[G$i]mot", range(1, 40)));
check("palette : pas de plafond à 28", count(editor_palette($many)) === 40);

// Extraction canonique des accords du morceau (alignement v42) :
// même liste lecture / Jouer / édition / PDF, composites éclatés.
check("canonique : Brown Eyed Girl G C D Em avant séparation",
      editor_song_chords("[G]a [C] [G]go? [G]b [D]c [G] [Em]girl [G] [D]d")
          === ['G', 'C', 'D', 'Em']);
check("canonique : crochet collé éclaté, ordre d'apparition",
      editor_song_chords("[G]a [G Em]girl [C G]days [C][G]deja")
          === ['G', 'Em', 'C']);
check("canonique : exotique non séparable conservé",
      editor_song_chords("[C Zz]mot [Gadd11]autre") === ['C Zz', 'Gadd11']);
check("canonique : palette sans composite",
      editor_palette("[G Em]girl [C] [G]go?") === ['G', 'Em', 'C']);
check("canonique : colonne chords éclatée",
      editor_chords_list("[G Em]girl [C]mot") === 'G Em C');

// Séparation d'accords collés (option 1, tuile en édition) :
// formes littérale et crochets espacés, positions inchangées.
check("séparation : parties valides",
      editor_chord_split_parts('C G') === ['C', 'G']
      && editor_chord_split_parts('C G D') === ['C', 'G', 'D']
      && editor_chord_split_parts('G Em') === ['G', 'Em']);
foreach (['C Zz', 'C add9', 'Zz G', 'C', '', 'C G]'] as $c) {
    check("séparation : non séparable « $c »",
          editor_chord_split_parts($c) === null);
}
$s = "[G]Hey, where did we [C] [G]go? [C G]Days [G Em]girl [C][G]deja";
[$split, $occ, $before] = editor_split_chord($s, 'C G');
check("séparation : occurrences multiples espacées et littérale",
      $occ === 2
      && $split === "[G]Hey, where did we [C][G]go? [C][G]Days [G Em]girl [C][G]deja");
check("séparation : exemple avant", $before === '[C] [G]');
[$split2, $occ2] = editor_split_chord($split, 'G Em');
check("séparation : second accord collé",
      $occ2 === 1 && str_contains($split2, '[G][Em]girl'));
check("séparation : déjà séparé, aucune occurrence",
      editor_split_chord("[C][G]mot", 'C G')[1] === 0);
check("séparation : partie invalide refusée",
      editor_split_chord("[C Zz]mot", 'C Zz') === null);
check("séparation : plus de deux parties",
      editor_split_chord("[C G D]mot et [C] [G] [D]autre", 'C G D')
          === ["[C][G][D]mot et [C][G][D]autre", 2, '[C G D]']);
check("séparation : ligne d'accords seule",
      editor_split_chord("[C G] | [D]", 'C G')[0] === "[C][G] | [D]");
check("séparation : info occurrences et avant",
      (editor_chord_split_info($s)['C G']['occurrences'] ?? 0) === 2
      && (editor_chord_split_info($s)['G Em']['before'] ?? '') === '[G Em]'
      && !isset(editor_chord_split_info("[C][G]mot")['C G']));
check("séparation : aller-retour éditeur après séparation",
      editor_apply_chords($split, initials($split)) === $split);


// Normalisation à l'import (décodeur des dépôts, v44) : les suites
// collées arrivent séparées, le reste est strictement inchangé.
[$norm, $normInfo] = editor_normalize_chord_sequences(
    "[G]Hey [C] [G]go? [C G]Days [G Em]girl [C][G]deja [C Zz]exotique");
check("normalisation : espacées et littérales séparées, exotique intact",
      $norm === "[G]Hey [C][G]go? [C][G]Days [G][Em]girl [C][G]deja [C Zz]exotique");
check("normalisation : occurrences par suite",
      ($normInfo['C G']['occurrences'] ?? 0) === 2
      && ($normInfo['G Em']['occurrences'] ?? 0) === 1
      && count($normInfo) === 2);
check("normalisation : idempotente",
      editor_normalize_chord_sequences($norm) === [$norm, []]);
check("normalisation : mots distincts et intra-mot intacts",
      editor_normalize_chord_sequences("[C]un [G]mot m[G]ore [D]hardco[D]re")
          === ["[C]un [G]mot m[G]ore [D]hardco[D]re", []]);
check("normalisation : ligne d'accords, crochet collé séparé, barres intactes",
      editor_normalize_chord_sequences("## Intro\n[Em7] [D/F#] | [C G] | [D]")
          === ["## Intro\n[Em7] [D/F#] | [C][G] | [D]",
               ['C G' => ['parts' => ['C', 'G'], 'occurrences' => 1]]]);
check("normalisation : plus de deux accords, ordre source",
      editor_normalize_chord_sequences("[G] [D] [B7] [Em]vent [A7 A A#]montee")[0]
          === "[G][D][B7][Em]vent [A7][A][A#]montee");
check("normalisation : aucun accord collé, texte identique",
      editor_normalize_chord_sequences("[G]mot [C]autre") === ["[G]mot [C]autre", []]);

// Sections : aucun mot éditable dans un titre de section.
$p = editor_parse_lyrics("## Couplet 1\n[G]mot\nRefrain\n[C]autre");
check("sections non éditables",
      count($p['anchors']) === 2
      && $p['lines'][0]['type'] === 'section'
      && $p['lines'][2]['type'] === 'section');

// Mode texte : fins de ligne des navigateurs, contrôle de la saisie.
check("texte : renvoyé sans modification, rendu tel quel",
      editor_posted_text("[G]a\r\nb", "[G]a\nb") === "[G]a\nb"
      && editor_posted_text("a\r\nb", "a\r\nb") === "a\r\nb"
      && editor_posted_text('', null) === null);
check("texte : modifié, fins de ligne simples",
      editor_posted_text("a\r\nc", "a\r\nb") === "a\nc");
foreach ($samples as $i => $s) {
    check("texte : échantillon " . ($i + 1) . " accepté", editor_text_error($s, '') === null);
}
check("texte : accord inconnu refusé avec sa ligne",
      str_starts_with((string)editor_text_error("[G]a\n[Refrain]\nb", ''), 'Ligne 2 : accord non reconnu « Refrain »'));
check("texte : accord exotique déjà dans la fiche toléré",
      editor_text_error("[C Zz]autre [G]mot", "[C Zz]mot") === null);
check("texte : crochet orphelin ou vide refusé",
      str_starts_with((string)editor_text_error("a\n[G mot", ''), 'Ligne 2 : crochet')
      && editor_text_error('G]mot', '') !== null && editor_text_error('[]mot', '') !== null);
check("texte : crochet orphelin déjà dans la fiche toléré",
      editor_text_error("a [2x\n[G]b", "a [2x\nb") === null);
check("texte : trop long ou illisible refusé",
      editor_text_error(str_repeat('a', 65001), '') !== null && editor_text_error("\xff", '') !== null);

echo "Éditeur : $pass réussis, $fail échoués\n";
exit($fail === 0 ? 0 : 1);
