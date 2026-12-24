<?php
declare(strict_types=1);

// Dépôts PDF/DOCX : contrôle du fichier, droits, finalisation et nettoyage.

/** Titre de la cible d'une mise à jour déclarée, ou null si introuvable. */
function deposit_update_target_title(array $d): ?string
{
    if (!empty($d['update_of_song_uuid'])) {
        $st = db()->prepare('SELECT title FROM partitions_songs WHERE uuid = ?');
        $st->execute([$d['update_of_song_uuid']]);
        $t = $st->fetchColumn();
        return $t === false ? null : $t;
    }
    if (!empty($d['update_of_deposit_id'])) {
        $st = db()->prepare('SELECT title FROM partitions_deposits WHERE id = ?');
        $st->execute([(int)$d['update_of_deposit_id']]);
        $t = $st->fetchColumn();
        return $t === false ? null : $t;
    }
    return null;
}

/**
 * Valide un fichier PDF/DOCX déposé (type réel par finfo, taille).
 * Retourne [ext, null] ou [null, message d'erreur].
 */
function validate_partition_upload(array $file): array
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK
        || empty($file['tmp_name'])
        || (int)($file['size'] ?? 0) > config()['max_upload_bytes']) {
        return [null, 'Fichier trop gros ou envoi interrompu.'];
    }
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
    $ext = strtolower(pathinfo($file['name'] ?? '', PATHINFO_EXTENSION));
    $isPdf = $ext === 'pdf' && $mime === 'application/pdf';
    $isDocx = $ext === 'docx' && in_array($mime, [
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'application/zip', // certains serveurs détectent le DOCX comme zip
    ], true);
    if (!$isPdf && !$isDocx) {
        return [null, 'Seuls les PDF et DOCX sont acceptés.'];
    }
    return [$ext, null];
}

function owns_deposit(array $d, array $user): bool
{
    if (!empty($d['member_id'])) {
        return (int)$d['member_id'] === (int)$user['member_id'];
    }
    return $user['id'] !== null && (int)($d['user_id'] ?? 0) === (int)$user['id'];
}

/**
 * Enregistre un dépôt finalisé (fichier déjà stocké sous storage/).
 * $updateTarget : similaire visé si mise à jour déclarée, sinon null.
 */
function finalize_deposit(array $user, array $p, ?array $updateTarget): int
{
    db()->prepare('INSERT INTO partitions_deposits
        (user_id, member_id, filename, file_type, size_bytes, storage_path, title, author, duration_seconds,
         comments, config_label, status, deposited_at,
         update_of_song_uuid, update_of_deposit_id, declared_update, visibility)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
        ->execute([$user['id'], $user['member_id'], $p['filename'], $p['ext'], (int)$p['size'],
                   $p['stored_path'], $p['title'], $p['author'], $p['duration_seconds'],
                   $p['comments'], $p['config_label'],
                   'a_relire', now(),
                   $updateTarget['uuid'] ?? null,
                   $updateTarget['deposit_id'] ?? null,
                   $updateTarget ? 1 : 0,
                   ($p['visibility'] ?? 'private') === 'public' ? 'public' : 'private']);
    $id = (int)db()->lastInsertId();
    journal((int)$user['id'], 'deposit.create', 'deposit', $id,
        ['title' => $p['title'], 'author' => $p['author'],
         'visibility' => ($p['visibility'] ?? 'private') === 'public' ? 'public' : 'private']);
    if ($updateTarget) {
        journal((int)$user['id'], 'deposit.declared_update', 'deposit', $id, [
            'title' => $p['title'],
            'update_of_song_uuid' => $updateTarget['uuid'] ?? null,
            'update_of_deposit_id' => $updateTarget['deposit_id'] ?? null,
            'target_title' => $updateTarget['title'],
        ]);
    }
    // Notification immédiate à l'administrateur (décision du 19/12/2026).
    send_mail(config()['admin_email'], 'Nouveau dépôt de partition à relire',
        $user['display_name'] . " a déposé « {$p['title']} » de {$p['author']}.\n"
        . ($updateTarget
            ? "Déclaré comme mise à jour de « {$updateTarget['title']} ».\n" : '')
        . 'Visibilité demandée : '
        . ((($p['visibility'] ?? 'private') === 'public') ? 'publique' : 'privée') . ".\n" 
        . 'À relire sur le site : ' . rtrim(config()['base_url'], '/') . '/deposits/' . $id . "/relecture\n");
    // En dernier : quoi qu'il arrive à l'analyse, le dépôt est enregistré.
    draft_analyse(['id' => $id, 'storage_path' => $p['stored_path'], 'file_type' => $p['ext'],
                   'title' => $p['title'], 'author' => $p['author'], 'duration_seconds' => $p['duration_seconds']]);
    return $id;
}

/** Nettoie les fichiers de dépôts en attente de choix, abandonnés (> 1 h). */
function cleanup_pending_deposits(): void
{
    $dir = config()['storage_dir'] . '/pending';
    if (!is_dir($dir)) {
        return;
    }
    foreach (glob($dir . '/*') ?: [] as $f) {
        if (is_file($f) && filemtime($f) < time() - 3600) {
            unlink($f);
        }
    }
}

/** Aperçu d'un brouillon d'analyse : métadonnées, points à vérifier, partition. */
function sheet_draft_html(array $draft): string
{
    $fields = [
        'Titre lu' => $draft['title'], 'Auteur lu' => $draft['author'],
        'Tonalité' => $draft['song_key'], 'Capo' => $draft['capo'],
        'Tempo' => $draft['tempo'] === null ? null : $draft['tempo'] . ' bpm',
        'Accordage' => $draft['tuning'], 'Rythme suggéré' => $draft['rhythm'],
        'Difficulté' => $draft['difficulty'] === null ? null : $draft['difficulty'] . '/5',
        'Doigtés indiqués' => implode(', ', array_map(
            fn($name, $frets) => "$name : $frets", array_keys($draft['fingerings']), $draft['fingerings'])),
    ];
    $rows = '';
    foreach ($fields as $label => $value) {
        if ($value !== null && $value !== '') {
            $rows .= '<li>' . e($label) . ' : <strong>' . e((string)$value) . '</strong></li>';
        }
    }
    $notes = implode('', array_map(fn($n) => '<li>' . e($n) . '</li>', $draft['notes']));
    return ($rows !== '' ? '<h2>Informations trouvées</h2><ul>' . $rows . '</ul>' : '')
        . ($notes !== '' ? '<h2>À vérifier</h2><ul class="note">' . $notes . '</ul>' : '')
        . '<h2>Brouillon</h2><div class="sheet">' . render_lyrics($draft['lyrics']) . '</div>'
        . ($draft['tablature'] !== '' ? '<h2>Tablature</h2><pre>' . e($draft['tablature']) . '</pre>' : '')
        . '<details><summary>Texte du brouillon, à copier</summary>'
        . '<textarea readonly rows="16" aria-label="Texte du brouillon">' . e($draft['lyrics']) . '</textarea></details>';
}

/** Création d'une partition depuis un texte analysé, par l'écran de création habituel. */
function text_draft_form(array $draft, string $title, string $author): string
{
    $key = $draft['song_key'] !== null && editor_valid_chord($draft['song_key']) ? $draft['song_key'] : '';
    $hidden = '';
    foreach (['title' => $title ?: $draft['title'], 'author' => $author ?: $draft['author'], 'song_key' => $key,
              'capo' => $draft['capo'], 'tempo' => $draft['tempo'], 'lyrics' => $draft['lyrics']] as $name => $value) {
        $hidden .= '<input type="hidden" name="' . $name . '" value="' . e((string)$value) . '">';
    }
    return '<form method="post" action="/songs/new">' . csrf_field() . $hidden
        . '<button class="primary">Créer la partition avec ce brouillon</button></form>'
        . '<p class="muted">Elle sera privée, à votre nom.'
        . ($draft['tablature'] !== '' ? ' La tablature n’est pas reprise : copiez-la ensuite dans l’éditeur.' : '') . '</p>';
}
