<?php
declare(strict_types=1);

// Corbeille des partitions : suppression réversible, puis définitive.

/**
 * Verrouille la fiche jusqu'à la fin de la transaction en cours. Une
 * écriture sans effet, première requête de la transaction, vaut aussi bien
 * sous MySQL (verrou de ligne) que sous SQLite (verrou d'écriture).
 */
function lock_song(string $uuid): void
{
    db()->prepare('UPDATE partitions_songs SET uuid = uuid WHERE uuid = ?')->execute([$uuid]);
}

/**
 * Sets non supprimés contenant la partition :
 *  - blocking : sets partagés à venir ou sans date, ils empêchent la suppression ;
 *  - named : autres sets visibles du demandeur ;
 *  - hidden : nombre de sets privés d'autres musiciens, jamais nommés.
 *
 * @return array{blocking: string[], named: string[], hidden: int}
 */
function song_trash_sets(string $uuid, array $user): array
{
    $st = db()->prepare('SELECT DISTINCT s.id, s.name, s.event_date, s.visibility, s.created_by, s.created_by_member_id
                           FROM partitions_sets s JOIN partitions_set_items i ON i.set_id = s.id
                          WHERE i.song_uuid = ? AND s.deleted_at IS NULL ORDER BY s.name, s.id');
    $st->execute([$uuid]);
    $sets = ['blocking' => [], 'named' => [], 'hidden' => 0];
    foreach ($st->fetchAll() as $s) {
        if ($s['visibility'] === 'private') {
            owns_set($s, $user) ? $sets['named'][] = $s['name'] : $sets['hidden']++;
        } elseif ($s['event_date'] === null || $s['event_date'] >= date('Y-m-d')) {
            $sets['blocking'][] = $s['name'];
        } else {
            $sets['named'][] = $s['name'];
        }
    }
    return $sets;
}

/** Partition de la corbeille, si le demandeur peut la gérer ; sinon 404. */
function trashed_song_or_404(string $uuid, array $user): array
{
    $st = db()->prepare('SELECT * FROM partitions_songs WHERE uuid = ? AND deleted_at IS NOT NULL');
    $st->execute([$uuid]);
    $song = $st->fetch();
    if (!$song || !can_edit_song($song, $user)) {
        http_response_code(404);
        exit('Partition introuvable dans la corbeille.');
    }
    return $song;
}

/** Met la partition à la corbeille ; faux si un set à venir l'interdit. */
function trash_song(array $song, array $user): bool
{
    return in_transaction(function () use ($song, $user): bool {
        lock_song($song['uuid']);
        if (song_trash_sets($song['uuid'], $user)['blocking'] !== []) {
            return false;
        }
        $st = db()->prepare('UPDATE partitions_songs SET deleted_at = ? WHERE uuid = ? AND deleted_at IS NULL');
        $st->execute([now(), $song['uuid']]);
        if ($st->rowCount() > 0) {
            journal((int)$user['id'], 'song.trash', 'song', $song['uuid'], ['title' => $song['title']]);
        }
        return true;
    });
}

/**
 * Efface la partition et tout ce qui n'existe que pour elle. Faux si un set
 * la contient encore. Le dépôt d'origine et le journal sont conservés.
 */
function purge_song(array $song, array $user): bool
{
    $uuid = $song['uuid'];
    $files = in_transaction(function () use ($song, $user, $uuid): ?array {
        lock_song($uuid);
        $sets = song_trash_sets($uuid, $user);
        $st = db()->prepare('SELECT deleted_at FROM partitions_songs WHERE uuid = ?');
        $st->execute([$uuid]);
        if ($sets['blocking'] !== [] || $sets['named'] !== [] || $sets['hidden'] > 0 || !$st->fetchColumn()) {
            return null;
        }
        $st = db()->prepare('SELECT DISTINCT storage_path FROM partitions_song_files WHERE song_uuid = ?');
        $st->execute([$uuid]);
        $files = $st->fetchAll(PDO::FETCH_COLUMN);
        // Restent seulement des lignes de sets eux-mêmes supprimés.
        db()->prepare('DELETE FROM partitions_set_item_configs WHERE set_item_id IN
                       (SELECT id FROM partitions_set_items WHERE song_uuid = ?)')->execute([$uuid]);
        foreach (['set_items', 'song_files', 'song_group', 'song_years', 'song_member_configs',
                  'song_versions', 'song_chord_fingerings'] as $table) {
            db()->prepare("DELETE FROM partitions_$table WHERE song_uuid = ?")->execute([$uuid]);
        }
        db()->prepare('UPDATE partitions_deposits SET song_uuid = NULL WHERE song_uuid = ?')->execute([$uuid]);
        db()->prepare('DELETE FROM partitions_songs WHERE uuid = ?')->execute([$uuid]);
        journal((int)$user['id'], 'song.purge', 'song', $uuid, ['title' => $song['title']]);
        return $files;
    });
    if ($files === null) {
        return false;
    }
    // Un même fichier joint à deux fiches n'est stocké qu'une fois.
    $used = db()->prepare('SELECT 1 FROM partitions_song_files WHERE storage_path = ?');
    foreach ($files as $path) {
        $used->execute([$path]);
        if (!$used->fetch() && is_file(config()['storage_dir'] . '/' . $path)) {
            unlink(config()['storage_dir'] . '/' . $path);
        }
    }
    return true;
}

/** Bouton d'une page de la corbeille : un formulaire par action. */
function song_trash_button(string $uuid, string $action, string $label, string $class, string $confirm = ''): string
{
    return '<form method="post" action="/songs/' . e($uuid) . '/' . $action . '" class="inline"'
        . ($confirm !== '' ? ' data-confirm="' . e($confirm) . '" onsubmit="return confirm(this.dataset.confirm)"' : '')
        . '>' . csrf_field() . '<button class="' . $class . '">' . e($label) . '</button></form>';
}
