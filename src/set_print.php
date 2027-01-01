<?php
declare(strict_types=1);

// Impression d'un set : page HTML à trois présentations, imprimée par le
// navigateur. public/assets/set-print.js choisit la présentation, masque les
// éléments décochés (data-opt) et ajuste la taille des caractères.

const SET_PRINT_FORMATS = [
    'affiche' => ['Affiche', 'Un tableau par set, sur une seule page',
        ['titre' => 1, 'duree' => 0, 'ton' => 0, 'pause' => 1, 'note' => 0, 'colonnes' => 0, 'gris' => 0]],
    'conducteur' => ['Conducteur', 'Une ligne par morceau, une colonne par musicien',
        ['titre' => 1, 'duree' => 1, 'ton' => 0, 'pause' => 0, 'note' => 0, 'membres' => 1, 'gris' => 0]],
    'scene' => ['Scène', 'Gros caractères, une page par set',
        ['titre' => 1, 'duree' => 0, 'ton' => 1, 'note' => 0, 'gris' => 0]],
];
const SET_PRINT_OPTIONS = [
    'titre' => 'Nom, date et lieu', 'duree' => 'Durées', 'ton' => 'Tonalités', 'pause' => 'Pauses',
    'note' => 'Notes', 'colonnes' => 'Deux colonnes', 'gris' => 'Noir et blanc',
];

function set_print_html(array $set, array $sections, array $items): string
{
    // Colonnes du conducteur : les musiciens qui ont une variante dans ce set.
    $members = [];
    foreach ($items as $it) {
        foreach ($it['configs'] as $c) {
            $members[(int)$c['member_id']] = $c['display_name'];
        }
    }
    asort($members, SORT_NATURAL | SORT_FLAG_CASE);
    $url = '/sets/' . (int)$set['id'];
    $choices = $options = '';
    foreach (SET_PRINT_FORMATS as $format => [$name, $detail, $defaults]) {
        $choices .= '<label class="print-format"><input type="radio" name="format" value="' . $format . '"'
            . ($format === 'affiche' ? ' checked' : '') . '><span><strong>' . t($name) . '</strong>'
            . '<span class="muted">' . t($detail) . '</span></span></label>';
        $options .= '<fieldset class="a-puces" data-format="' . $format . '"' . ($format === 'affiche' ? '' : ' hidden')
            . '><legend>' . t('À imprimer') . '</legend>';
        foreach ($defaults as $key => $on) {
            foreach ($key === 'membres' ? $members : [$key => t(SET_PRINT_OPTIONS[$key])] as $k => $label) {
                $options .= '<label class="check"><input type="checkbox" value="'
                    . ($key === 'membres' ? 'membre-' . $k : $key) . '"' . ($on ? ' checked' : '') . '> '
                    . e($label) . '</label>';
            }
        }
        $options .= '</fieldset>';
    }
    $title = '<header data-opt="titre"><h1>' . e($set['name']) . '</h1><p>'
        . e(implode(' · ', array_filter([set_date_text($set['event_date']), (string)($set['place'] ?? '')])))
        . '</p></header>';
    return '<link rel="stylesheet" href="/assets/set-print.css?v=82">'
        . '<div class="print-panel"><p class="set-back"><a href="' . $url . '">‹ ' . e($set['name']) . '</a></p>'
        . '<h1>' . t('Imprimer') . '</h1><form id="set-print-form"><div class="print-formats">' . $choices . '</div>' . $options
        . '<ul class="groupe app-only"><li><a class="rang" href="' . $url . '/pdf">' . app_badge_icon('pdf')
        . '<span class="c"><strong>' . t('Livret PDF') . '</strong><span class="s">' . t('Avec paroles et accords') . '</span></span>' . app_icon('suite') . '</a></li></ul>'
        . '<div class="set-actions pied"><button class="primary">' . t('Imprimer ou enregistrer en PDF') . '</button>'
        . '<a class="button hors-app" href="' . $url . '/pdf">' . t('Livret PDF avec paroles et accords') . '</a></div></form></div>'
        . '<div class="print-preview" role="region" aria-label="' . t('Aperçu avant impression') . '" tabindex="0"><div class="print-pages">'
        . set_print_affiche($title, $sections) . set_print_conducteur($title, $sections, $items, $members)
        . set_print_scene($title, $sections) . '</div></div>'
        . '<script src="/assets/set-print.js?v=82" defer></script>';
}

function set_print_title(array $it): string
{
    return '<span' . ($it['highlight'] ? ' class="hi"' : '') . '>' . e($it['title']) . '</span>'
        . ($it['note'] ? ' <em data-opt="note">' . e($it['note']) . '</em>' : '');
}

function set_print_key(array $it): string
{
    return $it['song_key'] ? e(transpose_chord($it['song_key'], (int)$it['transpose_semitones'], $it['song_key'])) : '';
}

function set_print_affiche(string $title, array $sections): string
{
    $html = '';
    foreach ($sections as $s) {
        if ($s['kind'] === 'pause') {
            $html .= '<p class="pause" data-opt="pause">' . e($s['label'])
                . '<span data-opt="duree">' . ($s['duration'] ? ' · ' . fmt_duration($s['duration']) : '') . '</span></p>';
            continue;
        }
        $html .= '<table><thead><tr><th colspan="4">' . e(mb_strtoupper($s['label']))
            . '<span data-opt="duree"> · ' . e(set_duration_text(...set_durations($s['items']))) . '</span></th></tr></thead><tbody>';
        foreach ($s['items'] as $n => $it) {
            $html .= '<tr' . ($it['highlight'] ? ' class="hi-row"' : '') . '><td class="n">' . ($n + 1) . '</td><td>'
                . set_print_title($it) . '</td><td class="r" data-opt="ton">' . set_print_key($it)
                . '</td><td class="r" data-opt="duree">' . fmt_duration($it['effective_duration']) . '</td></tr>';
        }
        $html .= '</tbody></table>';
    }
    return '<section class="sheet-a4 affiche" data-format="affiche" data-max="30">' . $title
        . '<div class="fit">' . $html . '</div></section>';
}

/** @param array<int, string> $members colonnes, dans l'ordre d'affichage */
function set_print_conducteur(string $title, array $sections, array $items, array $members): string
{
    $head = '';
    foreach ($members as $id => $name) {
        $head .= '<th data-opt="membre-' . $id . '">' . e($name) . '</th>';
    }
    $rows = '';
    $rank = $line = 0;
    foreach ($sections as $s) {
        if ($s['kind'] === 'pause') {
            $rows .= '<tr class="pause first" data-opt="pause"><td colspan="' . (5 + count($members)) . '">' . e($s['label'])
                . ($s['duration'] ? ' · ' . fmt_duration($s['duration']) : '') . '</td></tr>';
            continue;
        }
        $rank++;
        // « Set 2 » tient en un chiffre, « Rappel » garde son nom.
        $short = preg_match('/^set\s+(\d+)$/iu', trim($s['label']), $m) ? $m[1] : $s['label'];
        foreach ($s['items'] as $n => $it) {
            $labels = array_column($it['configs'], null, 'member_id');
            $rows .= '<tr class="' . ($line++ % 2 ? '' : 'z') . ($n === 0 && $rank > 1 ? ' first' : '') . '"><td class="n">'
                . e($short) . '</td><td class="n">' . ($n + 1) . '</td><td>' . set_print_title($it)
                . '</td><td data-opt="ton">' . set_print_key($it) . '</td>';
            foreach ($members as $id => $name) {
                $c = $labels[$id] ?? null;
                $rows .= '<td data-opt="membre-' . $id . '"'
                    . ($c && $c['color'] ? ' class="v" style="--v:' . e($c['color']) . '"' : '') . '>'
                    . e($c['label'] ?? '') . '</td>';
            }
            $rows .= '<td class="r" data-opt="duree">' . fmt_duration($it['effective_duration']) . '</td></tr>';
        }
    }
    return '<section class="sheet-a4 conducteur" data-format="conducteur" hidden>' . $title
        . '<table><thead><tr><th class="n">' . t('Set') . '</th><th class="n">' . t('Ordre') . '</th><th>' . t('Titre') . '</th><th data-opt="ton">' . t('Ton') . '</th>'
        . $head . '<th class="r" data-opt="duree">' . t('Durée') . '</th></tr></thead><tbody>' . $rows . '</tbody></table>'
        . '<p class="total" data-opt="duree">' . t('Total :') . ' ' . e(set_duration_text(...set_durations($items))) . '</p></section>';
}

function set_print_scene(string $title, array $sections): string
{
    $html = '';
    foreach ($sections as $s) {
        if ($s['kind'] === 'pause') {
            continue;
        }
        $html .= '<section class="sheet-a4 scene" data-format="scene" data-max="58" hidden>' . $title
            . '<h2>' . e($s['label']) . '</h2><ol class="fit">';
        foreach ($s['items'] as $n => $it) {
            $html .= '<li><span class="n">' . ($n + 1) . '</span><span class="t">' . set_print_title($it) . '</span>'
                . '<span class="x"><span data-opt="ton">' . set_print_key($it) . '</span> <span data-opt="duree">'
                . fmt_duration($it['effective_duration']) . '</span></span></li>';
        }
        $html .= '</ol></section>';
    }
    return $html;
}
