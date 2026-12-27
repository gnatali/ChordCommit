<?php
declare(strict_types=1);

// Routes : bibliothèque, création et fiche d'une partition. Inclus par public/index.php.

// ---------- Bibliothèque (lecture seule) ----------
if ($path === '/' ) {
    redirect(current_user() ? '/songs' : '/login');
}
if ($path === '/songs' && $method === 'GET') {
    $user = require_login();
    $q = trim($_GET['q'] ?? '');
    $year = $_GET['year'] ?? '';
    // Tris offerts (difficulté et rythme ne sont plus affichés côté groupe,
    // décision du 20/12/2026 ; les données restent synchronisées depuis Muse).
    $sorts = [
        'title_asc'     => 'Titre A → Z',
        'title_desc'    => 'Titre Z → A',
        'author_asc'    => 'Auteur A → Z',
        'year_desc'     => 'Année d’ajout : récent d’abord',
        'year_asc'      => 'Année d’ajout : ancien d’abord',
        'duration_asc'  => 'Durée : court d’abord',
        'duration_desc' => 'Durée : long d’abord',
    ];
    $sort = $_GET['sort'] ?? 'title_asc';
    if (!isset($sorts[$sort])) {
        $sort = 'title_asc';
    }
    $view = $_GET['view'] ?? 'all';
    if (!in_array($view, ['all', 'mine', 'public'], true)) {
        $view = 'all';
    }
    $instrument = $_GET['instrument'] ?? '';
    $instrument = is_string($instrument) && isset(INSTRUMENTS[$instrument]) ? $instrument : '';
    $texte = ($_GET['texte'] ?? '') === 'sans' ? 'sans' : '';
    $where = ['s.deleted_at IS NULL'];
    $params = [];
    if ($user['role'] !== 'admin') {
        $where[] = "(s.visibility = 'public' OR s.owner_member_id = ?)";
        $params[] = (int)$user['member_id'];
    }
    if ($view === 'mine') {
        $where[] = 's.owner_member_id = ?';
        $params[] = (int)$user['member_id'];
    } elseif ($view === 'public') {
        $where[] = "s.visibility = 'public'";
    }
    if ($q !== '') {
        $where[] = '(s.title LIKE ? OR s.author LIKE ?)';
        $params[] = "%$q%"; $params[] = "%$q%";
    }
    if ($instrument !== '') {
        $where[] = 's.instrument = ?';
        $params[] = $instrument;
    }
    if ($texte === 'sans') {
        // Ni paroles ni accords : champ absent, vide ou fait seulement de blancs
        // (TRIM ne retire que les espaces, en MySQL comme en SQLite).
        $where[] = "TRIM(REPLACE(REPLACE(REPLACE(COALESCE(s.lyrics, ''), ?, ''), ?, ''), ?, '')) = ''";
        array_push($params, "\r", "\n", "\t");
    }
    if ($year !== '') {
        $where[] = 'EXISTS (SELECT 1 FROM partitions_song_years y WHERE y.song_uuid = s.uuid AND y.year = ?)';
        $params[] = (int)$year;
    }
    $st = db()->prepare('SELECT s.uuid, s.title, s.author, s.visibility, s.owner_member_id, s.instrument,
                                  g.duration_seconds, g.added_year, m.display_name AS owner_name
                           FROM partitions_songs s
                           LEFT JOIN partitions_song_group g ON g.song_uuid = s.uuid
                           LEFT JOIN partitions_members m ON m.id = s.owner_member_id
                          WHERE ' . implode(' AND ', $where));
    $st->execute($params);
    $songs = $st->fetchAll();
    // Clés de tri calculées une seule fois par fiche, pas à chaque comparaison.
    $titleKeys = $authorKeys = [];
    foreach ($songs as $s) {
        $titleKeys[$s['uuid']] = song_title_sort_key($s['title']);
        if ($sort === 'author_asc') {
            $authorKeys[$s['uuid']] = song_title_sort_key($s['author'] ?? '');
        }
    }
    // Tri en PHP : accents/casse/articles gérés pareil en MySQL et SQLite,
    // valeurs absentes (année, durée) toujours en fin de liste.
    usort($songs, function ($a, $b) use ($sort, $titleKeys, $authorKeys) {
        $byTitle = $titleKeys[$a['uuid']] <=> $titleKeys[$b['uuid']];
        switch ($sort) {
            case 'title_desc':
                return -$byTitle;
            case 'author_asc':
                $byAuthor = $authorKeys[$a['uuid']] <=> $authorKeys[$b['uuid']];
                return $byAuthor !== 0 ? $byAuthor : $byTitle;
            case 'year_desc':
            case 'year_asc':
                $ya = $a['added_year'] !== null ? (int)$a['added_year'] : null;
                $yb = $b['added_year'] !== null ? (int)$b['added_year'] : null;
                if ($ya === null || $yb === null) {
                    return ($ya === null) <=> ($yb === null) ?: $byTitle;
                }
                return ($sort === 'year_desc' ? $yb <=> $ya : $ya <=> $yb) ?: $byTitle;
            case 'duration_asc':
            case 'duration_desc':
                $da = $a['duration_seconds'] !== null ? (int)$a['duration_seconds'] : null;
                $db = $b['duration_seconds'] !== null ? (int)$b['duration_seconds'] : null;
                if ($da === null || $db === null) {
                    return ($da === null) <=> ($db === null) ?: $byTitle;
                }
                return ($sort === 'duration_asc' ? $da <=> $db : $db <=> $da) ?: $byTitle;
            default:
                return $byTitle;
        }
    });
    // Ascenseur par lettre : tris titre A→Z, titre Z→A (lettres inversées)
    // et auteur (initiale de l'auteur, article écarté comme les titres).
    // Absent pour les tris année et durée. Ancres sur le premier élément
    // de chaque lettre dans l'ordre affiché.
    $alphaIndex = '';
    $letterOf = null;
    if ($songs !== [] && in_array($sort, ['title_asc', 'title_desc', 'author_asc'], true)) {
        $letterKeys = $sort === 'author_asc' ? $authorKeys : $titleKeys;
        $letterOf = fn($s) => sort_key_letter($letterKeys[$s['uuid']]);
        $anchors = [];
        foreach ($songs as $s) {
            $anchors[$letterOf($s)] = true;
        }
        $letters = $sort === 'title_desc'
            ? array_merge(array_reverse(range('A', 'Z')), ['#'])
            : array_merge(['#'], range('A', 'Z'));
        $links = '';
        foreach ($letters as $letter) {
            $id = $letter === '#' ? 'lettre-autre' : 'lettre-' . $letter;
            $links .= isset($anchors[$letter])
                ? '<a href="#' . $id . '" aria-label="Aller aux '
                  . ($sort === 'author_asc' ? 'auteurs' : 'titres') . ' en '
                  . ($letter === '#' ? 'chiffres et autres' : $letter) . '">' . $letter . '</a>'
                : '<span class="alpha-off" aria-hidden="true">' . $letter . '</span>';
        }
        $alphaIndex = '<nav class="alpha-index" aria-label="Aller à une lettre">' . $links . '</nav>';
    }
    $rows = '';
    $anchored = [];
    $currentYear = false; // false = pas encore d'en-tête (tri année)
    foreach ($songs as $s) {
        $header = '';
        if ($sort === 'year_desc' || $sort === 'year_asc') {
            $yearGroup = $s['added_year'] !== null ? (int)$s['added_year'] : null;
            if ($yearGroup !== $currentYear) {
                $currentYear = $yearGroup;
                $rows .= '<li class="year-group">' . ($yearGroup !== null ? $yearGroup : 'Sans année') . '</li>';
            }
        }
        $anchorAttr = '';
        $classes = 'song-row';
        if ($letterOf !== null) {
            $letter = $letterOf($s);
            if (!isset($anchored[$letter])) {
                $anchored[$letter] = true;
                $anchorAttr = ' id="' . ($letter === '#' ? 'lettre-autre' : 'lettre-' . $letter) . '"';
                $classes .= ' song-anchor';
                $header = '<li class="lettre app-only" aria-hidden="true">' . $letter . '</li>';
            }
        }
        // Ni tonalité ni tiret dans la liste (décision du 20/12/2026) :
        // auteur, durée et année seulement si renseignés.
        $meta = array_filter([
            trim($s['author'] ?? ''),
            $s['duration_seconds'] !== null ? fmt_duration((int)$s['duration_seconds']) : '',
            $s['added_year'] ? (string)(int)$s['added_year'] : '',
        ]);
        $rows .= $header . '<li' . $anchorAttr . ' class="' . $classes . '" data-cherche="'
               . e($s['title'] . ' ' . $s['author']) . '">'
               . '<a class="song-title" href="/songs/' . e($s['uuid']) . '">' . e($s['title']) . '</a> '
               . song_visibility_badge($s, $user) . instrument_badge_html($s)
               . ($meta !== [] ? ' <span class="song-meta muted">' . e(implode(' · ', $meta)) . '</span>' : '')
               . '<span class="s app-only">' . e(trim($s['author'] ?? '')) . '</span>'
               . '<span class="f app-only">' . ($s['duration_seconds'] !== null ? fmt_duration((int)$s['duration_seconds']) : '')
               . '</span></li>';
    }
    $sortOptions = implode('', array_map(
        fn($k, $label) => '<option value="' . $k . '"' . ($k === $sort ? ' selected' : '')
                        . '>' . e($label) . '</option>',
        array_keys($sorts), $sorts));
    // Téléphone : recherche en direct, puces et tri en feuille du bas.
    $link = function (array $change) use ($q, $year, $view, $sort, $instrument, $texte): string {
        $query = array_filter(array_merge(['q' => $q, 'year' => (string)$year, 'view' => $view, 'sort' => $sort, 'instrument' => $instrument, 'texte' => $texte], $change),
            fn($v, $k) => $v !== (['view' => 'all', 'sort' => 'title_asc'][$k] ?? ''), ARRAY_FILTER_USE_BOTH);
        return '/songs' . ($query !== [] ? '?' . http_build_query($query) : '');
    };
    $chips = '';
    foreach (['all' => 'Toutes', 'mine' => 'Mes partitions', 'public' => 'Publiques'] as $k => $label) {
        $chips .= '<a href="' . e($link(['view' => $k])) . '"' . ($k === $view ? ' aria-current="true"' : '') . '>' . $label . '</a>';
    }
    foreach (INSTRUMENTS as $k => $i) {
        $chips .= '<a href="' . e($link(['instrument' => $k === $instrument ? '' : $k])) . '"' . ($k === $instrument ? ' aria-current="true"' : '')
            . '>' . e($i['label']) . '</a>';
    }
    // Active, la puce passe en tête : en fin de rangée, elle serait hors de l'écran.
    $chips = $texte !== ''
        ? '<a href="' . e($link(['texte' => ''])) . '" aria-current="true">Sans texte</a>' . $chips
        : $chips . '<a href="' . e($link(['texte' => 'sans'])) . '">Sans texte</a>';
    foreach (['q' => $q !== '' ? '« ' . $q . ' »' : '', 'year' => $year !== '' ? 'Répertoire ' . $year : ''] as $k => $label) {
        $chips .= $label === '' ? '' : '<a href="' . e($link([$k => ''])) . '" aria-label="Retirer le filtre ' . e($label) . '">'
            . e($label) . app_icon('croix') . '</a>';
    }
    $mobileSearch = '<form method="get" action="/songs" class="ligne-cherche app-only" role="search">'
        . '<input type="hidden" name="view" value="' . $view . '"><input type="hidden" name="sort" value="' . $sort . '">'
        . ($instrument !== '' ? '<input type="hidden" name="instrument" value="' . $instrument . '">' : '')
        . ($texte !== '' ? '<input type="hidden" name="texte" value="sans">' : '')
        . '<label class="cherche">' . app_icon('loupe') . '<input type="search" name="q" placeholder="Titre ou auteur" aria-label="Rechercher"'
        // Liste déjà réduite par le serveur : la recherche repart de la liste entière, à l'envoi.
        . ($q === '' ? ' data-filtre="#partitions"' : '') . ' value="' . e($q) . '"></label>'
        . app_icon_button('tri', 'Trier', null, 'data-feuille="tri"') . '</form>'
        . app_sheet_html('tri', 'Trier par', array_map(fn($k, $label) => ['icone' => $k === $sort ? 'coche' : 'tri',
            'nom' => $label, 'url' => $link(['sort' => $k]), 'actif' => $k === $sort], array_keys($sorts), $sorts))
        . '<div class="puces app-only">' . $chips . '</div>';
    layout('Partitions', '<h1>Partitions</h1>' . $mobileSearch
        . '<p class="actions hors-app"><a class="button primary" href="/songs/new">'
        . 'Créer une partition sans fichier</a> '
        . hint_html('Créer une partition sans fichier',
            'Crée une fiche vide, privée par défaut, puis ouvre l’éditeur '
            . 'pour saisir les paroles et placer les accords mot à mot. '
            . 'Pour partir d’un PDF ou DOCX, utilisez plutôt les dépôts.')
        . ' <a class="button" href="/songs/trash">Corbeille</a></p>'
        . '<form method="get" action="/songs" class="hors-app filters' . ($alphaIndex !== '' ? ' filters-indexed' : '') . '">' 
        . '<input name="q" placeholder="Titre ou auteur" value="' . e($q) . '">'
        . '<input name="year" placeholder="Année" size="5" value="' . e($year) . '">'
        . '<label class="sort-label">Voir <select name="view" onchange="this.form.submit()">'
        . '<option value="all"' . ($view === 'all' ? ' selected' : '') . '>Toutes visibles</option>'
        . '<option value="mine"' . ($view === 'mine' ? ' selected' : '') . '>Mes partitions</option>'
        . '<option value="public"' . ($view === 'public' ? ' selected' : '') . '>Publiques</option>'
        . '</select></label>'
        . '<label class="sort-label">Instrument <select name="instrument" onchange="this.form.submit()">'
        . '<option value="">Tous</option>' . instrument_options($instrument) . '</select></label>'
        . '<label class="sort-label">Texte <select name="texte" onchange="this.form.submit()">'
        . '<option value="">Avec ou sans</option>'
        . '<option value="sans"' . ($texte !== '' ? ' selected' : '') . '>Sans texte</option></select></label>'
        . '<label class="sort-label">Trier <select name="sort" onchange="this.form.submit()">'
        . $sortOptions . '</select></label>'
        . '<button>Filtrer</button></form>'
        . $alphaIndex
        . '<ul id="partitions" class="songs' . ($alphaIndex !== '' ? ' songs-indexed' : '') . '">'
        . ($rows ?: '<li class="muted">' . ($texte !== '' ? 'Aucune partition sans texte ne correspond.'
            : 'Aucune partition pour le moment — créez-en une sans fichier ou déposez un PDF/DOCX !') . '</li>') . '</ul>'
        . app_add_song_html($user), $user, ['actions' => app_icon_button('jeter', 'Corbeille', '/songs/trash')]);
    exit;
}


// ---------- Création directe sans fichier déposé (23/12/2026) ----------
// Tout membre connecté crée sa fiche (propriétaire = créateur, en
// impersonation le musicien navigué), privée par défaut, puis éditeur B.
if ($path === '/songs/new') {
    $user = require_login();
    $values = ['title' => '', 'author' => '', 'song_key' => '', 'capo' => '',
               'tempo' => '', 'duration' => '', 'video_url' => '',
               'lyrics' => '', 'visibility' => 'private', 'instrument' => 'guitar'];
    $error = null;
    if ($method === 'POST') {
        csrf_check();
        foreach (array_keys($values) as $k) {
            $values[$k] = trim((string)($_POST[$k] ?? ''));
        }
        $values['lyrics'] = (string)($_POST['lyrics'] ?? '');
        $values['visibility'] = $values['visibility'] === 'public' ? 'public' : 'private';
        $values['instrument'] = instrument_name($values['instrument']);
        $capo = $tempo = $durationSeconds = null;
        if ($values['title'] === '' || $values['author'] === '') {
            $error = 'Titre et auteur sont obligatoires.';
        } else {
            $error = song_fields_error($values);
            $durationSeconds = parse_duration($values['duration']);
        }
        if ($error === null) {
            $capo = $values['capo'] !== '' ? (int)$values['capo'] : null;
            $tempo = $values['tempo'] !== '' ? (int)$values['tempo'] : null;
            // Doublon probable : avertissement non bloquant, comme au dépôt.
            $similars = find_similar_partitions($values['title'], null,
                (int)$user['member_id'], $user['role'] === 'admin');
            if ($similars !== [] && empty($_POST['confirm_similar'])) {
                $items = '';
                foreach ($similars as $sim) {
                    $items .= '<li>' . e($sim['title'])
                        . ($sim['author'] !== '' ? ' — ' . e($sim['author']) : '')
                        . ' <span class="muted">('
                        . ($sim['origin'] === 'song'
                            ? 'déjà dans la bibliothèque'
                            : 'dépôt en attente de relecture') . ')</span></li>';
                }
                $hidden = '';
                foreach ($values as $k => $v) {
                    $hidden .= '<input type="hidden" name="' . $k . '" value="' . e($v) . '">';
                }
                layout('Partition similaire détectée',
                    '<h1>Une partition similaire existe déjà</h1>'
                    . '<p>Vous créez « ' . e($values['title']) . ' » de '
                    . e($values['author']) . ' alors qu’une partition similaire existe :</p>'
                    . '<ul>' . $items . '</ul>'
                    . '<p>Ce n’est pas bloquant : créez quand même si c’est une autre version, '
                    . 'ou annulez et ouvrez la fiche existante depuis la liste.</p>'
                    . '<form method="post" action="/songs/new">' . csrf_field() . $hidden
                    . '<input type="hidden" name="confirm_similar" value="1">'
                    . '<button class="primary">Créer quand même et ouvrir l’éditeur</button></form>'
                    . '<p class="hors-app"><a href="/songs">Annuler</a></p>', $user,
                    ['titre' => 'Nouvelle partition', 'retour' => '/songs', 'modale' => true]);
                exit;
            }
            $uuid = new_song_uuid();
            $lyrics = trim($values['lyrics']) !== '' ? $values['lyrics'] : null;
            $hash = hash('sha256', json_encode([
                $values['title'], $values['author'], $values['song_key'],
                $capo, $tempo, $lyrics, $values['video_url'],
            ], JSON_UNESCAPED_UNICODE));
            db()->prepare('INSERT INTO partitions_songs
                (uuid, title, author, song_key, capo, tempo, difficulty, rhythm,
                 chords, lyrics, tablature, video_url, content_hash, published_at,
                 owner_member_id, visibility, instrument)
                VALUES (?,?,?,?,?,?,NULL,NULL,?,?,NULL,?,?,?,?,?,?)')
                ->execute([$uuid, $values['title'], $values['author'],
                    $values['song_key'] !== '' ? $values['song_key'] : null,
                    $capo, $tempo, editor_chords_list((string)$lyrics), $lyrics,
                    $values['video_url'] !== '' ? $values['video_url'] : null,
                    $hash, now(), (int)$user['member_id'], $values['visibility'], $values['instrument']]);
            if ($durationSeconds !== null) {
                db()->prepare('INSERT INTO partitions_song_group
                    (song_uuid, duration_seconds, comments, added_year, updated_at)
                    VALUES (?,?,NULL,NULL,?)')
                    ->execute([$uuid, $durationSeconds, now()]);
            }
            journal((int)$user['id'], 'song.create', 'song', $uuid,
                ['title' => $values['title'], 'author' => $values['author'],
                 'visibility' => $values['visibility'],
                 'owner_member_id' => (int)$user['member_id'],
                 'source' => 'sans_fichier']);
            flash('Partition créée'
                . ($values['visibility'] === 'private' ? ' en privé' : ' en public')
                . ' : placez les accords dans l’éditeur, puis enregistrez.');
            redirect('/songs/' . $uuid . '/edit');
        }
        http_response_code(422);
    }
    layout('Créer une partition', '<h1>Créer une partition sans fichier '
        . hint_html('Créer une partition sans fichier',
            'La fiche est créée tout de suite, privée par défaut et à votre nom, '
            . 'puis l’éditeur s’ouvre pour placer les accords mot à mot. '
            . 'Pour partir d’un PDF ou DOCX, passez par les dépôts : '
            . 'la partition sera relue avant publication.')
        . '</h1>'
        . ($error !== null ? '<p class="flash">' . e($error) . '</p>' : '')
        . '<form method="post" action="/songs/new">' . csrf_field()
        . '<div class="form-grid">'
        . '<label>Titre (obligatoire) <input name="title" required value="'
        . e($values['title']) . '"></label>'
        . '<label>Auteur (obligatoire) <input name="author" required value="'
        . e($values['author']) . '"></label></div>'
        . '<div class="edit-fields">'
        . '<label>Instrument <select name="instrument">' . instrument_options($values['instrument']) . '</select></label>'
        . '<label>Tonalité <input name="song_key" placeholder="ex. G, Em" value="'
        . e($values['song_key']) . '"></label>'
        . '<label>Capo <input name="capo" inputmode="numeric" placeholder="vide = aucun" value="'
        . e($values['capo']) . '"></label>'
        . '<label>Tempo (bpm) <input name="tempo" inputmode="numeric" placeholder="ex. 120" value="'
        . e($values['tempo']) . '"></label>'
        . '<label>Durée <input name="duration" placeholder="m:ss, ex. 3:30" value="'
        . e($values['duration']) . '"></label></div>'
        . '<div class="form-grid">'
        . '<label class="field-wide">Vidéo (adresse, optionnel) '
        . '<input name="video_url" placeholder="https://…" value="'
        . e($values['video_url']) . '"></label>'
        . '<label class="field-wide">Paroles (optionnel) '
        . hint_html('Paroles',
            'Collez ou tapez les paroles, une ligne par ligne ; '
            . 'les accords se placeront ensuite dans l’éditeur, mot à mot. '
            . 'Vous pouvez aussi laisser vide et tout saisir plus tard.')
        . ' <textarea name="lyrics" rows="8" '
        . 'placeholder="Une ligne de paroles par ligne…">'
        . e($values['lyrics']) . '</textarea></label></div>'
        . '<fieldset><legend>Visibilité '
        . hint_html('Visibilité',
            'Privée par défaut : seul vous (et l’administrateur) verrez la partition. '
            . 'Vous pourrez la rendre publique ensuite depuis sa fiche.')
        . '</legend><div class="choix">'
        . '<label class="check"><input type="radio" name="visibility" value="private"'
        . ($values['visibility'] === 'private' ? ' checked' : '') . '> Privée (moi seul)</label>'
        . '<label class="check"><input type="radio" name="visibility" value="public"'
        . ($values['visibility'] === 'public' ? ' checked' : '') . '> Publique (tout le groupe)</label>'
        . '</div></fieldset>'
        . '<div class="pied"><button class="primary">Créer et ouvrir l’éditeur</button></div></form>'
        . '<p class="hors-app"><a href="/songs">Retour à la liste</a></p>', $user,
        ['titre' => 'Nouvelle partition', 'retour' => '/songs', 'modale' => true, 'classe' => 'sans-h1']);
    exit;
}

if (preg_match('#^/songs/([0-9a-f-]{36})$#', $path, $m) && $method === 'GET') {
    $user = require_login();
    $song = song_or_404($m[1], $user);
    $st = db()->prepare('SELECT * FROM partitions_song_group WHERE song_uuid = ?');
    $st->execute([$song['uuid']]);
    $group = $st->fetch() ?: ['duration_seconds' => null, 'comments' => '', 'added_year' => null];
    $years = db()->prepare('SELECT year FROM partitions_song_years WHERE song_uuid = ? ORDER BY year');
    $years->execute([$song['uuid']]);
    $yearList = array_column($years->fetchAll(), 'year');
    $files = db()->prepare('SELECT * FROM partitions_song_files WHERE song_uuid = ?');
    $files->execute([$song['uuid']]);
    $fileLinks = '';
    foreach ($files->fetchAll() as $f) {
        $fileLinks .= '<li><a href="/files/' . (int)$f['id'] . '">' . e($f['filename']) . '</a></li>';
    }
    $members = db()->query('SELECT * FROM partitions_members WHERE deleted_at IS NULL AND active = 1 ORDER BY display_name')->fetchAll();
    $memberOptions = implode('', array_map(fn($mm) => '<option value="' . (int)$mm['id'] . '">' . e($mm['display_name']) . '</option>', $members));
    $variantOptions = variant_member_options($members, member_variants_map());
    // Annotations actuelles
    $cfgRows = '';
    $q = db()->prepare('SELECT m.id AS member_id, m.display_name, m.avatar_path, m.avatar_updated_at, m.avatar_initials, m.avatar_color, o.label, o.color FROM partitions_song_member_configs c
                          JOIN partitions_members m ON m.id = c.member_id
                          JOIN partitions_config_options o ON o.id = c.config_option_id WHERE c.song_uuid = ?');
    $q->execute([$song['uuid']]);
    foreach ($q->fetchAll() as $r) {
        $cfgRows .= '<span class="badge badge-member' . variant_text_class($r['color']) . '" style="background:' . e($r['color'] ?: '#444') . '">'
                  . avatar_html($r) . e($r['display_name'] . ' : ' . $r['label']) . '</span> ';
    }
    $transpose = (int)($_GET['transpose'] ?? 0);
    // Autre instrument que celui de la partition : accords qui s'entendent, sans capo.
    $instrument = shown_instrument((int)$user['member_id'], $song);
    $adapted = $instrument !== song_instrument($song);
    $shift = $transpose + ($adapted ? (int)$song['capo'] : 0);
    $shownLyrics = transpose_lyrics($song['lyrics'] ?? '', $shift, $song['song_key']);
    $pdfUrl = '/songs/' . $song['uuid'] . '/pdf' . ($adapted ? '?instrument=' . $instrument : '');
    $isPrivate = ($song['visibility'] ?? 'public') === 'private';
    $canToggle = $user['role'] === 'admin'
        || (int)($song['owner_member_id'] ?? 0) === (int)$user['member_id'];
    $visibilityBox = '';
    if ($canToggle) {
        $visibilityBox = '<section class="annot-section en-dernier"><h3>Visibilité '
            . hint_html('Visibilité',
                'Une partition privée n’est visible que par son propriétaire '
                . 'et l’administrateur ; une partition publique est visible '
                . 'par tout le groupe.')
            . '</h3>'
            . '<p>' . ($isPrivate
                ? 'Partition <strong>privée</strong> : visible par '
                  . ((int)($song['owner_member_id'] ?? 0) === (int)$user['member_id']
                      ? 'vous seul' : e($song['owner_name'] ?? 'son propriétaire'))
                  . ' et l’administrateur.'
                : 'Partition <strong>publique</strong> : visible par tout le groupe.') . '</p>'
            . '<form method="post" action="/songs/' . e($song['uuid']) . '/visibility"'
            . app_confirm_attr($isPrivate ? 'Rendre cette partition publique pour tout le groupe ?'
                : 'Rendre cette partition privée ? Les autres membres ne la verront plus.') . '>' . csrf_field()
            . '<input type="hidden" name="visibility" value="' . ($isPrivate ? 'public' : 'private') . '">'
            . '<button>' . ($isPrivate ? 'Rendre publique' : 'Rendre privée') . '</button></form></section>';
    }
    $body = '<h1>' . e($song['title']) . '</h1><p class="muted">' . e($song['author'] ?? '') . '</p>'
        . '<p>' . song_visibility_badge($song, $user) . instrument_badge_html($song)
        . ($song['song_key'] ? '<span class="badge" data-transpose>Tonalité ' . e(transpose_chord($song['song_key'], $shift, $song['song_key'])) . '</span> ' : '')
        . ($song['capo'] !== null && !$adapted ? '<span class="badge">Capo ' . (int)$song['capo'] . '</span> ' : '')
        . ($song['tempo'] ? '<span class="badge">' . (int)$song['tempo'] . ' bpm</span> ' : '')
        . ($group['duration_seconds'] !== null ? '<span class="badge">Durée ' . fmt_duration((int)$group['duration_seconds']) . '</span>' : '') . '</p>'
        . '<p class="actions hors-app"><a class="button primary" href="/songs/' . e($song['uuid']) . '/play">Jouer (plein écran)</a> '
        . (empty($user['impersonating']) ? '<a class="button" href="/songs/' . e($song['uuid']) . '/play#repeter">✎ Répéter</a> ' : '')
        . '<a class="button" href="' . e($pdfUrl) . '">Export PDF</a>'
        . ($canToggle
            ? ' <a class="button" href="/songs/' . e($song['uuid']) . '/edit">Éditer</a>'
              . ' <a class="button" href="/songs/' . e($song['uuid']) . '/versions">Historique</a>'
              . ' <a class="button" href="/songs/' . e($song['uuid']) . '/trash">Supprimer</a>'
            : '')
        . ($song['video_url'] ? ' <a class="button" href="' . e($song['video_url']) . '" target="_blank" rel="noopener">Vidéo</a>' : '')
        . '</p>'
        . app_segments_html(['partie-morceau' => 'Partition', 'partie-groupe' => 'Dans le groupe'], 'Partie de la fiche')
        . '<div id="partie-morceau">'
        . '<form method="get" class="transpose hors-app"><label for="transpose">Transposer</label>'
        . '<input id="transpose" type="number" name="transpose" value="' . $transpose . '" min="-11" max="11">'
        . '<button>Appliquer</button></form>'
        . '<div data-transpose>'
        . '<div class="pas app-only"><span>Transposer</span>'
        . '<a href="?transpose=' . max(-11, $transpose - 1) . '" aria-label="Un demi-ton plus bas">−</a>'
        . '<b aria-live="polite">' . ($transpose > 0 ? '+' : '') . $transpose . '</b>'
        . '<a href="?transpose=' . min(11, $transpose + 1) . '" aria-label="Un demi-ton plus haut">+</a></div>'
        . instrument_switch_html($song, $instrument, $transpose)
        . chords_box_html($shownLyrics, $song['uuid'], false, false, $shift, instrument: $instrument)
        . '<div class="sheet">' . render_lyrics($shownLyrics) . '</div></div>'
        . ($song['tablature'] ? '<h2>Tablature' . ($adapted ? ' pour ' . e(mb_strtolower(INSTRUMENTS[song_instrument($song)]['label'])) : '') . '</h2><pre>' . e($song['tablature']) . '</pre>' : '')
        . ($fileLinks ? '<h2>Fichiers joints</h2><ul>' . $fileLinks . '</ul>' : '')
        . '</div><div id="partie-groupe" class="partie-cachee">'
        . ($canToggle
            ? '<section class="annot-section collapsible-block en-dernier">'
              . '<div class="block-head"><h3>Mettre à jour depuis un fichier</h3>'
              . hint_html('Mettre à jour depuis un fichier',
                  'Chargez un PDF ou DOCX : il part en dépôt, déclaré comme mise à jour '
                  . 'de cette partition, et sera relu avant tout remplacement. '
                  . 'Rien ne change sur cette fiche tant que la relecture n’a pas abouti ; '
                  . 'le suivi se fait dans la page Dépôts. Propriétaire, visibilité, '
                  . 'annotations et présence dans les sets seront conservés.')
              . '<button type="button" class="block-toggle" aria-expanded="false"'
              . ' aria-controls="champs-maj-fichier">'
              . '<span class="toggle-word">Déplier</span>'
              . '<span class="chev" aria-hidden="true">▾</span></button></div>'
              . '<div class="annot-current"><strong>Actuellement enregistré :</strong>'
              . '<p>Le contenu ci-dessus reste en place jusqu’à la relecture du fichier déposé.</p></div>'
              . '<div class="collapsible-fields" id="champs-maj-fichier" hidden>'
              . '<form method="post" action="/songs/' . e($song['uuid']) . '/update-deposit"'
              . ' enctype="multipart/form-data">' . csrf_field()
              . '<div class="form-grid">'
              . '<label class="field-wide">Fichier PDF ou DOCX '
              . '<input type="file" name="file" accept=".pdf,.docx" required></label>'
              . '<label class="field-wide">Commentaires (optionnel) '
              . '<textarea name="comments" rows="2"></textarea></label></div>'
              . '<p>Ce fichier sera déposé comme <strong>mise à jour de « '
              . e($song['title']) . ' »</strong> et relu avant remplacement : '
              . 'aucun changement immédiat sur cette fiche.</p>'
              . '<button class="primary">Déposer pour relecture</button></form></div></section>'
            : '')
        . $visibilityBox
        . '<h2 class="hors-app">Annotations du groupe '
        . hint_html('Annotations du groupe',
            ($isPrivate
                ? 'Partition privée : ces informations ne sont visibles que par son propriétaire et l’administrateur.'
                : 'Ces informations sont partagées par tout le groupe et modifiables par chaque membre.')
            . ' Elles ne changent pas la partition elle-même (paroles et accords s’éditent '
            . 'par le bouton « Éditer », réservé au propriétaire et à l’administrateur).')
        . '</h2>'

        // --- Section 1 : le morceau dans le groupe ---
        . '<section class="annot-section collapsible-block">'
        . '<div class="block-head"><h3>Le morceau dans le groupe</h3>'
        . hint_html('Le morceau dans le groupe',
            'Durée, notes et années du morceau. La durée sert au total des sets, '
            . 'les années au tri et au filtre de la liste des partitions.')
        . '<button type="button" class="block-toggle" aria-expanded="false"'
        . ' aria-controls="champs-morceau-groupe">'
        . '<span class="toggle-word">Déplier</span>'
        . '<span class="chev" aria-hidden="true">▾</span></button></div>'
        . '<div class="annot-current"><strong>Actuellement enregistré :</strong><ul>'
        . '<li>Durée de référence : ' . ($group['duration_seconds'] !== null
            ? e(fmt_duration((int)$group['duration_seconds'])) : '<span class="muted">non renseignée</span>') . '</li>'
        . '<li>Année d’ajout : ' . (!empty($group['added_year'])
            ? e((string)(int)$group['added_year']) : '<span class="muted">non renseignée</span>') . '</li>'
        . '<li>Années de répertoire : ' . ($yearList !== []
            ? e(implode(', ', $yearList)) : '<span class="muted">aucune</span>') . '</li>'
        . '<li>Commentaires : ' . (!empty($group['comments'])
            ? nl2br(e($group['comments'])) : '<span class="muted">aucun</span>') . '</li>'
        . '</ul></div>'
        . '<div class="collapsible-fields" id="champs-morceau-groupe" hidden>'
        . '<form method="post" action="/songs/' . e($song['uuid']) . '/annotations">' . csrf_field()
        . edit_merge_html(edit_base(annotation_values($song['uuid'])))
        . '<div class="form-grid">'
        . '<label class="field-wide">Durée de référence '
        . hint_html('Durée de référence',
            'Durée habituelle du morceau, utilisée pour calculer la durée totale d’un set. '
            . 'Elle peut être ajustée dans chaque set.')
        . ' <input name="duration" placeholder="m:ss, ex. 3:30" value="'
        . ($group['duration_seconds'] !== null ? fmt_duration((int)$group['duration_seconds']) : '') . '"></label>'
        . '</div><div class="form-grid">'
        . '<label>Année d’ajout '
        . hint_html('Année d’ajout',
            'Année où le groupe a commencé à jouer ce morceau. '
            . 'Elle s’affiche dans la liste et sert au tri par année.')
        . ' <input name="added_year" size="5" inputmode="numeric" placeholder="ex. 2026" value="'
        . e((string)($group['added_year'] ?? '')) . '"></label>'
        . '<label>Années de répertoire '
        . hint_html('Années de répertoire',
            'Années où le morceau était au répertoire, séparées par des virgules. '
            . 'Elles servent au filtre par année de la liste.')
        . ' <input name="years" placeholder="ex. 2024, 2025" value="'
        . e(implode(', ', $yearList)) . '"></label>'
        . '</div><div class="form-grid">'
        . '<label class="field-wide">Commentaires du groupe '
        . hint_html('Commentaires du groupe',
            'Notes partagées, visibles par tous les membres sur cette fiche.')
        . ' <textarea name="comments" rows="2" '
        . 'placeholder="ex. Intro à la guitare seule, finir en douceur…">' . e($group['comments'] ?? '') . '</textarea></label>'
        . '</div>'
        . '<button class="primary">Enregistrer les annotations du morceau</button></form></div></section>'

        // --- Section 2 : qui joue quoi ---
        . '<section class="annot-section collapsible-block">'
        . '<div class="block-head"><h3>Qui joue quoi sur ce morceau</h3>'
        . hint_html('Qui joue quoi sur ce morceau',
            'La façon habituelle de jouer de chaque membre, percussion comprise : '
            . 'une seule variante par membre, choisie parmi celles cochées dans son profil. '
            . 'Ces réglages s’affichent sur la fiche, dans les sets et en mode Jouer ; '
            . 'dans un set, on peut les changer pour un concert sans toucher à l’habitude.')
        . '<button type="button" class="block-toggle" aria-expanded="false"'
        . ' aria-controls="champs-qui-joue-quoi">'
        . '<span class="toggle-word">Déplier</span>'
        . '<span class="chev" aria-hidden="true">▾</span></button></div>'
        . '<div class="annot-current"><strong>Actuellement enregistré :</strong>'
        . '<p>Variantes : ' . ($cfgRows !== '' ? $cfgRows : '<span class="muted">aucune pour le moment</span>') . '</p></div>'
        . '<div class="collapsible-fields" id="champs-qui-joue-quoi" hidden>'
        . '<h4>Variante d’un membre</h4>'
        . '<form method="post" action="/songs/' . e($song['uuid']) . '/config" id="config-form">' . csrf_field()
        . '<div class="form-grid">'
        . '<label>Membre concerné '
        . hint_html('Membre concerné',
            'Le membre dont on définit la façon de jouer sur ce morceau.')
        . ' <select name="member_id" id="config-member">' . $memberOptions . '</select></label>'
        . '<label>Variante habituelle sur ce morceau '
        . hint_html('Variante habituelle sur ce morceau',
            'Sa façon habituelle de jouer ce morceau, parmi les variantes cochées dans son profil '
            . '— Normal, Slide, 12 Cordes, Cajon… Une seule par membre ; elle pourra être changée '
            . 'dans un set pour un concert précis. « Aucune » retire la variante.')
        . ' <select name="config_option_id" id="config-variant">' . $variantOptions . '</select></label></div>'
        . '<p class="muted" id="config-none" hidden>Aucune variante cochée pour ce membre : '
        . 'cochez-en dans son profil ou sa fiche admin.</p>'
        . '<button class="primary" id="config-submit">Définir la variante du membre choisi</button></form>'
        . '<script>(function(){var m=document.getElementById("config-member"),'
        . 'v=document.getElementById("config-variant"),b=document.getElementById("config-submit"),'
        . 'n=document.getElementById("config-none");'
        . 'function maj(){if(!m||!v)return;var mid=m.value,first=null,count=0;'
        . 'Array.prototype.forEach.call(v.options,function(o){'
        . 'var show=!o.dataset.memberId||o.dataset.memberId===mid;'
        . 'o.hidden=!show;o.disabled=!show;'
        . 'if(show&&o.dataset.memberId){count++;if(!first)first=o;}});'
        . 'if(v.selectedOptions.length&&v.selectedOptions[0].disabled)v.value="";'
        . 'if(n)n.hidden=count>0;'
        . 'if(b&&m.selectedIndex>=0)b.textContent="Définir la variante de "+m.options[m.selectedIndex].text;}'
        . 'if(m){m.addEventListener("change",maj);maj();}})();</script>'
        . '</div></section></div>'
        . '<div class="pied app-only">'
        . (empty($user['impersonating']) ? '<a class="button" href="/songs/' . e($song['uuid']) . '/play#repeter">' . app_icon('crayon') . 'Répéter</a>' : '')
        . '<a class="button primary" href="/songs/' . e($song['uuid']) . '/play">'
        . app_icon('joue') . 'Jouer</a></div>';
    $url = '/songs/' . $song['uuid'];
    layout($song['title'], $body, $user, ['retour' => '/songs', 'actions' =>
        ($canToggle ? app_icon_button('crayon', 'Éditer', $url . '/edit') : '')
        . app_menu_button('actions-fiche', $song['title'], [
            ['icone' => 'pdf', 'nom' => 'Exporter en PDF', 'url' => $pdfUrl],
            $song['video_url'] ? ['icone' => 'joue', 'nom' => 'Voir la vidéo', 'url' => $song['video_url'], 'externe' => true] : null,
            $canToggle ? ['icone' => 'horloge', 'nom' => 'Historique', 'sous' => 'Revenir à une version d’avant', 'url' => $url . '/versions'] : null,
            $canToggle ? ['icone' => 'jeter', 'nom' => 'Mettre à la corbeille', 'url' => $url . '/trash', 'danger' => true] : null,
        ])]);
    exit;
}


// Mise à jour par fichier depuis la fiche : dépôt via un autre chemin,
// déclaré mise à jour de cette partition. Propriétaire/admin seulement,
// comme l'édition du contenu ; relecture avant tout remplacement.
if (preg_match('#^/songs/([0-9a-f-]{36})/update-deposit$#', $path, $m) && $method === 'POST') {
    $user = require_login();
    csrf_check();
    $song = song_or_404($m[1], $user);
    if (!can_edit_song($song, $user)) {
        http_response_code(403);
        exit('Mise à jour par fichier réservée au propriétaire et à l’administrateur.');
    }
    if (empty($_FILES['file']['tmp_name'])) {
        flash('Choisissez un fichier PDF ou DOCX à déposer.');
        redirect('/songs/' . $song['uuid']);
    }
    $file = $_FILES['file'];
    [$ext, $uploadError] = validate_partition_upload($file);
    if ($uploadError !== null) {
        flash($uploadError);
        redirect('/songs/' . $song['uuid']);
    }
    $dir = config()['storage_dir'] . '/deposits';
    if (!is_dir($dir)) {
        mkdir($dir, 0775, true);
    }
    $stored = bin2hex(random_bytes(16)) . '.' . $ext;
    if (!move_uploaded_file($file['tmp_name'], $dir . '/' . $stored)) {
        flash('Échec de l’enregistrement du fichier.');
        redirect('/songs/' . $song['uuid']);
    }
    finalize_deposit($user, [
        'filename' => basename($file['name']), 'ext' => $ext,
        'size' => (int)$file['size'],
        'title' => $song['title'], 'author' => $song['author'] ?? '',
        'duration_seconds' => song_group_duration($song['uuid']),
        'comments' => trim($_POST['comments'] ?? ''),
        'config_label' => '',
        // Visibilité/propriétaire conservés au remplacement ; le dépôt
        // porte la visibilité actuelle de la fiche.
        'visibility' => ($song['visibility'] ?? 'public') === 'public' ? 'public' : 'private',
        'stored_path' => 'deposits/' . $stored,
    ], ['uuid' => $song['uuid'], 'deposit_id' => null, 'title' => $song['title']]);
    flash('Fichier déposé comme mise à jour de « ' . $song['title']
        . ' » : rien n’a changé sur la fiche, relecture avant remplacement. '
        . 'Suivi dans cette page Dépôts.');
    redirect('/deposits');
}

if (preg_match('#^/songs/([0-9a-f-]{36})/(annotations|config)$#', $path, $m) && $method === 'POST') {
    $user = require_login();
    csrf_check();
    $song = song_or_404($m[1], $user);
    if ($m[2] === 'annotations') {
        $mine = [];
        foreach (['duration', 'added_year', 'years', 'comments'] as $field) {
            $mine[$field] = is_string($_POST[$field] ?? null) ? trim($_POST[$field]) : '';
        }
        $duration = null;
        $merge = in_transaction(function () use ($song, $mine, &$duration): array {
            lock_song($song['uuid']);
            $merge = edit_merge($mine, annotation_values($song['uuid']), $_POST);
            if ($merge['conflicts'] !== []) {
                return $merge;
            }
            $values = $merge['values'];
            $duration = parse_duration($values['duration']);
            $upsert = is_sqlite()
                ? 'INSERT INTO partitions_song_group (song_uuid, duration_seconds, comments, added_year, updated_at)
                   VALUES (?,?,?,?,?) ON CONFLICT(song_uuid) DO UPDATE SET duration_seconds=excluded.duration_seconds,
                   comments=excluded.comments, added_year=excluded.added_year, updated_at=excluded.updated_at'
                : 'INSERT INTO partitions_song_group (song_uuid, duration_seconds, comments, added_year, updated_at)
                   VALUES (?,?,?,?,?) ON DUPLICATE KEY UPDATE duration_seconds=VALUES(duration_seconds),
                   comments=VALUES(comments), added_year=VALUES(added_year), updated_at=VALUES(updated_at)';
            db()->prepare($upsert)->execute([$song['uuid'], $duration, $values['comments'],
                $values['added_year'] !== '' ? (int)$values['added_year'] : null, now()]);
            preg_match_all('/(?<!\d)\d{4}(?!\d)/', $values['years'], $years);
            db()->prepare('DELETE FROM partitions_song_years WHERE song_uuid = ?')->execute([$song['uuid']]);
            foreach (array_unique($years[0]) as $y) {
                db()->prepare('INSERT INTO partitions_song_years (song_uuid, year) VALUES (?,?)')
                    ->execute([$song['uuid'], (int)$y]);
            }
            return $merge;
        });
        if ($merge['conflicts'] !== []) {
            // Même annotation changée des deux côtés : la personne choisit.
            http_response_code(409);
            $hidden = '';
            foreach ($merge['values'] as $field => $value) {
                $hidden .= '<input type="hidden" name="' . $field . '" value="' . e($value) . '">';
            }
            layout('Annotations de ' . $song['title'], '<h1>Annotations : ' . e($song['title']) . '</h1>'
                . '<form method="post" action="/songs/' . e($song['uuid']) . '/annotations">' . csrf_field() . $hidden
                . edit_merge_html($merge['base'], $merge['conflicts'], $merge['values'])
                . '<p class="actions"><button class="primary">Enregistrer</button> '
                . '<a class="button" href="/songs/' . e($song['uuid']) . '">Annuler</a></p></form>', $user,
                ['retour' => '/songs/' . $song['uuid'], 'modale' => true]);
            exit;
        }
        journal((int)$user['id'], 'annotation.update', 'song', $song['uuid'],
            ['duration' => $duration, 'title' => $song['title']]);
    } else {
        $memberId = (int)($_POST['member_id'] ?? 0);
        $optionId = (int)($_POST['config_option_id'] ?? 0);
        $st = db()->prepare('SELECT id, display_name FROM partitions_members
                              WHERE id = ? AND deleted_at IS NULL AND active = 1');
        $st->execute([$memberId]);
        $member = $st->fetch();
        if (!$member) {
            flash('Membre introuvable.');
            redirect('/songs/' . $song['uuid']);
        }
        if ($optionId === 0) {
            db()->prepare('DELETE FROM partitions_song_member_configs WHERE song_uuid = ? AND member_id = ?')
                ->execute([$song['uuid'], $memberId]);
            journal((int)$user['id'], 'annotation.variant', 'song', $song['uuid'],
                ['member_id' => $memberId, 'label' => null]);
        } elseif (!member_has_variant($memberId, $optionId)) {
            flash('Variante non cochée pour ' . $member['display_name']
                . ' : cochez-la d’abord dans son profil ou sa fiche admin.');
            redirect('/songs/' . $song['uuid']);
        } else {
            $upsert = is_sqlite()
                ? 'INSERT INTO partitions_song_member_configs (song_uuid, member_id, config_option_id) VALUES (?,?,?)
                   ON CONFLICT(song_uuid, member_id) DO UPDATE SET config_option_id=excluded.config_option_id'
                : 'INSERT INTO partitions_song_member_configs (song_uuid, member_id, config_option_id) VALUES (?,?,?)
                   ON DUPLICATE KEY UPDATE config_option_id=VALUES(config_option_id)';
            db()->prepare($upsert)->execute([$song['uuid'], $memberId, $optionId]);
            $st = db()->prepare('SELECT label FROM partitions_config_options WHERE id = ?');
            $st->execute([$optionId]);
            journal((int)$user['id'], 'annotation.variant', 'song', $song['uuid'],
                ['member_id' => $memberId, 'label' => $st->fetchColumn()]);
        }
    }
    flash('Annotations enregistrées.');
    redirect('/songs/' . $song['uuid']);
}

if (preg_match('#^/songs/([0-9a-f-]{36})/visibility$#', $path, $m) && $method === 'POST') {
    $user = require_login();
    csrf_check();
    $song = song_or_404($m[1], $user);
    if ($user['role'] !== 'admin'
        && (int)($song['owner_member_id'] ?? 0) !== (int)$user['member_id']) {
        http_response_code(403);
        exit('Seul le propriétaire ou l’administrateur peut changer la visibilité.');
    }
    $target = ($_POST['visibility'] ?? '') === 'private' ? 'private' : 'public';
    if ($target === ($song['visibility'] ?? 'public')) {
        redirect('/songs/' . $song['uuid']);
    }
    if ($target === 'private') {
        // Interdit si présente dans un set partagé (décision 21/12/2026).
        $st = db()->prepare("SELECT DISTINCT st.name FROM partitions_set_items i
                               JOIN partitions_sets st ON st.id = i.set_id
                              WHERE i.song_uuid = ? AND st.visibility = 'shared'
                                AND st.deleted_at IS NULL ORDER BY st.name");
        $st->execute([$song['uuid']]);
        $sharedSets = array_column($st->fetchAll(), 'name');
        if ($sharedSets !== []) {
            flash('Impossible de rendre cette partition privée : elle est dans le(s) set(s) partagé(s) « '
                . implode(' », « ', $sharedSets) . ' ». Retirez-la d’abord de ces sets.');
            redirect('/songs/' . $song['uuid']);
        }
    } else {
        // Privé -> public : avertissement si un similaire public existe.
        $similars = array_filter(
            find_similar_partitions($song['title'], null, (int)$user['member_id'], $user['role'] === 'admin'),
            fn($x) => $x['origin'] === 'song' && $x['uuid'] !== $song['uuid']);
        if ($similars !== [] && empty($_POST['confirm_similar'])) {
            $items = '';
            foreach ($similars as $x) {
                $items .= '<li>' . e($x['title'])
                    . ($x['author'] !== '' ? ' — ' . e($x['author']) : '') . '</li>';
            }
            layout('Partition similaire déjà publique',
                '<h1>Une partition similaire existe déjà</h1>'
                . '<p>Rendre « ' . e($song['title']) . ' » publique alors qu’une partition '
                . 'similaire est déjà visible du groupe :</p><ul>' . $items . '</ul>'
                . '<form method="post" action="/songs/' . e($song['uuid']) . '/visibility">'
                . csrf_field()
                . '<input type="hidden" name="visibility" value="public">'
                . '<input type="hidden" name="confirm_similar" value="1">'
                . '<button class="primary">Rendre publique quand même</button></form>'
                . '<p class="hors-app"><a href="/songs/' . e($song['uuid']) . '">Annuler</a></p>', $user,
                ['titre' => 'Rendre publique', 'retour' => '/songs/' . $song['uuid'], 'modale' => true]);
            exit;
        }
    }
    db()->prepare('UPDATE partitions_songs SET visibility = ? WHERE uuid = ?')
        ->execute([$target, $song['uuid']]);
    journal((int)$user['id'], 'song.visibility', 'song', $song['uuid'],
        ['title' => $song['title'], 'visibility' => $target]);
    flash($target === 'private'
        ? 'Partition rendue privée : seuls son propriétaire et l’administrateur la voient.'
        : 'Partition rendue publique pour tout le groupe.');
    redirect('/songs/' . $song['uuid']);
}
