<?php
declare(strict_types=1);

// Modifications simultanées : chaque formulaire porte l'empreinte des valeurs
// affichées à son ouverture (base[champ]). À l'enregistrement, on distingue
// ainsi ce que la personne a changé de ce qu'une autre a changé entre-temps.

/** Empreinte d'un champ, sans les écarts dus au navigateur (fins de ligne). */
function edit_field_hash(string $field, string $value): string
{
    $value = str_replace(["\r\n", "\r"], "\n", $value);
    return substr(hash('sha256', $field === 'tablature' ? $value : trim($value)), 0, 20);
}

/**
 * Rapproche la saisie ($mine) des valeurs enregistrées ($current), champ par
 * champ. Un champ non touché garde la valeur de l'autre personne. Un champ
 * changé des deux côtés est un conflit, jusqu'au choix choice[champ] fait
 * devant la valeur actuelle (seen[champ]).
 * Sans base[champ], page ouverte avant cette protection : la saisie l'emporte.
 *
 * @param array<string, string> $mine
 * @param array<string, string> $current
 * @return array{values: array<string, string>, base: array<string, string>, conflicts: array<string, string>}
 */
function edit_merge(array $mine, array $current, array $post): array
{
    $text = fn(string $group, string $field): string =>
        is_array($post[$group] ?? null) && is_string($post[$group][$field] ?? null) ? $post[$group][$field] : '';
    $merge = ['values' => [], 'base' => [], 'conflicts' => []];
    foreach ($current as $field => $now) {
        $hash = edit_field_hash($field, $now);
        $base = $text('base', $field);
        $typed = edit_field_hash($field, $mine[$field]);
        $choice = $text('seen', $field) === $hash ? $text('choice', $field) : '';
        if ($typed === $hash || $typed === $base || $choice === 'theirs') {
            [$value, $base] = [$now, $hash];
        } else {
            $value = $mine[$field];
            if ($base === '' || $base === $hash || $choice === 'mine') {
                $base = $hash;
            } else {
                $merge['conflicts'][$field] = $now;
            }
        }
        $merge['values'][$field] = $value;
        $merge['base'][$field] = $base;
    }
    return $merge;
}

/** @param array<string, string> $values valeurs affichées à l'ouverture */
function edit_base(array $values): array
{
    return array_combine(array_keys($values), array_map(edit_field_hash(...), array_keys($values), $values));
}

/** Champs cachés d'un formulaire protégé et, s'il y a lieu, choix à faire. */
function edit_merge_html(array $base, array $conflicts = [], array $mine = []): string
{
    $html = '';
    foreach ($base as $field => $hash) {
        $html .= '<input type="hidden" name="base[' . e($field) . ']" value="' . e($hash) . '">';
    }
    if ($conflicts === []) {
        return $html;
    }
    $labels = ['title' => t('Titre'), 'author' => t('Auteur'), 'song_key' => t('Tonalité'), 'capo' => 'Capo', 'instrument' => t('Instrument'),
        'tempo' => t('Tempo'), 'duration' => t('Durée'), 'video_url' => t('Vidéo'), 'tablature' => t('Tablature'),
        'comments' => t('Commentaires'), 'added_year' => t('Année d’ajout'), 'years' => t('Années de répertoire')];
    $shown = fn(string $value): string => trim($value) === '' ? '<em>vide</em>'
        : '<span class="conflict-value">' . e($value) . '</span>';
    $html .= '<section class="conflicts" role="alert"><h3>' . t('Une autre personne vient de modifier cette partition') . '</h3>'
        . '<p>' . t('Rien n’a encore été enregistré. Choisissez la valeur à garder, puis enregistrez.') . '</p>';
    foreach ($conflicts as $field => $theirs) {
        $say = fn(string $value): string => $shown($field === 'instrument' ? instrument_label(instrument_name($value)) : $value);
        $radio = fn(string $choice, string $label, string $value): string =>
            '<label><input type="radio" name="choice[' . e($field) . ']" value="' . $choice . '" required> '
            . '<span>' . $label . t(' : ') . $say($value) . '</span></label>';
        $html .= '<fieldset><legend>' . $labels[$field] . '</legend>'
            . '<input type="hidden" name="seen[' . e($field) . ']" value="' . e(edit_field_hash($field, $theirs)) . '">'
            . $radio('mine', t('Ma saisie'), $mine[$field]) . $radio('theirs', t('Déjà enregistré'), $theirs) . '</fieldset>';
    }
    return $html . '</section>';
}

/** Annotations du morceau, telles que leur formulaire les affiche. */
function annotation_values(string $uuid): array
{
    $st = db()->prepare('SELECT duration_seconds, comments, added_year FROM partitions_song_group WHERE song_uuid = ?');
    $st->execute([$uuid]);
    $group = $st->fetch() ?: ['duration_seconds' => null, 'comments' => null, 'added_year' => null];
    $st = db()->prepare('SELECT year FROM partitions_song_years WHERE song_uuid = ? ORDER BY year');
    $st->execute([$uuid]);
    return [
        'duration' => $group['duration_seconds'] !== null ? fmt_duration((int)$group['duration_seconds']) : '',
        'added_year' => (string)($group['added_year'] ?? ''),
        'years' => implode(', ', $st->fetchAll(PDO::FETCH_COLUMN)),
        'comments' => (string)($group['comments'] ?? ''),
    ];
}
