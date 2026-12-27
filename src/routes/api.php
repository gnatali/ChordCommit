<?php
declare(strict_types=1);

// Routes : API de synchronisation (jeton secret). Inclus par public/index.php.

// ---------- API de synchronisation Muse <-> OVH (jeton secret) ----------
if (str_starts_with($path, '/api/')) {
    header('Content-Type: application/json; charset=utf-8');
    $token = $_SERVER['HTTP_X_SYNC_TOKEN'] ?? '';
    if (!hash_equals((string)config()['sync_token'], $token) || config()['sync_token'] === 'CHANGER_CE_JETON') {
        http_response_code(401);
        echo json_encode(['error' => 'jeton invalide']);
        exit;
    }
    $json = json_decode(file_get_contents('php://input') ?: '', true) ?: [];

    // Lecture complète d'UNE fiche du site pour le côte à côte du nouvel
    // espace de traitement (dissociation, 21/12/2026). Lecture seule.
    if (preg_match('#^/api/sync/songs/([0-9a-f-]{36})$#', $path, $m)
        && $method === 'GET') {
        $song = sync_song_payload($m[1]);
        if ($song === null) {
            http_response_code(404);
            echo json_encode(['error' => 'partition introuvable']);
            exit;
        }
        echo json_encode(['song' => $song], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // Republication d'UNE fiche issue d'un dépôt traité (nouvel espace,
    // dissociation 21/12/2026). Jamais de réécriture globale :
    // - mode create : nouvelle fiche, propriétaire/visibilité du dépôt ;
    //   UUID déjà présent = conflit, sauf contenu strictement identique
    //   (rejeu idempotent après réponse perdue).
    // - mode replace : remplacement ciblé décidé par Guillaume après
    //   côte à côte ; identité, propriétaire d'origine, visibilité
    //   actuelle, annotations et sets conservés ; expected_revision
    //   obligatoire, 409 si la fiche a été éditée sur le site depuis la
    //   relecture ; contenu d'avant versé à l'historique des versions.
    if ($path === '/api/sync/republish' && $method === 'POST') {
        $mode = $json['mode'] ?? '';
        if (!in_array($mode, ['create', 'replace'], true)) {
            http_response_code(422);
            echo json_encode(['error' => 'mode attendu : create ou replace']);
            exit;
        }
        $uuid = (string)($mode === 'replace'
            ? ($json['target_uuid'] ?? '') : ($json['uuid'] ?? ''));
        if (!preg_match('/^[0-9a-f-]{36}$/', $uuid)) {
            http_response_code(422);
            echo json_encode(['error' => 'uuid de fiche invalide']);
            exit;
        }
        $title = trim((string)($json['title'] ?? ''));
        if ($title === '') {
            http_response_code(422);
            echo json_encode(['error' => 'title obligatoire']);
            exit;
        }
        [$capo, $okCapo] = sync_nullable_int($json['capo'] ?? null, 0, 12);
        [$tempo, $okTempo] = sync_nullable_int($json['tempo'] ?? null, 20, 300);
        [$difficulty, $okDiff] = sync_nullable_int($json['difficulty'] ?? null, 1, 5);
        $hasDuration = array_key_exists('duration_seconds', $json);
        [$duration, $okDuration] = sync_nullable_int(
            $json['duration_seconds'] ?? null, 0, 36000);
        if (!$okCapo || !$okTempo || !$okDiff || !$okDuration) {
            http_response_code(422);
            echo json_encode(['error' => 'capo, tempo, difficulty ou duration_seconds hors limites']);
            exit;
        }
        [$readyFiles, $fileError] = sync_prepare_files($json['files'] ?? null);
        if ($fileError !== null) {
            http_response_code(422);
            echo json_encode(['error' => $fileError], JSON_UNESCAPED_UNICODE);
            exit;
        }
        // Garde-fou du décodeur (22/12/2026) : une suite d'accords
        // collée du contenu entrant ([C G]mot, [C] [G]mot) est
        // normalisée en crochets adjacents [C][G]mot avant écriture,
        // dans l'ordre source, parties valides seulement. Ne touche
        // jamais aux fiches existantes ni aux éditions du site : en
        // replace, seul le contenu décidé après côte à côte entre,
        // expected_revision et historique inchangés. Rejeu du même
        // payload = même normalisation, donc unchanged.
        [$lyrics, $normalizedSequences] =
            editor_normalize_chord_sequences((string)($json['lyrics'] ?? ''));
        $chords = $json['chords'] ?? null;
        if (is_array($chords)) {
            $chords = implode(' ', array_map('strval', $chords));
        }
        $chords = sync_nullable_text($chords) ?? sync_nullable_text(editor_chords_list($lyrics));
        if ($chords !== null) {
            // Un composite « C G » dans la liste fournie contribue C et G.
            $chords = implode(' ', editor_expand_chord_names(
                preg_split('/\s+/u', $chords) ?: []));
        }
        $fields = [
            'uuid' => $uuid, 'title' => $title,
            'author' => sync_nullable_text($json['author'] ?? null),
            'song_key' => sync_nullable_text($json['song_key'] ?? null),
            'capo' => $capo, 'tempo' => $tempo, 'difficulty' => $difficulty,
            'rhythm' => sync_nullable_text($json['rhythm'] ?? null),
            'chords' => $chords, 'lyrics' => $lyrics,
            'tablature' => sync_nullable_text($json['tablature'] ?? null),
            'video_url' => sync_nullable_text($json['video_url'] ?? null),
        ];
        $depositId = isset($json['deposit_id']) && is_numeric($json['deposit_id'])
            ? (int)$json['deposit_id'] : null;

        db()->beginTransaction();
        try {
            $st = db()->prepare('SELECT * FROM partitions_songs WHERE uuid = ?');
            $st->execute([$uuid]);
            $existing = $st->fetch() ?: null;
            $current = ($existing && empty($existing['deleted_at']))
                ? sync_song_payload($uuid) : null;

            if ($mode === 'create') {
                $ownerId = isset($json['owner_member_id'])
                    && $json['owner_member_id'] !== null
                    ? (int)$json['owner_member_id'] : null;
                if ($ownerId !== null) {
                    $chk = db()->prepare(
                        'SELECT id FROM partitions_members WHERE id = ? AND deleted_at IS NULL');
                    $chk->execute([$ownerId]);
                    if (!$chk->fetch()) {
                        db()->rollBack();
                        http_response_code(422);
                        echo json_encode(['error' => 'owner_member_id inconnu']);
                        exit;
                    }
                }
                $visibility = ($json['visibility'] ?? 'private') === 'public'
                    ? 'public' : 'private';
                $desired = sync_song_canonical(
                    $fields + ['owner_member_id' => $ownerId,
                               'visibility' => $visibility],
                    $hasDuration ? $duration : null,
                    array_column($readyFiles, 'hash'));
                if ($existing !== null) {
                    if ($current !== null
                        && sync_song_revision($desired) === $current['revision']) {
                        db()->commit();
                        echo json_encode(['ok' => true, 'action' => 'unchanged',
                            'song_uuid' => $uuid, 'revision' => $current['revision'],
                            'owner_member_id' => $current['owner_member_id'],
                            'visibility' => $current['visibility'],
                            'normalized_chord_sequences' => $normalizedSequences],
                            JSON_UNESCAPED_UNICODE);
                        exit;
                    }
                    db()->rollBack();
                    http_response_code(409);
                    echo json_encode(['error' => 'uuid déjà présent sur le site',
                        'song_uuid' => $uuid], JSON_UNESCAPED_UNICODE);
                    exit;
                }
                db()->prepare(
                    'INSERT INTO partitions_songs
                        (uuid, title, author, song_key, capo, tempo, difficulty,
                         rhythm, chords, lyrics, tablature, video_url,
                         content_hash, published_at, owner_member_id, visibility)
                     VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
                    ->execute([$uuid, $fields['title'], $fields['author'],
                        $fields['song_key'], $fields['capo'], $fields['tempo'],
                        $fields['difficulty'], $fields['rhythm'], $fields['chords'],
                        $fields['lyrics'], $fields['tablature'], $fields['video_url'],
                        sync_song_revision($desired), now(), $ownerId, $visibility]);
                sync_set_song_duration($uuid, $hasDuration ? $duration : null);
                sync_attach_files($uuid, $readyFiles);
                journal(null, 'song.republish_create', 'song', $uuid,
                        ['title' => $title, 'deposit_id' => $depositId]
                        + ($normalizedSequences !== []
                            ? ['normalized_chord_sequences' => $normalizedSequences]
                            : []));
                $action = 'created';
            } else {
                if ($current === null) {
                    db()->rollBack();
                    http_response_code(404);
                    echo json_encode(['error' => 'fiche cible introuvable']);
                    exit;
                }
                $expected = (string)($json['expected_revision'] ?? '');
                if (!preg_match('/^[0-9a-f]{64}$/', $expected)) {
                    db()->rollBack();
                    http_response_code(422);
                    echo json_encode(['error' => 'expected_revision obligatoire (révision relue du site)']);
                    exit;
                }
                // Propriétaire d'origine et visibilité actuelle conservés :
                // le remplacement ne privatise ni ne publie jamais en douce.
                $desired = sync_song_canonical(
                    $fields + ['owner_member_id' => $current['owner_member_id'],
                               'visibility' => $current['visibility']],
                    $hasDuration ? $duration : $current['duration_seconds'],
                    array_merge(array_column($current['files'], 'content_hash'),
                                array_column($readyFiles, 'hash')));
                if (sync_song_revision($desired) === $current['revision']) {
                    db()->commit();
                    echo json_encode(['ok' => true, 'action' => 'unchanged',
                        'song_uuid' => $uuid, 'revision' => $current['revision'],
                        'owner_member_id' => $current['owner_member_id'],
                        'visibility' => $current['visibility'],
                        'normalized_chord_sequences' => $normalizedSequences],
                        JSON_UNESCAPED_UNICODE);
                    exit;
                }
                if (!hash_equals($current['revision'], $expected)) {
                    db()->rollBack();
                    http_response_code(409);
                    echo json_encode([
                        'error' => 'la fiche a changé sur le site depuis la relecture',
                        'song_uuid' => $uuid,
                        'current_revision' => $current['revision']], JSON_UNESCAPED_UNICODE);
                    exit;
                }
                snapshot_song_version($existing, [
                    'id' => null, 'member_id' => null,
                    'display_name' => 'Traitement des dépôts (Muse)']);
                // content_hash historique conservé, comme l'éditeur du
                // site ; l'ancienne publication globale est désactivée
                // (410) et ne peut plus écraser ce remplacement.
                db()->prepare(
                    'UPDATE partitions_songs SET title=?, author=?, song_key=?,
                            capo=?, tempo=?, difficulty=?, rhythm=?, chords=?,
                            lyrics=?, tablature=?, video_url=?, published_at=?
                      WHERE uuid=?')
                    ->execute([$fields['title'], $fields['author'],
                        $fields['song_key'], $fields['capo'], $fields['tempo'],
                        $fields['difficulty'], $fields['rhythm'], $fields['chords'],
                        $fields['lyrics'], $fields['tablature'], $fields['video_url'],
                        now(), $uuid]);
                if ($hasDuration) {
                    sync_set_song_duration($uuid, $duration);
                }
                sync_attach_files($uuid, $readyFiles);
                journal(null, 'song.republish_replace', 'song', $uuid,
                        ['title' => $title, 'deposit_id' => $depositId]
                        + ($normalizedSequences !== []
                            ? ['normalized_chord_sequences' => $normalizedSequences]
                            : []));
                $action = 'replaced';
            }
            db()->prepare(
                'INSERT INTO partitions_sync_log (direction, started_at, finished_at, item_count)
                 VALUES (?,?,?,?)')
                ->execute(['republication', now(), now(), 1]);
            db()->commit();
        } catch (Throwable $e) {
            if (db()->inTransaction()) {
                db()->rollBack();
            }
            throw $e;
        }
        $after = sync_song_payload($uuid);
        echo json_encode(['ok' => true, 'action' => $action,
            'song_uuid' => $uuid, 'revision' => $after['revision'],
            'owner_member_id' => $after['owner_member_id'],
            'visibility' => $after['visibility'],
            'normalized_chord_sequences' => $normalizedSequences],
            JSON_UNESCAPED_UNICODE);
        exit;
    }

    // Ancienne publication globale depuis l'espace personnel : désactivée
    // définitivement (dissociation finale, 21/12/2026). Le site fait foi
    // pour le contenu ; seules les fiches issues de dépôts traités sont
    // republiées une par une via /api/sync/republish. Aucune écriture ici.
    if ($path === '/api/sync/songs' && $method === 'POST') {
        http_response_code(410);
        echo json_encode([
            'error' => 'publication globale désactivée : utiliser le traitement des dépôts',
            'replacement' => '/api/sync/republish',
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // Récupération des dépôts à relire.
    if ($path === '/api/sync/deposits' && $method === 'GET') {
        $rows = db()->query(
            "SELECT d.id, d.filename, d.file_type, d.size_bytes, d.title, d.author,
                    d.duration_seconds, d.comments, d.config_label,
                    d.deposited_at, d.retrieved_at, d.update_of_song_uuid,
                    d.update_of_deposit_id, d.declared_update, d.visibility,
                    COALESCE(d.member_id, u.member_id) AS owner_member_id,
                    m.display_name AS depositor, m.display_name AS owner_name
               FROM partitions_deposits d
               LEFT JOIN partitions_users u ON u.id = d.user_id
               JOIN partitions_members m ON m.id = COALESCE(d.member_id, u.member_id)
              WHERE d.status = 'a_relire' ORDER BY d.deposited_at")->fetchAll();
        foreach ($rows as &$row) {
            $row['declared_update'] = (bool)$row['declared_update'];
            $row['update_of_deposit_id'] = $row['update_of_deposit_id'] !== null
                ? (int)$row['update_of_deposit_id'] : null;
            // Similaires détectés à cet instant (hors le dépôt lui-même) :
            // l'espace marque « doublon probable » ou « mise à jour de… ».
            $row['owner_member_id'] = $row['owner_member_id'] !== null ? (int)$row['owner_member_id'] : null;
            $row['visibility'] = ($row['visibility'] ?? 'private') === 'public' ? 'public' : 'private';
            $row['similars'] = find_similar_partitions(
                $row['title'], (int)$row['id'], $row['owner_member_id']);
            // Cible de mise à jour supprimée/introuvable : l'espace retombe
            // en fiche indépendante avec mention explicite.
            $row['update_target_missing'] = false;
            $row['update_target_title'] = null;
            if (!empty($row['update_of_song_uuid'])) {
                $st = db()->prepare('SELECT title, deleted_at, owner_member_id, visibility
                                       FROM partitions_songs WHERE uuid = ?');
                $st->execute([$row['update_of_song_uuid']]);
                $song = $st->fetch();
                // Cible devenue privée d'autrui : inaccessible, sans révéler.
                $inaccessible = $song && ($song['visibility'] ?? 'public') === 'private'
                    && (int)($song['owner_member_id'] ?? 0) !== (int)$row['owner_member_id'];
                $row['update_target_missing'] = !$song || !empty($song['deleted_at']) || $inaccessible;
                $row['update_target_title'] = $row['update_target_missing'] ? null : $song['title'];
            } elseif (!empty($row['update_of_deposit_id'])) {
                $st = db()->prepare('SELECT d.title, d.status, COALESCE(d.member_id, u.member_id) AS mid
                                       FROM partitions_deposits d
                                       LEFT JOIN partitions_users u ON u.id = d.user_id
                                      WHERE d.id = ?');
                $st->execute([$row['update_of_deposit_id']]);
                $dep = $st->fetch();
                $row['update_target_missing'] = !$dep || $dep['status'] === 'annule'
                    || (int)($dep['mid'] ?? 0) !== (int)$row['owner_member_id'];
                $row['update_target_title'] = $row['update_target_missing'] ? null : $dep['title'];
            }
        }
        unset($row);
        echo json_encode(['deposits' => $rows], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if (preg_match('#^/api/sync/deposits/(\d+)/file$#', $path, $m) && $method === 'GET') {
        $st = db()->prepare('SELECT * FROM partitions_deposits WHERE id = ?');
        $st->execute([(int)$m[1]]);
        $d = $st->fetch();
        $full = config()['storage_dir'] . '/' . ($d['storage_path'] ?? '');
        if (!$d || $d['status'] === 'annule' || !is_file($full)) {
            http_response_code(404);
            echo json_encode(['error' => 'dépôt introuvable']);
            exit;
        }
        // Première récupération par Muse : datée, idempotente ensuite.
        // Dès cet instant, le déposant ne peut plus annuler son dépôt.
        if (empty($d['retrieved_at'])) {
            db()->prepare('UPDATE partitions_deposits SET retrieved_at = ? WHERE id = ?')
                ->execute([now(), $d['id']]);
            journal(null, 'deposit.retrieved', 'deposit', $d['id'], ['title' => $d['title']]);
        }
        header_remove('Content-Type');
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="' . basename($d['filename']) . '"');
        readfile($full);
        exit;
    }
    // Renvoi du statut après relecture dans Muse.
    if (preg_match('#^/api/sync/deposits/(\d+)/status$#', $path, $m) && $method === 'POST') {
        $status = $json['status'] ?? '';
        if (!in_array($status, ['integre', 'refuse'], true)) {
            http_response_code(422);
            echo json_encode(['error' => 'statut attendu : integre ou refuse']);
            exit;
        }
        $st = db()->prepare('SELECT d.*, u.email FROM partitions_deposits d
                               LEFT JOIN partitions_users u ON u.id = d.user_id WHERE d.id = ?');
        $st->execute([(int)$m[1]]);
        $d = $st->fetch();
        if (!$d) {
            http_response_code(404);
            echo json_encode(['error' => 'dépôt introuvable']);
            exit;
        }
        db()->prepare('UPDATE partitions_deposits SET status = ?, song_uuid = ?, refusal_reason = ?,
                       processed_at = ? WHERE id = ?')
            ->execute([$status, $json['song_uuid'] ?? null, $json['refusal_reason'] ?? null,
                       now(), $d['id']]);
        draft_delete((int)$d['id']);
        journal(null, 'deposit.' . $status, 'deposit', $d['id'], ['title' => $d['title']]);
        if (!empty($d['email'])) {
            in_language(email_language($d['email']), fn() => send_mail($d['email'],
                $status === 'integre' ? t('Votre partition est en ligne') : t('Votre dépôt de partition'),
                ($status === 'integre'
                    ? t('« %s » a été relue et publiée dans la bibliothèque du groupe.', $d['title'])
                    : (empty($json['refusal_reason']) ? t("« %s » n'a pas été retenue.", $d['title'])
                        : t("« %s » n'a pas été retenue.\nMotif : %s", $d['title'], $json['refusal_reason']))) . "\n"));
        }
        echo json_encode(['ok' => true]);
        exit;
    }

    // Ancien miroir de l'espace personnel : désactivé définitivement
    // (dissociation finale, 21/12/2026). Le nouvel espace de traitement
    // lit une fiche précise via GET /api/sync/songs/{uuid} ; aucun flux
    // actif ne dépend du miroir global. Aucune donnée exposée ici.
    if ($path === '/api/sync/mirror' && $method === 'GET') {
        http_response_code(410);
        echo json_encode([
            'error' => 'miroir global désactivé : lire une fiche via /api/sync/songs/{uuid}',
            'replacement' => '/api/sync/songs/{uuid}',
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    http_response_code(404);
    echo json_encode(['error' => 'route API inconnue']);
    exit;
}
