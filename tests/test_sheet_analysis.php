<?php
declare(strict_types=1);
// Tests unitaires du lecteur PDF et de l'analyse des partitions.
// Lancé par run_tests.sh, ou seul : php tests/test_sheet_analysis.php
// Morceaux inventés : aucune partition réelle n'est versée au dépôt.
require dirname(__DIR__) . '/src/sheet_analysis.php';

$fail = 0;
function verifier(string $nom, mixed $obtenu, mixed $attendu = true): void
{
    global $fail;
    $ok = $obtenu === $attendu;
    echo ($ok ? 'OK   ' : 'ÉCHEC ') . $nom . "\n";
    if (!$ok) {
        $fail++;
        echo '  attendu : ' . json_encode($attendu, JSON_UNESCAPED_UNICODE)
            . "\n  obtenu  : " . json_encode($obtenu, JSON_UNESCAPED_UNICODE) . "\n";
    }
}

/** PDF d'essai : $objets s'ajoutent au catalogue (1), aux pages (2) et à la page (3, contenu 4). */
function pdf_essai(string $contenu, string $police = '<</Type/Font/Subtype/Type1/BaseFont/Courier/Encoding/WinAnsiEncoding>>',
    string $page = '', string $filtre = '', array $objets = []): string
{
    $objets += [
        1 => '<</Type/Catalog/Pages 2 0 R>>', 2 => '<</Type/Pages/Kids[3 0 R]/Count 1>>',
        3 => "<</Type/Page/Parent 2 0 R/Contents 4 0 R$page/Resources<</Font<</F1 5 0 R>>/XObject<</X1 6 0 R>>>>>>",
        4 => '<<' . $filtre . '/Length ' . strlen($contenu) . ">>\nstream\n$contenu\nendstream", 5 => $police,
    ];
    $pdf = "%PDF-1.4\n";
    foreach ($objets as $id => $corps) {
        $pdf .= "$id 0 obj\n$corps\nendobj\n";
    }
    return $pdf . "%%EOF\n";
}

/** Lignes de texte en Courier 10 (6 points par caractère), de haut en bas. */
function page_courier(array $lignes, float $x = 40, float $y = 800): string
{
    $out = 'BT /F1 10 Tf ';
    foreach ($lignes as $i => $ligne) {
        $texte = str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], mb_convert_encoding($ligne, 'Windows-1252', 'UTF-8'));
        $out .= sprintf("1 0 0 1 %.1f %.1f Tm (%s) Tj\n", $x, $y - 12 * $i, $texte);
    }
    return $out . 'ET';
}

function brouillon(array $lignes, string $titre = '', string $auteur = ''): array
{
    return analyse_pdf(pdf_essai(page_courier($lignes)), $titre, $auteur);
}

function texte_lu(string $pdf): string
{
    return implode('', array_column(PdfReader::read($pdf)['glyphs'], 'text'));
}

function erreur(string $pdf): string
{
    try {
        analyse_pdf($pdf);
        return '';
    } catch (PdfUnreadable $e) {
        return $e->getMessage();
    }
}

// ---------- PDF complets (Chromium et LibreOffice) ----------
$attendu = trim((string)file_get_contents(__DIR__ . '/fixtures/partition-attendue.txt'));
foreach (['navigateur', 'traitement-texte'] as $source) {
    $r = analyse_pdf((string)file_get_contents(__DIR__ . "/fixtures/partition-$source.pdf"));
    verifier("PDF $source : partition exacte", preg_replace('/\n+/', "\n", $r['lyrics']), $attendu);
    verifier("PDF $source : titre et auteur", [$r['title'], $r['author']], ['Rivière d’essai', 'Auteur Inventé']);
}

// ---------- Lecteur ----------
verifier('chaînes : échappements, octal et hexadécimal',
    texte_lu(pdf_essai('BT /F1 10 Tf (a\\(b\\) \\351 (c)) Tj <4142> Tj ET')), 'a(b) é (c)AB');
$plat = 'BT /F1 10 Tf (compression) Tj ET';
verifier('flux Flate', texte_lu(pdf_essai((string)gzcompress($plat), filtre: '/Filter/FlateDecode')), 'compression');
verifier('flux Flate abîmé : début conservé',
    str_starts_with(texte_lu(pdf_essai(substr((string)gzcompress(str_repeat($plat, 50) . random_bytes(2000)), 0, -900),
        filtre: '/Filter/FlateDecode')), 'compression'));
verifier('flux ASCII hexadécimal', texte_lu(pdf_essai(bin2hex($plat) . '>', filtre: '/Filter/ASCIIHexDecode')), 'compression');
$objStm = '5 0 <</Type/Font/Subtype/Type1/BaseFont/Courier>>';
verifier('objets compressés', texte_lu(pdf_essai($plat, objets: [
    5 => '<<>>', 9 => '<</Type/ObjStm/N 1/First 4/Length ' . strlen($objStm) . ">>\nstream\n$objStm\nendstream"])), 'compression');
$cmap = "beginbfchar <0001> <0047> endbfchar beginbfrange <0002> <0004> <0061> <0010> <0011> [<00E9> <00660069>] endbfrange";
$police0 = '<</Type/Font/Subtype/Type0/ToUnicode 7 0 R/DescendantFonts[<</DW 500/W[1[700] 2 4 400]>>]>>';
$pdf0 = pdf_essai('BT /F1 10 Tf <00010002000400100011> Tj ET', $police0,
    objets: [7 => '<</Length ' . strlen($cmap) . ">>\nstream\n$cmap\nendstream"]);
$lu = PdfReader::read($pdf0)['glyphs'];
verifier('police à deux octets : texte', implode('', array_column($lu, 'text')), 'Gacéfi');
verifier('police à deux octets : largeurs', array_map(fn($g) => round($g['x'], 2), $lu), [0.0, 7.0, 11.0, 15.0, 20.0]);
verifier('noms de caractères', texte_lu(pdf_essai('BT /F1 10 Tf (\\001\\002\\003) Tj ET',
    '<</Type/Font/Subtype/Type1/BaseFont/X/Encoding<</Differences[1/eacute/uni0047/numbersign]>>>>')), 'éG#');
verifier('encodage MacRoman', texte_lu(pdf_essai('BT /F1 10 Tf (\\216) Tj ET',
    '<</Type/Font/Subtype/TrueType/BaseFont/X/Encoding/MacRomanEncoding>>')), 'é');
$formulaire = 'BT /F1 10 Tf (dans un bloc) Tj ET';
$bloc = PdfReader::read(pdf_essai('q 1 0 0 1 100 0 cm /X1 Do Q', objets: [
    6 => '<</Type/XObject/Subtype/Form/Matrix[1 0 0 1 5 0]/Length ' . strlen($formulaire) . ">>\nstream\n$formulaire\nendstream"]))['glyphs'];
verifier('bloc réutilisé : texte et position', [implode('', array_column($bloc, 'text')), $bloc[0]['x']], ['dans un bloc', 105.0]);
$boucle = '/X1 Do BT /F1 10 Tf (x) Tj ET';
verifier('bloc qui s’appelle lui-même : borné', strlen(texte_lu(pdf_essai('/X1 Do', objets: [
    6 => '<</Subtype/Form/Length ' . strlen($boucle) . ">>\nstream\n$boucle\nendstream"]))) < 10);
verifier('filigrane en travers ignoré', texte_lu(pdf_essai('BT /F1 10 Tf (oui) Tj .7 .7 -.7 .7 0 0 Tm (non) Tj ET')), 'oui');
verifier('page pivotée lue droite', texte_lu(pdf_essai('BT /F1 10 Tf 0 1 -1 0 50 50 Tm (droit) Tj ET', page: '/Rotate 90')), 'droit');
verifier('image dans la page sautée', texte_lu(pdf_essai("BI /W 1 ID \x00(\xff EI BT /F1 10 Tf (apres) Tj ET")), 'apres');
$ancien = pdf_essai('BT /F1 10 Tf (ancien) Tj ET');
verifier('mise à jour incrémentale : dernière version', texte_lu($ancien
    . "4 0 obj\n<</Length 99>>\nstream\nBT /F1 10 Tf (nouveau) Tj ET\nendstream\nendobj\n"), 'nouveau');

// ---------- Fichiers refusés proprement ----------
verifier('PDF sans texte : scan signalé', str_contains(erreur(pdf_essai('')), 'scan'));
verifier('PDF protégé signalé', str_contains(erreur(pdf_essai($plat) . 'trailer<</Encrypt 9 0 R>>'), 'protégé'));
verifier('fichier qui n’est pas un PDF', str_contains(erreur('bonjour'), 'pas un PDF'));
verifier('structure imbriquée sans fin', str_contains(erreur("%PDF-1.4\n1 0 obj\n" . str_repeat('[', 5000)), 'endommagé'));
verifier('décompression démesurée refusée', str_contains(erreur(pdf_essai(
    (string)gzcompress(str_repeat(' ', 45_000_000)), filtre: '/Filter/FlateDecode')), 'trop volumineux'));
verifier('pages en boucle', str_contains(erreur(pdf_essai('', objets: [2 => '<</Type/Pages/Kids[2 0 R 2 0 R]>>'])), 'scan'));
mt_srand(5);
$modele = (string)file_get_contents(__DIR__ . '/fixtures/partition-navigateur.pdf');
$inattendu = '';
for ($essai = 0; $essai < 150; $essai++) {
    $abime = $modele;
    for ($k = 0; $k < 40; $k++) {
        $abime[mt_rand(9, strlen($abime) - 1)] = chr(mt_rand(0, 255));
    }
    try {
        erreur($essai % 3 ? $abime : substr($abime, 0, mt_rand(20, strlen($abime))));
    } catch (Throwable $e) {
        $inattendu = get_class($e) . ' : ' . $e->getMessage() . ' ligne ' . $e->getLine();
    }
}
verifier('150 fichiers abîmés : aucune erreur PHP', $inattendu, '');

// ---------- Accords ----------
foreach (['Am' => 'Am', 'F#m7' => 'F#m7', 'Fmaj7(#11)/E' => 'Fmaj7(#11)/E', '(G)' => 'G', '[G]' => 'G', 'Lam' => 'Am',
          'Rém7' => 'Dm7', 'Do#m' => 'C#m', 'Sib' => 'Bb', 'Sol/Si' => 'G/B', 'la' => null, 'Laisse' => null,
          'Domino' => null, 'Bonjour' => null, '' => null] as $texte => $nom) {
    verifier("accord « $texte »", sheet_chord((string)$texte), $nom);
}

// ---------- Brouillon ----------
$r = brouillon([
    'Chanson de test', 'Groupe Imaginaire', 'Difficulté : 3/5   Capo : 2   Tonalité : Lam   Tempo : 96 Bpm',
    'Rythme suggéré : Rythme ballade douce', '..............', 'Intro : Am7  D/F#  |  G  (4X)', 'Couplet 2',
    'G          D', 'Une rivière dorée', 'Am      Am/G(3X2210)', 'Le vent se lève encore',
    'C - G-D', 'Rien ici', '12',
], 'Chanson de test', 'Groupe Imaginaire');
verifier('brouillon : partition', $r['lyrics'], implode("\n", [
    '## Intro', '[Am7] [D/F#] | [G] (4X)', '', '## Couplet 2', '[G]Une rivière [D]dorée',
    '[Am]Le vent [Am/G]se lève encore', '[C] - [G] - [D]', 'Rien ici']));
verifier('brouillon : métadonnées',
    [$r['title'], $r['author'], $r['difficulty'], $r['capo'], $r['song_key'], $r['tempo'], $r['rhythm']],
    ['Chanson de test', 'Groupe Imaginaire', 3, 2, 'Am', 96, 'Ballade douce']);
verifier('brouillon : doigté écrit après l’accord', $r['fingerings'], ['Am/G' => '3x2210']);

$r = brouillon(['G   C     D             Em  (2X)', 'mot plus loin', 'Am | G', 'encore une']);
verifier('accords après les paroles et répétition gardés', $r['lyrics'],
    "[G]mot [C]plus l[D]oin [Em] (2X)\n[Am]encor[G]e une");
verifier('barres non reprises signalées', str_contains(implode($r['notes']), 'non repris'));
$r = brouillon(['C G', 'Voilà le jour']);
verifier('accords serrés devant un même mot', $r['lyrics'], '[C][G]Voilà le jour');
verifier('accords serrés signalés', str_contains(implode($r['notes']), 'C G'));
$r = brouillon(['G       D', '   Em', 'Trois lignes de suite']);
verifier('ligne d’accords repliée : rien de perdu', $r['lyrics'], "[G] [D]\nTro[Em]is lignes de suite");
verifier('ligne d’accords repliée : signalée', str_contains(implode($r['notes']), 'Deux lignes d’accords'));
verifier('chant « La La La » gardé en paroles', brouillon(['La La La', 'on chante encore ensemble'])['lyrics'],
    "La La La\non chante encore ensemble");
$tab = ['e|--0---2--|', 'B|--1-3----|', 'G|-----h2--|'];
$r = brouillon(['G', 'Avant la tablature', ...$tab, 'Après la tablature']);
verifier('tablature séparée, colonnes intactes', $r['tablature'], implode("\n", $tab));
verifier('tablature retirée des paroles', $r['lyrics'], "[G]Avant la tablature\nAprès la tablature");
$r = analyse_pdf(pdf_essai(page_courier(['G', 'vers un', 'G', 'vers deux', '', '', 'G', 'vers trois', 'G', 'vers quatre'])));
verifier('couplets séparés par un blanc', $r['lyrics'], "[G]vers un\n[G]vers deux\n\n[G]vers trois\n[G]vers quatre");
verifier('capo contradictoire laissé vide', brouillon(['Capo : 2', 'G', 'un vers assez long', 'Capo : 4', 'fin du morceau'])['capo'], null);
verifier('sans accord : signalé', brouillon(['un texte sans aucun accord'])['notes'], ['Aucun accord reconnu dans ce fichier.']);
$gauche = $droite = [];
foreach (range(1, 6) as $n) {
    array_push($gauche, 'G      D', "gauche vers $n");
    array_push($droite, 'C      F', "droite vers $n");
}
$r = analyse_pdf(pdf_essai(page_courier($gauche) . ' ' . page_courier($droite, 320)));
verifier('deux colonnes lues l’une après l’autre', $r['lyrics'], implode("\n", [
    ...array_map(fn($n) => "[G]gauche [D]vers $n", range(1, 6)), ...array_map(fn($n) => "[C]droite [F]vers $n", range(1, 6))]));
verifier('deux colonnes signalées', str_contains(implode($r['notes']), 'deux colonnes'));
$exposant = 'BT /F1 10 Tf 1 0 0 1 40 800 Tm (Em) Tj /F1 6 Tf 1 0 0 1 52 803.5 Tm (7) Tj /F1 10 Tf 1 0 0 1 40 788 Tm (un vers avec exposant) Tj ET';
verifier('chiffre d’accord en exposant', analyse_pdf(pdf_essai($exposant))['lyrics'], '[Em7]un vers avec exposant');

echo $fail === 0 ? "Analyse des partitions : tout est vert\n" : "Analyse des partitions : $fail échec(s)\n";
exit($fail === 0 ? 0 : 1);
