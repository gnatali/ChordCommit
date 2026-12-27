<?php
declare(strict_types=1);

// Menu de l'en-tête du mode Jouer : instrument, capo, accords et annotations
// derrière un seul bouton (play-menu.js, play-annotate.js pour l'affichage).

/** Pictogramme au trait du menu. */
function play_menu_icon(string $name): string
{
    $paths = [
        'menu' => '<path d="M4 7h9M19 7h1M4 17h1M11 17h9"/><circle cx="16" cy="7" r="2.6"/><circle cx="8" cy="17" r="2.6"/>',
        'instrument' => '<path d="M20 4l-7.5 7.5M18 2.5l3.5 3.5M12.5 11.5c1.8 2 .9 4-.8 4.7-1.4.6-1.3 1.7-2 2.9-1.3 2.1-4 2-5.6.4s-1.7-4.3.4-5.6c1.2-.7 2.3-.6 2.9-2 .7-1.7 2.9-2.3 5.1-.4z"/>',
        'capo' => '<path d="M8 3v18M12 3v18M16 3v18"/><rect x="4" y="8" width="16" height="4.5" rx="2" fill="currentColor"/>',
        'chords' => '<path d="M5 5h14v15H5zM9.7 5v15M14.3 5v15M5 10h14M5 15h14"/><circle cx="9.7" cy="12.5" r="1.5" fill="currentColor"/>',
        'annotations' => '<path d="M4 5h16v11H11l-4 4v-4H4zM8 9h8M8 12h5"/>',
        'back' => '<path d="M15 5l-7 7 7 7"/>',
    ];
    return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round"'
        . ' stroke-linejoin="round" aria-hidden="true">' . $paths[$name] . '</svg>';
}

/** Sous le titre : tonalité des accords affichés, instrument et capo. */
function play_summary(array $song, int $sounding, int $bandCapo, int $capo, string $instrument): string
{
    $key = (string)$song['song_key'];
    return implode(' · ', array_filter([
        $key !== '' ? transpose_chord($key, $sounding - $capo, $key) : '',
        instrument_label($instrument),
        $capo > 0 ? 'capo ' . $capo : ($bandCapo > 0 ? t('sans capo') : ''),
        $capo !== $bandCapo && $key !== '' ? t('sonne en') . ' ' . transpose_chord($key, $sounding, $key) : '',
    ]));
}

/** Bouton et menu qu'il ouvre. Un point le signale quand un choix diffère de celui du groupe. */
function play_menu_html(array $song, array $member, int $itemId, int $sounding, int $bandCapo, int $capo, string $instrument): string
{
    $display = play_display($member);
    $style = play_annotation_style($member);
    $switch = fn(string $id, string $icon, string $label, bool $on): string =>
        '<button id="' . $id . '" class="menu-row while-playing" type="button" role="switch" aria-checked="' . ($on ? 'true' : 'false') . '">'
        . play_menu_icon($icon) . '<span class="n">' . $label . '</span><span class="menu-switch"></span></button>';
    $styles = '';
    foreach (['labels' => t('Étiquettes'), 'inline' => t('Dans la ligne')] as $value => $label) {
        $styles .= '<button type="button" data-annotation-style="' . $value . '" title="' . e(t(PLAY_ANNOTATION_STYLES[$value]))
            . '" aria-pressed="' . ($value === $style ? 'true' : 'false') . '">' . $label . '</button>';
    }
    $mine = $capo !== $bandCapo || $instrument !== song_instrument($song);
    return '<button id="menu-btn" class="play-icon-btn' . ($mine ? ' mine' : '') . '" type="button" aria-expanded="false" aria-controls="play-menu"'
        . ' aria-label="' . t('Instrument, capo, accords et annotations') . '" title="' . t('Instrument, capo, accords et annotations') . '">' . play_menu_icon('menu') . '</button>'
        . '<div id="play-menu" role="group" aria-label="' . t('Réglages de la partition') . '" data-display="' . e($display) . '" data-style="' . e($style) . '" hidden>'
        . '<div id="menu-main">' . instrument_choice_html($song, $itemId, $instrument)
        . '<button id="capo-btn" class="menu-row" type="button">' . play_menu_icon('capo') . '<span class="n">Capo</span>'
        . '<span class="v">' . ($capo === 0 ? t('Sans') : t('Case') . ' ' . $capo) . '</span><span aria-hidden="true">›</span></button>'
        . $switch('show-chords', 'chords', t('Accords'), !in_array($display, ['no-chords', 'lyrics'], true))
        . $switch('show-annotations', 'annotations', t('Annotations'), !in_array($display, ['no-annotations', 'lyrics'], true))
        . '<div class="menu-row while-rehearsing">' . play_menu_icon('annotations') . '<span class="n">' . t('Annotations') . '</span></div>'
        . '<div id="menu-styles" class="menu-segments" role="group" aria-label="' . t('Présentation des annotations') . '">' . $styles . '</div></div>'
        . '<div id="menu-capo" hidden><button id="menu-back" class="menu-row" type="button" aria-label="' . t('Mon capo, revenir au menu') . '">'
        . play_menu_icon('back') . '<span class="n">' . t('Mon capo') . '</span></button>'
        . capo_choice_html($song, $itemId, $sounding, $bandCapo, $capo, $instrument) . '</div></div>';
}
