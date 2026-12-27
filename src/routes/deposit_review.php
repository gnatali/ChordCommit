<?php
declare(strict_types=1);

// Routes : relecture et décision sur un dépôt. Inclus par public/index.php.

// PDF déposé, affiché à côté du brouillon : administrateur seulement.
if (preg_match('#^/deposits/(\d+)/original$#', $path, $m) && $method === 'GET') {
    require_admin();
    $deposit = review_deposit((int)$m[1]);
    $full = config()['storage_dir'] . '/' . ($deposit['storage_path'] ?? '');
    if (!$deposit || $deposit['status'] === 'annule' || $deposit['file_type'] !== 'pdf' || !is_file($full)) {
        http_response_code(404);
        exit(t('Fichier introuvable.'));
    }
    // Seule exception aux cadres refusés : le site affiche son propre PDF.
    header("Content-Security-Policy: frame-ancestors 'self'");
    header('X-Frame-Options: SAMEORIGIN');
    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="' . basename($deposit['filename']) . '"');
    header('Content-Length: ' . filesize($full));
    session_write_close(); // ne bloque pas les autres pages de l'utilisateur
    readfile($full);
    exit;
}

// Une photo d'un dépôt fait par photo, pour la lecture dans le navigateur.
if (preg_match('#^/deposits/(\d+)/photos/(\d{1,2})$#', $path, $m) && $method === 'GET') {
    require_admin();
    $deposit = review_deposit((int)$m[1]);
    $photo = $deposit && $deposit['status'] === 'a_relire' && deposit_photos_count($deposit) > 0
        ? photos_from_pdf((string)file_get_contents(config()['storage_dir'] . '/' . $deposit['storage_path']))[(int)$m[2] - 1] ?? null
        : null;
    if ($photo === null) {
        http_response_code(404);
        exit(t('Photo introuvable.'));
    }
    header('Content-Type: image/jpeg');
    header('Content-Length: ' . strlen($photo));
    echo $photo;
    exit;
}

// Mots lus sur les photos par assets/photo-read.js : placement des accords,
// puis remplissage du brouillon.
if (preg_match('#^/deposits/(\d+)/lecture$#', $path, $m) && $method === 'POST') {
    require_admin();
    json_csrf_check([]);
    $deposit = review_deposit((int)$m[1]);
    if (!$deposit || $deposit['status'] !== 'a_relire' || deposit_photos_count($deposit) === 0) {
        json_out(['error' => t('Ce dépôt n’est plus à relire, ou ne contient pas de photos.')], 404);
    }
    $body = json_body();
    $pages = photo_pages_check($body['pages'] ?? null);
    if ($pages === null || count($pages) !== deposit_photos_count($deposit) || !is_int($body['revision'] ?? null)) {
        json_out(['error' => t('Lecture des photos incomplète : rechargez la page.')], 422);
    }
    try {
        $read = analyse_photos($pages, $deposit['title'], $deposit['author']);
        draft_store($deposit, $read, $read['lyrics'] === '' ? t('Aucun texte lisible sur ces photos : saisissez-le à la main.') : null,
            $body['revision']);
    } catch (ReviewConflict $e) {
        json_out(['error' => $e->getMessage()], 409);
    }
    flash(t('Photos lues : comparez le brouillon avec l’original avant de publier.'));
    json_out(['location' => '/deposits/' . (int)$deposit['id'] . '/relecture']);
}

if (preg_match('#^/deposits/(\d+)/relecture$#', $path, $m) && in_array($method, ['GET', 'POST'], true)) {
    $user = require_admin();
    if ($method === 'POST') {
        csrf_check();
    }
    $deposit = review_deposit((int)$m[1]);
    if (!$deposit) {
        http_response_code(404);
        exit(t('Dépôt introuvable.'));
    }
    if ($deposit['status'] !== 'a_relire') {
        flash(t('Ce dépôt est déjà traité ou annulé : il n’y a plus rien à relire.'));
        redirect('/deposits?finalises=1');
    }
    $here = '/deposits/' . (int)$deposit['id'] . '/relecture';
    if ($method === 'GET') {
        review_page($user, $deposit);
        exit;
    }
    $post = fn(string $name): string => is_string($_POST[$name] ?? null) ? $_POST[$name] : '';
    $action = $post('action');
    if ($action === 'analyse') {
        draft_analyse($deposit);
        flash(t('Analyse relancée : le brouillon repart du fichier déposé.'));
        redirect($here);
    }
    if ($action === 'refuse') {
        $reason = trim($post('reason'));
        if ($reason === '' || mb_strlen($reason) > 1000) {
            http_response_code(422);
            review_page($user, $deposit, null, t('Le motif du refus est obligatoire (1000 caractères au plus).'));
            exit;
        }
        try {
            deposit_refuse($user, $deposit, $reason);
        } catch (ReviewConflict $e) {
            flash($e->getMessage());
            redirect('/deposits');
        }
        deposit_notify($user, $deposit, false, $reason);
        flash(t('Dépôt refusé. Le motif est affiché au déposant.'));
        redirect('/deposits');
    }
    if (!in_array($action, ['save', 'create', 'replace'], true)) {
        http_response_code(422);
        exit(t('Action inconnue.'));
    }
    $values = ['lyrics' => $post('lyrics'), 'tablature' => $post('tablature')];
    foreach (['title', 'author', 'song_key', 'capo', 'tempo', 'duration'] as $name) {
        $values[$name] = trim($post($name));
    }
    // Page ouverte avant l'arrivée de ce champ : instrument du brouillon inchangé.
    $values['instrument'] = isset($_POST['instrument'])
        ? instrument_name($_POST['instrument']) : song_instrument(deposit_draft($deposit));
    [$fields, $error] = draft_fields($values);
    if ($error !== null) {
        http_response_code(422);
        review_page($user, $deposit, $values + ['revision' => (int)$post('revision')], $error);
        exit;
    }
    // Le brouillon est toujours enregistré d'abord : une publication refusée
    // (fiche modifiée entre-temps) ne perd pas les corrections.
    try {
        draft_save((int)$deposit['id'], $fields, (int)$post('revision'));
    } catch (ReviewConflict $e) {
        http_response_code(409);
        review_page($user, $deposit, $values + ['revision' => (int)$post('revision')], $e->getMessage());
        exit;
    }
    if ($action === 'save') {
        flash(t('Brouillon enregistré. L’aperçu est en bas de la page.'));
        redirect($here . '#apercu');
    }
    try {
        $replace = null;
        if ($action === 'replace') {
            $replace = ['uuid' => $post('target_uuid'), 'revision' => $post('target_revision')];
            // Seule la fiche proposée à la comparaison peut être remplacée.
            if ((review_target($deposit)['song']['uuid'] ?? null) !== $replace['uuid']) {
                throw new ReviewConflict(t('La fiche à remplacer n’est plus la même : comparez de nouveau avant de décider.'));
            }
        }
        $uuid = deposit_publish($user, $deposit, $fields, $replace);
    } catch (ReviewConflict $e) {
        http_response_code(409);
        review_page($user, $deposit, null, $e->getMessage());
        exit;
    }
    deposit_notify($user, $deposit, true);
    flash($replace !== null
        ? t('Fiche remplacée. La version d’avant est dans l’historique.')
        : t('Partition publiée') . ($deposit['visibility'] === 'public' ? '.' : ' ' . t('en privé pour %s.', $deposit['depositor'])));
    redirect('/songs/' . $uuid);
}
