<?php
declare(strict_types=1);

// Notes personnelles en mode Jouer. Une note tient à sa ligne par le texte de
// celle-ci, sans les accords : elle la suit si la ligne est déplacée ou si ses
// accords changent. Ligne réécrite ou supprimée : la note reste, en haut de
// la partition, à replacer.

const NOTE_MAX = 500;
const NOTE_GENERAL = 'general'; // note posée en haut de la partition

/** @return array<int, array{key: string, text: string}> repères des lignes non vides, par numéro de ligne */
function lyrics_line_keys(string $lyrics): array
{
    $lines = $seen = [];
    foreach (preg_split('/\r?\n/', $lyrics) as $n => $line) {
        $text = lyrics_section_title($line) ?? preg_replace('/\[[^\]]+\]/', '', $line);
        // Ligne d'accords seule : ses accords écrits la distinguent.
        $text = trim(preg_replace('/\s+/u', ' ', preg_match('/\p{L}/u', $text) ? $text : $line));
        if ($text === '') {
            continue;
        }
        $rank = $seen[$text] = ($seen[$text] ?? 0) + 1;
        $lines[$n] = ['key' => sha1($rank . "\n" . $text), 'text' => $text];
    }
    return $lines;
}

/** @return array<string, array> notes du membre sur ce morceau, par repère de ligne */
function member_notes(int $memberId, string $songUuid): array
{
    $st = db()->prepare('SELECT * FROM partitions_member_notes WHERE member_id = ? AND song_uuid = ? ORDER BY id');
    $st->execute([$memberId, $songUuid]);
    return array_column($st->fetchAll(), null, 'line_key');
}

function member_note_html(array $note, bool $lost = false): string
{
    return '<div class="my-note' . ($lost ? ' lost' : '') . '" data-note="' . (int)$note['id'] . '" data-at="' . e($note['line_key']) . '">'
        . ($lost ? '<small>À replacer, était sur « ' . e($note['line_text']) . ' »</small>' : '')
        . '<span>' . e($note['note']) . '</span></div>';
}

/** Partition du mode Jouer : chaque ligne porte son repère, précédée de sa note. */
function play_sheet_html(string $lyrics, int $shift, ?string $key, array $notes): string
{
    $keys = lyrics_line_keys($lyrics);
    $lost = array_diff_key($notes, array_column($keys, null, 'key'), [NOTE_GENERAL => true]);
    $html = isset($notes[NOTE_GENERAL]) ? member_note_html($notes[NOTE_GENERAL]) : '';
    foreach ($lost as $note) {
        $html .= member_note_html($note, true);
    }
    foreach (preg_split('/\r?\n/', $lyrics) as $n => $line) {
        $rendered = render_lyrics(transpose_lyrics($line, $shift, $key));
        if (isset($keys[$n])) {
            $at = $keys[$n]['key'];
            $html .= (isset($notes[$at]) ? member_note_html($notes[$at]) : '')
                . '<div data-line="' . $at . '"' . substr($rendered, strlen('<div'));
        } else {
            $html .= $rendered;
        }
    }
    return $html;
}

/** Bouton « Notes » de l'en-tête, commandes et fenêtre de saisie (play-notes.js). */
function notes_button_html(array $song): string
{
    return '<button id="notes-btn" class="badge" type="button" aria-expanded="false" aria-controls="notes-bar" title="Mes notes">✎ Notes</button>'
        . '<div id="notes-bar" role="group" aria-label="Mes notes" hidden><p role="status">Touchez une ligne pour y écrire. Vous seul voyez vos notes.</p>'
        . '<button id="notes-general" type="button">Note générale</button>'
        . '<button id="notes-hide" type="button" aria-pressed="false">Masquer</button>'
        . '<button id="notes-done" class="primary" type="button">Terminé</button></div>'
        . '<dialog id="note-dialog" class="variant-dialog" aria-labelledby="note-title">'
        . '<form method="post" action="/songs/' . e($song['uuid']) . '/notes">' . csrf_field()
        . '<h3 id="note-title">Ma note</h3><p id="note-line" class="muted"></p>'
        . '<textarea name="note" rows="4" maxlength="' . NOTE_MAX . '" aria-labelledby="note-title"></textarea>'
        . '<p id="note-error" class="flash flash-error" role="alert" hidden></p>'
        . '<div class="variant-dialog-actions"><button id="note-delete" type="button">Supprimer</button>'
        . '<button id="note-move" type="button">Déplacer</button>'
        . '<button id="note-cancel" type="button">Annuler</button><button class="primary">Enregistrer</button></div></form></dialog>';
}

/**
 * Enregistre, déplace ($id) ou efface (texte vide) une note. Posée sur une
 * ligne qui en a déjà une autre, elle s'y ajoute : rien n'est perdu.
 * Retourne la note, ou null si elle est effacée.
 */
function save_member_note(int $memberId, string $songUuid, int $id, string $key, string $lineText, string $text): ?array
{
    return in_transaction(function () use ($memberId, $songUuid, $id, $key, $lineText, $text): ?array {
        lock_song($songUuid);
        $there = member_notes($memberId, $songUuid)[$key] ?? null;
        if ($id > 0) {
            db()->prepare('DELETE FROM partitions_member_notes WHERE id = ? AND member_id = ? AND song_uuid = ?')
                ->execute([$id, $memberId, $songUuid]);
        }
        if ($text === '') {
            return null;
        }
        if ($there !== null && (int)$there['id'] !== $id) {
            $text = $there['note'] === $text ? $text : $there['note'] . "\n" . $text;
            db()->prepare('DELETE FROM partitions_member_notes WHERE id = ?')->execute([$there['id']]);
        }
        db()->prepare('INSERT INTO partitions_member_notes (member_id, song_uuid, line_key, line_text, note, updated_at) VALUES (?,?,?,?,?,?)')
            ->execute([$memberId, $songUuid, $key, mb_substr($lineText, 0, 200), $text, now()]);
        return member_notes($memberId, $songUuid)[$key];
    });
}
