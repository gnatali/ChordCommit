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
        . "Statut : à relire dans l'espace Muse.\n");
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
