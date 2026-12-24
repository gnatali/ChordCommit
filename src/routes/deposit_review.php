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
        exit('Fichier introuvable.');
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

if (preg_match('#^/deposits/(\d+)/relecture$#', $path, $m) && in_array($method, ['GET', 'POST'], true)) {
    $user = require_admin();
    if ($method === 'POST') {
        csrf_check();
    }
    $deposit = review_deposit((int)$m[1]);
    if (!$deposit) {
        http_response_code(404);
        exit('Dépôt introuvable.');
    }
    if ($deposit['status'] !== 'a_relire') {
        flash('Ce dépôt est déjà traité ou annulé : il n’y a plus rien à relire.');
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
        flash('Analyse relancée : le brouillon repart du fichier déposé.');
        redirect($here);
    }
    if ($action === 'refuse') {
        $reason = trim($post('reason'));
        if ($reason === '' || mb_strlen($reason) > 1000) {
            http_response_code(422);
            review_page($user, $deposit, null, 'Le motif du refus est obligatoire (1000 caractères au plus).');
            exit;
        }
        try {
            deposit_refuse($user, $deposit, $reason);
        } catch (ReviewConflict $e) {
            flash($e->getMessage());
            redirect('/deposits');
        }
        deposit_notify($user, $deposit, false, $reason);
        flash('Dépôt refusé. Le motif est affiché au déposant.');
        redirect('/deposits');
    }
    if (!in_array($action, ['save', 'create', 'replace'], true)) {
        http_response_code(422);
        exit('Action inconnue.');
    }
    $values = ['lyrics' => $post('lyrics'), 'tablature' => $post('tablature')];
    foreach (['title', 'author', 'song_key', 'capo', 'tempo', 'duration'] as $name) {
        $values[$name] = trim($post($name));
    }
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
        flash('Brouillon enregistré. L’aperçu est en bas de la page.');
        redirect($here . '#apercu');
    }
    try {
        $replace = null;
        if ($action === 'replace') {
            $replace = ['uuid' => $post('target_uuid'), 'revision' => $post('target_revision')];
            // Seule la fiche proposée à la comparaison peut être remplacée.
            if ((review_target($deposit)['song']['uuid'] ?? null) !== $replace['uuid']) {
                throw new ReviewConflict('La fiche à remplacer n’est plus la même : comparez de nouveau avant de décider.');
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
        ? 'Fiche remplacée. La version d’avant est dans l’historique.'
        : 'Partition publiée' . ($deposit['visibility'] === 'public' ? '.' : ' en privé pour ' . $deposit['depositor'] . '.'));
    redirect('/songs/' . $uuid);
}
