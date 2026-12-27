<?php
declare(strict_types=1);

// Annotations posées sur la partition en mode Répétition (play-annotate.js),
// privées ou partagées avec tous les membres qui peuvent ouvrir le morceau.
// Une annotation tient à sa ligne par le texte de celle-ci, sans les accords,
// et à son mot par le rang d'un caractère : elle les suit si la ligne est
// déplacée ou si ses accords changent, même quand un accord coupe le mot.
// Ligne réécrite ou supprimée : l'annotation reste, en haut de la partition,
// à replacer.

const ANNOTATION_MAX = 500;
const ANNOTATION_GENERAL = 'general'; // annotation posée en haut de la partition

/**
 * @return array<int, array{key: string, text: string, last: int}> par numéro de
 *         ligne non vide : son repère, son texte et sa dernière position
 */
function lyrics_line_keys(string $lyrics): array
{
    $lines = $seen = [];
    foreach (preg_split('/\r?\n/', $lyrics) as $n => $line) {
        $title = lyrics_section_title($line);
        $words = $title ?? preg_replace('/\[[^\]]+\]/', '', $line);
        // Ligne d'accords seule : ses accords écrits la distinguent.
        $text = trim(preg_replace('/\s+/u', ' ', preg_match('/\p{L}/u', $words) ? $words : $line));
        if ($text === '') {
            continue;
        }
        $rank = $seen[$text] = ($seen[$text] ?? 0) + 1;
        $last = match (true) {
            $title !== null => 0,
            is_chord_line($line) => preg_match_all('/\[[^\]]+\]/', $line) - 1,
            // Même découpage en mots que render_lyrics ; un accord en fin de
            // ligne ajoute un endroit après la dernière lettre.
            default => max(0, mb_strlen(preg_replace('/\s+/', '', $words)) - (preg_match('/\]\s*$/', $line) ? 0 : 1)),
        };
        $lines[$n] = ['key' => sha1($rank . "\n" . $text), 'text' => $text, 'last' => $last];
    }
    return $lines;
}

/** @return array[] annotations que ce membre peut voir sur ce morceau ; $own à false : partagées seulement */
function visible_annotations(int $memberId, string $songUuid, bool $own = true): array
{
    $st = db()->prepare('SELECT a.*, m.display_name FROM partitions_annotations a
                         JOIN partitions_members m ON m.id = a.member_id
                         WHERE a.song_uuid = ? AND (a.shared = 1 OR a.member_id = ?) ORDER BY a.id');
    $st->execute([$songUuid, $own ? $memberId : 0]);
    return $st->fetchAll();
}

/** $lost : la ligne de l'annotation n'existe plus. */
function annotation_html(array $a, int $memberId, bool $lost = false): string
{
    $mine = (int)$a['member_id'] === $memberId;
    return '<span class="an' . ($a['shared'] ? ' shared' : '') . ($lost ? ' lost' : '') . '" data-an="' . (int)$a['id']
        . '" data-key="' . e($a['line_key']) . '" data-pos="' . (int)$a['char_pos'] . '"' . ($mine ? ' data-mine' : '') . '>'
        . ($lost ? '<small>' . ($mine ? t('À replacer, était') : t('Était')) . ' ' . t('sur « %s »', e($a['line_text'])) . '</small>' : '')
        . ($mine ? '' : '<span class="an-who">' . e($a['display_name']) . '</span>')
        . '<span class="an-text">' . e($a['body']) . '</span></span>';
}

/** Partition du mode Jouer : lignes et mots portent leur repère et leurs annotations. */
function play_sheet_html(string $lyrics, int $shift, ?string $key, array $annotations, int $memberId): string
{
    $keys = lyrics_line_keys($lyrics);
    $known = array_column($keys, 'last', 'key');
    $top = '';
    $placed = [];
    foreach ($annotations as $a) {
        $at = $a['line_key'];
        if (isset($known[$at])) {
            $pos = min((int)$a['char_pos'], $known[$at]);
            $placed[$at][$pos] = ($placed[$at][$pos] ?? '') . annotation_html($a, $memberId);
        } else {
            $top .= annotation_html($a, $memberId, $at !== ANNOTATION_GENERAL);
        }
    }
    $html = $top === '' ? '' : '<div class="an-top">' . $top . '</div>';
    foreach (preg_split('/\r?\n/', $lyrics) as $n => $line) {
        $line = transpose_lyrics($line, $shift, $key);
        $at = $keys[$n]['key'] ?? null;
        $html .= $at === null ? render_lyrics($line)
            : '<div data-line="' . $at . '"' . substr(render_lyrics($line, $placed[$at] ?? []), strlen('<div'));
    }
    return $html;
}

/** Commandes d'annotation du mode Répétition et fenêtre de saisie (play-annotate.js). */
function annotate_tools_html(array $song): string
{
    return '<div id="annotate-bar" hidden><p role="status">' . t('Touchez un mot, un accord ou une annotation.') . '</p>'
        . '<button id="annotate-cancel" type="button" hidden>' . t('Annuler') . '</button>'
        . '<button id="annotate-top" type="button">' . t('Note en haut') . '</button></div>'
        . '<dialog id="an-dialog" class="variant-dialog" aria-labelledby="an-title">'
        . '<form method="post" action="/songs/' . e($song['uuid']) . '/play/annotations">' . csrf_field()
        . '<h3 id="an-title"></h3><p id="an-where"></p><p id="an-read" hidden></p>'
        . '<div id="an-edit"><textarea name="text" rows="3" maxlength="' . ANNOTATION_MAX . '" aria-label="' . t('Texte de l’annotation') . '"></textarea>'
        . '<fieldset><legend>' . t('Visible par') . '</legend>'
        . '<label><input type="radio" name="shared" value="0" checked> ' . t('Moi seul') . '</label>'
        . '<label><input type="radio" name="shared" value="1"> ' . t('Tout le groupe') . '</label></fieldset></div>'
        . '<p id="an-error" class="flash flash-error" role="alert" hidden></p>'
        . '<div class="variant-dialog-actions"><button id="an-delete" type="button">' . t('Supprimer') . '</button>'
        . '<button id="an-move" type="button">' . t('Déplacer') . '</button>'
        . '<button id="an-mine" type="button">' . t('Ajouter la mienne') . '</button>'
        . '<button id="an-cancel" type="button">' . t('Annuler') . '</button>'
        . '<button id="an-save" class="primary">' . t('Enregistrer') . '</button></div></form></dialog>';
}

/** Annotation du membre sur ce morceau, ou null si elle n'existe pas ou n'est pas à lui. */
function own_annotation(int $id, int $memberId, string $songUuid): ?array
{
    $st = db()->prepare('SELECT * FROM partitions_annotations WHERE id = ? AND member_id = ? AND song_uuid = ?');
    $st->execute([$id, $memberId, $songUuid]);
    return $st->fetch() ?: null;
}

/** Efface une annotation : la sienne, ou celle qu'un autre a partagée pour un administrateur. */
function delete_annotation(int $id, int $memberId, string $songUuid, bool $admin): bool
{
    $st = db()->prepare('DELETE FROM partitions_annotations WHERE id = ? AND song_uuid = ? AND (member_id = ?'
        . ($admin ? ' OR shared = 1' : '') . ')');
    $st->execute([$id, $songUuid, $memberId]);
    return $st->rowCount() > 0;
}

/** Crée ($id = 0) ou modifie une annotation du membre, et la rend telle qu'enregistrée. */
function save_annotation(int $memberId, string $songUuid, int $id, string $key, string $lineText, int $pos, string $text, bool $shared): array
{
    $values = [$key, mb_substr($lineText, 0, 200), $pos, $text, $shared ? 1 : 0, now()];
    if ($id > 0) {
        db()->prepare('UPDATE partitions_annotations SET line_key = ?, line_text = ?, char_pos = ?, body = ?, shared = ?, updated_at = ?
                       WHERE id = ? AND member_id = ? AND song_uuid = ?')
            ->execute([...$values, $id, $memberId, $songUuid]);
    } else {
        db()->prepare('INSERT INTO partitions_annotations (line_key, line_text, char_pos, body, shared, updated_at, member_id, song_uuid)
                       VALUES (?,?,?,?,?,?,?,?)')->execute([...$values, $memberId, $songUuid]);
        $id = (int)db()->lastInsertId();
    }
    return own_annotation($id, $memberId, $songUuid);
}
