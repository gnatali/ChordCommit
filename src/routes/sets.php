<?php
declare(strict_types=1);

// Routes : sets de concert. Inclus par public/index.php.

// ---------- Sets ----------
if ($path === '/sets' && $method === 'GET') {
    $user = require_login();
    // Nombre et durée agrégés en SQL, avec les mêmes règles que set_items()
    // et can_view_song() : durée adaptée sinon de référence, privées non
    // visibles du lecteur exclues.
    $isAdmin = $user['role'] === 'admin';
    $st = db()->prepare(
        "SELECT s.*, t.item_count, t.total_duration FROM partitions_sets s
           LEFT JOIN (SELECT i.set_id, COUNT(*) AS item_count,
                             SUM(COALESCE(i.duration_override_seconds, g.duration_seconds)) AS total_duration
                        FROM partitions_set_items i
                        JOIN partitions_songs so ON so.uuid = i.song_uuid
                        LEFT JOIN partitions_song_group g ON g.song_uuid = i.song_uuid
                       " . ($isAdmin ? '' : "WHERE so.visibility <> 'private' OR so.owner_member_id = ?") . "
                       GROUP BY i.set_id) t ON t.set_id = s.id
          WHERE s.deleted_at IS NULL AND (s.visibility = 'shared'
                 OR s.created_by_member_id = ? OR s.created_by = ?)
          ORDER BY COALESCE(s.event_date, s.created_at) DESC");
    $st->execute([...($isAdmin ? [] : [$user['member_id']]),
                  $user['member_id'], $user['id']]);
    $rows = '';
    foreach ($st->fetchAll() as $s) {
        $total = (int)$s['total_duration'];
        $rows .= '<li><a href="/sets/' . (int)$s['id'] . '">' . e($s['name']) . '</a> '
               . '<span class="muted">' . e($s['event_date'] ?? '') . ' ' . e($s['place'] ?? '') . '</span> '
               . '<span class="badge">' . ($s['visibility'] === 'shared' ? 'partagé' : 'privé') . '</span> '
               . '<span class="badge">' . ($s['status'] === 'final' ? 'figé' : 'brouillon') . '</span> '
               . '<span class="muted">' . (int)$s['item_count'] . ' morceaux' . ($total ? ' · ' . fmt_duration($total) : '') . '</span></li>';
    }
    layout('Sets', '<h1>Sets</h1><p><a class="button primary" href="/sets/new">Nouveau set</a></p>'
        . '<ul class="songs">' . ($rows ?: '<li class="muted">Aucun set.</li>') . '</ul>', $user);
    exit;
}
if ($path === '/sets/new') {
    $user = require_login();
    if ($method === 'GET') {
        layout('Nouveau set', '<h1>Nouveau set</h1>'
            . '<form method="post" action="/sets/new">' . csrf_field()
            . '<div class="form-grid">'
            . '<label class="field-wide">Nom <input name="name" required placeholder="Concert du…"></label>'
            . '<label>Date <input type="date" name="event_date"></label>'
            . '<label>Lieu <input name="place"></label>'
            . '<label>Visibilité <select name="visibility"><option value="shared">Partagé avec le groupe</option>'
            . '<option value="private">Privé</option></select></label></div>'
            . '<button class="primary">Créer</button></form>', $user);
        exit;
    }
    csrf_check();
    db()->prepare('INSERT INTO partitions_sets (name, event_date, place, visibility, status, created_by, created_by_member_id, created_at, updated_at)
                   VALUES (?,?,?,?,?,?,?,?,?)')
        ->execute([trim($_POST['name']), ($_POST['event_date'] ?? '') ?: null,
                   trim($_POST['place'] ?? ''), $_POST['visibility'] === 'private' ? 'private' : 'shared',
                   'draft', $user['id'], $user['member_id'], now(), now()]);
    $id = (int)db()->lastInsertId();
    db()->prepare('INSERT INTO partitions_set_parts (set_id, label, sort_order) VALUES (?,?,0)')
        ->execute([$id, 'Set 1']);
    journal((int)$user['id'], 'set.create', 'set', $id, ['name' => trim($_POST['name'])]);
    redirect('/sets/' . $id);
}

if (preg_match('#^/sets/(\d+)$#', $path, $m) && $method === 'GET') {
    $user = require_login();
    $set = set_or_404((int)$m[1], $user);
    $items = set_items((int)$set['id'], $user);
    $editable = can_edit_set($set, $user) && $set['status'] !== 'final';
    // Ajoutables : publiques ; set privé : + privées du propriétaire du set.
    $setOwner = !empty($set['created_by_member_id']) ? (int)$set['created_by_member_id'] : null;
    $songs = array_filter(
        db()->query('SELECT uuid, title, author, owner_member_id, visibility FROM partitions_songs
                      WHERE deleted_at IS NULL ORDER BY title')->fetchAll(),
        fn($x) => ($x['visibility'] ?? 'public') === 'public'
            || ($set['visibility'] === 'private' && $setOwner !== null
                && (int)($x['owner_member_id'] ?? 0) === $setOwner));
    $songOptions = implode('', array_map(fn($s) => '<option value="' . e($s['uuid']) . '">'
        . e($s['title'] . ' — ' . ($s['author'] ?? '')
            . (($s['visibility'] ?? 'public') === 'private' ? ' (privée)' : '')) . '</option>', $songs));
    $parts = db()->prepare('SELECT * FROM partitions_set_parts WHERE set_id = ? ORDER BY sort_order');
    $parts->execute([$set['id']]);
    $partRows = $parts->fetchAll();
    $partOptions = implode('', array_map(fn($p) => '<option value="' . (int)$p['id'] . '">' . e($p['label']) . '</option>', $partRows));
    $members = db()->query('SELECT * FROM partitions_members WHERE deleted_at IS NULL AND active = 1 ORDER BY display_name')->fetchAll();
    $memberOptions = implode('', array_map(fn($mm) => '<option value="' . (int)$mm['id'] . '">' . e($mm['display_name']) . '</option>', $members));
    $variantOptions = variant_member_options($members, member_variants_map());

    $body = '<h1>' . e($set['name']) . '</h1>'
        . '<p class="muted">' . e($set['event_date'] ?? '') . ' ' . e($set['place'] ?? '')
        . ' · ' . ($set['visibility'] === 'shared' ? 'partagé' : 'privé')
        . ' · ' . ($set['status'] === 'final' ? 'figé' : 'brouillon') . '</p>';
    if ($items !== []) {
        $first = $items[0];
        $body .= '<p><a class="button primary" href="/songs/' . e($first['song_uuid'])
               . '/play?set=' . (int)$set['id'] . '&item=' . (int)$first['id'] . '">Jouer le set</a> '
               . '<a class="button" href="/sets/' . (int)$set['id'] . '/pdf">Export PDF du set</a></p>'
               . set_offline_html($set, $items, $user);
    }
    $currentPart = null;
    $partTotal = 0;
    $grandTotal = 0;
    $list = '';
    foreach ($items as $it) {
        if ($it['part_label'] !== $currentPart) {
            if ($currentPart !== null) {
                if ($partTotal > 0) {
                    $list .= '<li class="part-total">Durée ' . e($currentPart) . ' : ' . fmt_duration($partTotal) . '</li>';
                }
            }
            $currentPart = $it['part_label'];
            $partTotal = 0;
            $list .= '<li class="part">' . e($currentPart ?? 'Sans partie') . '</li>';
        }
        $partTotal += (int)($it['effective_duration'] ?? 0);
        $grandTotal += (int)($it['effective_duration'] ?? 0);
        $badges = [];
        if ($it['song_key']) {
            $badges[] = '<span class="badge">' . e(transpose_chord($it['song_key'], (int)$it['transpose_semitones'])) . '</span>';
        }
        if ($it['capo'] !== null) {
            $badges[] = '<span class="badge">Capo ' . (int)$it['capo'] . '</span>';
        }
        foreach ($it['configs'] as $c) {
            $badges[] = '<span class="badge badge-member" style="background:'
                      . e($c['color'] ?: '#444') . '">' . avatar_html($c)
                      . e($c['display_name'] . ' : ' . $c['label'] . (!empty($c['override']) ? ' *' : ''))
                      . '</span>';
        }
        if ($it['choir_level'] > 0) {
            $badges[] = '<span class="badge">' . e(str_repeat('🧡', (int)$it['choir_level'])) . '</span>';
        }
        if ($it['recording']) {
            $badges[] = '<span class="badge">' . e($it['recording']) . '</span>';
        }
        $list .= '<li class="set-item"><span class="pos">' . ((int)$it['position'] + 1) . '.</span> '
               . '<a href="/songs/' . e($it['song_uuid']) . '/play?set=' . (int)$set['id'] . '&item=' . (int)$it['id'] . '">'
               . e($it['title']) . '</a> <span class="muted">' . e($it['author'] ?? '') . '</span> '
               . song_visibility_badge(['visibility' => $it['song_visibility'],
                    'owner_member_id' => $it['owner_member_id']], $user)
               . implode(' ', $badges)
               . ($it['effective_duration'] !== null
                    ? ' <span class="muted">' . fmt_duration((int)$it['effective_duration'])
                      . ($it['duration_override_seconds'] !== null ? ' (adaptée)' : '') . '</span>' : '')
               . ($it['note'] ? '<div class="note">' . e($it['note']) . '</div>' : '');
        if ($editable) {
            $list .= '<details><summary>Annoter / déplacer</summary>'
                . '<form method="post" action="/sets/' . (int)$set['id'] . '/items/' . (int)$it['id'] . '">' . csrf_field()
                . '<div class="form-grid form-grid-compact">'
                . '<label>Transposition (demi-tons) <input type="number" name="transpose" value="' . (int)$it['transpose_semitones'] . '"></label>'
                . '<label>Capo du set <input type="number" name="capo" value="' . e((string)($it['capo'] ?? '')) . '"></label>'
                . '<label>Durée adaptée <input name="duration_override" placeholder="m:ss, vide = référence" value="'
                . ($it['duration_override_seconds'] !== null ? fmt_duration((int)$it['duration_override_seconds']) : '') . '"></label>'
                . '<label>Chœurs (0-3) <input type="number" name="choir_level" min="0" max="3" value="' . (int)$it['choir_level'] . '"></label>'
                . '<label>Enregistrement <select name="recording"><option value="">—</option>'
                . '<option' . ($it['recording'] === 'record' ? ' selected' : '') . '>record</option>'
                . '<option' . ($it['recording'] === 'multitrack' ? ' selected' : '') . '>multitrack</option></select></label>'
                . '<label class="field-wide">Note libre <input name="note" value="' . e($it['note'] ?? '') . '"></label></div>'
                . '<button>Enregistrer</button></form>'
                . '<form method="post" action="/sets/' . (int)$set['id'] . '/items/' . (int)$it['id'] . '/override-config" class="variant-override-form">' . csrf_field()
                . '<div class="form-grid">'
                . '<label>Surcharge variante — membre <select name="member_id" class="variant-member"></select></label>'
                . '<label>Variante pour ce set '
                . hint_html('Variante pour ce set',
                    'Remplace la variante habituelle de ce membre pour ce concert seulement, '
                    . 'parmi celles cochées dans son profil. « Aucune » retire la surcharge.')
                . ' <select name="config_option_id" class="variant-select"></select></label></div>'
                . '<button>Surcharge</button></form>'
                . '<form method="post" action="/sets/' . (int)$set['id'] . '/items/' . (int)$it['id'] . '/move" class="inline">' . csrf_field()
                . '<button name="dir" value="up">↑</button><button name="dir" value="down">↓</button></form> '
                . '<form method="post" action="/sets/' . (int)$set['id'] . '/items/' . (int)$it['id'] . '/remove" class="inline">' . csrf_field()
                . '<button>Retirer</button></form></details>';
        }
        $list .= '</li>';
    }
    if ($currentPart !== null) {
        if ($partTotal > 0) {
            $list .= '<li class="part-total">Durée ' . e($currentPart) . ' : ' . fmt_duration($partTotal) . '</li>';
        }
    }
    $body .= '<ol class="setlist">' . $list . '</ol>'
           . ($grandTotal > 0 ? '<p><strong>Durée totale : ' . fmt_duration($grandTotal) . '</strong></p>' : '');
    if ($editable) {
        $body .= '<h2>Ajouter un morceau</h2>'
            . '<form method="post" action="/sets/' . (int)$set['id'] . '/items" class="set-add-song-form">' . csrf_field()
            . '<div class="form-grid form-grid-main-side">'
            . '<label>Morceau '
            . hint_html('Ajouter un morceau',
                'Tapez une partie du titre ou de l’auteur : la liste se filtre en direct, '
                . 'sans tenir compte des accents ni de la casse. Choisissez ensuite le morceau '
                . 'dans les résultats, au toucher ou au clavier, puis la partie du set.')
            . '<select name="song_uuid" required>' . $songOptions . '</select></label>'
            . '<label>Partie <select name="part_id">' . $partOptions . '</select></label></div>'
            . '<button type="submit">Ajouter</button></form>'
            . '<script src="/assets/set-song-picker.js?v=57" defer></script>'
            . '<h2>Ajouter une partie</h2>'
            . '<form method="post" action="/sets/' . (int)$set['id'] . '/parts">' . csrf_field()
            . '<label class="field-medium">Libellé <input name="label" placeholder="Set 2, Rappel…"></label>'
            . '<button>Ajouter la partie</button></form>';
    }
    if (can_edit_set($set, $user)) {
        $body .= '<h2>Gestion</h2>'
            . '<form method="post" action="/sets/' . (int)$set['id'] . '/duplicate" class="inline">' . csrf_field()
            . '<button>Dupliquer (nouvelle version)</button></form> '
            . '<form method="post" action="/sets/' . (int)$set['id'] . '/toggle-status" class="inline">' . csrf_field()
            . '<button>' . ($set['status'] === 'final' ? 'Repasser en brouillon' : 'Figer le set') . '</button></form> '
            . '<form method="post" action="/sets/' . (int)$set['id'] . '/delete" class="inline">' . csrf_field()
            . '<button>Supprimer</button></form>';
    }
    // Listes membres/variantes identiques pour chaque morceau : envoyées une
    // seule fois, copiées dans un formulaire quand on déplie son morceau.
    if ($editable && $items !== []) {
        $body .= '<template id="variant-options"><select>' . $memberOptions . '</select>'
            . '<select>' . $variantOptions . '</select></template>'
            . '<script>document.querySelectorAll(".variant-override-form").forEach(function(f){'
        . 'var d=f.closest("details"),m=f.querySelector(".variant-member"),v=f.querySelector(".variant-select");'
        . 'function remplir(){if(m.options.length)return;'
        . 'var l=document.getElementById("variant-options").content.cloneNode(true).querySelectorAll("select");'
        . 'm.append.apply(m,l[0].childNodes);v.append.apply(v,l[1].childNodes);m.selectedIndex=0;v.selectedIndex=0;maj();}'
        . 'function maj(){Array.prototype.forEach.call(v.options,function(o){'
        . 'var show=!o.dataset.memberId||o.dataset.memberId===m.value;'
        . 'o.hidden=!show;o.disabled=!show;});'
        . 'if(v.selectedOptions.length&&v.selectedOptions[0].disabled)v.value="";}'
        . 'm.addEventListener("change",maj);d.addEventListener("toggle",remplir);if(d.open)remplir();});</script>';
    }
    layout($set['name'], $body, $user);
    exit;
}

if (preg_match('#^/sets/(\d+)/(items|parts|duplicate|toggle-status|delete)$#', $path, $m) && $method === 'POST') {
    $user = require_login();
    csrf_check();
    $set = set_or_404((int)$m[1], $user);
    if (!can_edit_set($set, $user)) {
        http_response_code(403);
        exit('Set non modifiable par vous.');
    }
    if (in_array($m[2], ['items', 'parts'], true) && $set['status'] === 'final') {
        http_response_code(403);
        exit('Set figé ou non modifiable.');
    }
    if ($m[2] === 'items') {
        $song = song_or_404($_POST['song_uuid'] ?? '', $user);
        $partId = (int)($_POST['part_id'] ?? 0);
        $st = db()->prepare('SELECT 1 FROM partitions_set_parts WHERE id = ? AND set_id = ?');
        $st->execute([$partId, $set['id']]);
        if (!$st->fetch()) {
            flash('Partie introuvable dans ce set.');
            redirect('/sets/' . $set['id']);
        }
        if (($song['visibility'] ?? 'public') === 'private') {
            $setOwner = !empty($set['created_by_member_id']) ? (int)$set['created_by_member_id'] : null;
            if ($set['visibility'] === 'shared') {
                flash('Partition privée : impossible de l’ajouter à un set partagé. '
                    . 'Rendez-la d’abord publique, ou ajoutez-la à un set privé.');
                redirect('/sets/' . $set['id']);
            }
            if ($setOwner === null || (int)($song['owner_member_id'] ?? 0) !== $setOwner) {
                flash('Partition privée d’un autre musicien : impossible de l’ajouter à ce set privé.');
                redirect('/sets/' . $set['id']);
            }
        }
        $st = db()->prepare('SELECT COALESCE(MAX(position), -1) + 1 AS p FROM partitions_set_items WHERE set_id = ? AND part_id = ?');
        $st->execute([$set['id'], $partId]);
        db()->prepare('INSERT INTO partitions_set_items (set_id, part_id, position, song_uuid) VALUES (?,?,?,?)')
            ->execute([$set['id'], $partId, (int)$st->fetch()['p'], $song['uuid']]);
        journal((int)$user['id'], 'set.item.add', 'set', $set['id'], ['song' => $song['title']]);
    } elseif ($m[2] === 'parts') {
        $st = db()->prepare('SELECT COALESCE(MAX(sort_order), -1) + 1 AS p FROM partitions_set_parts WHERE set_id = ?');
        $st->execute([$set['id']]);
        db()->prepare('INSERT INTO partitions_set_parts (set_id, label, sort_order) VALUES (?,?,?)')
            ->execute([$set['id'], trim($_POST['label'] ?: 'Partie'), (int)$st->fetch()['p']]);
        journal((int)$user['id'], 'set.part.add', 'set', $set['id'], ['label' => trim($_POST['label'] ?? '')]);
    } elseif ($m[2] === 'duplicate') {
        $newId = in_transaction(function () use ($set, $user): int {
            db()->prepare('INSERT INTO partitions_sets (name, event_date, place, visibility, status, parent_set_id, created_by, created_by_member_id, created_at, updated_at)
                           VALUES (?,?,?,?,?,?,?,?,?,?)')
                ->execute([$set['name'] . ' (copie)', $set['event_date'], $set['place'], $set['visibility'],
                           'draft', $set['id'], $user['id'], $user['member_id'], now(), now()]);
            $newId = (int)db()->lastInsertId();
            $partMap = [];
            $st = db()->prepare('SELECT * FROM partitions_set_parts WHERE set_id = ? ORDER BY sort_order');
            $st->execute([$set['id']]);
            foreach ($st->fetchAll() as $p) {
                db()->prepare('INSERT INTO partitions_set_parts (set_id, label, sort_order) VALUES (?,?,?)')
                    ->execute([$newId, $p['label'], $p['sort_order']]);
                $partMap[$p['id']] = (int)db()->lastInsertId();
            }
            $st = db()->prepare('SELECT i.*, s.owner_member_id, s.visibility AS song_visibility
                                   FROM partitions_set_items i
                                   JOIN partitions_songs s ON s.uuid = i.song_uuid
                                  WHERE i.set_id = ? AND s.deleted_at IS NULL ORDER BY i.position');
            $st->execute([$set['id']]);
            foreach ($st->fetchAll() as $it) {
                if (!can_view_song(['visibility' => $it['song_visibility'],
                        'owner_member_id' => $it['owner_member_id']], $user)) {
                    continue;
                }
                if (($it['song_visibility'] ?? 'public') === 'private'
                    && ($set['visibility'] === 'shared'
                        || (int)($it['owner_member_id'] ?? 0) !== (int)$user['member_id'])) {
                    continue;
                }
                db()->prepare('INSERT INTO partitions_set_items
                    (set_id, part_id, position, song_uuid, transpose_semitones, capo, note, choir_level, recording, duration_override_seconds)
                    VALUES (?,?,?,?,?,?,?,?,?,?)')
                    ->execute([$newId, $partMap[$it['part_id']] ?? null, $it['position'], $it['song_uuid'],
                               $it['transpose_semitones'], $it['capo'], $it['note'], $it['choir_level'],
                               $it['recording'], $it['duration_override_seconds']]);
                $newItem = (int)db()->lastInsertId();
                db()->prepare('INSERT INTO partitions_set_item_configs (set_item_id, member_id, config_option_id)
                               SELECT ?, member_id, config_option_id FROM partitions_set_item_configs WHERE set_item_id = ?')
                    ->execute([$newItem, $it['id']]);
            }
            journal((int)$user['id'], 'set.duplicate', 'set', $newId, ['from' => (int)$set['id']]);
            return $newId;
        });
        redirect('/sets/' . $newId);
    } elseif ($m[2] === 'toggle-status') {
        $new = $set['status'] === 'final' ? 'draft' : 'final';
        db()->prepare('UPDATE partitions_sets SET status = ?, updated_at = ? WHERE id = ?')
            ->execute([$new, now(), $set['id']]);
        journal((int)$user['id'], 'set.status', 'set', $set['id'], ['status' => $new]);
    } else {
        db()->prepare('UPDATE partitions_sets SET deleted_at = ? WHERE id = ?')->execute([now(), $set['id']]);
        journal((int)$user['id'], 'set.delete', 'set', $set['id'], ['name' => $set['name']]);
        redirect('/sets');
    }
    db()->prepare('UPDATE partitions_sets SET updated_at = ? WHERE id = ?')->execute([now(), $set['id']]);
    redirect('/sets/' . $set['id']);
}

if (preg_match('#^/sets/(\d+)/items/(\d+)(/(move|remove|override-config))?$#', $path, $m) && $method === 'POST') {
    $user = require_login();
    csrf_check();
    $set = set_or_404((int)$m[1], $user);
    if (!can_edit_set($set, $user) || $set['status'] === 'final') {
        http_response_code(403);
        exit('Set figé ou non modifiable.');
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
            exit('Élément introuvable.');
        }
    }
    if ($action === 'update') {
        db()->prepare('UPDATE partitions_set_items SET transpose_semitones = ?, capo = ?, note = ?,
                       choir_level = ?, recording = ?, duration_override_seconds = ? WHERE id = ? AND set_id = ?')
            ->execute([(int)($_POST['transpose'] ?? 0),
                       ($_POST['capo'] ?? '') !== '' ? (int)$_POST['capo'] : null,
                       trim($_POST['note'] ?? ''), max(0, min(3, (int)($_POST['choir_level'] ?? 0))),
                       ($_POST['recording'] ?? '') ?: null,
                       parse_duration($_POST['duration_override'] ?? ''), $itemId, $set['id']]);
        journal((int)$user['id'], 'set.item.update', 'set', $set['id'], ['item' => $itemId]);
    } elseif ($action === 'remove') {
        // Les surcharges de variante partent avec l'élément (clé étrangère).
        db()->beginTransaction();
        db()->prepare('DELETE FROM partitions_set_item_configs WHERE set_item_id IN
                       (SELECT id FROM partitions_set_items WHERE id = ? AND set_id = ?)')
            ->execute([$itemId, $set['id']]);
        db()->prepare('DELETE FROM partitions_set_items WHERE id = ? AND set_id = ?')->execute([$itemId, $set['id']]);
        db()->commit();
        journal((int)$user['id'], 'set.item.remove', 'set', $set['id'], ['item' => $itemId]);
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
            flash('Membre introuvable.');
            redirect('/sets/' . $set['id']);
        }
        if ($optionId === 0) {
            db()->prepare('DELETE FROM partitions_set_item_configs WHERE set_item_id = ? AND member_id = ?')
                ->execute([$itemId, $memberId]);
            journal((int)$user['id'], 'set.item.override_variant', 'set', $set['id'],
                ['item' => $itemId, 'member_id' => $memberId, 'label' => null]);
        } elseif (!member_has_variant($memberId, $optionId)) {
            flash('Variante non cochée pour ' . $member['display_name']
                . ' : cochez-la d’abord dans son profil ou sa fiche admin.');
            redirect('/sets/' . $set['id']);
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
    redirect('/sets/' . $set['id']);
}

if (preg_match('#^/sets/(\d+)/pdf$#', $path, $m)) {
    $user = require_login();
    $set = set_or_404((int)$m[1], $user);
    $items = set_items((int)$set['id'], $user);
    $sections = [];
    $summary = [$set['event_date'] ?? '', $set['place'] ?? '', ''];
    foreach ($items as $it) {
        $summary[] = ($it['part_label'] ? '[' . $it['part_label'] . '] ' : '')
            . $it['title'] . ' — ' . ($it['author'] ?? '') . ' · ' . fmt_duration($it['effective_duration'])
            . ($it['note'] ? ' · ' . $it['note'] : '');
    }
    $sections[] = ['title' => $set['name'], 'lines' => $summary];
    // Paroles et doigtés de tout le set chargés en une fois. Un morceau
    // absent de la liste (supprimé) garde le refus de song_or_404().
    $st = db()->prepare('SELECT uuid, title, author, lyrics FROM partitions_songs
                          WHERE deleted_at IS NULL AND uuid IN
                                (SELECT song_uuid FROM partitions_set_items WHERE set_id = ?)');
    $st->execute([$set['id']]);
    $songs = array_column($st->fetchAll(), null, 'uuid');
    preload_song_chord_fingerings(array_column($items, 'song_uuid'));
    foreach ($items as $it) {
        $song = $songs[$it['song_uuid']] ?? song_or_404($it['song_uuid'], $user);
        $lines = array_filter([
            ($song['author'] ?? '') . '  ' . fmt_duration($it['effective_duration']),
            $it['note'] ?? '',
            '',
        ]);
        $setLyrics = transpose_lyrics($song['lyrics'] ?? '', (int)$it['transpose_semitones']);
        $fingeringLine = pdf_chord_fingerings_line(
            $setLyrics, $song['uuid'], (int)$it['transpose_semitones']);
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
