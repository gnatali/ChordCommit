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
