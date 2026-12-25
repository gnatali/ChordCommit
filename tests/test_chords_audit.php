<?php
declare(strict_types=1);
// Transposition des notes enharmoniques et reconnaissance des accords au PDF.
require dirname(__DIR__) . '/src/bootstrap.php';
require dirname(__DIR__) . '/src/pdf.php';

$errors = [];
foreach (['Cb' => 'C#', 'Fb' => 'F#', 'E#' => 'G', 'B#' => 'D', 'Cb/Eb' => 'C#/F',
          'Bb7' => 'C7', 'Em7/D' => 'F#m7/E'] as $from => $to) {
    $got = transpose_chord((string)$from, 2);
    if ($got !== $to) {
        $errors[] = "$from +2 : $got au lieu de $to";
    }
}
// Dièses ou bémols selon la tonalité, capo compris (demi-tons négatifs).
foreach ([['G', 3, 'G', 'Bb'], ['Em', 3, 'G', 'Gm'], ['D/F#', 3, 'G', 'F/A'], ['A', -4, 'A', 'F'], ['F#m7', -4, 'A', 'Dm7'],
          ['D', -4, 'A', 'Bb'], ['C#7', -4, 'A', 'A7'], ['G', 2, 'G', 'A'], ['E/G#', 2, 'E', 'F#/A#'], ['F', 2, 'Dm', 'G'],
          ['C', -2, 'C', 'Bb'], ['C', -2, null, 'Bb'], ['Am', -1, null, 'G#m'], ['A', -1, null, 'Ab'], ['Bm', -1, null, 'Bbm'],
          ['Cmaj7', 1, 'C', 'Dbmaj7'], ['Dmaj7', 1, 'Bm', 'Ebmaj7'], ['Em', 6, 'Em', 'Bbm'], ['C/E', 2, 'Gm', 'D/F#'],
          ['N.C.', 2, 'G', 'N.C.'], ['Bb', 0, 'B', 'Bb'], ['F#m7b5', -12, 'G', 'F#m7b5']] as [$from, $n, $key, $to]) {
    $got = transpose_chord($from, $n, $key);
    if ($got !== $to) {
        $errors[] = "$from $n en $key : $got au lieu de $to";
    }
}
foreach (['C7b9', 'G7#9', 'Dmin', 'Dm(maj7)', 'Fmaj7(#11)/E', 'D7sus4', 'G*'] as $c) {
    if (!pdf_is_chord($c)) {
        $errors[] = "accord non reconnu au PDF : $c";
    }
}
foreach (['Break', 'Fin', 'Ad lib', 'x2', 'Coda'] as $label) {
    if (pdf_is_chord($label)) {
        $errors[] = "libellé pris pour un accord : $label";
    }
}
echo $errors === [] ? "Accords audit : tout est vert\n" : implode("\n", $errors) . "\n";
exit($errors === [] ? 0 : 1);
