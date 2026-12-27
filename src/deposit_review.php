<?php
declare(strict_types=1);

// Relecture d'un dépôt sur le site : brouillon d'analyse, fiche à comparer,
// publication ou refus. Rien n'est publié sans décision de l'administrateur.

/** Décision impossible ; le message est affichable tel quel. */
final class ReviewConflict extends RuntimeException
{
}

/** Dépôt avec son propriétaire (membre déposant), ou null. */
function review_deposit(int $id): ?array
{
    $st = db()->prepare('SELECT d.*, m.id AS owner_id, m.display_name AS depositor,
                                m.deleted_at AS owner_deleted_at
                           FROM partitions_deposits d
                           LEFT JOIN partitions_users u ON u.id = d.user_id
                           JOIN partitions_members m ON m.id = COALESCE(d.member_id, u.member_id)
                          WHERE d.id = ?');
    $st->execute([$id]);
    return $st->fetch() ?: null;
}

/**
 * Analyse le fichier d'un dépôt et (re)crée son brouillon. Un fichier
 * illisible donne un brouillon vide, à saisir à la main, avec la raison.
 */
function draft_analyse(array $deposit): void
{
    $full = config()['storage_dir'] . '/' . $deposit['storage_path'];
    $read = [];
    $error = null;
    if (deposit_photos_count($deposit) > 0) {
        draft_store($deposit, [], PHOTO_TO_READ);
        return;
    }
    try {
        $data = is_file($full) ? (string)file_get_contents($full) : '';
        if ($data === '') {
            throw new SheetUnreadable(t('Le fichier déposé est introuvable sur le serveur.'));
        }
        $read = $deposit['file_type'] === 'pdf'
            ? analyse_pdf($data, $deposit['title'], $deposit['author'])
            : analyse_docx($data, $deposit['title'], $deposit['author']);
    } catch (SheetUnreadable $e) {
        $error = $e->getMessage();
    } catch (Throwable $e) {
        error_log('Analyse du dépôt ' . $deposit['id'] . ' : ' . $e->getMessage());
        $error = t('L’analyse automatique a échoué sur ce fichier.');
    }
    draft_store($deposit, $read, $error);
}

/**
 * Enregistre le résultat d'une analyse comme brouillon du dépôt. Avec
 * $revision, refuse si le brouillon a changé entre-temps.
 */
function draft_store(array $deposit, array $read, ?string $error, ?int $revision = null): void
{
    $notes = $read['notes'] ?? [];
    $key = $read['song_key'] ?? null;
    if ($key !== null && !editor_valid_chord($key)) {
        $notes[] = t('Tonalité lue mais non reconnue : « %s ».', $key);
        $key = null;
    }
    $info = ['error' => $error, 'notes' => $notes];
    foreach (['title', 'author', 'tuning', 'rhythm', 'difficulty', 'fingerings'] as $name) {
        $info[$name] = $read[$name] ?? null;
    }
    // Titre et auteur saisis au dépôt : le fichier ne les remplace pas.
    // Sans indice dans le fichier : l'instrument de la partition à mettre à jour, sinon la guitare.
    $instrument = $read['instrument'] ?? null;
    if ($instrument === null && !empty($deposit['declared_update'])) {
        $target = review_target($deposit)['song'];
        $instrument = $target === null ? null : song_instrument($target);
    }
    $values = [
        $deposit['title'], $deposit['author'], $key, $read['capo'] ?? null, $read['tempo'] ?? null,
        $deposit['duration_seconds'], $read['lyrics'] ?? '', ($read['tablature'] ?? '') ?: null, instrument_name($instrument),
        json_encode($info, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), now(), (int)$deposit['id'],
    ];
    $st = db()->prepare('UPDATE partitions_deposit_drafts
                            SET title = ?, author = ?, song_key = ?, capo = ?, tempo = ?, duration_seconds = ?,
                                lyrics = ?, tablature = ?, instrument = ?, info = ?, analysed_at = ?,
                                edited_at = NULL, revision = revision + 1
                          WHERE deposit_id = ?' . ($revision !== null ? ' AND revision = ?' : ''));
    $st->execute($revision !== null ? [...$values, $revision] : $values);
    if ($st->rowCount() === 0 && $revision !== null) {
        throw new ReviewConflict(t('Ce brouillon a changé pendant la lecture des photos : rien n’a été remplacé. Rechargez la page.'));
    }
    if ($st->rowCount() === 0) {
        db()->prepare('INSERT INTO partitions_deposit_drafts
            (title, author, song_key, capo, tempo, duration_seconds, lyrics, tablature, instrument, info,
             analysed_at, deposit_id) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)')->execute($values);
    }
}

/** Brouillon d'un dépôt, créé s'il manque (dépôt antérieur à l'analyse automatique). */
function deposit_draft(array $deposit): array
{
    $st = db()->prepare('SELECT * FROM partitions_deposit_drafts WHERE deposit_id = ?');
    $st->execute([(int)$deposit['id']]);
    $draft = $st->fetch();
    if (!$draft) {
        draft_analyse($deposit);
        $st->execute([(int)$deposit['id']]);
        $draft = $st->fetch();
    }
    $draft['info'] = json_decode((string)$draft['info'], true) ?: [];
    return $draft;
}

function draft_delete(int $depositId): void
{
    db()->prepare('DELETE FROM partitions_deposit_drafts WHERE deposit_id = ?')->execute([$depositId]);
}

/** Champs du formulaire de relecture, en texte brut. */
function draft_values(array $draft): array
{
    return [
        'title' => (string)$draft['title'], 'author' => (string)$draft['author'],
        'song_key' => (string)$draft['song_key'], 'capo' => (string)$draft['capo'],
        'tempo' => (string)$draft['tempo'], 'duration' => $draft['duration_seconds'] === null
            ? '' : fmt_duration((int)$draft['duration_seconds']),
        'lyrics' => (string)$draft['lyrics'], 'tablature' => (string)$draft['tablature'],
        'instrument' => song_instrument($draft),
    ];
}

/** Contrôle la saisie. Retourne [champs prêts à écrire, erreur ou null]. */
function draft_fields(array $values): array
{
    $error = match (true) {
        $values['title'] === '' || $values['author'] === '' => t('Titre et auteur sont obligatoires.'),
        mb_strlen($values['title']) > 255 || mb_strlen($values['author']) > 255
            => t('Titre et auteur : 255 caractères au plus.'),
        // Taille des colonnes TEXT de la bibliothèque sous MySQL.
        strlen($values['lyrics']) > 65000 || strlen($values['tablature']) > 65000
            => t('Paroles ou tablature trop longues.'),
        !mb_check_encoding(implode('', $values), 'UTF-8') => t('Texte illisible.'),
        default => song_fields_error($values),
    };
    if ($error !== null) {
        return [[], $error];
    }
    $lyrics = str_replace(["\r\n", "\r"], "\n", $values['lyrics']);
    return [[
        'title' => $values['title'], 'author' => $values['author'],
        'song_key' => $values['song_key'] !== '' ? $values['song_key'] : null,
        'capo' => $values['capo'] !== '' ? (int)$values['capo'] : null,
        'tempo' => $values['tempo'] !== '' ? (int)$values['tempo'] : null,
        'duration_seconds' => parse_duration($values['duration']),
        // Suites collées ([C G]mot) séparées, comme à tout import.
        'lyrics' => editor_normalize_chord_sequences($lyrics)[0],
        'tablature' => trim($values['tablature']) !== ''
            ? str_replace(["\r\n", "\r"], "\n", $values['tablature']) : null,
        'instrument' => instrument_name($values['instrument']),
    ], null];
}

/** Enregistre le brouillon ; refuse si une autre page l'a modifié entre-temps. */
function draft_save(int $depositId, array $fields, int $revision): void
{
    $st = db()->prepare('UPDATE partitions_deposit_drafts
                            SET title = ?, author = ?, song_key = ?, capo = ?, tempo = ?, duration_seconds = ?,
                                lyrics = ?, tablature = ?, instrument = ?, edited_at = ?, revision = revision + 1
                          WHERE deposit_id = ? AND revision = ?');
    $st->execute([$fields['title'], $fields['author'], $fields['song_key'], $fields['capo'],
                  $fields['tempo'], $fields['duration_seconds'], $fields['lyrics'], $fields['tablature'],
                  $fields['instrument'], now(), $depositId, $revision]);
    if ($st->rowCount() !== 1) {
        throw new ReviewConflict(t('Ce brouillon a été modifié dans un autre onglet ou déjà traité : rien n’a été enregistré. Copiez vos corrections, puis rechargez la page.'));
    }
}

/**
 * Fiche du site à comparer : cible déclarée par le déposant, sinon première
 * fiche au titre similaire. Jamais une fiche privée d'un autre membre.
 *
 * @return array{song: ?array, declared: bool, notes: string[]}
 */
function review_target(array $deposit): array
{
    $notes = [];
    $owner = (int)$deposit['owner_id'];
    $visible = function (?string $uuid) use ($owner): ?array {
        $song = $uuid ? sync_song_payload($uuid) : null;
        return $song !== null && ($song['visibility'] === 'public' || $song['owner_member_id'] === $owner)
            ? $song : null;
    };
    if (!empty($deposit['declared_update'])) {
        $uuid = $deposit['update_of_song_uuid'];
        if (!$uuid && $deposit['update_of_deposit_id']) {
            $other = review_deposit((int)$deposit['update_of_deposit_id']);
            if ($other !== null && $other['status'] === 'a_relire') {
                $notes[] = t('Déclaré comme mise à jour d’un autre dépôt encore à relire, « %s » : traitez d’abord cet autre dépôt pour pouvoir les comparer.', $other['title']);
                return ['song' => null, 'declared' => true, 'notes' => $notes];
            }
            $uuid = $other['song_uuid'] ?? null;
        }
        $song = $visible($uuid);
        if ($song !== null) {
            return ['song' => $song, 'declared' => true, 'notes' => []];
        }
        $notes[] = t('La partition à mettre à jour n’est plus accessible : ce dépôt est traité comme une nouvelle partition.');
    }
    $song = null;
    $others = [];
    foreach (find_similar_partitions($deposit['title'], (int)$deposit['id'], $owner) as $similar) {
        $found = $song === null && $similar['origin'] === 'song' ? $visible($similar['uuid']) : null;
        if ($found !== null) {
            $song = $found;
        } else {
            $others[] = t('« %s »', $similar['title'])
                . ($similar['origin'] === 'song' ? '' : ' (' . t('dépôt à relire') . ')');
        }
    }
    if ($others !== []) {
        $notes[] = t('Autres partitions au titre similaire : %s.', implode(', ', $others));
    }
    return ['song' => $song, 'declared' => false, 'notes' => $notes];
}

/**
 * Adresse de la fiche issue d'un dépôt : UUID v5 fixe, le même que celui de
 * l'ancien espace de traitement. Un dépôt ne peut donc pas être publié deux fois.
 */
function deposit_song_uuid(int $depositId): string
{
    $namespace = hex2bin('6ba7b8119dad11d180b400c04fd430c8'); // espace de noms URL
    $h = substr(sha1($namespace . 'traitement-des-depots-partitions:deposit:' . $depositId), 0, 32);
    $h[12] = '5';
    $h[16] = dechex((hexdec($h[16]) & 0x3) | 0x8);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split($h, 4));
}

/** Clôt un dépôt encore à relire. À appeler dans la transaction de la décision. */
function deposit_close(array $deposit, string $status, ?string $reason = null): void
{
    $st = db()->prepare("UPDATE partitions_deposits SET status = ?, refusal_reason = ?, processed_at = ?
                          WHERE id = ? AND status = 'a_relire'");
    $st->execute([$status, $reason, now(), (int)$deposit['id']]);
    if ($st->rowCount() !== 1) {
        throw new ReviewConflict(t('Ce dépôt a déjà été traité ou annulé : rien n’a été changé.'));
    }
    draft_delete((int)$deposit['id']);
}

/**
 * Publie un brouillon relu, fichier déposé joint, en une transaction.
 * $replace null : nouvelle fiche, au nom du déposant et avec sa visibilité.
 * Sinon fiche affichée pendant la relecture ('uuid', 'revision') : contenu
 * remplacé, identité, propriétaire, visibilité, vidéo, annotations et sets
 * conservés, version d'avant gardée dans l'historique.
 * Retourne l'uuid de la fiche.
 */
function deposit_publish(array $user, array $deposit, array $fields, ?array $replace): string
{
    $full = config()['storage_dir'] . '/' . $deposit['storage_path'];
    $content = is_file($full) ? (string)file_get_contents($full) : '';
    if ($content === '') {
        throw new ReviewConflict(t('Le fichier déposé est introuvable sur le serveur : rien n’a été publié.'));
    }
    $files = [['filename' => basename($deposit['filename']), 'ext' => $deposit['file_type'],
               'content' => $content, 'hash' => hash('sha256', $content)]];
    return in_transaction(function () use ($user, $deposit, $fields, $replace, $files): string {
        deposit_close($deposit, 'integre');
        if ($replace !== null) {
            $uuid = $replace['uuid'];
            $st = db()->prepare('SELECT * FROM partitions_songs WHERE uuid = ? AND deleted_at IS NULL'
                . (is_sqlite() ? '' : ' FOR UPDATE'));
            $st->execute([$uuid]);
            $song = $st->fetch();
            if (!$song || !hash_equals(sync_song_payload($uuid)['revision'], $replace['revision'])) {
                throw new ReviewConflict(t('La fiche du site a changé depuis l’ouverture de cette page : rien n’a été remplacé. Comparez de nouveau avec la version actuelle ci-dessous.'));
            }
            snapshot_song_version($song, $user);
            apply_song_content($uuid, $fields + ['video_url' => $song['video_url']]);
            db()->prepare('UPDATE partitions_songs SET published_at = ? WHERE uuid = ?')->execute([now(), $uuid]);
        } else {
            $uuid = deposit_song_uuid((int)$deposit['id']);
            $st = db()->prepare('SELECT deleted_at FROM partitions_songs WHERE uuid = ?');
            $st->execute([$uuid]);
            $existing = $st->fetch();
            if ($existing && $existing['deleted_at'] === null) {
                throw new ReviewConflict(t('Une fiche a déjà été créée depuis ce dépôt : rien n’a été publié.'));
            }
            if ($existing) {
                $uuid = new_song_uuid(); // fiche supprimée depuis : son adresse n'est pas réutilisée
            }
            db()->prepare('INSERT INTO partitions_songs
                (uuid, title, author, song_key, capo, tempo, chords, lyrics, tablature,
                 instrument, content_hash, published_at, owner_member_id, visibility)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
                ->execute([$uuid, $fields['title'], $fields['author'], $fields['song_key'],
                    $fields['capo'], $fields['tempo'], editor_chords_list($fields['lyrics']),
                    $fields['lyrics'], $fields['tablature'], $fields['instrument'],
                    hash('sha256', json_encode($fields, JSON_UNESCAPED_UNICODE)), now(),
                    empty($deposit['owner_deleted_at']) ? (int)$deposit['owner_id'] : null,
                    $deposit['visibility'] === 'public' ? 'public' : 'private']);
            sync_set_song_duration($uuid, $fields['duration_seconds']);
        }
        sync_attach_files($uuid, $files);
        db()->prepare('UPDATE partitions_deposits SET song_uuid = ? WHERE id = ?')
            ->execute([$uuid, (int)$deposit['id']]);
        journal((int)$user['id'], $replace !== null ? 'song.deposit_replace' : 'song.deposit_create',
            'song', $uuid, ['title' => $fields['title'], 'deposit_id' => (int)$deposit['id']]);
        journal((int)$user['id'], 'deposit.integre', 'deposit', $deposit['id'], ['title' => $deposit['title']]);
        return $uuid;
    });
}

function deposit_refuse(array $user, array $deposit, string $reason): void
{
    in_transaction(function () use ($user, $deposit, $reason): void {
        deposit_close($deposit, 'refuse', $reason);
        journal((int)$user['id'], 'deposit.refuse', 'deposit', $deposit['id'], ['title' => $deposit['title']]);
    });
}

/** Prévient le déposant de la décision ; un échec d'envoi ne la remet pas en cause. */
function deposit_notify(array $user, array $deposit, bool $published, string $reason = ''): void
{
    if ((int)$deposit['owner_id'] === (int)$user['member_id']) {
        return; // l'administrateur traite son propre dépôt
    }
    $st = db()->prepare('SELECT email FROM partitions_users WHERE member_id = ? AND disabled_at IS NULL');
    $st->execute([(int)$deposit['owner_id']]);
    $email = $st->fetchColumn();
    if (!$email) {
        return;
    }
    try {
        in_language(member_language((int)$deposit['owner_id']), fn() => send_mail($email,
            $published ? t('Votre partition est en ligne') : t('Votre dépôt de partition'),
            $published
                ? t('« %s » a été relue et publiée dans la bibliothèque du groupe.', $deposit['title']) . "\n"
                : t("« %s » n'a pas été retenue.\nMotif : %s", $deposit['title'], $reason) . "\n"));
    } catch (Throwable $e) {
        error_log('E-mail de décision non envoyé : ' . $e->getMessage());
    }
}

/** Page de relecture d'un dépôt. $values : saisie à réafficher après une erreur. */
function review_page(array $user, array $deposit, ?array $values = null, ?string $error = null): void
{
    $id = (int)$deposit['id'];
    $draft = deposit_draft($deposit);
    $info = $draft['info'];
    $target = review_target($deposit);
    $song = $target['song'];
    // Après une erreur, garder la révision d'origine : un conflit reste un conflit.
    $revision = $values['revision'] ?? (int)$draft['revision'];
    $values ??= draft_values($draft);

    $notes = array_merge(isset($info['error']) ? [t($info['error'])] : [], $target['notes'], $info['notes'] ?? []);
    if (!empty($deposit['retrieved_at'])) {
        $notes[] = t('Ce dépôt a aussi été récupéré par Muse : ne prenez la décision qu’à un seul endroit.');
    }
    foreach (['title' => t('Titre lu dans le fichier'), 'author' => t('Auteur lu dans le fichier')] as $name => $label) {
        if (!empty($info[$name]) && similar_title_key($info[$name]) !== similar_title_key($deposit[$name])) {
            $notes[] = $label . t(' : ') . t('« %s »', $info[$name]) . '.';
        }
    }
    // Photos jamais lues et brouillon intact : la page les lit toute seule.
    $photos = $error === null && ($info['error'] ?? null) === PHOTO_TO_READ && $draft['edited_at'] === null
        ? deposit_photos_count($deposit) : 0;
    if ($photos > 0) {
        $notes = array_values(array_diff($notes, [t(PHOTO_TO_READ)]));
    }
    $extra = array_filter([
        t('Accordage') => $info['tuning'] ?? null, t('Rythme suggéré') => $info['rhythm'] ?? null,
        t('Difficulté') => empty($info['difficulty']) ? null : $info['difficulty'] . '/5',
        t('Doigtés') => implode(', ', array_map(fn($name, $frets) => "$name : $frets",
            array_keys($info['fingerings'] ?? []), $info['fingerings'] ?? [])),
        t('Variante de jeu demandée') => $deposit['config_label'], t('Commentaire du déposant') => $deposit['comments'],
    ]);
    $list = fn(array $items, string $class) => $items === [] ? ''
        : '<ul class="' . $class . '">' . implode('', array_map(fn($i) => '<li>' . $i . '</li>', $items)) . '</ul>';

    $input = fn(string $name, string $label, string $more = '') => '<label>' . $label . ' <input name="' . $name
        . '" value="' . e($values[$name]) . '"' . $more . '></label>';
    $file = '/deposits/' . $id . '/download';
    $original = $deposit['file_type'] === 'pdf'
        ? '<p><a class="button" href="/deposits/' . $id . '/original" target="_blank">' . t('Ouvrir l’original') . '</a></p>'
          . '<iframe class="review-original" src="/deposits/' . $id . '/original" title="' . t('Fichier déposé') . '"></iframe>'
        : '<p><a class="button" href="' . $file . '">' . t('Télécharger l’original (DOCX)') . '</a></p>'
          . '<p class="muted">' . t('Un document Word ne s’affiche pas dans le navigateur : ouvrez-le à côté de cette page.') . '</p>';

    $public = $deposit['visibility'] === 'public';
    $newLabel = $public ? t('visible de tout le groupe') : t('privée, visible de %s et de vous', $deposit['depositor']);
    $button = fn(string $action, string $label, string $confirm, string $class = '') =>
        '<button name="action" value="' . $action . '"' . ($class !== '' ? ' class="' . $class . '"' : '')
        . app_confirm_attr($confirm, 'onclick') . '>' . $label . '</button> ';
    $decisions = $song === null
        ? $button('create', t('Publier'), t('Publier cette partition ? Elle sera %s.', $newLabel), 'primary')
        : $button('replace', t('Remplacer la fiche du site'), t('Remplacer le contenu de la fiche ? La version actuelle reste dans l’historique.'), $target['declared'] ? 'primary' : '')
          . $button('create', t('Garder les deux'), t('Publier une deuxième partition ? Elle sera %s.', $newLabel));

    $restart = t('Relancer l’analyse ? Vos corrections du brouillon seront perdues.');
    // Téléphone : les deux décisions restent en bas de l'écran.
    $mobile = '<div class="pied app-only"><button type="button" class="non" data-feuille="refus">' . t('Refuser') . '</button>'
        . '<button type="button" class="primary" data-clic="#review-form [value=' . ($song === null ? 'create' : 'replace') . ']">'
        . ($song === null ? t('Publier') : t('Remplacer')) . '</button></div>'
        . '<dialog class="feuille app-only" id="refus" aria-labelledby="refus-titre"><h2 id="refus-titre">' . t('Refuser ce dépôt') . '</h2>'
        . '<form method="post" action="/deposits/' . $id . '/relecture">' . csrf_field()
        . '<label>' . t('Motif, visible par') . ' ' . e($deposit['depositor']) . ' <input name="reason" required maxlength="1000"></label>'
        . '<button name="action" value="refuse" class="danger-btn">' . t('Refuser le dépôt') . '</button></form></dialog>';

    layout(t('Relire « %s »', $deposit['title']), '<div class="review">'
        . '<p class="hors-app"><a href="/deposits">' . t('← Dépôts') . '</a></p><h1>' . e($deposit['title']) . ' — ' . e($deposit['author']) . '</h1>'
        . '<p><span class="badge' . ($public ? '' : ' badge-private') . '">' . ($public ? t('Publique') : t('Privée')) . '</span> '
        . ($song === null ? '' : '<span class="badge">' . ($target['declared'] ? t('Mise à jour déclarée') : t('Doublon probable')) . '</span> ')
        . '<span class="muted">' . t('Déposé par %s. Rien n’est publié sans votre décision.', e($deposit['depositor'])) . '</span></p>'
        . ($error !== null ? '<p class="flash" role="alert">' . e($error) . '</p>' : '')
        . ($photos === 0 ? '' : photo_reading_html($id, $photos))
        . ($notes === [] ? '' : '<h2>' . t('À vérifier') . '</h2>' . $list(array_map(e(...), $notes), 'note'))
        . ($extra === [] ? '' : '<h2>' . t('Autres informations') . '</h2><p class="muted">' . t('Sans champ dans ce brouillon : à reporter sur la fiche après publication si besoin.') . '</p>'
            . $list(array_map(fn($k, $v) => $k . t(' : ') . '<strong>' . e((string)$v) . '</strong>',
                array_keys($extra), $extra), 'review-extra'))
        . app_segments_html(['partie-brouillon' => t('Brouillon'), 'partie-original' => t('Original'),
            'partie-apercu' => $song === null ? t('Aperçu') : t('Comparer')], t('Partie du dépôt'))
        . '<div class="review-columns"><section id="partie-original" class="partie-cachee"><h2>' . t('Original') . '</h2>' . $original . '</section>'
        . '<section id="partie-brouillon"><h2>' . t('Brouillon') . '</h2><form method="post" id="review-form" action="/deposits/' . $id . '/relecture">' . csrf_field()
        . '<input type="hidden" name="revision" value="' . (int)$revision . '">'
        . ($song === null ? '' : '<input type="hidden" name="target_uuid" value="' . e($song['uuid']) . '">'
            . '<input type="hidden" name="target_revision" value="' . e($song['revision']) . '">')
        . '<div class="form-grid">' . $input('title', t('Titre'), ' required maxlength="255"')
        . $input('author', t('Auteur'), ' required maxlength="255"') . '</div><div class="edit-fields">'
        . '<label>' . t('Instrument') . ' <select name="instrument">' . instrument_options($values['instrument']) . '</select></label>'
        . $input('song_key', t('Tonalité'), ' placeholder="' . t('ex. G, Em') . '"')
        . $input('capo', 'Capo', ' inputmode="numeric" placeholder="' . t('vide = aucun') . '"')
        . $input('tempo', 'Tempo (bpm)', ' inputmode="numeric" placeholder="' . t('ex. 120') . '"')
        . $input('duration', t('Durée'), ' placeholder="m:ss"') . '</div>'
        . '<label>' . t('Paroles et accords') . ' ' . hint_html(t('Paroles et accords'),
            t('Chaque accord s’écrit entre crochets, collé à la lettre au-dessus de laquelle il tombe : [G]matin, hardco[D]re. Un titre de section commence par « ## ».'))
        . ' <textarea name="lyrics" class="review-text" rows="24" wrap="off" spellcheck="false">' . "\n"
        . e($values['lyrics']) . '</textarea></label>'
        . '<label>' . t('Tablature') . ' <textarea name="tablature" class="review-text" rows="'
        . ($values['tablature'] === '' ? 2 : 10) . '" wrap="off" spellcheck="false">' . "\n"
        . e($values['tablature']) . '</textarea></label>'
        . '<p class="actions"><button name="action" value="save">' . t('Enregistrer et voir l’aperçu') . '</button></p>'
        . '<h2 class="hors-app">' . t('Décision') . '</h2><p class="actions hors-app">' . $decisions . '</p></form>'
        . '<form method="post" class="hors-app" action="/deposits/' . $id . '/relecture"'
        . app_confirm_attr(t('Refuser ce dépôt ? Le déposant verra le motif.')) . '>' . csrf_field()
        . '<label>' . ($song === null ? t('Motif du refus') : t('Garder la fiche actuelle et refuser le dépôt : motif'))
        . ' <input name="reason" required maxlength="1000"></label>'
        . '<button name="action" value="refuse">' . t('Refuser') . '</button></form>'
        . '<form method="post" class="hors-app" action="/deposits/' . $id . '/relecture"'
        . app_confirm_attr($restart) . '>'
        . csrf_field() . '<button name="action" value="analyse">' . t('Relancer l’analyse du fichier') . '</button></form></section></div>'
        . '<div id="partie-apercu" class="partie-cachee' . ($song === null ? '' : ' review-columns') . '">'
        . '<section id="apercu"><h2>' . t('Aperçu du brouillon enregistré') . '</h2><div class="sheet">' . render_lyrics($draft['lyrics']) . '</div></section>'
        . ($song === null ? '' : '<section><h2>' . t('Fiche actuelle du site') . '</h2>' . review_differences($draft, $song)
            . '<div class="sheet">' . render_lyrics($song['lyrics']) . '</div></section>')
        . '</div>' . $mobile . '</div>', $user, ['titre' => t('Relire'), 'retour' => '/deposits', 'modale' => true,
            'actions' => app_menu_button('actions-relecture', t('Relecture'), [
                $song === null ? null : ['icone' => 'plus', 'nom' => t('Garder les deux'), 'sous' => t('Publier une deuxième partition'),
                    'clic' => '#review-form [value=create]'],
                ['icone' => 'horloge', 'nom' => t('Relancer l’analyse'), 'sous' => t('Les corrections du brouillon seront perdues'),
                 'post' => '/deposits/' . $id . '/relecture', 'champs' => ['action' => 'analyse'], 'confirm' => $restart],
                ['icone' => 'pdf', 'nom' => t('Télécharger l’original'), 'url' => $file],
            ])]);
}

/** Informations que le remplacement changerait, une ligne par champ. */
function review_differences(array $draft, array $song): string
{
    $rows = song_instrument($song) === song_instrument($draft) ? ''
        : '<li>' . t('Instrument : <strong>%s</strong> deviendrait <strong>%s</strong>', e(instrument_label(song_instrument($song))), e(instrument_label(song_instrument($draft)))) . '</li>';
    foreach (['title' => t('Titre'), 'author' => t('Auteur'), 'song_key' => t('Tonalité'), 'capo' => 'Capo',
              'tempo' => t('Tempo'), 'duration_seconds' => t('Durée')] as $name => $label) {
        $show = fn($v) => $v === null || $v === '' ? 'vide'
            : ($name === 'duration_seconds' ? fmt_duration((int)$v) : (string)$v);
        [$old, $new] = [$show($song[$name]), $show($draft[$name])];
        if ($old !== $new) {
            $rows .= '<li>' . $label . t(' : ') . t('<strong>%s</strong> deviendrait <strong>%s</strong>', e($old), e($new)) . '</li>';
        }
    }
    if (trim((string)$song['tablature']) !== trim((string)$draft['tablature'])) {
        $rows .= '<li>' . t('Tablature : <strong>%s</strong>', (trim((string)$draft['tablature']) === ''
            ? t('celle de la fiche serait effacée') : t('remplacée par celle du brouillon'))) . '</li>';
    }
    return '<p><a href="/songs/' . e($song['uuid']) . '" target="_blank">' . t('Ouvrir la fiche') . '</a></p>'
        . ($rows === '' ? '<p class="muted">' . t('Mêmes informations (titre, tonalité, tempo…).') . '</p>'
            : '<p>' . t('Si vous la remplacez :') . '</p><ul class="note">' . $rows . '</ul>');
}
