<?php
declare(strict_types=1);

// Routes : sets de concert. Inclus par public/index.php.

// ---------- Sets ----------
if ($path === '/sets' && $method === 'GET') {
    $user = require_login();
    // Nombre et durée agrégés en SQL, avec les mêmes règles que set_items()
    // et can_view_song() : durée adaptée sinon de référence, privées non
    // visibles du lecteur et partitions de la corbeille exclues.
    $isAdmin = $user['role'] === 'admin';
    $st = db()->prepare(
        "SELECT s.*, t.item_count, t.total_duration, t.missing_count FROM partitions_sets s
           LEFT JOIN (SELECT i.set_id, COUNT(*) AS item_count,
                             SUM(COALESCE(i.duration_override_seconds, g.duration_seconds)) AS total_duration,
                             SUM(CASE WHEN COALESCE(i.duration_override_seconds, g.duration_seconds) IS NULL
                                      THEN 1 ELSE 0 END) AS missing_count
                        FROM partitions_set_items i
                        JOIN partitions_songs so ON so.uuid = i.song_uuid AND so.deleted_at IS NULL
                        LEFT JOIN partitions_song_group g ON g.song_uuid = i.song_uuid
                       " . ($isAdmin ? '' : "WHERE so.visibility <> 'private' OR so.owner_member_id = ?") . "
                       GROUP BY i.set_id) t ON t.set_id = s.id
          WHERE s.deleted_at IS NULL AND (s.visibility = 'shared'
                 OR s.created_by_member_id = ? OR s.created_by = ?)
          ORDER BY s.created_at DESC, s.id DESC");
    $st->execute([...($isAdmin ? [] : [$user['member_id']]),
                  $user['member_id'], $user['id']]);
    $sets = $st->fetchAll();
    $first = set_first_items($user);
    $body = '<div class="set-title-row"><h1>' . t('Sets') . '</h1><a class="button primary hors-app" href="/sets/new">' . t('Nouveau set') . '</a></div>';
    foreach (set_groups($sets, date('Y-m-d')) as $label => $group) {
        $rows = '';
        foreach ($group as $s) {
            $id = (int)$s['id'];
            $infos = array_filter([
                (string)($s['place'] ?? ''),
                set_count_text((int)$s['item_count'], (int)$s['total_duration'], (int)$s['missing_count']),
                $s['status'] === 'final' ? t('figé') : '',
                $s['visibility'] === 'private' ? t('privé') : '',
            ], fn($x) => $x !== '');
            $rows .= '<li class="set-row"><a class="set-link" href="/sets/' . $id . '">'
                . set_day_html($s['event_date'])
                . '<span class="set-name"><strong>' . e($s['name']) . '</strong>'
                . '<span class="muted">' . e(implode(' · ', $infos)) . '</span></span></a>'
                . (isset($first[$id])
                    ? '<a class="button play-icon-btn" href="' . e($first[$id]) . '" aria-label="' . t('Jouer') . ' '
                      . e($s['name']) . '" title="' . t('Jouer') . '"><span class="hors-app">▶</span><span class="app-only">' . app_icon('joue') . '</span></a>' : '')
                . '</li>';
        }
        $body .= '<h2 class="set-group">' . e(t($label)) . '</h2><ul class="set-list">' . $rows . '</ul>';
    }
    layout(t('Sets'), $body . ($sets === [] ? '<p class="muted">' . t('Aucun set.') . '</p>' : '')
        . app_fab_html(t('Nouveau set'), '/sets/new'), $user);
    exit;
}
if ($path === '/sets/new') {
    $user = require_login();
    if ($method === 'GET') {
        $st = db()->prepare("SELECT id, name FROM partitions_sets
                              WHERE deleted_at IS NULL AND (visibility = 'shared'
                                    OR created_by_member_id = ? OR created_by = ?)
                              ORDER BY created_at DESC, id DESC");
        $st->execute([$user['member_id'], $user['id']]);
        $sources = implode('', array_map(fn($s) => '<option value="' . (int)$s['id'] . '"'
            . ((int)$s['id'] === (int)($_GET['copie'] ?? 0) ? ' selected' : '') . '>' . t('Copie de') . ' '
            . e($s['name']) . '</option>', $st->fetchAll()));
        layout(t('Nouveau set'), '<h1>' . t('Nouveau set') . '</h1>'
            . '<form method="post" action="/sets/new">' . csrf_field()
            . set_infos_fields(null, true)
            . ($sources !== '' ? '<label class="field-medium">' . t('Partir de') . ' <select name="copy_from">'
                . '<option value="">' . t('Un set vide') . '</option>' . $sources . '</select></label>' : '')
            . '<div class="pied"><button class="primary">' . t('Créer') . '</button></div></form>', $user,
            ['titre' => t('Nouveau set'), 'retour' => '/sets', 'modale' => true, 'classe' => 'sans-h1']);
        exit;
    }
    csrf_check();
    [$infos, $erreur] = set_infos_from_post($_POST);
    if ($erreur !== null) {
        flash($erreur);
        redirect('/sets/new');
    }
    if ((int)($_POST['copy_from'] ?? 0) > 0) {
        $source = set_or_404((int)$_POST['copy_from'], $user);
        redirect('/sets/' . duplicate_set($source, $infos, $user) . '/edit');
    }
    db()->prepare('INSERT INTO partitions_sets (name, event_date, place, visibility, status, created_by, created_by_member_id, created_at, updated_at)
                   VALUES (?,?,?,?,?,?,?,?,?)')
        ->execute([$infos['name'], $infos['event_date'], $infos['place'], $infos['visibility'],
                   'draft', $user['id'], $user['member_id'], now(), now()]);
    $id = (int)db()->lastInsertId();
    db()->prepare('INSERT INTO partitions_set_parts (set_id, label, sort_order) VALUES (?,?,0)')
        ->execute([$id, 'Set 1']);
    journal((int)$user['id'], 'set.create', 'set', $id, ['name' => $infos['name']]);
    redirect('/sets/' . $id . '/edit');
}

// Lecture : la liste simple, sans aucun formulaire.
if (preg_match('#^/sets/(\d+)$#', $path, $m) && $method === 'GET') {
    $user = require_login();
    $set = set_or_404((int)$m[1], $user);
    $items = set_items((int)$set['id'], $user);
    $url = '/sets/' . (int)$set['id'];
    $sections = $items !== [] ? set_sections((int)$set['id'], $items) : [];
    $editor = can_edit_set($set, $user);
    $body = set_header_html($set, $items) . set_figures_html($set, $items, $sections) . '<div class="set-actions hors-app">';
    if (set_playable($items) !== []) {
        $body .= '<a class="button primary" href="' . e(set_play_url((int)$set['id'], set_playable($items)[0])) . '">' . t('Jouer le set') . '</a> ';
    }
    if ($editor) {
        $body .= '<a class="button" href="' . $url . '/edit">' . t('Modifier') . '</a> ';
    }
    if ($items !== []) {
        $body .= '<a class="button" href="' . $url . '/print">' . t('Imprimer') . '</a></div>'
               . set_offline_html($set, $items, $user);
    } else {
        $body .= '</div><p class="muted">' . t('Ce set ne contient encore aucun morceau.') . '</p>';
    }
    foreach ($sections as $group) {
        if ($group['kind'] === 'pause') {
            $body .= set_pause_html($group);
            continue;
        }
        if ($group['items'] === []) {
            continue;
        }
        $body .= set_part_heading($group['label'], $group['items']) . '<ol class="setlist">';
        foreach ($group['items'] as $n => $it) {
            $body .= '<li class="set-item">' . set_item_html($set, $it, $n + 1, $user) . '</li>';
        }
        $body .= '</ol>';
    }
    if (set_playable($items) !== []) {
        $body .= '<div class="pied app-only"><a class="button primary" href="'
            . e(set_play_url((int)$set['id'], set_playable($items)[0])) . '">' . app_icon('joue') . t('Jouer le set') . '</a></div>';
    }
    layout($set['name'], $body, $user, ['retour' => '/sets', 'actions' =>
        ($editor ? app_icon_button('crayon', t('Modifier le set'), $url . '/edit') : '')
        . app_menu_button('actions-set', $set['name'], [
            $items !== [] ? ['icone' => 'nuage', 'nom' => t('Préparer hors-ligne'), 'sous' => t('Pour jouer sans réseau'),
                             'clic' => '#set-offline-btn'] : null,
            $items !== [] ? ['icone' => 'imprime', 'nom' => t('Imprimer'), 'sous' => t('Affiche, conducteur ou scène'),
                             'url' => $url . '/print'] : null,
            ['icone' => 'liste', 'nom' => t('Dupliquer'), 'sous' => t('Créer un set à partir de celui-ci'),
             'url' => '/sets/new?copie=' . (int)$set['id']],
        ])]);
    exit;
}

// Impression : trois présentations, choisies dans la page.
if (preg_match('#^/sets/(\d+)/print$#', $path, $m) && $method === 'GET') {
    $user = require_login();
    $set = set_or_404((int)$m[1], $user);
    $items = set_items((int)$set['id'], $user);
    if ($items === []) {
        redirect('/sets/' . $set['id']);
    }
    $sections = array_values(array_filter(set_sections((int)$set['id'], $items),
        fn($s) => $s['kind'] === 'pause' || $s['items'] !== []));
    layout($set['name'], set_print_html($set, $sections, $items), $user,
        ['titre' => t('Imprimer'), 'retour' => '/sets/' . (int)$set['id'], 'modale' => true, 'classe' => 'sans-h1']);
    exit;
}

// Édition : informations, parties, morceaux et gestion du set.
if (preg_match('#^/sets/(\d+)/edit$#', $path, $m) && $method === 'GET') {
    $user = require_login();
    $set = set_or_404((int)$m[1], $user);
    if (!can_edit_set($set, $user)) {
        http_response_code(403);
        exit(t('Set non modifiable par vous.'));
    }
    $items = set_items((int)$set['id'], $user);
    $editable = $set['status'] !== 'final';
    $url = '/sets/' . (int)$set['id'];
    $body = set_header_html($set, $items, true)
        . '<div class="set-actions hors-app"><a class="button" href="' . $url . '">' . t('Terminer') . '</a></div>';
    if (!$editable) {
        $body .= '<p>' . t('Ce set est figé : repassez-le en brouillon pour le modifier.') . '</p>';
    } else {
        // Ajoutables : publiques ; set privé : + privées du propriétaire du set.
        $setOwner = !empty($set['created_by_member_id']) ? (int)$set['created_by_member_id'] : null;
        $songs = array_filter(
            db()->query('SELECT uuid, title, author, owner_member_id, visibility FROM partitions_songs
                          WHERE deleted_at IS NULL ORDER BY title')->fetchAll(),
            fn($x) => ($x['visibility'] ?? 'public') === 'public'
                || ($set['visibility'] === 'private' && $setOwner !== null
                    && (int)($x['owner_member_id'] ?? 0) === $setOwner));
        $songOptions = implode('', array_map(fn($s) => '<option value="' . e($s['uuid']) . '" data-title="' . e($s['title']) . '">'
            . e($s['title'] . ' — ' . ($s['author'] ?? '')
                . (($s['visibility'] ?? 'public') === 'private' ? ' (' . t('privée') . ')' : '')) . '</option>', $songs));
        $sections = set_sections((int)$set['id'], $items);
        $placed = array_values(array_filter($sections, fn($s) => $s['id'] !== 0));
        $partRows = array_values(array_filter($placed, fn($s) => $s['kind'] === 'set'));
        // Après un ajout : même partie proposée pour le morceau suivant.
        $added = array_values(array_filter($items, fn($it) => (int)$it['id'] === (int)($_GET['ajoute'] ?? 0)))[0] ?? null;
        $partOptions = implode('', array_map(fn($p) => '<option value="' . (int)$p['id'] . '"'
            . ($added !== null && (int)$added['part_id'] === (int)$p['id'] ? ' selected' : '') . '>'
            . e($p['label']) . '</option>', $partRows));
        $members = db()->query('SELECT * FROM partitions_members WHERE deleted_at IS NULL AND active = 1 ORDER BY display_name')->fetchAll();
        $memberOptions = implode('', array_map(fn($mm) => '<option value="' . (int)$mm['id'] . '">' . e($mm['display_name']) . '</option>', $members));
        $variantOptions = variant_member_options($members, member_variants_map());

        $body .= '<details class="set-infos"><summary>' . t('Nom, date, lieu et visibilité') . '</summary>'
            . '<form method="post" action="' . $url . '/update">' . csrf_field()
            . set_infos_fields($set, owns_set($set, $user))
            . '<button>' . t('Enregistrer les informations') . '</button></form></details>';
        // Grand écran : set-order.js y place le répertoire, à côté des parties.
        $body .= '<div class="set-edit"><aside class="set-songs" id="set-songs" aria-label="' . t('Répertoire') . '" hidden></aside><div class="set-parts">';
        foreach ($sections as $group) {
            $pause = $group['kind'] === 'pause';
            $body .= $pause ? set_pause_html($group)
                : set_part_heading($group['label'], $group['items'], $group['id']);
            if ($group['id'] !== 0) {
                $body .= set_part_form_html($url, $group, $group === $placed[0], $group === $placed[count($placed) - 1],
                    $pause || count($partRows) > 1);
            }
            if ($pause) {
                continue;
            }
            $list = '';
            foreach ($group['items'] as $n => $it) {
                $list .= set_item_edit_html($set, $it, $n + 1, $user);
            }
            // La ligne « Aucun morceau » reste en dernier : le style la masque
            // dès qu'un morceau la précède, même déposé sans recharger.
            $body .= '<ol class="setlist" data-part="' . $group['id'] . '" data-label="'
                . e($group['label']) . '">' . $list . '<li class="set-empty muted">' . t('Aucun morceau.') . '</li></ol>';
        }
        $body .= '<div class="pied app-only"><a class="button primary" href="#ajouter">' . app_icon('plus') . t('Ajouter un morceau') . '</a></div>'
            . '<div class="set-add"><h2 id="ajouter">' . t('Ajouter un morceau') . '</h2>'
            . ($added !== null ? '<p class="set-added" role="status">' . t('« %s » ajouté à %s.', e($added['title']), e($added['part_label'] ?? '')) . '</p>' : '')
            . '<form method="post" action="' . $url . '/items" class="set-add-song-form">' . csrf_field()
            . '<div class="form-grid form-grid-main-side">'
            . '<label>' . t('Morceau') . ' '
            . hint_html(t('Ajouter un morceau'),
                t('Tapez une partie du titre ou de l’auteur : la liste se filtre en direct, sans tenir compte des accents ni de la casse. Choisissez ensuite le morceau dans les résultats, au toucher ou au clavier, puis la partie du set.'))
            . '<select name="song_uuid" required>' . $songOptions . '</select></label>'
            . '<label>' . t('Partie') . ' <select name="part_id">' . $partOptions . '</select></label></div>'
            . '<button type="submit">' . t('Ajouter') . '</button></form></div>'
            . '<script src="/assets/set-song-picker.js?v=83" defer></script>'
            . '<h2>' . t('Ajouter une partie') . '</h2>'
            . '<form method="post" action="' . $url . '/parts">' . csrf_field()
            . '<label class="field-medium">' . t('Libellé') . ' <input name="label" placeholder="' . t('Set 2, Rappel…') . '"></label>'
            . '<button>' . t('Ajouter la partie') . '</button></form>'
            . '<h2>' . t('Ajouter une pause') . '</h2>'
            . '<form method="post" action="' . $url . '/parts">' . csrf_field()
            . '<input type="hidden" name="kind" value="pause">'
            . '<label class="field-medium">' . t('Nom') . ' <input name="label" maxlength="255" placeholder="' . t('Pause fraîcheur…') . '"></label>'
            . set_pause_minutes_field(null) . '<button>' . t('Ajouter la pause') . '</button></form></div></div>'
            // Sans JavaScript, les flèches ↑ ↓ de chaque morceau restent le repli.
            . '<div id="set-order" data-url="' . $url . '" data-revision="' . (int)$set['revision']
            . '" data-csrf="' . e(csrf_token()) . '" hidden></div>'
            . '<script src="/assets/set-order.js?v=83" defer></script>';
    }
    $body .= '<h2>' . t('Gestion') . '</h2><div class="set-actions">'
        . '<form method="post" action="' . $url . '/duplicate" class="inline">' . csrf_field()
        . '<button>' . t('Dupliquer (nouvelle version)') . '</button></form> '
        . '<form method="post" action="' . $url . '/toggle-status" class="inline">' . csrf_field()
        . '<button>' . ($editable ? t('Figer le set') : t('Repasser en brouillon')) . '</button></form> '
        . '<form method="post" action="' . $url . '/delete" class="inline"'
        . ' data-confirm="' . e(t('Supprimer le set « %s » ?', $set['name'])) . '"'
        . ' onsubmit="return confirm(this.dataset.confirm)">' . csrf_field()
        . '<button class="danger-btn">' . t('Supprimer') . '</button></form></div>';
    // Listes membres/variantes identiques pour chaque morceau : envoyées une
    // seule fois, copiées dans un formulaire quand on déplie son morceau.
    // Écouteurs sur le document : ils valent aussi pour un morceau ajouté
    // sans recharger la page.
    if ($editable) {
        $body .= '<template id="variant-options"><select>' . $memberOptions . '</select>'
            . '<select>' . $variantOptions . '</select></template>'
            . '<script>(function(){'
        . 'function maj(f){var m=f.querySelector(".variant-member"),v=f.querySelector(".variant-select");'
        . 'Array.prototype.forEach.call(v.options,function(o){'
        . 'var show=!o.dataset.memberId||o.dataset.memberId===m.value;'
        . 'o.hidden=!show;o.disabled=!show;});'
        . 'if(v.selectedOptions.length&&v.selectedOptions[0].disabled)v.value="";}'
        . 'function remplir(d){var f=d.open&&d.querySelector(".variant-override-form");if(!f)return;'
        . 'var m=f.querySelector(".variant-member"),v=f.querySelector(".variant-select");if(m.options.length)return;'
        . 'var l=document.getElementById("variant-options").content.cloneNode(true).querySelectorAll("select");'
        . 'm.append.apply(m,l[0].childNodes);v.append.apply(v,l[1].childNodes);m.selectedIndex=0;v.selectedIndex=0;maj(f);}'
        . 'document.addEventListener("toggle",function(e){if(e.target.matches(".set-item > details"))remplir(e.target);},true);'
        . 'document.addEventListener("change",function(e){if(e.target.matches(".variant-member"))maj(e.target.form);});'
        . 'document.querySelectorAll(".set-item > details[open]").forEach(remplir);})();</script>';
    }
    layout(t('Modifier') . ' ' . $set['name'], $body, $user, ['titre' => t('Modifier le set'), 'retour' => $url, 'modale' => true,
        'actions' => '<a class="tb" href="' . $url . '">' . t('Terminer') . '</a>']);
    exit;
}

if (preg_match('#^/sets/(\d+)/(items|parts|update|duplicate|toggle-status|delete)$#', $path, $m) && $method === 'POST') {
    $user = require_login();
    csrf_check();
    $set = set_or_404((int)$m[1], $user);
    if (!can_edit_set($set, $user)) {
        http_response_code(403);
        exit(t('Set non modifiable par vous.'));
    }
    if (in_array($m[2], ['items', 'parts', 'update'], true) && $set['status'] === 'final') {
        http_response_code(403);
        exit(t('Set figé ou non modifiable.'));
    }
    if ($m[2] === 'items') {
        // Depuis le répertoire latéral : sans recharger, réponse en JSON.
        $ajax = ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'fetch';
        $refuse = function (string $message) use ($ajax, $set): never {
            if ($ajax) {
                json_out(['error' => $message], 422);
            }
            flash($message);
            redirect('/sets/' . $set['id'] . '/edit');
        };
        $song = song_or_404($_POST['song_uuid'] ?? '', $user);
        $partId = (int)($_POST['part_id'] ?? 0);
        $st = db()->prepare("SELECT 1 FROM partitions_set_parts WHERE id = ? AND set_id = ? AND kind = 'set'");
        $st->execute([$partId, $set['id']]);
        if (!$st->fetch()) {
            $refuse(t('Partie introuvable dans ce set.'));
        }
        if (($song['visibility'] ?? 'public') === 'private') {
            $setOwner = !empty($set['created_by_member_id']) ? (int)$set['created_by_member_id'] : null;
            if ($set['visibility'] === 'shared') {
                $refuse(t('Partition privée : impossible de l’ajouter à un set partagé. Rendez-la d’abord publique, ou ajoutez-la à un set privé.'));
            }
            if ($setOwner === null || (int)($song['owner_member_id'] ?? 0) !== $setOwner) {
                $refuse(t('Partition privée d’un autre musicien : impossible de l’ajouter à ce set privé.'));
            }
        }
        $revision = $ajax ? (int)($_POST['revision'] ?? 0) : null;
        $itemId = in_transaction(function () use ($set, $partId, $song, $user, $revision): int {
            if (!set_touch((int)$set['id'], $revision)) {
                return 0;
            }
            $st = db()->prepare('SELECT COALESCE(MAX(position), -1) + 1 AS p FROM partitions_set_items WHERE set_id = ? AND part_id = ?');
            $st->execute([$set['id'], $partId]);
            db()->prepare('INSERT INTO partitions_set_items (set_id, part_id, position, song_uuid) VALUES (?,?,?,?)')
                ->execute([$set['id'], $partId, (int)$st->fetch()['p'], $song['uuid']]);
            $id = (int)db()->lastInsertId();
            journal((int)$user['id'], 'set.item.add', 'set', $set['id'], ['song' => $song['title']]);
            return $id;
        });
        if ($itemId === 0) {
            $ajax ? json_out(['error' => t('Ce set a été modifié ailleurs entre-temps.')], 409) : $refuse(t('Set introuvable.'));
        }
        if ($ajax) {
            $group = array_values(array_filter(set_items((int)$set['id'], $user), fn($it) => (int)$it['part_id'] === $partId));
            $rank = (int)array_search($itemId, array_map(fn($it) => (int)$it['id'], $group), true);
            json_out(['id' => $itemId, 'html' => set_item_edit_html($set, $group[$rank], $rank + 1, $user)]
                + set_edit_state($set, $revision + 1, $user));
        }
        redirect('/sets/' . $set['id'] . '/edit?ajoute=' . $itemId . '#ajouter');
    } elseif ($m[2] === 'parts') {
        $st = db()->prepare('SELECT COALESCE(MAX(sort_order), -1) + 1 AS p FROM partitions_set_parts WHERE set_id = ?');
        $st->execute([$set['id']]);
        $pause = ($_POST['kind'] ?? '') === 'pause';
        $label = set_part_label($_POST, $pause ? t('Pause') : t('Partie'));
        db()->prepare('INSERT INTO partitions_set_parts (set_id, label, sort_order, kind, duration_seconds) VALUES (?,?,?,?,?)')
            ->execute([$set['id'], $label, (int)$st->fetch()['p'], $pause ? 'pause' : 'set',
                       $pause ? set_pause_seconds($_POST) : null]);
        journal((int)$user['id'], $pause ? 'set.pause.add' : 'set.part.add', 'set', $set['id'], ['label' => $label]);
    } elseif ($m[2] === 'duplicate') {
        $newId = duplicate_set($set, ['name' => mb_substr($set['name'], 0, 247) . ' (copie)',
            'event_date' => $set['event_date'], 'place' => $set['place'],
            'visibility' => $set['visibility']], $user);
        redirect('/sets/' . $newId . '/edit');
    } elseif ($m[2] === 'update') {
        [$infos, $erreur] = set_infos_from_post($_POST, $set, $user);
        if ($erreur !== null) {
            flash($erreur);
            redirect('/sets/' . $set['id'] . '/edit');
        }
        db()->prepare('UPDATE partitions_sets SET name = ?, event_date = ?, place = ?, visibility = ? WHERE id = ?')
            ->execute([$infos['name'], $infos['event_date'], $infos['place'], $infos['visibility'], $set['id']]);
        journal((int)$user['id'], 'set.update', 'set', $set['id'], $infos);
        flash(t('Informations du set enregistrées.'));
    } elseif ($m[2] === 'toggle-status') {
        $new = $set['status'] === 'final' ? 'draft' : 'final';
        db()->prepare('UPDATE partitions_sets SET status = ?, updated_at = ? WHERE id = ?')
            ->execute([$new, now(), $set['id']]);
        journal((int)$user['id'], 'set.status', 'set', $set['id'], ['status' => $new]);
        redirect('/sets/' . $set['id'] . ($new === 'draft' ? '/edit' : ''));
    } else {
        db()->prepare('UPDATE partitions_sets SET deleted_at = ? WHERE id = ?')->execute([now(), $set['id']]);
        journal((int)$user['id'], 'set.delete', 'set', $set['id'], ['name' => $set['name']]);
        redirect('/sets');
    }
    set_touch((int)$set['id']);
    redirect('/sets/' . $set['id'] . '/edit');
}

// Ordre complet du set après un glisser-déposer (public/assets/set-order.js).
if (preg_match('#^/sets/(\d+)/order$#', $path, $m) && $method === 'POST') {
    $user = require_login();
    $body = json_body();
    json_csrf_check($body);
    $set = set_or_404((int)$m[1], $user);
    if (!can_edit_set($set, $user) || $set['status'] === 'final') {
        json_out(['error' => t('Set figé ou non modifiable.')], 403);
    }
    [$status, $data] = save_set_order($set, $body, $user);
    json_out($data, $status);
}

// Une partie : renommer, déplacer, supprimer avec ses morceaux.
if (preg_match('#^/sets/(\d+)/parts/(\d+)(/(move|delete))?$#', $path, $m) && $method === 'POST') {
    $user = require_login();
    csrf_check();
    $set = set_or_404((int)$m[1], $user);
    if (!can_edit_set($set, $user) || $set['status'] === 'final') {
        http_response_code(403);
        exit(t('Set figé ou non modifiable.'));
    }
    $partId = (int)$m[2];
    $st = db()->prepare('SELECT * FROM partitions_set_parts WHERE set_id = ? ORDER BY sort_order, id');
    $st->execute([$set['id']]);
    $parts = array_column($st->fetchAll(), null, 'id');
    if (!isset($parts[$partId])) {
        http_response_code(404);
        exit(t('Partie introuvable.'));
    }
    $label = $parts[$partId]['label'];
    $action = $m[4] ?? 'rename';
    if ($action === 'rename') {
        $pause = $parts[$partId]['kind'] === 'pause';
        $new = set_part_label($_POST, $pause ? t('Pause') : t('Partie'));
        db()->prepare('UPDATE partitions_set_parts SET label = ?, duration_seconds = ? WHERE id = ?')
            ->execute([$new, $pause ? set_pause_seconds($_POST) : null, $partId]);
        journal((int)$user['id'], 'set.part.rename', 'set', $set['id'], ['from' => $label, 'to' => $new]);
    } elseif ($action === 'move') {
        $ids = array_keys($parts);
        $from = array_search($partId, $ids, true);
        $to = $from + (($_POST['dir'] ?? '') === 'up' ? -1 : 1);
        if (isset($ids[$to])) {
            [$ids[$from], $ids[$to]] = [$ids[$to], $ids[$from]];
            in_transaction(function () use ($ids, $set, $user, $label): void {
                foreach ($ids as $n => $id) {
                    db()->prepare('UPDATE partitions_set_parts SET sort_order = ? WHERE id = ?')->execute([$n, $id]);
                }
                journal((int)$user['id'], 'set.part.move', 'set', $set['id'], ['label' => $label]);
            });
        }
    } else {
        $st = db()->prepare('SELECT s.visibility, s.owner_member_id FROM partitions_set_items i
                               JOIN partitions_songs s ON s.uuid = i.song_uuid
                              WHERE i.set_id = ? AND i.part_id = ?');
        $st->execute([$set['id'], $partId]);
        $songs = $st->fetchAll();
        // Ne jamais retirer sans le dire un morceau que le lecteur ne voit pas.
        $hidden = array_filter($songs, fn($s) => !can_view_song($s, $user));
        $pause = $parts[$partId]['kind'] === 'pause';
        if (!$pause && count(array_filter($parts, fn($p) => $p['kind'] === 'set')) === 1) {
            flash(t('Un set garde au moins une partie : renommez-la, ou supprimez le set.'));
        } elseif ($hidden !== []) {
            flash(t('Partie non supprimée : elle contient une partition privée d’un autre musicien.'));
        } else {
            in_transaction(function () use ($partId, $set, $user, $label, $songs): void {
                db()->prepare('DELETE FROM partitions_set_item_configs WHERE set_item_id IN
                               (SELECT id FROM partitions_set_items WHERE set_id = ? AND part_id = ?)')
                    ->execute([$set['id'], $partId]);
                db()->prepare('DELETE FROM partitions_member_capos WHERE set_item_id IN
                               (SELECT id FROM partitions_set_items WHERE set_id = ? AND part_id = ?)')
                    ->execute([$set['id'], $partId]);
                db()->prepare('DELETE FROM partitions_set_items WHERE set_id = ? AND part_id = ?')
                    ->execute([$set['id'], $partId]);
                db()->prepare('DELETE FROM partitions_set_parts WHERE id = ?')->execute([$partId]);
                journal((int)$user['id'], 'set.part.delete', 'set', $set['id'],
                    ['label' => $label, 'songs' => count($songs)]);
            });
            flash(($pause ? t('Pause') : t('Partie')) . ' ' . t('« %s » supprimée.', $label));
        }
    }
    set_touch((int)$set['id']);
    redirect('/sets/' . $set['id'] . '/edit');
}

if (preg_match('#^/sets/(\d+)/items/(\d+)(/(move|remove|override-config))?$#', $path, $m) && $method === 'POST') {
    $user = require_login();
    csrf_check();
    $set = set_or_404((int)$m[1], $user);
    if (!can_edit_set($set, $user) || $set['status'] === 'final') {
        http_response_code(403);
        exit(t('Set figé ou non modifiable.'));
    }
    $itemId = (int)$m[2];
    $action = $m[4] ?? 'update';
    if ($action !== 'remove') {
        $st = db()->prepare('SELECT s.owner_member_id, s.visibility AS song_visibility
                               FROM partitions_set_items i
                               JOIN partitions_songs s ON s.uuid = i.song_uuid
                              WHERE i.id = ? AND i.set_id = ?');
        $st->execute([$itemId, $set['id']]);
        $row = $st->fetch();
        if (!$row || !can_view_song(['visibility' => $row['song_visibility'],
                'owner_member_id' => $row['owner_member_id']], $user)) {
            http_response_code(404);
            exit(t('Élément introuvable.'));
        }
    }
    if ($action === 'update') {
        db()->prepare('UPDATE partitions_set_items SET transpose_semitones = ?, capo = ?, note = ?,
                       choir_level = ?, recording = ?, duration_override_seconds = ?, highlight = ? WHERE id = ? AND set_id = ?')
            ->execute([(int)($_POST['transpose'] ?? 0),
                       ($_POST['capo'] ?? '') !== '' ? (int)$_POST['capo'] : null,
                       trim($_POST['note'] ?? ''), max(0, min(3, (int)($_POST['choir_level'] ?? 0))),
                       ($_POST['recording'] ?? '') ?: null,
                       parse_duration($_POST['duration_override'] ?? ''), empty($_POST['highlight']) ? 0 : 1, $itemId, $set['id']]);
        journal((int)$user['id'], 'set.item.update', 'set', $set['id'], ['item' => $itemId]);
    } elseif ($action === 'remove') {
        // Les surcharges de variante partent avec l'élément (clé étrangère).
        // En JSON : annulation d'un ajout fait depuis le répertoire latéral.
        $revision = ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'fetch' ? (int)($_POST['revision'] ?? 0) : null;
        db()->beginTransaction();
        if (!set_touch((int)$set['id'], $revision) && $revision !== null) {
            db()->rollBack();
            json_out(['error' => t('Ce set a été modifié ailleurs entre-temps.')], 409);
        }
        db()->prepare('DELETE FROM partitions_set_item_configs WHERE set_item_id IN
                       (SELECT id FROM partitions_set_items WHERE id = ? AND set_id = ?)')
            ->execute([$itemId, $set['id']]);
        db()->prepare('DELETE FROM partitions_member_capos WHERE set_item_id IN
                       (SELECT id FROM partitions_set_items WHERE id = ? AND set_id = ?)')
            ->execute([$itemId, $set['id']]);
        db()->prepare('DELETE FROM partitions_set_items WHERE id = ? AND set_id = ?')->execute([$itemId, $set['id']]);
        db()->commit();
        journal((int)$user['id'], 'set.item.remove', 'set', $set['id'], ['item' => $itemId]);
        if ($revision !== null) {
            json_out(set_edit_state($set, $revision + 1, $user));
        }
    } elseif ($action === 'move') {
        $st = db()->prepare('SELECT * FROM partitions_set_items WHERE id = ? AND set_id = ?');
        $st->execute([$itemId, $set['id']]);
        $item = $st->fetch();
        $dir = ($_POST['dir'] ?? '') === 'up' ? -1 : 1;
        $st = db()->prepare('SELECT * FROM partitions_set_items WHERE set_id = ? AND part_id = ?
                              AND position ' . ($dir < 0 ? '<' : '>') . ' ? ORDER BY position '
                            . ($dir < 0 ? 'DESC' : 'ASC') . ' LIMIT 1');
        $st->execute([$set['id'], $item['part_id'], $item['position']]);
        if ($other = $st->fetch()) {
            set_touch((int)$set['id']);
            db()->prepare('UPDATE partitions_set_items SET position = ? WHERE id = ?')
                ->execute([$other['position'], $itemId]);
            db()->prepare('UPDATE partitions_set_items SET position = ? WHERE id = ?')
                ->execute([$item['position'], $other['id']]);
        }
        journal((int)$user['id'], 'set.item.move', 'set', $set['id'], ['item' => $itemId, 'dir' => $dir]);
    } else {
        $memberId = (int)($_POST['member_id'] ?? 0);
        $optionId = (int)($_POST['config_option_id'] ?? 0);
        $st = db()->prepare('SELECT id, display_name FROM partitions_members
                              WHERE id = ? AND deleted_at IS NULL AND active = 1');
        $st->execute([$memberId]);
        $member = $st->fetch();
        if (!$member) {
            flash(t('Membre introuvable.'));
            redirect('/sets/' . $set['id'] . '/edit');
        }
        if ($optionId === 0) {
            db()->prepare('DELETE FROM partitions_set_item_configs WHERE set_item_id = ? AND member_id = ?')
                ->execute([$itemId, $memberId]);
            journal((int)$user['id'], 'set.item.override_variant', 'set', $set['id'],
                ['item' => $itemId, 'member_id' => $memberId, 'label' => null]);
        } elseif (!member_has_variant($memberId, $optionId)) {
            flash(t('Variante non cochée pour %s : cochez-la d’abord dans son profil ou sa fiche admin.', $member['display_name']));
            redirect('/sets/' . $set['id'] . '/edit');
        } else {
            $upsert = is_sqlite()
                ? 'INSERT INTO partitions_set_item_configs (set_item_id, member_id, config_option_id) VALUES (?,?,?)
                   ON CONFLICT(set_item_id, member_id) DO UPDATE SET config_option_id=excluded.config_option_id'
                : 'INSERT INTO partitions_set_item_configs (set_item_id, member_id, config_option_id) VALUES (?,?,?)
                   ON DUPLICATE KEY UPDATE config_option_id=VALUES(config_option_id)';
            db()->prepare($upsert)->execute([$itemId, $memberId, $optionId]);
            $st = db()->prepare('SELECT label FROM partitions_config_options WHERE id = ?');
            $st->execute([$optionId]);
            journal((int)$user['id'], 'set.item.override_variant', 'set', $set['id'],
                ['item' => $itemId, 'member_id' => $memberId, 'label' => $st->fetchColumn()]);
        }
    }
    redirect('/sets/' . $set['id'] . '/edit');
}

if (preg_match('#^/sets/(\d+)/pdf$#', $path, $m)) {
    $user = require_login();
    $set = set_or_404((int)$m[1], $user);
    $items = set_items((int)$set['id'], $user);
    $sections = [];
    $summary = [$set['event_date'] ?? '', $set['place'] ?? '', ''];
    foreach (set_sections((int)$set['id'], $items) as $group) {
        if ($group['kind'] === 'pause') {
            $summary[] = '— ' . $group['label'] . ($group['duration'] ? ' · ' . fmt_duration($group['duration']) : '') . ' —';
        }
        foreach ($group['items'] as $it) {
            $summary[] = ($it['part_label'] ? '[' . $it['part_label'] . '] ' : '')
                . $it['title'] . ' — ' . ($it['author'] ?? '') . ' · ' . fmt_duration($it['effective_duration'])
                . ($it['note'] ? ' · ' . $it['note'] : '');
        }
    }
    $sections[] = ['title' => $set['name'], 'lines' => $summary];
    // Paroles et doigtés de tout le set chargés en une fois. Un morceau
    // supprimé du répertoire reste au sommaire, sans paroles : il ne doit
    // pas faire perdre le livret entier.
    $st = db()->prepare('SELECT uuid, title, author, lyrics, instrument FROM partitions_songs
                          WHERE deleted_at IS NULL AND uuid IN
                                (SELECT song_uuid FROM partitions_set_items WHERE set_id = ?)');
    $st->execute([$set['id']]);
    $songs = array_column($st->fetchAll(), null, 'uuid');
    preload_song_chord_fingerings(array_column($items, 'song_uuid'));
    foreach ($items as $it) {
        $song = $songs[$it['song_uuid']] ?? null;
        if ($song === null) {
            $sections[] = ['title' => $it['title'], 'lines' => [t('Partition supprimée du répertoire.')]];
            continue;
        }
        $lines = array_filter([
            ($song['author'] ?? '') . '  ' . fmt_duration($it['effective_duration']),
            $it['note'] ?? '',
            '',
        ]);
        $setLyrics = transpose_lyrics($song['lyrics'] ?? '', (int)$it['transpose_semitones'], $it['song_key']);
        $fingeringLine = pdf_chord_fingerings_line(
            $setLyrics, $song['uuid'], (int)$it['transpose_semitones'], song_instrument($song));
        if ($fingeringLine !== null) {
            $lines[] = $fingeringLine;
            $lines[] = '';
        }
        $lines = array_merge($lines, preg_split('/\r?\n/', $setLyrics));
        $sections[] = ['title' => $song['title'], 'lines' => $lines];
    }
    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="'
        . preg_replace('/[^\w -]+/u', '', $set['name']) . '.pdf"');
    echo build_pdf($sections);
    exit;
}
