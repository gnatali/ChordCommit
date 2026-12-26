<?php
declare(strict_types=1);

// Routes : édition d'une partition, versions et doigtés. Inclus par public/index.php.

// ---------- Éditeur visuel mot à mot (approche B) + historique ----------
// Édition propriétaire/admin, publique comme privée. Le formulaire ne
// renvoie que les accords par ancre (voir src/editor.php) : le texte
// d'origine n'est jamais reconstruit, seulement retouché localement.
// Le mode texte (mode=text) renvoie les paroles entières. Changer de mode
// (switch=text|words) réaffiche la saisie dans l'autre mode sans rien
// enregistrer ; le mot à mot la garde alors dans draft_lyrics.

if (preg_match('#^/songs/([0-9a-f-]{36})/edit$#', $path, $m) && $method === 'GET') {
    $user = require_login();
    $song = song_or_404($m[1], $user);
    if (!can_edit_song($song, $user)) {
        http_response_code(403);
        exit('Édition réservée au propriétaire et à l’administrateur.');
    }
    editor_render_page($song, $user, editor_values_from_song($song), [], null);
    exit;
}

if (preg_match('#^/songs/([0-9a-f-]{36})/edit$#', $path, $m) && $method === 'POST') {
    $user = require_login();
    csrf_check();
    $song = song_or_404($m[1], $user);
    if (!can_edit_song($song, $user)) {
        http_response_code(403);
        exit('Édition réservée au propriétaire et à l’administrateur.');
    }
    $values = [
        'title' => trim($_POST['title'] ?? ''),
        'author' => trim($_POST['author'] ?? ''),
        'song_key' => trim($_POST['song_key'] ?? ''),
        'capo' => trim($_POST['capo'] ?? ''),
        'tempo' => trim($_POST['tempo'] ?? ''),
        'duration' => trim($_POST['duration'] ?? ''),
        'video_url' => trim($_POST['video_url'] ?? ''),
        'tablature' => is_string($_POST['tablature'] ?? null)
            ? (string)editor_posted_text($_POST['tablature'], $song['tablature'])
            : (string)$song['tablature'],
        // Page ouverte avant l'arrivée de ce champ : instrument inchangé.
        'instrument' => isset($_POST['instrument']) ? instrument_name($_POST['instrument']) : song_instrument($song),
    ];
    $saved = editor_values_from_song($song);
    $merge = edit_merge($values, $saved, $_POST);
    $values = $merge['values'];
    $stored = (string)($song['lyrics'] ?? '');
    $textMode = ($_POST['mode'] ?? '') === 'text' && is_string($_POST['lyrics'] ?? null);
    $switch = in_array($_POST['switch'] ?? null, ['text', 'words'], true) ? $_POST['switch'] : null;
    // Paroles saisies en mode texte, ou transmises par lui au mot à mot.
    $typed = $textMode ? $_POST['lyrics'] : ($_POST['draft_lyrics'] ?? null);
    $draft = is_string($typed) ? (string)editor_posted_text($typed, $stored) : null;
    $submitted = is_array($_POST['chords'] ?? null) ? $_POST['chords'] : [];
    $error = null;
    if (isset($_POST['chords_json'])) {
        $submitted = json_decode((string)$_POST['chords_json'], true);
        if (!is_array($submitted)) {
            $submitted = [];
            $error = 'Accords reçus illisibles. Rien n’a été enregistré.';
        }
    } elseif (!$textMode && count($_POST, COUNT_RECURSIVE) - (isset($_POST['chords']) ? 1 : 0)
              >= (int)ini_get('max_input_vars')) {
        // Navigateur sans l'événement formdata : envoi tronqué par PHP.
        $error = 'Partition trop longue pour ce navigateur : l’envoi a été tronqué. '
            . 'Rien n’a été enregistré, utilisez un navigateur plus récent.';
    }
    // Les ancres sont numérotées sur les paroles affichées : si elles ont
    // changé depuis, les accords tomberaient sur les mauvais mots.
    if (!editor_base_unchanged($song)) {
        http_response_code(409);
        if ($draft !== null) {
            // Texte saisi : jamais perdu. L'empreinte d'origine est gardée,
            // un second envoi reste refusé au lieu d'écraser l'autre version.
            $kept = $textMode ? $draft : (editor_apply_chords($draft, $submitted) ?? $draft);
            editor_render_page($song, $user, $values, [],
                'Les paroles de cette partition ont changé depuis l’ouverture de la page '
                . '(autre onglet ou autre personne). Rien n’a été enregistré : copiez votre '
                . 'texte ci-dessous, puis rouvrez l’éditeur pour repartir de la version actuelle.',
                $kept, true, (string)$_POST['base_hash'], $merge);
            exit;
        }
        editor_render_page($song, $user, $values, [],
            'Les paroles de cette partition ont changé depuis l’ouverture de la page '
            . '(autre onglet ou autre personne). Rien n’a été enregistré : la version '
            . 'actuelle est affichée ci-dessous, reprenez vos accords puis enregistrez.', merge: $merge);
        exit;
    }
    $capo = $tempo = null;
    $durationSeconds = null;
    if ($error !== null) {
        // Envoi illisible ou tronqué : rien d'autre à valider.
    } elseif ($switch !== null) {
        // Changement de mode : les champs seront contrôlés à l'enregistrement.
    } elseif ($values['title'] === '') {
        $error = 'Le titre est obligatoire.';
    } else {
        $error = song_fields_error($values);
        $durationSeconds = parse_duration($values['duration']);
    }
    if ($values['capo'] !== '') {
        $capo = (int)$values['capo'];
    }
    if ($values['tempo'] !== '') {
        $tempo = (int)$values['tempo'];
    }
    $newLyrics = match (true) {
        $error !== null => null,
        $textMode => $draft,
        default => editor_apply_chords($draft ?? $stored, $submitted),
    };
    if ($error === null && $newLyrics === null) {
        $error = 'Un accord saisi n’est pas reconnu (ex. G, Em7, D/F#). Rien n’a été enregistré.';
    }
    if ($error === null && $draft !== null) {
        $error = editor_text_error($newLyrics, $stored);
    }
    if ($error !== null) {
        http_response_code(422);
        $overrides = [];
        foreach ($submitted as $id => $c) {
            if (is_string($c)) {
                $overrides[(int)$id] = trim($c);
            }
        }
        editor_render_page($song, $user, $values, $textMode ? [] : $overrides, $error,
            $draft, $textMode, merge: $merge);
        exit;
    }
    if ($switch !== null) {
        editor_render_page($song, $user, $values, [], null, $newLyrics, $switch === 'text', merge: $merge);
        exit;
    }
    if ($merge['conflicts'] !== []) {
        // Même champ changé des deux côtés : la personne choisit, rien n'est écrit.
        http_response_code(409);
        editor_render_page($song, $user, $values, [], null, $newLyrics, $textMode, merge: $merge);
        exit;
    }
    $fields = [
        'title' => $values['title'],
        'author' => $values['author'] !== '' ? $values['author'] : null,
        'song_key' => $values['song_key'] !== '' ? $values['song_key'] : null,
        'capo' => $capo, 'tempo' => $tempo,
        'duration_seconds' => $durationSeconds,
        'video_url' => $values['video_url'] !== '' ? $values['video_url'] : null,
        'lyrics' => $newLyrics,
        'tablature' => trim((string)$values['tablature']) !== ''
            ? (string)$values['tablature'] : null,
        'instrument' => $values['instrument'],
    ];
    $changed = [];
    $before = [
        'title' => $song['title'], 'author' => $song['author'],
        'song_key' => $song['song_key'],
        'capo' => $song['capo'] === null ? null : (int)$song['capo'],
        'tempo' => $song['tempo'] === null ? null : (int)$song['tempo'],
        'duration_seconds' => song_group_duration($song['uuid']),
        'video_url' => $song['video_url'], 'lyrics' => $song['lyrics'],
        'tablature' => $song['tablature'], 'instrument' => song_instrument($song),
    ];
    foreach ($fields as $k => $val) {
        if ($val !== $before[$k]) {
            $changed[] = $k;
        }
    }
    if ($changed === []) {
        flash('Aucun changement : la partition est déjà dans cet état.');
        redirect('/songs/' . $song['uuid']);
    }
    $written = in_transaction(function () use ($song, $user, $fields, $changed, $saved): bool {
        // Fiche relue sous verrou : un autre enregistrement a pu passer
        // depuis le début de cette requête.
        lock_song($song['uuid']);
        $st = db()->prepare('SELECT * FROM partitions_songs WHERE uuid = ?');
        $st->execute([$song['uuid']]);
        $fresh = $st->fetch();
        if (!$fresh || $fresh['deleted_at'] !== null || $fresh['lyrics'] !== $song['lyrics']
            || editor_values_from_song($fresh) !== $saved) {
            return false;
        }
        snapshot_song_version($song, $user);
        apply_song_content($song['uuid'], $fields);
        journal(!empty($user['id']) ? (int)$user['id'] : 0, 'song.edit', 'song',
                $song['uuid'], ['title' => $fields['title'], 'changed' => $changed]);
        return true;
    });
    if (!$written) {
        http_response_code(409);
        editor_render_page($song, $user, $values, [], 'Une autre personne vient d’enregistrer cette partition. '
            . 'Votre saisie est encore là : enregistrez de nouveau.', $newLyrics, $textMode, merge: $merge);
        exit;
    }
    flash('Partition enregistrée. La version d’avant est dans l’historique.');
    redirect('/songs/' . $song['uuid']);
}

if (preg_match('#^/songs/([0-9a-f-]{36})/versions$#', $path, $m) && $method === 'GET') {
    $user = require_login();
    $song = song_or_404($m[1], $user);
    if (!can_edit_song($song, $user)) {
        http_response_code(403);
        exit('Historique réservé au propriétaire et à l’administrateur.');
    }
    $st = db()->prepare(
        'SELECT * FROM partitions_song_versions WHERE song_uuid = ? ORDER BY id DESC');
    $st->execute([$song['uuid']]);
    $rows = $st->fetchAll();
    $items = '';
    $restoreConfirm = 'Restaurer cette version ? Le contenu actuel sera lui aussi conservé dans l’historique.';
    foreach ($rows as $r) {
        $when = date('d/m/Y à H:i', strtotime((string)$r['created_at']));
        $items .= '<li><div class="hors-app"><strong>Version du ' . e($when) . '</strong> — contenu d’avant '
            . 'l’enregistrement de ' . e($r['editor_name'] ?? 'un membre')
            . ' <span class="muted">(' . e($r['title']) . ')</span>'
            . '<p class="actions"><a class="button" href="/songs/' . e($song['uuid'])
            . '/versions/' . (int)$r['id'] . '">Voir cette version</a> '
            . '<form method="post" class="inline" action="/songs/' . e($song['uuid'])
            . '/versions/' . (int)$r['id'] . '/restore"' . app_confirm_attr(
                $restoreConfirm) . '>'
            . csrf_field() . '<button>Restaurer</button></form></p></div>'
            . app_row_html(app_badge_icon('horloge'), $when, 'Avant l’enregistrement de ' . ($r['editor_name'] ?? 'un membre'),
                app_icon('suite'), '/songs/' . $song['uuid'] . '/versions/' . (int)$r['id']) . '</li>';
    }
    layout('Historique — ' . $song['title'],
        '<h1>Historique : ' . e($song['title']) . ' '
        . hint_html('Historique',
            'Chaque enregistrement depuis l’éditeur conserve ici le '
            . 'contenu d’avant. Restaurer ne détruit rien : le contenu actuel devient '
            . 'à son tour une version de l’historique.')
        . '</h1>'
        . ($rows === []
            ? '<p>Aucune version pour le moment : l’historique commencera au premier '
              . 'enregistrement depuis l’éditeur.</p>'
            : '<ul class="songs">' . $items . '</ul>')
        . '<p class="hors-app"><a href="/songs/' . e($song['uuid']) . '">Retour à la fiche</a></p>',
        $user, ['titre' => 'Historique', 'retour' => '/songs/' . $song['uuid']]);
    exit;
}

if (preg_match('#^/songs/([0-9a-f-]{36})/versions/(\d+)$#', $path, $m) && $method === 'GET') {
    $user = require_login();
    $song = song_or_404($m[1], $user);
    if (!can_edit_song($song, $user)) {
        http_response_code(403);
        exit('Historique réservé au propriétaire et à l’administrateur.');
    }
    $st = db()->prepare(
        'SELECT * FROM partitions_song_versions WHERE id = ? AND song_uuid = ?');
    $st->execute([(int)$m[2], $song['uuid']]);
    $r = $st->fetch();
    if (!$r) {
        http_response_code(404);
        exit('Version introuvable.');
    }
    $when = date('d/m/Y à H:i', strtotime((string)$r['created_at']));
    layout('Version du ' . $when,
        '<h1>' . e($r['title']) . '</h1>'
        . '<p class="muted">' . e($r['author'] ?? '') . ' — version du ' . e($when)
        . ', contenu d’avant l’enregistrement de ' . e($r['editor_name'] ?? 'un membre') . '.</p>'
        . '<p>' . instrument_badge_html($r)
        . ($r['song_key'] ? '<span class="badge">Tonalité ' . e($r['song_key']) . '</span> ' : '')
        . ($r['capo'] !== null ? '<span class="badge">Capo ' . (int)$r['capo'] . '</span> ' : '')
        . ($r['tempo'] ? '<span class="badge">' . (int)$r['tempo'] . ' bpm</span> ' : '')
        . ($r['duration_seconds'] !== null
            ? '<span class="badge">Durée ' . fmt_duration((int)$r['duration_seconds']) . '</span>' : '')
        . '</p>'
        . '<div class="sheet">' . render_lyrics((string)($r['lyrics'] ?? '')) . '</div>'
        . (!empty($r['tablature'])
            ? '<h2>Tablature</h2><pre>' . e($r['tablature']) . '</pre>' : '')
        . '<div class="pied pied-version"><form method="post" class="inline" action="/songs/'
        . e($song['uuid']) . '/versions/' . (int)$r['id'] . '/restore"'
        . app_confirm_attr('Restaurer cette version ? Le contenu actuel sera lui aussi conservé dans l’historique.') . '>'
        . csrf_field() . '<button class="primary">Restaurer cette version</button></form> '
        . '<a class="button hors-app" href="/songs/' . e($song['uuid']) . '/versions">Historique</a> '
        . '<a class="button hors-app" href="/songs/' . e($song['uuid']) . '">Fiche actuelle</a></div>',
        $user, ['titre' => 'Version du ' . $when, 'retour' => '/songs/' . $song['uuid'] . '/versions']);
    exit;
}

if (preg_match('#^/songs/([0-9a-f-]{36})/versions/(\d+)/restore$#', $path, $m)
    && $method === 'POST') {
    $user = require_login();
    csrf_check();
    $song = song_or_404($m[1], $user);
    if (!can_edit_song($song, $user)) {
        http_response_code(403);
        exit('Historique réservé au propriétaire et à l’administrateur.');
    }
    $st = db()->prepare(
        'SELECT * FROM partitions_song_versions WHERE id = ? AND song_uuid = ?');
    $st->execute([(int)$m[2], $song['uuid']]);
    $r = $st->fetch();
    if (!$r) {
        http_response_code(404);
        exit('Version introuvable.');
    }
    in_transaction(function () use ($song, $user, $r): void {
        snapshot_song_version($song, $user);
        apply_song_content($song['uuid'], [
            'title' => $r['title'], 'author' => $r['author'],
            'song_key' => $r['song_key'],
            'capo' => $r['capo'] === null ? null : (int)$r['capo'],
            'tempo' => $r['tempo'] === null ? null : (int)$r['tempo'],
            'duration_seconds' => $r['duration_seconds'] === null
                ? null : (int)$r['duration_seconds'],
            'video_url' => $r['video_url'], 'lyrics' => $r['lyrics'],
            'tablature' => $r['tablature'], 'instrument' => song_instrument($r),
        ]);
        // Doigtés du morceau : restaurés si la version les a conservés
        // (versions d'avant la migration 013 : null, on ne touche à rien).
        if (($r['chord_fingerings'] ?? null) !== null) {
            delete_song_chord_fingerings($song['uuid']);
            foreach (json_decode((string)$r['chord_fingerings'], true) ?: [] as $cf) {
                save_song_chord_fingering($song['uuid'], $cf['chord_name'],
                    $cf['fingering'], (int)$cf['base_fret'],
                    !empty($user['member_id']) ? (int)$user['member_id'] : null, instrument_name($cf['instrument'] ?? null));
            }
        }
        journal(!empty($user['id']) ? (int)$user['id'] : 0, 'song.restore', 'song',
                $song['uuid'], ['title' => $r['title'], 'version_id' => (int)$r['id']]);
    });
    flash('Version restaurée. Le contenu remplacé est conservé dans l’historique.');
    redirect('/songs/' . $song['uuid']);
}


// Éditeur visuel d'accord, proposé uniquement dans l'écran d'édition
// de la partition : doigté propre au morceau (historique des versions)
// ou bibliothèque partagée (admin seul, journal). Depuis l'éditeur,
// l'enregistrement part en arrière-plan (réponse JSON) pour ne jamais
// perdre les modifications de la partition en cours ; sans JavaScript,
// retour à l'écran d'édition.
if (preg_match('#^/songs/([0-9a-f-]{36})/chord-fingering$#', $path, $m)
    && $method === 'POST') {
    $user = require_login();
    csrf_check();
    $ajax = ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'fetch'
        || str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json');
    $song = song_or_404($m[1], $user);
    if (!can_edit_song($song, $user)) {
        http_response_code(403);
        exit('Édition réservée au propriétaire et à l’administrateur.');
    }
    $originalName = trim($_POST['original_name'] ?? '');
    $creating = $originalName === '';
    $name = trim($_POST['name'] ?? '');
    $scope = ($_POST['scope'] ?? 'song') === 'shared' ? 'shared' : 'song';
    $rename = !$creating && !empty($_POST['rename_lyrics']);
    $instrument = song_instrument($song);
    $validated = fingering_validate(trim($_POST['fingering'] ?? ''),
                                    (int)($_POST['base_fret'] ?? 1), $instrument);
    $lyricsChords = array_filter(explode(' ',
        editor_chords_list((string)($song['lyrics'] ?? ''))));
    $inLyrics = in_array($originalName, $lyricsChords, true);
    $alreadyDefined = in_array($name, $lyricsChords, true)
        || isset(song_chord_fingerings($song['uuid'], $instrument)[$name])
        || isset(shared_chord_fingerings($instrument)[$name]);
    $error = null;
    if (instrument_name($_POST['instrument'] ?? $instrument) !== $instrument) {
        $error = 'L’instrument de cette partition a changé : rechargez la page.';
    } elseif ($creating && !editor_valid_chord($name)) {
        $error = 'Nom d’accord non reconnu : « ' . $name . ' » (ex. G, Em7, D/F#).';
    } elseif ($creating && $alreadyDefined) {
        $error = 'L’accord « ' . $name . ' » est déjà défini : utilisez son crayon '
            . 'pour modifier son doigté.';
    } elseif (!$creating && !$inLyrics && !editor_valid_chord($originalName)) {
        // Un accord valide placé dans l'éditeur mais pas encore enregistré
        // dans la partition peut recevoir son doigté dès maintenant.
        $error = 'Accord introuvable dans cette partition.';
    } elseif (!$creating && $name !== $originalName && !editor_valid_chord($name)) {
        // Nom inchangé toujours accepté : compléter le doigté d'un accord
        // au nom exotique (« doigté à compléter ») doit rester possible.
        $error = 'Nom d’accord non reconnu : « ' . $name . ' » (ex. G, Em7, D/F#).';
    } elseif ($validated === null) {
        $error = 'Doigté invalide : pose au moins une corde jouée, dans les 5 cases affichées.';
    } elseif ($scope === 'shared' && $user['role'] !== 'admin') {
        $error = 'La bibliothèque partagée est réservée à l’administrateur.';
    } elseif (!$creating && $name !== $originalName && !$rename) {
        $error = 'Le nom a changé sans renommer les paroles : rien n’a été enregistré.';
    } elseif ($rename && $name !== $originalName && !editor_base_unchanged($song)) {
        $error = editor_base_error();
    }
    if ($error !== null) {
        if ($ajax) {
            http_response_code(422);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => false, 'error' => $error],
                             JSON_UNESCAPED_UNICODE);
            exit;
        }
        flash($error);
        redirect('/songs/' . $song['uuid'] . '/edit');
    }
    [$fingering, $base] = $validated;
    $memberId = !empty($user['member_id']) ? (int)$user['member_id'] : null;
    $newLyrics = $rename && $name !== $originalName
        ? str_replace('[' . $originalName . ']', '[' . $name . ']',
                      (string)($song['lyrics'] ?? ''))
        : null;
    in_transaction(function () use ($song, $user, $scope, $rename, $name, $originalName,
                                    $fingering, $base, $memberId, $newLyrics, $creating, $instrument): void {
        if ($scope === 'song' || ($rename && $name !== $originalName)) {
            // L'historique couvre le changement : version d'avant conservée,
            // doigtés du morceau compris (snapshot_song_version).
            snapshot_song_version($song, $user);
        }
        if ($scope === 'song') {
            if ($rename && $name !== $originalName) {
                delete_song_chord_fingerings($song['uuid'], $originalName);
            }
            save_song_chord_fingering($song['uuid'], $name, $fingering, $base, $memberId, $instrument);
        } else {
            save_shared_chord_fingering($name, $fingering, $base, $memberId, $instrument);
        }
        if ($newLyrics !== null) {
            db()->prepare('UPDATE partitions_songs SET lyrics = ?, chords = ? WHERE uuid = ?')
                ->execute([$newLyrics, editor_chords_list($newLyrics), $song['uuid']]);
        }
        journal(!empty($user['id']) ? (int)$user['id'] : 0,
                $scope === 'shared' ? 'chord.shared_fingering' : 'chord.song_fingering',
                'song', $song['uuid'],
                ['title' => $song['title'], 'chord' => $name,
                 'original_chord' => $originalName, 'fingering' => $fingering,
                 'base_fret' => $base, 'scope' => $scope, 'instrument' => $instrument, 'renamed' => $rename,
                 'created' => $creating]);
    });
    $message = $creating
        ? 'Accord ' . $name . ' créé'
          . ($scope === 'shared'
              ? ' dans la bibliothèque partagée.'
              : ' pour ce morceau. La version d’avant est dans l’historique.')
        : ($scope === 'shared'
            ? 'Doigté de ' . $name . ' enregistré dans la bibliothèque partagée.'
            : 'Doigté de ' . $name . ' enregistré pour ce morceau. '
              . 'La version d’avant est dans l’historique.');
    if ($ajax) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'ok' => true, 'message' => $message,
            'original_name' => $originalName, 'name' => $name,
            'fingering' => $fingering, 'base' => $base, 'scope' => $scope,
            'created' => $creating,
            'renamed' => $rename && $name !== $originalName,
            'base_hash' => $newLyrics !== null ? editor_base_hash($newLyrics) : null,
            'original_effective' => effective_chord_fingering(
                $originalName, $song['uuid'], 0, $instrument),
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }
    flash($message);
    redirect('/songs/' . $song['uuid'] . '/edit');
}

// Séparation d'un accord collé depuis sa tuile, dans l'écran
// d'édition seulement (option 1 validée par Guillaume le 22/12/2026,
// cas Brown Eyed Girl : [C] [G]go regroupé en tuile « C G »).
// Toutes les occurrences deviennent [C][G] à la même position
// d'ancrage ; historique des versions couvrant la séparation, journal
// chord.split. En arrière-plan (JSON) pour conserver les modifications
// en cours de l'éditeur B ; sans JavaScript, retour à l'édition.
// Le lecteur/décodage des dépôts n'est pas corrigé dans ce lot.
if (preg_match('#^/songs/([0-9a-f-]{36})/chord-split$#', $path, $m)
    && $method === 'POST') {
    $user = require_login();
    csrf_check();
    $ajax = ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'fetch'
        || str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json');
    $song = song_or_404($m[1], $user);
    if (!can_edit_song($song, $user)) {
        http_response_code(403);
        exit('Édition réservée au propriétaire et à l’administrateur.');
    }
    $name = trim($_POST['name'] ?? '');
    $result = editor_split_chord((string)($song['lyrics'] ?? ''), $name);
    $error = null;
    if ($result === null) {
        $error = '« ' . $name . ' » ne peut pas être séparé : chaque partie '
            . 'doit être un accord valide reconnu (ex. C G, G Em). '
            . 'Rien n’a été enregistré.';
    } elseif (!editor_base_unchanged($song)) {
        $error = editor_base_error();
    } elseif ($result[1] === 0) {
        $error = 'Aucune occurrence de « ' . $name . ' » à séparer dans les '
            . 'paroles enregistrées de cette partition. Rien n’a été enregistré.';
    }
    if ($error !== null) {
        if ($ajax) {
            http_response_code(422);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => false, 'error' => $error],
                             JSON_UNESCAPED_UNICODE);
            exit;
        }
        flash($error);
        redirect('/songs/' . $song['uuid'] . '/edit');
    }
    [$newLyrics, $occurrences, $before] = $result;
    $parts = editor_chord_split_parts($name);
    // L'historique couvre la séparation : version d'avant conservée,
    // doigtés du morceau compris (snapshot_song_version). Restaurer
    // ramène l'accord collé et son bouton « Séparer ».
    in_transaction(function () use ($song, $user, $name, $newLyrics, $parts,
                                    $occurrences, $before): void {
        snapshot_song_version($song, $user);
        db()->prepare('UPDATE partitions_songs SET lyrics = ?, chords = ? WHERE uuid = ?')
            ->execute([$newLyrics, editor_chords_list($newLyrics), $song['uuid']]);
        // Un doigté propre au morceau enregistré sous le nom collé n'a plus
        // d'objet ; il reste dans la version d'avant, restaurable.
        delete_song_chord_fingerings($song['uuid'], $name);
        journal(!empty($user['id']) ? (int)$user['id'] : 0,
                'chord.split', 'song', $song['uuid'],
                ['title' => $song['title'], 'chord' => $name,
                 'parts' => $parts, 'occurrences' => $occurrences,
                 'before' => $before]);
    });
    $message = 'Accord « ' . $name . ' » séparé en '
        . implode(' et ', $parts) . ' sur ' . $occurrences
        . ' occurrence' . ($occurrences > 1 ? 's' : '')
        . '. La version d’avant est dans l’historique.';
    if ($ajax) {
        $fingerings = [];
        foreach ($parts as $part) {
            $fingerings[$part] = effective_chord_fingering(
                $part, $song['uuid'], 0, song_instrument($song));
        }
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'ok' => true, 'message' => $message,
            'original_name' => $name, 'parts' => $parts,
            'occurrences' => $occurrences, 'before' => $before,
            'fingerings' => $fingerings,
            'base_hash' => editor_base_hash($newLyrics),
            'expanded_anchors' => editor_split_expanded_anchors(
                (string)($song['lyrics'] ?? ''), $name),
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }
    flash($message);
    redirect('/songs/' . $song['uuid'] . '/edit');
}
