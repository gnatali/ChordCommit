<?php
declare(strict_types=1);

// Routes : PDF d'une partition et fichiers joints. Inclus par public/index.php.

if (preg_match('#^/songs/([0-9a-f-]{36})/pdf$#', $path, $m)) {
    $user = require_login();
    $song = song_or_404($m[1], $user);
    $lines = array_filter([
        $song['author'] ?? '',
        trim(($song['song_key'] ? 'Tonalité ' . $song['song_key'] . '  ' : '')
           . ($song['capo'] !== null ? 'Capo ' . $song['capo'] . '  ' : '')
           . ($song['tempo'] ? $song['tempo'] . ' bpm' : '')),
        '',
    ]);
    $fingeringLine = pdf_chord_fingerings_line($song['lyrics'] ?? '', $song['uuid']);
    if ($fingeringLine !== null) {
        $lines[] = $fingeringLine;
        $lines[] = '';
    }
    $lines = array_merge($lines, preg_split('/\r?\n/', $song['lyrics'] ?? ''));
    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="'
        . preg_replace('/[^\w -]+/u', '', $song['title']) . '.pdf"');
    echo build_pdf([['title' => $song['title'], 'lines' => $lines]]);
    exit;
}

if (preg_match('#^/files/(\d+)$#', $path, $m)) {
    $user = require_login();
    // Fiche parente supprimée ou inexistante : fichier refusé à tous,
    // admin compris (décision 21/12/2026).
    $st = db()->prepare('SELECT f.*, s.owner_member_id, s.visibility AS song_visibility
                           FROM partitions_song_files f
                           JOIN partitions_songs s ON s.uuid = f.song_uuid
                          WHERE f.id = ? AND s.deleted_at IS NULL');
    $st->execute([(int)$m[1]]);
    $file = $st->fetch();
    $full = config()['storage_dir'] . '/' . ($file['storage_path'] ?? '');
    if (!$file || !is_file($full) || !can_view_song(
            ['visibility' => $file['song_visibility'], 'owner_member_id' => $file['owner_member_id']], $user)) {
        http_response_code(404);
        exit('Fichier introuvable.');
    }
    header('Content-Type: ' . ($file['file_type'] === 'pdf'
        ? 'application/pdf'
        : 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'));
    header('Content-Disposition: attachment; filename="' . basename($file['filename']) . '"');
    header('Content-Length: ' . filesize($full));
    session_write_close(); // ne bloque pas les autres pages de l'utilisateur
    readfile($full);
    exit;
}
