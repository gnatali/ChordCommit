<?php
declare(strict_types=1);

// Routes : dépôts PDF/DOCX. Inclus par public/index.php.

// ---------- Dépôts PDF/DOCX ----------
if ($path === '/deposits' && $method === 'GET') {
    $user = require_login();
    $isAdmin = $user['role'] === 'admin';
    // Le déposant voit ses dépôts (hors ceux retirés de sa liste une fois
    // finalisés) ; l'administrateur voit tous les dépôts, retirés compris.
    $sql = 'SELECT d.*, m.display_name AS depositor, r.edited_at AS draft_edited_at,
                   s.deleted_at AS song_deleted_at FROM partitions_deposits d
              LEFT JOIN partitions_deposit_drafts r ON r.deposit_id = d.id
              LEFT JOIN partitions_users u ON u.id = d.user_id
              LEFT JOIN partitions_songs s ON s.uuid = d.song_uuid
              JOIN partitions_members m ON m.id = COALESCE(d.member_id, u.member_id)'
         . ($isAdmin ? '' : ' WHERE COALESCE(d.member_id, u.member_id) = ? + 0 AND d.dismissed_at IS NULL')
         . ' ORDER BY d.deposited_at DESC';
    $st = db()->prepare($sql);
    $st->execute($isAdmin ? [] : [$user['member_id']]);
    $deposits = $st->fetchAll();
    // Filtre activé par défaut : les dépôts finalisés (intégré/refusé/annulé)
    // sont masqués à l'arrivée ; ?finalises=1 les réaffiche (choix dans l'URL).
    // Onglet « Terminés » du téléphone : ?finalises=seuls, sans les autres.
    $onlyFinalized = ($_GET['finalises'] ?? '') === 'seuls';
    $showFinalized = $onlyFinalized || ($_GET['finalises'] ?? '') === '1';
    if ($onlyFinalized) {
        $deposits = array_filter($deposits, fn($d) => in_array($d['status'], ['integre', 'refuse', 'annule'], true));
    }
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
        return $ts ? date($year ? 'd/m/Y' : 'd/m', $ts) . ' ' . t('à') . ' ' . date('H:i', $ts) : $dt;
    };
    $trashSvg = '<svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor"'
        . ' stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
        . '<path d="M3 6h18"/><path d="M8 6V4a1 1 0 0 1 1-1h6a1 1 0 0 1 1 1v2"/>'
        . '<path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6"/>'
        . '<path d="M10 11v6"/><path d="M14 11v6"/></svg>';
    $rows = '';
    $cancelConfirm = t('Annuler ce dépôt ? Le fichier sera supprimé.');
    $dismissConfirm = t('Retirer ce dépôt finalisé de votre liste ? Il restera conservé dans l’historique du groupe.');
    foreach ($deposits as $d) {
        // État court du dépôt, dates au format français.
        if ($d['status'] === 'annule') {
            $state = t('Annulé') . ($d['processed_at'] ? ' ' . t('le') . ' ' . $fmtFr($d['processed_at'], false) : '');
            $why = t('Dépôt déjà annulé : rien à annuler.');
        } elseif ($d['status'] === 'integre') {
            $state = t('Intégré') . ($d['processed_at'] ? ' ' . t('le') . ' ' . $fmtFr($d['processed_at'], false) : '');
            $why = t('Dépôt déjà intégré à la bibliothèque : annulation impossible.');
        } elseif ($d['status'] === 'refuse') {
            $state = t('Refusé') . ($d['processed_at'] ? ' ' . t('le') . ' ' . $fmtFr($d['processed_at'], false) : '');
            $why = t('Dépôt déjà refusé : annulation impossible.');
        } elseif (!empty($d['retrieved_at'])) {
            $state = t('Récupéré le %s — en relecture', $fmtFr($d['retrieved_at'], false));
            $why = t('Déjà récupéré par Muse, en relecture : annulation impossible.');
        } elseif (!empty($d['draft_edited_at'])) {
            $state = t('En relecture depuis le') . ' ' . $fmtFr($d['draft_edited_at'], false);
            $why = t('Dépôt déjà en relecture : annulation impossible.');
        } else {
            $state = t('En attente de relecture');
            $why = '';
        }
        // Mise à jour déclarée : préfixe explicite devant l'état.
        if (!empty($d['declared_update'])) {
            $target = deposit_update_target_title($d);
            $state = t('Mise à jour de « %s »', ($target ?? $d['title'])) . ' — '
                   . lcfirst($state);
        }
        $cancellable = $d['status'] === 'a_relire' && empty($d['retrieved_at'])
            && empty($d['draft_edited_at']);
        $canDownload = $d['status'] !== 'annule'
            && ($isAdmin || owns_deposit($d, $user));
        $titleText = e($d['title']) . ' — ' . e($d['author']);
        $titleHtml = $canDownload
            ? '<a href="/deposits/' . (int)$d['id'] . '/download"'
              . ' title="' . t('Télécharger le fichier déposé') . '"'
              . ' aria-label="' . t('Télécharger le fichier déposé :') . ' ' . $titleText . '">'
              . $titleText . '</a>'
            : $titleText;
        $trash = $cancellable
            ? '<form method="post" action="/deposits/' . (int)$d['id'] . '/cancel" class="inline"'
              . app_confirm_attr($cancelConfirm) . '>'
              . csrf_field()
              . '<button class="trash-btn" title="' . t('Annuler le dépôt') . '" aria-label="' . t('Annuler le dépôt') . '">'
              . $trashSvg . '</button></form>'
            : '<button type="button" class="trash-btn is-disabled" aria-disabled="true"'
              . ' title="' . t('Annuler le dépôt') . '" aria-label="' . t('Annuler le dépôt (impossible)') . '"'
              . ' onclick="alert(' . e(json_encode($why, JSON_UNESCAPED_UNICODE)) . ')">'
              . $trashSvg . '</button>';
        // Retrait de la liste du déposant, une fois le dépôt finalisé
        // (intégré/refusé/annulé) : masquage seul, rien n'est effacé.
        // À ne pas confondre avec l'annulation (poubelle, avant récupération).
        $finalized = in_array($d['status'], ['integre', 'refuse', 'annule'], true);
        $dismiss = '';
        $dismissable = $finalized && empty($d['dismissed_at']) && owns_deposit($d, $user);
        if ($dismissable) {
            $dismiss = '<form method="post" action="/deposits/' . (int)$d['id'] . '/dismiss" class="inline"'
              . app_confirm_attr($dismissConfirm) . '>'
              . csrf_field()
              . '<button class="dismiss-btn"'
              . ' title="' . t('Retirer de ma liste (dépôt finalisé, historique conservé)') . '"'
              . ' aria-label="' . t('Retirer ce dépôt finalisé de ma liste') . '">' . t('Retirer de ma liste') . '</button></form>';
        }
        // Téléphone : une ligne touchable, les actions dans son menu.
        $url = '/deposits/' . (int)$d['id'];
        $songUrl = $d['status'] === 'integre' && $d['song_uuid'] && $d['song_deleted_at'] === null ? '/songs/' . $d['song_uuid'] : null;
        $toReview = $isAdmin && $d['status'] === 'a_relire';
        [$icon, $tone] = match ($d['status']) {
            'integre' => ['coche', 'ok'], 'refuse', 'annule' => ['croix', 'non'], default => ['horloge', ''],
        };
        $mobileRow = app_row_html(app_badge_icon($icon, $tone), $d['title'],
            ($isAdmin ? t('Par') . ' ' . $d['depositor'] . ' · ' : '') . $state,
            app_menu_button('depot-' . (int)$d['id'], $d['title'], [
                $toReview ? ['icone' => 'crayon', 'nom' => t('Relire et décider'), 'url' => $url . '/relecture'] : null,
                $songUrl ? ['icone' => 'note', 'nom' => t('Voir la fiche'), 'url' => $songUrl] : null,
                $canDownload ? ['icone' => 'pdf', 'nom' => t('Télécharger le fichier'), 'url' => $url . '/download'] : null,
                $dismissable ? ['icone' => 'oeil', 'nom' => t('Retirer de ma liste'), 'sous' => t('L’historique est gardé'),
                    'post' => $url . '/dismiss', 'confirm' => $dismissConfirm] : null,
                $cancellable ? ['icone' => 'jeter', 'nom' => t('Annuler le dépôt'), 'sous' => t('Le fichier sera supprimé'),
                    'post' => $url . '/cancel', 'confirm' => $cancelConfirm, 'danger' => true] : null,
            ], t('Actions pour') . ' ' . $d['title']),
            $toReview ? $url . '/relecture' : $songUrl, ($d['visibility'] ?? 'private') === 'private');
        $rows .= '<li class="deposit-row">' . $mobileRow . '<div class="hors-app"><div class="deposit-head">'
               . '<span class="deposit-title">' . $titleHtml . '</span>' . $dismiss . $trash . '</div>'
               . '<div class="deposit-meta"><span class="badge">' . e($state) . '</span> '
               . '<span class="badge' . (($d['visibility'] ?? 'private') === 'private' ? ' badge-private' : '')
               . '">' . (($d['visibility'] ?? 'private') === 'private' ? t('Privée') : t('Publique')) . '</span> '
               . '<span class="muted">' . t('Déposé le') . ' ' . e($fmtFr($d['deposited_at'])) . '</span>'
               . ($isAdmin ? ' <span class="muted">' . t('par') . ' ' . e($d['depositor']) . '</span>' : '')
               . ($isAdmin && !empty($d['dismissed_at'])
                    ? ' <span class="muted">· ' . t('retiré de la liste du déposant le') . ' '
                      . e($fmtFr($d['dismissed_at'], false)) . '</span>' : '')
               . ($d['status'] === 'integre' && $d['song_uuid'] && $d['song_deleted_at'] === null
                    ? ' · <a href="/songs/' . e($d['song_uuid']) . '">' . t('Voir la fiche') . '</a>' : '')
               . '</div>'
               . ($isAdmin && $d['status'] === 'a_relire'
                    ? '<p class="actions"><a class="button" href="/deposits/' . (int)$d['id']
                      . '/relecture">' . t('Relire et décider') . '</a></p>' : '') . '</div>'
               . ($d['status'] === 'refuse' && $d['refusal_reason']
                    ? '<div class="note">' . e($d['refusal_reason']) . '</div>' : '')
               . '</li>';
    }
    $hiddenLabel = $hiddenFinalized . ' ' . t('dépôt%1$s finalisé%1$s masqué%1$s', $hiddenFinalized > 1 ? 's' : '');
    // Interrupteur du filtre : coché = finalisés masqués (défaut). Le champ
    // caché porte l'état inverse pour distinguer « décoché » de l'arrivée
    // sans paramètre, qui doit masquer.
    $filter = '<form method="get" action="/deposits" class="deposit-filter hors-app">'
        . '<input type="hidden" name="finalises" value="' . ($showFinalized ? '0' : '1') . '">'
        . '<label><input type="checkbox" onchange="this.form.submit()"'
        . ($showFinalized ? '' : ' checked') . '> ' . t('Masquer les dépôts finalisés') . '</label>'
        . '<noscript><button>' . t('Appliquer') . '</button></noscript>'
        . (!$showFinalized && $hiddenFinalized > 0
            ? ' <span class="muted">' . $hiddenLabel . '.</span>' : '')
        . '</form>';
    $empty = !$showFinalized && $hiddenFinalized > 0
        ? t('Aucun dépôt en cours. %s.', $hiddenLabel)
        : t('Aucun dépôt.');
    layout($isAdmin ? t('Dépôts du groupe') : t('Mes dépôts'),
        '<h1>' . ($isAdmin ? t('Dépôts du groupe') : t('Mes dépôts')) . '</h1>'
        . '<p class="actions hors-app"><a class="button primary" href="/deposits/new">' . t('Déposer une partition (PDF ou DOCX)') . '</a>'
        . ' <a class="button primary" href="/deposits/photo">' . t('Photographier une partition') . '</a>'
        . ($isAdmin ? ' <a class="button" href="/deposits/texte">' . t('Analyser un texte collé') . '</a>' : '') . '</p>'
        . $filter
        . app_segment_links_html([['/deposits', $isAdmin ? t('À relire') : t('En cours'), !$showFinalized],
            ['/deposits?finalises=seuls', t('Terminés'), $onlyFinalized]], t('Dépôts affichés'))
        . '<ul class="songs">' . ($rows ?: '<li class="muted">' . $empty . '</li>') . '</ul>' . app_add_song_html($user),
        $user, ['titre' => t('Dépôts')]);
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
        exit(t('Dépôt introuvable.'));
    }
    if (!owns_deposit($d, $user) && $user['role'] !== 'admin') {
        http_response_code(403);
        exit(t('Réservé au déposant et à l’administrateur.'));
    }
    $full = config()['storage_dir'] . '/' . $d['storage_path'];
    if (!is_file($full)) {
        http_response_code(404);
        exit(t('Fichier introuvable.'));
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
// Analyse d'un texte collé : aperçu, puis création d'une partition si voulu.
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
            $draft = analyse_text($input['text'], trim($input['title']), trim($input['author']));
            $content = sheet_draft_html($draft) . text_draft_form($draft, trim($input['title']), trim($input['author']));
        } catch (SheetUnreadable $e) {
            $content = '<p class="note">' . e($e->getMessage()) . '</p>';
        }
    }
    layout(t('Analyser un texte collé'),
        '<p class="hors-app"><a href="/deposits">' . t('← Dépôts') . '</a></p><h1>' . t('Analyser un texte collé') . '</h1>'
        . '<p class="muted">' . t('Rien n’est enregistré avant de créer la partition. Les accords doivent être alignés au-dessus des paroles par des espaces, ou déjà écrits entre crochets.') . '</p>'
        . '<form method="post" action="/deposits/texte">' . csrf_field()
        . '<div class="form-grid">'
        . '<label>' . t('Titre (optionnel)') . ' <input name="title" value="' . e($input['title']) . '"></label>'
        . '<label>' . t('Auteur (optionnel)') . ' <input name="author" value="' . e($input['author']) . '"></label>'
        . '<label class="field-wide">' . t('Texte de la partition') . ' <textarea name="text" rows="14" required wrap="off"'
        . ' spellcheck="false" style="font-family:monospace;overflow-x:auto">' . "\n" . e($input['text']) . '</textarea></label>'
        . '</div>' . ($content === '' ? '<div class="pied"><button class="primary">' . t('Analyser') . '</button></div>'
            : '<button class="primary">' . t('Analyser') . '</button>') . '</form>' . $content, $user,
        ['titre' => t('Coller un texte'), 'retour' => '/deposits', 'modale' => true, 'classe' => 'sans-h1']);
    exit;
}
// Annulation d'un dépôt dont la relecture n'a pas commencé (déposant ou admin).
if (preg_match('#^/deposits/(\d+)/cancel$#', $path, $m) && $method === 'POST') {
    $user = require_login();
    csrf_check();
    $st = db()->prepare('SELECT * FROM partitions_deposits WHERE id = ?');
    $st->execute([(int)$m[1]]);
    $d = $st->fetch();
    if (!$d) {
        flash(t('Dépôt introuvable.'));
        redirect('/deposits');
    }
    if (!owns_deposit($d, $user) && $user['role'] !== 'admin') {
        http_response_code(403);
        exit(t('Réservé au déposant et à l’administrateur.'));
    }
    // Condition dans la requête : une relecture commencée au même instant gagne.
    $st = db()->prepare("UPDATE partitions_deposits SET status = 'annule', processed_at = ?
                          WHERE id = ? AND status = 'a_relire' AND retrieved_at IS NULL
                            AND NOT EXISTS (SELECT 1 FROM partitions_deposit_drafts r
                                             WHERE r.deposit_id = partitions_deposits.id AND r.edited_at IS NOT NULL)");
    $st->execute([now(), $d['id']]);
    if ($st->rowCount() !== 1) {
        flash(t('Annulation impossible : ce dépôt est déjà en relecture ou traité.'));
        redirect('/deposits');
    }
    draft_delete((int)$d['id']);
    $full = config()['storage_dir'] . '/' . $d['storage_path'];
    if (is_file($full)) {
        unlink($full);
    }
    journal((int)$user['id'], 'deposit.cancel', 'deposit', $d['id'],
        ['title' => $d['title'], 'author' => $d['author']]);
    flash(t('Dépôt annulé, fichier supprimé.'));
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
        flash(t('Dépôt introuvable.'));
        redirect('/deposits');
    }
    // Seul le déposant retire de sa liste ; l'admin ne le fait pas à sa place.
    if (!owns_deposit($d, $user)) {
        http_response_code(403);
        exit(t('Réservé au déposant : chacun retire ses dépôts de sa propre liste.'));
    }
    if (!in_array($d['status'], ['integre', 'refuse', 'annule'], true)) {
        flash(t('Retrait impossible : ce dépôt n’est pas encore finalisé.'));
        redirect('/deposits');
    }
    if (!empty($d['dismissed_at'])) {
        flash(t('Ce dépôt est déjà retiré de votre liste.'));
        redirect('/deposits');
    }
    db()->prepare('UPDATE partitions_deposits SET dismissed_at = ?, dismissed_by_member_id = ? WHERE id = ?')
        ->execute([now(), $user['member_id'] ?? null, $d['id']]);
    journal((int)$user['id'], 'deposit.dismiss', 'deposit', $d['id'],
        ['title' => $d['title'], 'author' => $d['author'], 'status' => $d['status']]);
    flash(t('Dépôt retiré de votre liste. Il reste dans l’historique du groupe.'));
    redirect('/deposits');
}
if ($path === '/deposits/new') {
    $user = require_login();
    if ($method === 'GET') {
        layout(t('Déposer une partition'), '<h1>' . t('Déposer une partition') . '</h1>'
            . '<p>' . t('Partition sur papier ?') . ' <a href="/deposits/photo">' . t('Photographiez-la') . '</a>.</p>'
            . '<form method="post" action="/deposits/new" enctype="multipart/form-data">' . csrf_field()
            . '<div class="form-grid">'
            . '<label class="field-wide">' . t('Fichier PDF ou DOCX') . ' <input type="file" name="file" accept=".pdf,.docx" required id="deposit-file"></label>'
            . deposit_common_fields() . '</div>' . deposit_visibility_field()
            . '<div class="pied"><button class="primary">' . t('Déposer') . '</button></div></form>'
            . '<script>document.getElementById("deposit-file").addEventListener("change",function(){'
            . 'var t=document.getElementById("deposit-title");'
            . 'if(!t.value&&this.files[0]){t.value=this.files[0].name.replace(/\.(pdf|docx)$/i,"").replace(/[-_]+/g," ");}});</script>',
            $user, ['titre' => t('Importer un fichier'), 'retour' => '/deposits', 'modale' => true, 'classe' => 'sans-h1']);
        exit;
    }
    csrf_check();
    $pending = deposit_fields($_POST);
    if ($pending['title'] === '' || $pending['author'] === '' || empty($_FILES['file']['tmp_name'])) {
        flash(t('Titre, auteur et fichier sont obligatoires.'));
        redirect('/deposits/new');
    }
    $file = $_FILES['file'];
    [$ext, $uploadError] = validate_partition_upload($file);
    if ($uploadError !== null) {
        flash($uploadError);
        redirect('/deposits/new');
    }
    $pending += ['filename' => basename($file['name']), 'ext' => $ext, 'size' => (int)$file['size']];
    $similars = deposit_receive($user, $pending, fn(string $to): bool => move_uploaded_file($file['tmp_name'], $to));
    if ($similars === null) {
        flash(t('Échec de l’enregistrement du fichier.'));
        redirect('/deposits/new');
    }
    if ($similars !== []) {
        layout(t('Partition similaire détectée'), deposit_similar_html($pending, $similars), $user, ['titre' => t('Déposer'), 'modale' => true]);
        exit;
    }
    flash(t('Dépôt enregistré, statut : à relire. Merci !'));
    redirect('/deposits');
}
// Dépôt par photo : l'écran prépare les pages dans le navigateur, puis les
// envoie ensemble ; la réponse JSON indique la page suivante.
if ($path === '/deposits/photo' && in_array($method, ['GET', 'POST'], true)) {
    $user = require_login();
    if ($method === 'GET') {
        // Vignettes : images créées par la page elle-même (adresses blob:).
        header(str_replace("img-src 'self' data:", "img-src 'self' data: blob:",
            'Content-Security-Policy: ' . security_headers(config())['Content-Security-Policy']));
        header('Cache-Control: no-store');
        layout(t('Photographier une partition'), photo_deposit_html($user), $user,
            ['titre' => t('Photographier'), 'retour' => '/deposits', 'modale' => true, 'classe' => 'sans-h1']);
        exit;
    }
    json_csrf_check([]);
    $pending = deposit_fields($_POST);
    [$photos, $error] = photos_read($_FILES['photos'] ?? null);
    if ($error === null && ($pending['title'] === '' || $pending['author'] === '')) {
        $error = t('Titre et auteur sont obligatoires.');
    }
    if ($error !== null) {
        json_out(['error' => $error], 422);
    }
    $pdf = photos_pdf($photos);
    $pending += ['filename' => photos_filename($pending['title']), 'ext' => 'pdf', 'size' => strlen($pdf)];
    unset($photos);
    $similars = deposit_receive($user, $pending,
        fn(string $to): bool => file_put_contents($to, $pdf) === strlen($pdf));
    if ($similars === null) {
        json_out(['error' => t('Échec de l’enregistrement. Vos photos sont toujours ici : réessayez.')], 500);
    }
    if ($similars === []) {
        flash(t('Dépôt enregistré, statut : à relire. Merci !'));
    }
    json_out(['location' => $similars === [] ? '/deposits' : '/deposits/confirm']);
}
// Choix à faire après un dépôt par photo ressemblant à une partition existante.
if ($path === '/deposits/confirm' && $method === 'GET') {
    $user = require_login();
    start_session();
    $pending = $_SESSION['pending_deposit'] ?? null;
    if (!$pending) {
        redirect('/deposits');
    }
    layout(t('Partition similaire détectée'), deposit_similar_html($pending,
        find_similar_partitions($pending['title'], null, (int)$user['member_id'], $user['role'] === 'admin')), $user,
        ['titre' => t('Déposer'), 'modale' => true]);
    exit;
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
        flash(t('Dépôt en attente introuvable, recommencez le dépôt.'));
        redirect('/deposits/new');
    }
    $fullPending = config()['storage_dir'] . '/' . $pending['stored_path'];
    $choice = $_POST['choice'] ?? '';
    if ($choice === 'cancel') {
        if (is_file($fullPending)) {
            unlink($fullPending);
        }
        flash(t('Dépôt annulé.'));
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
            flash(t('Partition similaire introuvable, recommencez le dépôt.'));
            redirect('/deposits/new');
        }
    }
    $dir = config()['storage_dir'] . '/deposits';
    if (!is_dir($dir)) {
        mkdir($dir, 0775, true);
    }
    $stored = basename($pending['stored_path']);
    if (!is_file($fullPending) || !rename($fullPending, $dir . '/' . $stored)) {
        flash(t('Échec de l’enregistrement du fichier.'));
        redirect('/deposits/new');
    }
    $pending['stored_path'] = 'deposits/' . $stored;
    finalize_deposit($user, $pending, $target);
    flash($target
        ? t('Dépôt enregistré comme mise à jour de « %s », statut : à relire. Merci !', $target['title'])
        : t('Dépôt enregistré, statut : à relire. Merci !'));
    redirect('/deposits');
}
