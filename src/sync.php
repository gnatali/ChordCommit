<?php
declare(strict_types=1);

// API de synchronisation : lecture et écriture d'une fiche.

/** Normalise un entier optionnel de l'API de republication unitaire. */
function sync_nullable_int(mixed $value, int $min, int $max): array
{
    if ($value === null || $value === '') {
        return [null, true];
    }
    if (is_int($value)) {
        $n = $value;
    } elseif (is_string($value) && preg_match('/^-?\d+$/', trim($value))) {
        $n = (int)trim($value);
    } else {
        return [null, false];
    }
    return [$n, $n >= $min && $n <= $max];
}

function sync_nullable_text(mixed $value): ?string
{
    if ($value === null) {
        return null;
    }
    $text = trim((string)$value);
    return $text === '' ? null : $text;
}

/** Fichiers joints d'une fiche, métadonnées seulement (jamais les octets). */
function sync_song_files(string $uuid): array
{
    $st = db()->prepare(
        'SELECT id, filename, file_type, size_bytes, content_hash, created_at
           FROM partitions_song_files WHERE song_uuid = ? ORDER BY id');
    $st->execute([$uuid]);
    return array_map(fn($f) => [
        'id' => (int)$f['id'], 'filename' => $f['filename'],
        'file_type' => $f['file_type'], 'size_bytes' => (int)$f['size_bytes'],
        'content_hash' => $f['content_hash'], 'created_at' => $f['created_at'],
    ], $st->fetchAll());
}

/**
 * Forme canonique d'une fiche pour la révision de republication : contenu
 * réel du site (éditions comprises), propriétaire, visibilité, durée et
 * empreintes des fichiers. content_hash historique n'y entre pas : il ne
 * reflète plus le contenu depuis l'éditeur du site.
 */
function sync_song_canonical(array $song, ?int $duration, array $fileHashes): array
{
    $hashes = array_values(array_unique($fileHashes));
    sort($hashes, SORT_STRING);
    $instrument = song_instrument($song);
    return [
        'uuid' => (string)$song['uuid'],
        'title' => trim((string)($song['title'] ?? '')),
        'author' => sync_nullable_text($song['author'] ?? null),
        'song_key' => sync_nullable_text($song['song_key'] ?? null),
        'capo' => isset($song['capo']) && $song['capo'] !== null ? (int)$song['capo'] : null,
        'tempo' => isset($song['tempo']) && $song['tempo'] !== null ? (int)$song['tempo'] : null,
        'difficulty' => isset($song['difficulty']) && $song['difficulty'] !== null
            ? (int)$song['difficulty'] : null,
        'rhythm' => sync_nullable_text($song['rhythm'] ?? null),
        'chords' => sync_nullable_text($song['chords'] ?? null),
        'lyrics' => (string)($song['lyrics'] ?? ''),
        'tablature' => sync_nullable_text($song['tablature'] ?? null),
        'video_url' => sync_nullable_text($song['video_url'] ?? null),
        'duration_seconds' => $duration,
        'owner_member_id' => !empty($song['owner_member_id'])
            ? (int)$song['owner_member_id'] : null,
        'visibility' => ($song['visibility'] ?? 'public') === 'private'
            ? 'private' : 'public',
        'file_hashes' => $hashes,
        // Absent pour la guitare : la révision de ces fiches ne change pas pour Muse.
    ] + ($instrument === 'guitar' ? [] : ['instrument' => $instrument]);
}

function sync_song_revision(array $canonical): string
{
    return hash('sha256', json_encode($canonical, JSON_UNESCAPED_UNICODE));
}

/** Fiche complète du site pour le côte à côte, ou null si absente/supprimée. */
function sync_song_payload(string $uuid): ?array
{
    $st = db()->prepare(
        'SELECT s.*, m.display_name AS owner_name FROM partitions_songs s
           LEFT JOIN partitions_members m ON m.id = s.owner_member_id
          WHERE s.uuid = ? AND s.deleted_at IS NULL');
    $st->execute([$uuid]);
    $song = $st->fetch();
    if (!$song) {
        return null;
    }
    $duration = song_group_duration($uuid);
    $files = sync_song_files($uuid);
    $canonical = sync_song_canonical(
        $song, $duration, array_column($files, 'content_hash'));
    return $canonical + [
        'owner_name' => $song['owner_name'] ?? null,
        'published_at' => $song['published_at'],
        // Le nouvel espace nomme ce champ updatedAt dans currentSite ; le
        // site n'a pas d'horodatage de modification, la révision fait foi.
        'updated_at' => $song['published_at'],
        'revision' => sync_song_revision($canonical),
        'files' => $files,
    ];
}

/** Pose la durée sans toucher commentaires/année d'ajout (annotations). */
function sync_set_song_duration(string $uuid, ?int $duration): void
{
    $st = db()->prepare(
        'SELECT comments, added_year FROM partitions_song_group WHERE song_uuid = ?');
    $st->execute([$uuid]);
    $group = $st->fetch();
    if (!$group && $duration === null) {
        return;
    }
    $group = $group ?: ['comments' => null, 'added_year' => null];
    $upsert = is_sqlite()
        ? 'INSERT INTO partitions_song_group (song_uuid, duration_seconds, comments, added_year, updated_at)
           VALUES (?,?,?,?,?) ON CONFLICT(song_uuid) DO UPDATE SET duration_seconds=excluded.duration_seconds,
           updated_at=excluded.updated_at'
        : 'INSERT INTO partitions_song_group (song_uuid, duration_seconds, comments, added_year, updated_at)
           VALUES (?,?,?,?,?) ON DUPLICATE KEY UPDATE duration_seconds=VALUES(duration_seconds),
           updated_at=VALUES(updated_at)';
    db()->prepare($upsert)->execute(
        [$uuid, $duration, $group['comments'], $group['added_year'], now()]);
}

/**
 * Valide les fichiers transmis à la republication avant toute écriture.
 * Retourne [fichiers prêts, erreur|null] ; aucun fichier invalide n'est
 * silencieusement ignoré, contrairement à l'ancienne publication globale.
 */
function sync_prepare_files(mixed $files): array
{
    if ($files === null) {
        return [[], null];
    }
    if (!is_array($files)) {
        return [[], 'files doit être une liste'];
    }
    $ready = [];
    foreach ($files as $f) {
        if (!is_array($f) || empty($f['filename']) || !isset($f['content_base64'])) {
            return [[], 'chaque fichier exige filename et content_base64'];
        }
        $ext = strtolower(pathinfo((string)$f['filename'], PATHINFO_EXTENSION));
        if (!in_array($ext, ['pdf', 'docx'], true)) {
            return [[], 'seuls les fichiers PDF et DOCX sont acceptés'];
        }
        $content = base64_decode((string)$f['content_base64'], true);
        if ($content === false || $content === '') {
            return [[], 'content_base64 illisible pour ' . basename((string)$f['filename'])];
        }
        if (strlen($content) > (int)(config()['max_upload_bytes'] ?? 20 * 1024 * 1024)) {
            return [[], 'fichier trop volumineux : ' . basename((string)$f['filename'])];
        }
        $ready[] = ['filename' => basename((string)$f['filename']), 'ext' => $ext,
                    'content' => $content, 'hash' => hash('sha256', $content)];
    }
    return [$ready, null];
}

/** Attache les fichiers préparés, dédoublonnés par empreinte. */
function sync_attach_files(string $uuid, array $ready): void
{
    foreach ($ready as $f) {
        $st = db()->prepare(
            'SELECT id FROM partitions_song_files WHERE song_uuid = ? AND content_hash = ?');
        $st->execute([$uuid, $f['hash']]);
        if ($st->fetch()) {
            continue;
        }
        $dir = config()['storage_dir'] . '/files';
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $stored = $f['hash'] . '.' . $f['ext'];
        if (!is_file($dir . '/' . $stored)) {
            file_put_contents($dir . '/' . $stored, $f['content']);
        }
        db()->prepare(
            'INSERT INTO partitions_song_files
                (song_uuid, filename, file_type, size_bytes, storage_path, content_hash, created_at)
             VALUES (?,?,?,?,?,?,?)')
            ->execute([$uuid, $f['filename'], $f['ext'], strlen($f['content']),
                       'files/' . $stored, $f['hash'], now()]);
    }
}
