<?php
declare(strict_types=1);

// Routes : dépôts PDF/DOCX. Inclus par public/index.php.

// ---------- Dépôts PDF/DOCX ----------
if ($path === '/deposits' && $method === 'GET') {
    $user = require_login();
    $isAdmin = $user['role'] === 'admin';
    // Le déposant voit ses dépôts (hors ceux retirés de sa liste une fois
    // finalisés) ; l'administrateur voit tous les dépôts, retirés compris.
    $sql = 'SELECT d.*, m.display_name AS depositor FROM partitions_deposits d
              LEFT JOIN partitions_users u ON u.id = d.user_id
              JOIN partitions_members m ON m.id = COALESCE(d.member_id, u.member_id)'
         . ($isAdmin ? '' : ' WHERE COALESCE(d.member_id, u.member_id) = ? + 0 AND d.dismissed_at IS NULL')
         . ' ORDER BY d.deposited_at DESC';
    $st = db()->prepare($sql);
    $st->execute($isAdmin ? [] : [$user['member_id']]);
    $deposits = $st->fetchAll();
    // Filtre activé par défaut : les dépôts finalisés (intégré/refusé/annulé)
    // sont masqués à l'arrivée ; ?finalises=1 les réaffiche (choix dans l'URL).
    $showFinalized = ($_GET['finalises'] ?? '') === '1';
    $hiddenFinalized = 0;
    if (!$showFinalized) {
        $visible = [];
        foreach ($deposits as $d) {
            if (in_array($d['status'], ['integre', 'refuse', 'annule'], true)) {
                $hiddenFinalized++;
            } else {
                $visible[] = $d;
            }
        }
        $deposits = $visible;
    }
    $fmtFr = function (?string $dt, bool $year = true): string {
        if (!$dt) return '';
        $ts = strtotime($dt);
        return $ts ? date($year ? 'd/m/Y' : 'd/m', $ts) . ' à ' . date('H:i', $ts) : $dt;
    };
    $trashSvg = '<svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor"'
        . ' stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
        . '<path d="M3 6h18"/><path d="M8 6V4a1 1 0 0 1 1-1h6a1 1 0 0 1 1 1v2"/>'
        . '<path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6"/>'
        . '<path d="M10 11v6"/><path d="M14 11v6"/></svg>';
    $rows = '';
    foreach ($deposits as $d) {
        // État court du dépôt, dates au format français.
        if ($d['status'] === 'annule') {
            $state = 'Annulé' . ($d['processed_at'] ? ' le ' . $fmtFr($d['processed_at'], false) : '');
            $why = 'Dépôt déjà annulé : rien à annuler.';
        } elseif ($d['status'] === 'integre') {
            $state = 'Intégré' . ($d['processed_at'] ? ' le ' . $fmtFr($d['processed_at'], false) : '');
            $why = 'Dépôt déjà intégré à la bibliothèque : annulation impossible.';
        } elseif ($d['status'] === 'refuse') {
            $state = 'Refusé' . ($d['processed_at'] ? ' le ' . $fmtFr($d['processed_at'], false) : '');
            $why = 'Dépôt déjà refusé : annulation impossible.';
        } elseif (!empty($d['retrieved_at'])) {
            $state = 'Récupéré le ' . $fmtFr($d['retrieved_at'], false) . ' — en relecture';
            $why = 'Déjà récupéré par Muse, en relecture : annulation impossible.';
        } else {
            $state = 'En attente de récupération';
            $why = '';
        }
        // Mise à jour déclarée : préfixe explicite devant l'état.
        if (!empty($d['declared_update'])) {
            $target = deposit_update_target_title($d);
            $state = 'Mise à jour de « ' . ($target ?? $d['title']) . ' » — '
                   . lcfirst($state);
        }
        $cancellable = $d['status'] === 'a_relire' && empty($d['retrieved_at']);
        $canDownload = $d['status'] !== 'annule'
            && ($isAdmin || owns_deposit($d, $user));
        $titleText = e($d['title']) . ' — ' . e($d['author']);
        $titleHtml = $canDownload
            ? '<a href="/deposits/' . (int)$d['id'] . '/download"'
              . ' title="Télécharger le fichier déposé"'
              . ' aria-label="Télécharger le fichier déposé : ' . $titleText . '">'
              . $titleText . '</a>'
            : $titleText;
        $trash = $cancellable
            ? '<form method="post" action="/deposits/' . (int)$d['id'] . '/cancel" class="inline"'
              . ' onsubmit="return confirm(\'Annuler ce dépôt ? Le fichier sera supprimé.\')">'
              . csrf_field()
              . '<button class="trash-btn" title="Annuler le dépôt" aria-label="Annuler le dépôt">'
              . $trashSvg . '</button></form>'
            : '<button type="button" class="trash-btn is-disabled" aria-disabled="true"'
              . ' title="Annuler le dépôt" aria-label="Annuler le dépôt (impossible)"'
              . ' onclick="alert(' . e(json_encode($why, JSON_UNESCAPED_UNICODE)) . ')">'
              . $trashSvg . '</button>';
        // Retrait de la liste du déposant, une fois le dépôt finalisé
        // (intégré/refusé/annulé) : masquage seul, rien n'est effacé.
        // À ne pas confondre avec l'annulation (poubelle, avant récupération).
        $finalized = in_array($d['status'], ['integre', 'refuse', 'annule'], true);
        $dismiss = '';
        if ($finalized && empty($d['dismissed_at']) && owns_deposit($d, $user)) {
            $dismiss = '<form method="post" action="/deposits/' . (int)$d['id'] . '/dismiss" class="inline"'
              . ' onsubmit="return confirm(\'Retirer ce dépôt finalisé de votre liste ?'
              . ' Il restera conservé dans l’historique du groupe.\')">'
              . csrf_field()
              . '<button class="dismiss-btn"'
              . ' title="Retirer de ma liste (dépôt finalisé, historique conservé)"'
              . ' aria-label="Retirer ce dépôt finalisé de ma liste">Retirer de ma liste</button></form>';
        }
        $rows .= '<li class="deposit-row"><div class="deposit-head">'
               . '<span class="deposit-title">' . $titleHtml . '</span>' . $dismiss . $trash . '</div>'
               . '<div class="deposit-meta"><span class="badge">' . e($state) . '</span> '
               . '<span class="badge' . (($d['visibility'] ?? 'private') === 'private' ? ' badge-private' : '')
               . '">' . (($d['visibility'] ?? 'private') === 'private' ? 'Privée' : 'Publique') . '</span> '
               . '<span class="muted">Déposé le ' . e($fmtFr($d['deposited_at'])) . '</span>'
               . ($isAdmin ? ' <span class="muted">par ' . e($d['depositor']) . '</span>' : '')
               . ($isAdmin && !empty($d['dismissed_at'])
                    ? ' <span class="muted">· retiré de la liste du déposant le '
                      . e($fmtFr($d['dismissed_at'], false)) . '</span>' : '')
               . ($d['status'] === 'integre' && $d['song_uuid']
                    ? ' · <a href="/songs/' . e($d['song_uuid']) . '">Voir la fiche</a>' : '')
               . ($isAdmin && $canDownload
                    ? ' · <a href="/deposits/' . (int)$d['id'] . '/analyse">Analyser</a>' : '')
               . '</div>'
               . ($d['status'] === 'refuse' && $d['refusal_reason']
                    ? '<div class="note">' . e($d['refusal_reason']) . '</div>' : '')
               . '</li>';
    }
    $hiddenLabel = $hiddenFinalized . ' dépôt' . ($hiddenFinalized > 1 ? 's' : '')
        . ' finalisé' . ($hiddenFinalized > 1 ? 's' : '')
        . ' masqué' . ($hiddenFinalized > 1 ? 's' : '');
    // Interrupteur du filtre : coché = finalisés masqués (défaut). Le champ
    // caché porte l'état inverse pour distinguer « décoché » de l'arrivée
    // sans paramètre, qui doit masquer.
    $filter = '<form method="get" action="/deposits" class="deposit-filter">'
        . '<input type="hidden" name="finalises" value="' . ($showFinalized ? '0' : '1') . '">'
        . '<label><input type="checkbox" onchange="this.form.submit()"'
        . ($showFinalized ? '' : ' checked') . '> Masquer les dépôts finalisés</label>'
        . '<noscript><button>Appliquer</button></noscript>'
        . (!$showFinalized && $hiddenFinalized > 0
            ? ' <span class="muted">' . $hiddenLabel . '.</span>' : '')
        . '</form>';
    $empty = !$showFinalized && $hiddenFinalized > 0
        ? 'Aucun dépôt en cours. ' . $hiddenLabel . '.'
        : 'Aucun dépôt.';
    layout($isAdmin ? 'Dépôts du groupe' : 'Mes dépôts',
        '<h1>' . ($isAdmin ? 'Dépôts du groupe' : 'Mes dépôts') . '</h1>'
        . '<p><a class="button primary" href="/deposits/new">Déposer une partition (PDF ou DOCX)</a>'
        . ($isAdmin ? ' <a class="button" href="/deposits/texte">Analyser un texte collé</a>' : '') . '</p>'
        . $filter
        . '<ul class="songs">' . ($rows ?: '<li class="muted">' . $empty . '</li>') . '</ul>', $user);
    exit;
}
// Téléchargement du fichier déposé : déposant ou administrateur uniquement.
if (preg_match('#^/deposits/(\d+)/download$#', $path, $m) && $method === 'GET') {
    $user = require_login();
    $st = db()->prepare('SELECT * FROM partitions_deposits WHERE id = ?');
    $st->execute([(int)$m[1]]);
    $d = $st->fetch();
    if (!$d || $d['status'] === 'annule') {
        http_response_code(404);
        exit('Dépôt introuvable.');
    }
    if (!owns_deposit($d, $user) && $user['role'] !== 'admin') {
        http_response_code(403);
        exit('Réservé au déposant et à l’administrateur.');
    }
    $full = config()['storage_dir'] . '/' . $d['storage_path'];
    if (!is_file($full)) {
        http_response_code(404);
        exit('Fichier introuvable.');
    }
    journal((int)$user['id'], 'deposit.download', 'deposit', $d['id'], ['title' => $d['title']]);
    header('Content-Type: ' . ($d['file_type'] === 'pdf'
        ? 'application/pdf'
        : 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'));
    header('Content-Disposition: attachment; filename="' . basename($d['filename']) . '"');
    header('Content-Length: ' . filesize($full));
    session_write_close(); // ne bloque pas les autres pages de l'utilisateur
    readfile($full);
    exit;
}
// Analyse d'un dépôt : aperçu du brouillon, recalculé à chaque ouverture.
// Rien n'est enregistré ni publié, l'état du dépôt ne change pas.
if (preg_match('#^/deposits/(\d+)/analyse$#', $path, $m) && $method === 'GET') {
    $user = require_admin();
    $st = db()->prepare('SELECT * FROM partitions_deposits WHERE id = ?');
    $st->execute([(int)$m[1]]);
    $d = $st->fetch();
    $full = config()['storage_dir'] . '/' . ($d['storage_path'] ?? '');
    if (!$d || $d['status'] === 'annule' || !is_file($full)) {
        http_response_code(404);
        exit('Dépôt introuvable.');
    }
    session_write_close(); // ne bloque pas les autres pages pendant l'analyse
    try {
        $data = (string)file_get_contents($full);
        $content = sheet_draft_html($d['file_type'] === 'pdf'
            ? analyse_pdf($data, $d['title'], $d['author'])
            : analyse_docx($data, $d['title'], $d['author']));
    } catch (SheetUnreadable $e) {
        $content = '<p class="note">' . e($e->getMessage()) . '</p>';
    }
    layout('Analyse du dépôt',
        '<p><a href="/deposits">← Dépôts</a></p><h1>' . e($d['title']) . ' — ' . e($d['author']) . '</h1>'
        . '<p class="muted">Aperçu de l’analyse automatique : rien n’est enregistré ni publié. Comparez avec '
        . '<a href="/deposits/' . (int)$d['id'] . '/download">le fichier déposé</a>.</p>' . $content, $user);
    exit;
}
// Analyse d'un texte collé : même aperçu, rien n'est enregistré.
if ($path === '/deposits/texte' && in_array($method, ['GET', 'POST'], true)) {
    $user = require_admin();
    $input = ['title' => '', 'author' => '', 'text' => ''];
    $content = '';
    if ($method === 'POST') {
        csrf_check();
        foreach ($input as $name => $_) {
            $input[$name] = is_string($_POST[$name] ?? null) ? $_POST[$name] : '';
        }
        try {
            $content = sheet_draft_html(analyse_text($input['text'], trim($input['title']), trim($input['author'])));
        } catch (SheetUnreadable $e) {
            $content = '<p class="note">' . e($e->getMessage()) . '</p>';
        }
    }
    layout('Analyser un texte collé',
        '<p><a href="/deposits">← Dépôts</a></p><h1>Analyser un texte collé</h1>'
        . '<p class="muted">Aperçu seulement : rien n’est enregistré ni publié. Les accords doivent être '
        . 'alignés au-dessus des paroles par des espaces, ou déjà écrits entre crochets.</p>'
        . '<form method="post" action="/deposits/texte">' . csrf_field()
        . '<div class="form-grid">'
        . '<label>Titre (optionnel) <input name="title" value="' . e($input['title']) . '"></label>'
        . '<label>Auteur (optionnel) <input name="author" value="' . e($input['author']) . '"></label>'
        . '<label class="field-wide">Texte de la partition <textarea name="text" rows="14" required wrap="off"'
        . ' spellcheck="false" style="font-family:monospace;overflow-x:auto">' . "\n" . e($input['text']) . '</textarea></label>'
        . '</div><button class="primary">Analyser</button></form>' . $content, $user);
    exit;
}
// Annulation d'un dépôt pas encore récupéré par Muse (déposant ou admin).
if (preg_match('#^/deposits/(\d+)/cancel$#', $path, $m) && $method === 'POST') {
    $user = require_login();
    csrf_check();
    $st = db()->prepare('SELECT * FROM partitions_deposits WHERE id = ?');
    $st->execute([(int)$m[1]]);
    $d = $st->fetch();
    if (!$d) {
        flash('Dépôt introuvable.');
        redirect('/deposits');
    }
    if (!owns_deposit($d, $user) && $user['role'] !== 'admin') {
        http_response_code(403);
        exit('Réservé au déposant et à l’administrateur.');
    }
    if ($d['status'] !== 'a_relire' || !empty($d['retrieved_at'])) {
        flash('Annulation impossible : ce dépôt a déjà été récupéré, il est en relecture.');
        redirect('/deposits');
    }
    $full = config()['storage_dir'] . '/' . $d['storage_path'];
    if (is_file($full)) {
        unlink($full);
    }
    db()->prepare("UPDATE partitions_deposits SET status = 'annule', processed_at = ? WHERE id = ?")
        ->execute([now(), $d['id']]);
    journal((int)$user['id'], 'deposit.cancel', 'deposit', $d['id'],
        ['title' => $d['title'], 'author' => $d['author']]);
    flash('Dépôt annulé, fichier supprimé.');
    redirect('/deposits');
}
// Retrait d'un dépôt finalisé de la liste du déposant (masquage seul :
// dépôt, fichier et historique conservés, l'admin continue de tout voir).
if (preg_match('#^/deposits/(\d+)/dismiss$#', $path, $m) && $method === 'POST') {
    $user = require_login();
    csrf_check();
    $st = db()->prepare('SELECT * FROM partitions_deposits WHERE id = ?');
    $st->execute([(int)$m[1]]);
    $d = $st->fetch();
    if (!$d) {
        flash('Dépôt introuvable.');
        redirect('/deposits');
    }
    // Seul le déposant retire de sa liste ; l'admin ne le fait pas à sa place.
    if (!owns_deposit($d, $user)) {
        http_response_code(403);
        exit('Réservé au déposant : chacun retire ses dépôts de sa propre liste.');
    }
    if (!in_array($d['status'], ['integre', 'refuse', 'annule'], true)) {
        flash('Retrait impossible : ce dépôt n’est pas encore finalisé.');
        redirect('/deposits');
    }
    if (!empty($d['dismissed_at'])) {
        flash('Ce dépôt est déjà retiré de votre liste.');
        redirect('/deposits');
    }
    db()->prepare('UPDATE partitions_deposits SET dismissed_at = ?, dismissed_by_member_id = ? WHERE id = ?')
        ->execute([now(), $user['member_id'] ?? null, $d['id']]);
    journal((int)$user['id'], 'deposit.dismiss', 'deposit', $d['id'],
        ['title' => $d['title'], 'author' => $d['author'], 'status' => $d['status']]);
    flash('Dépôt retiré de votre liste. Il reste dans l’historique du groupe.');
    redirect('/deposits');
}
if ($path === '/deposits/new') {
    $user = require_login();
    if ($method === 'GET') {
        $variantSelect = '<option value="">— aucune —</option>' . implode('', array_map(
            fn($o) => '<option value="' . e($o['label']) . '">' . e($o['label']) . '</option>',
            variant_catalogue()));
        layout('Déposer une partition', '<h1>Déposer une partition</h1>'
            . '<form method="post" action="/deposits/new" enctype="multipart/form-data">' . csrf_field()
            . '<div class="form-grid">'
            . '<label class="field-wide">Fichier PDF ou DOCX <input type="file" name="file" accept=".pdf,.docx" required id="deposit-file"></label>'
            . '<label>Titre (obligatoire) <input name="title" required id="deposit-title"></label>'
            . '<label>Auteur (obligatoire) <input name="author" required></label>'
            . '<label>Durée (optionnel) <input name="duration" placeholder="m:ss, ex. 3:30"></label>'
            . '<label>Variante de jeu (optionnel) '
            . hint_html('Variante de jeu',
                'Votre façon de jouer ce morceau, parmi la liste du groupe — guitare, Cajon, Shake…')
            . ' <select name="config_label">' . $variantSelect . '</select></label>'
            . '<label class="field-wide">Commentaires (optionnel) <textarea name="comments" rows="2"></textarea></label>'
            . '</div>'
            . '<fieldset><legend>Visibilité après publication '
            . hint_html('Visibilité après publication',
                'Privée par défaut : seul vous (et l’administrateur qui relit) '
                . 'verrez la partition. Vous pourrez la rendre publique ensuite depuis sa fiche.')
            . '</legend>'
            . '<label class="check"><input type="radio" name="visibility" value="private" checked> '
            . 'Privée (moi seul)</label>'
            . '<label class="check"><input type="radio" name="visibility" value="public"> '
            . 'Publique (tout le groupe)</label>'
            . '</fieldset>'
            . '<button class="primary">Déposer</button></form>'
            . '<script>document.getElementById("deposit-file").addEventListener("change",function(){'
            . 'var t=document.getElementById("deposit-title");'
            . 'if(!t.value&&this.files[0]){t.value=this.files[0].name.replace(/\.(pdf|docx)$/i,"").replace(/[-_]+/g," ");}});</script>',
            $user);
        exit;
    }
    csrf_check();
    $title = trim($_POST['title'] ?? '');
    $author = trim($_POST['author'] ?? '');
    if ($title === '' || $author === '' || empty($_FILES['file']['tmp_name'])) {
        flash('Titre, auteur et fichier sont obligatoires.');
        redirect('/deposits/new');
    }
    $file = $_FILES['file'];
    [$ext, $uploadError] = validate_partition_upload($file);
    if ($uploadError !== null) {
        flash($uploadError);
        redirect('/deposits/new');
    }
    $pending = [
        'filename' => basename($file['name']), 'ext' => $ext,
        'size' => (int)$file['size'], 'title' => $title, 'author' => $author,
        'duration_seconds' => parse_duration($_POST['duration'] ?? ''),
        'comments' => trim($_POST['comments'] ?? ''),
        'config_label' => in_array(trim($_POST['config_label'] ?? ''),
            array_column(variant_catalogue(), 'label'), true)
            ? trim($_POST['config_label']) : '',
        'visibility' => ($_POST['visibility'] ?? 'private') === 'public' ? 'public' : 'private',
    ];
    // Doublons/mises à jour (plan du 20/12/2026) : si un similaire existe
    // (bibliothèque publiée ou dépôt en attente/en relecture), écran de
    // choix avant enregistrement — jamais bloquant définitivement.
    $similars = find_similar_partitions($title, null, (int)$user['member_id'], $user['role'] === 'admin');
    cleanup_pending_deposits();
    $stored = bin2hex(random_bytes(16)) . '.' . $ext;
    if ($similars !== []) {
        $dir = config()['storage_dir'] . '/pending';
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        if (!move_uploaded_file($file['tmp_name'], $dir . '/' . $stored)) {
            flash('Échec de l’enregistrement du fichier.');
            redirect('/deposits/new');
        }
        $pending['stored_path'] = 'pending/' . $stored;
        start_session();
        $_SESSION['pending_deposit'] = $pending;
        $items = '';
        foreach ($similars as $s) {
            $origin = $s['origin'] === 'song'
                ? 'déjà dans la bibliothèque du groupe'
                : 'dépôt en attente de relecture'
                  . (!empty($s['depositor']) ? ' par ' . e($s['depositor']) : '');
            $value = $s['origin'] === 'song'
                ? 'song:' . $s['uuid'] : 'deposit:' . $s['deposit_id'];
            $items .= '<li class="deposit-row"><div class="deposit-head">'
                . '<span class="deposit-title">' . e($s['title'])
                . ($s['author'] !== '' ? ' — ' . e($s['author']) : '') . '</span></div>'
                . '<div class="deposit-meta"><span class="muted">' . $origin . '</span></div>'
                . '<form method="post" action="/deposits/confirm">' . csrf_field()
                . '<button class="primary" name="choice" value="' . e($value) . '">'
                . 'C’est une mise à jour de cette partition</button></form></li>';
        }
        layout('Partition similaire détectée',
            '<h1>Une partition similaire existe déjà</h1>'
            . '<p>Vous déposez « ' . e($title) . ' » de ' . e($author) . '. '
            . 'Est-ce une mise à jour d’une partition existante, ou une autre version ?</p>'
            . '<ul class="songs">' . $items . '</ul>'
            . '<form method="post" action="/deposits/confirm">' . csrf_field()
            . '<button class="primary" name="choice" value="independent">'
            . 'C’est une autre version / un autre morceau</button></form>'
            . '<form method="post" action="/deposits/confirm">' . csrf_field()
            . '<button name="choice" value="cancel">Annuler le dépôt</button></form>',
            $user);
        exit;
    }
    $dir = config()['storage_dir'] . '/deposits';
    if (!is_dir($dir)) {
        mkdir($dir, 0775, true);
    }
    if (!move_uploaded_file($file['tmp_name'], $dir . '/' . $stored)) {
        flash('Échec de l’enregistrement du fichier.');
        redirect('/deposits/new');
    }
    $pending['stored_path'] = 'deposits/' . $stored;
    finalize_deposit($user, $pending, null);
    flash('Dépôt enregistré, statut : à relire. Merci !');
    redirect('/deposits');
}
// Confirmation après l'écran « partition similaire » : mise à jour déclarée,
// autre version indépendante, ou annulation (fichier en attente supprimé).
if ($path === '/deposits/confirm' && $method === 'POST') {
    $user = require_login();
    csrf_check();
    start_session();
    $pending = $_SESSION['pending_deposit'] ?? null;
    unset($_SESSION['pending_deposit']);
    if (!$pending || empty($pending['stored_path'])) {
        flash('Dépôt en attente introuvable, recommencez le dépôt.');
        redirect('/deposits/new');
    }
    $fullPending = config()['storage_dir'] . '/' . $pending['stored_path'];
    $choice = $_POST['choice'] ?? '';
    if ($choice === 'cancel') {
        if (is_file($fullPending)) {
            unlink($fullPending);
        }
        flash('Dépôt annulé.');
        redirect('/deposits');
    }
    $target = null;
    if ($choice !== 'independent') {
        // Le choix doit viser un similaire encore détecté à cet instant.
        foreach (find_similar_partitions($pending['title'], null, (int)$user['member_id'], $user['role'] === 'admin') as $s) {
            $value = $s['origin'] === 'song'
                ? 'song:' . $s['uuid'] : 'deposit:' . $s['deposit_id'];
            if ($value === $choice) {
                $target = $s;
                break;
            }
        }
        if ($target === null) {
            if (is_file($fullPending)) {
                unlink($fullPending);
            }
            flash('Partition similaire introuvable, recommencez le dépôt.');
            redirect('/deposits/new');
        }
    }
    $dir = config()['storage_dir'] . '/deposits';
    if (!is_dir($dir)) {
        mkdir($dir, 0775, true);
    }
    $stored = basename($pending['stored_path']);
    if (!is_file($fullPending) || !rename($fullPending, $dir . '/' . $stored)) {
        flash('Échec de l’enregistrement du fichier.');
        redirect('/deposits/new');
    }
    $pending['stored_path'] = 'deposits/' . $stored;
    finalize_deposit($user, $pending, $target);
    flash($target
        ? 'Dépôt enregistré comme mise à jour de « ' . $target['title'] . ' », statut : à relire. Merci !'
        : 'Dépôt enregistré, statut : à relire. Merci !');
    redirect('/deposits');
}
