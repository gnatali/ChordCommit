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
        return [null, t('Fichier trop gros ou envoi interrompu.')];
    }
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
    $ext = strtolower(pathinfo($file['name'] ?? '', PATHINFO_EXTENSION));
    $isPdf = $ext === 'pdf' && $mime === 'application/pdf';
    $isDocx = $ext === 'docx' && in_array($mime, [
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'application/zip', // certains serveurs détectent le DOCX comme zip
    ], true);
    if (!$isPdf && !$isDocx) {
        return [null, t('Seuls les PDF et DOCX sont acceptés.')];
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

/** Champs communs aux deux formulaires de dépôt (fichier et photo). */
function deposit_common_fields(): string
{
    $variantSelect = '<option value="">— ' . t('aucune') . ' —</option>' . implode('', array_map(
        fn($o) => '<option value="' . e($o['label']) . '">' . e($o['label']) . '</option>',
        variant_catalogue()));
    return '<label>' . t('Titre (obligatoire)') . ' <input name="title" required id="deposit-title"></label>'
        . '<label>' . t('Auteur (obligatoire)') . ' <input name="author" required></label>'
        . '<label>' . t('Durée (optionnel)') . ' <input name="duration" placeholder="' . t('m:ss, ex. 3:30') . '"></label>'
        . '<label>' . t('Variante de jeu (optionnel)') . ' '
        . hint_html(t('Variante de jeu'),
            t('Votre façon de jouer ce morceau, parmi la liste du groupe — guitare, Cajon, Shake…'))
        . ' <select name="config_label">' . $variantSelect . '</select></label>'
        . '<label class="field-wide">' . t('Commentaires (optionnel)') . ' <textarea name="comments" rows="2"></textarea></label>';
}

function deposit_visibility_field(): string
{
    return '<fieldset><legend>' . t('Visibilité après publication') . ' '
        . hint_html(t('Visibilité après publication'),
            t('Privée par défaut : seul vous (et l’administrateur qui relit) verrez la partition. Vous pourrez la rendre publique ensuite depuis sa fiche.'))
        . '</legend><div class="choix">'
        . '<label class="check"><input type="radio" name="visibility" value="private" checked> '
        . t('Privée (moi seul)') . '</label>'
        . '<label class="check"><input type="radio" name="visibility" value="public"> '
        . t('Publique (tout le groupe)') . '</label>'
        . '</div></fieldset>';
}

/** Saisie des formulaires de dépôt, sans le fichier. */
function deposit_fields(array $post): array
{
    $text = fn(string $name): string => is_string($post[$name] ?? null) ? trim($post[$name]) : '';
    return [
        'title' => $text('title'), 'author' => $text('author'),
        'duration_seconds' => parse_duration($text('duration')),
        'comments' => $text('comments'),
        'config_label' => in_array($text('config_label'), array_column(variant_catalogue(), 'label'), true)
            ? $text('config_label') : '',
        'visibility' => $text('visibility') === 'public' ? 'public' : 'private',
    ];
}

/**
 * Reçoit un dépôt contrôlé. $write enregistre le fichier au chemin donné.
 * Doublons/mises à jour (plan du 20/12/2026) : si un similaire existe
 * (bibliothèque publiée ou dépôt en attente/en relecture), le dépôt attend le
 * choix du déposant dans la session, jamais bloquant définitivement.
 *
 * @return ?array similaires trouvés, [] si le dépôt est enregistré, null si l'écriture échoue
 */
function deposit_receive(array $user, array $pending, callable $write): ?array
{
    $similars = find_similar_partitions($pending['title'], null, (int)$user['member_id'], $user['role'] === 'admin');
    cleanup_pending_deposits();
    $folder = $similars === [] ? 'deposits' : 'pending';
    $dir = config()['storage_dir'] . '/' . $folder;
    if (!is_dir($dir)) {
        mkdir($dir, 0775, true);
    }
    $stored = bin2hex(random_bytes(16)) . '.' . $pending['ext'];
    if (!$write($dir . '/' . $stored)) {
        if (is_file($dir . '/' . $stored)) {
            unlink($dir . '/' . $stored); // écriture partielle (disque plein)
        }
        return null;
    }
    $pending['stored_path'] = $folder . '/' . $stored;
    if ($similars === []) {
        finalize_deposit($user, $pending, null);
    } else {
        start_session();
        $_SESSION['pending_deposit'] = $pending;
    }
    return $similars;
}

/** Écran de choix : mise à jour d'une partition similaire, ou autre version. */
function deposit_similar_html(array $pending, array $similars): string
{
    $items = '';
    foreach ($similars as $s) {
        $origin = $s['origin'] === 'song'
            ? t('déjà dans la bibliothèque du groupe')
            : t('dépôt en attente de relecture')
              . (!empty($s['depositor']) ? ' ' . t('par') . ' ' . e($s['depositor']) : '');
        $value = $s['origin'] === 'song'
            ? 'song:' . $s['uuid'] : 'deposit:' . $s['deposit_id'];
        $items .= '<li class="deposit-row"><div class="deposit-head">'
            . '<span class="deposit-title">' . e($s['title'])
            . ($s['author'] !== '' ? ' — ' . e($s['author']) : '') . '</span></div>'
            . '<div class="deposit-meta"><span class="muted">' . $origin . '</span></div>'
            . '<form method="post" action="/deposits/confirm">' . csrf_field()
            . '<button class="primary" name="choice" value="' . e($value) . '">'
            . t('C’est une mise à jour de cette partition') . '</button></form></li>';
    }
    return '<h1>' . t('Une partition similaire existe déjà') . '</h1>'
        . '<p>' . t('Vous déposez « %s » de %s. Est-ce une mise à jour d’une partition existante, ou une autre version ?', e($pending['title']), e($pending['author'])) . '</p>'
        . '<ul class="songs">' . $items . '</ul>'
        . '<form method="post" action="/deposits/confirm">' . csrf_field()
        . '<button class="primary" name="choice" value="independent">'
        . t('C’est une autre version / un autre morceau') . '</button></form>'
        . '<form method="post" action="/deposits/confirm">' . csrf_field()
        . '<button name="choice" value="cancel">' . t('Annuler le dépôt') . '</button></form>';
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
    $adminEmail = (string)config()['admin_email'];
    in_language(email_language($adminEmail), fn() => send_mail($adminEmail, t('Nouveau dépôt de partition à relire'),
        t('%s a déposé « %s » de %s.', $user['display_name'], $p['title'], $p['author']) . "\n"
        . ($updateTarget ? t('Déclaré comme mise à jour de « %s ».', $updateTarget['title']) . "\n" : '')
        . t('Visibilité demandée : %s.', ($p['visibility'] ?? 'private') === 'public' ? t('publique') : t('privée')) . "\n"
        . t('À relire sur le site :') . ' ' . rtrim(config()['base_url'], '/') . '/deposits/' . $id . "/relecture\n"));
    // En dernier : quoi qu'il arrive à l'analyse, le dépôt est enregistré.
    $deposit = review_deposit($id);
    if ($deposit !== null) {
        draft_analyse($deposit);
    }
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
        t('Instrument') => instrument_label(instrument_name($draft['instrument'])),
        t('Titre lu') => $draft['title'], t('Auteur lu') => $draft['author'],
        t('Tonalité') => $draft['song_key'], 'Capo' => $draft['capo'],
        t('Tempo') => $draft['tempo'] === null ? null : $draft['tempo'] . ' bpm',
        t('Accordage') => $draft['tuning'], t('Rythme suggéré') => $draft['rhythm'],
        t('Difficulté') => $draft['difficulty'] === null ? null : $draft['difficulty'] . '/5',
        t('Doigtés indiqués') => implode(', ', array_map(
            fn($name, $frets) => "$name : $frets", array_keys($draft['fingerings']), $draft['fingerings'])),
    ];
    $rows = '';
    foreach ($fields as $label => $value) {
        if ($value !== null && $value !== '') {
            $rows .= '<li>' . e($label) . t(' : ') . '<strong>' . e((string)$value) . '</strong></li>';
        }
    }
    $notes = implode('', array_map(fn($n) => '<li>' . e($n) . '</li>', $draft['notes']));
    return ($rows !== '' ? '<h2>' . t('Informations trouvées') . '</h2><ul>' . $rows . '</ul>' : '')
        . ($notes !== '' ? '<h2>' . t('À vérifier') . '</h2><ul class="note">' . $notes . '</ul>' : '')
        . '<h2>' . t('Brouillon') . '</h2><div class="sheet">' . render_lyrics($draft['lyrics']) . '</div>'
        . ($draft['tablature'] !== '' ? '<h2>' . t('Tablature') . '</h2><pre>' . e($draft['tablature']) . '</pre>' : '')
        . '<details><summary>' . t('Texte du brouillon, à copier') . '</summary>'
        . '<textarea readonly rows="16" aria-label="' . t('Texte du brouillon') . '">' . e($draft['lyrics']) . '</textarea></details>';
}

/** Création d'une partition depuis un texte analysé, par l'écran de création habituel. */
function text_draft_form(array $draft, string $title, string $author): string
{
    $key = $draft['song_key'] !== null && editor_valid_chord($draft['song_key']) ? $draft['song_key'] : '';
    $hidden = '';
    foreach (['title' => $title ?: $draft['title'], 'author' => $author ?: $draft['author'], 'song_key' => $key,
              'capo' => $draft['capo'], 'tempo' => $draft['tempo'], 'lyrics' => $draft['lyrics'],
              'instrument' => instrument_name($draft['instrument'])] as $name => $value) {
        $hidden .= '<input type="hidden" name="' . $name . '" value="' . e((string)$value) . '">';
    }
    return '<form method="post" action="/songs/new">' . csrf_field() . $hidden
        . '<button class="primary">' . t('Créer la partition avec ce brouillon') . '</button></form>'
        . '<p class="muted">' . t('Elle sera privée, à votre nom.')
        . ($draft['tablature'] !== '' ? ' ' . t('La tablature n’est pas reprise : copiez-la ensuite dans l’éditeur.') : '') . '</p>';
}
