<?php
declare(strict_types=1);

// Routes : corbeille des partitions. Inclus par public/index.php.

if ($path === '/songs/trash' && $method === 'GET') {
    $user = require_login();
    $isAdmin = $user['role'] === 'admin';
    $st = db()->prepare('SELECT s.uuid, s.title, s.author, s.deleted_at, m.display_name AS owner_name
                           FROM partitions_songs s
                           LEFT JOIN partitions_members m ON m.id = s.owner_member_id
                          WHERE s.deleted_at IS NOT NULL' . ($isAdmin ? '' : ' AND s.owner_member_id = ?') . '
                          ORDER BY s.deleted_at DESC, s.title');
    $st->execute($isAdmin ? [] : [(int)$user['member_id']]);
    $rows = '';
    foreach ($st->fetchAll() as $s) {
        $infos = array_filter([(string)$s['author'], $isAdmin ? (string)$s['owner_name'] : '',
            t('supprimée le') . ' ' . date('d/m/Y', strtotime($s['deleted_at']))]);
        $purge = t('Effacer définitivement « %s », son historique et ses fichiers ? Impossible à annuler.', $s['title']);
        $rows .= '<li><div class="hors-app"><strong>' . e($s['title']) . '</strong> <span class="muted">' . e(implode(' · ', $infos)) . '</span>'
            . '<div class="actions compact">' . song_trash_button($s['uuid'], 'untrash', t('Restaurer'), 'small')
            . ($isAdmin ? ' ' . song_trash_button($s['uuid'], 'purge', t('Supprimer définitivement'), 'small danger-btn', $purge) : '')
            . '</div></div>'
            . app_row_html('', $s['title'], implode(' · ', $infos), app_menu_button('corbeille-' . $s['uuid'], $s['title'], [
                ['icone' => 'retour', 'nom' => t('Restaurer'), 'sous' => t('Avec son historique et sa place dans les sets'),
                 'post' => '/songs/' . $s['uuid'] . '/untrash'],
                $isAdmin ? ['icone' => 'jeter', 'nom' => t('Supprimer définitivement'), 'sous' => t('Impossible à annuler'), 'danger' => true,
                 'post' => '/songs/' . $s['uuid'] . '/purge', 'confirm' => $purge] : null,
            ], t('Actions pour') . ' ' . $s['title'])) . '</li>';
    }
    layout(t('Corbeille'), '<p class="set-back"><a href="/songs">' . t('‹ Partitions') . '</a></p><h1>' . t('Corbeille') . '</h1>'
        . '<p class="muted">' . t('Une partition restaurée retrouve ses paroles, son historique, ses fichiers et sa place dans les sets.') . '</p>'
        . '<ul class="songs">' . ($rows ?: '<li class="muted">' . t('La corbeille est vide.') . '</li>') . '</ul>', $user, ['retour' => '/songs']);
    exit;
}

if (preg_match('#^/songs/([0-9a-f-]{36})/trash$#', $path, $m) && in_array($method, ['GET', 'POST'], true)) {
    $user = require_login();
    if ($method === 'POST') {
        csrf_check();
    }
    $song = song_or_404($m[1], $user);
    if (!can_edit_song($song, $user)) {
        http_response_code(403);
        exit(t('Suppression réservée au propriétaire et à l’administrateur.'));
    }
    if ($method === 'POST' && trash_song($song, $user)) {
        flash(t('« %s » est dans la corbeille : vous pouvez la restaurer.', $song['title']));
        redirect('/songs/trash');
    }
    // Page de confirmation, ou refus : un set à venir contient la partition.
    $sets = song_trash_sets($song['uuid'], $user);
    $list = fn(array $names): string => '<ul><li>' . implode('</li><li>', array_map('e', $names)) . '</li></ul>';
    $back = '<a class="button" href="/songs/' . e($song['uuid']) . '">' . ($sets['blocking'] !== [] ? t('Retour à la partition') : t('Annuler')) . '</a>';
    if ($sets['blocking'] !== []) {
        http_response_code($method === 'POST' ? 409 : 200);
        $body = '<p class="flash flash-error" role="alert">' . t('Suppression impossible : cette partition est dans un set partagé à venir ou sans date. Retirez-la d’abord de :') . '</p>' . $list($sets['blocking']) . '<p>' . $back . '</p>';
    } else {
        $body = '<p>' . t('Elle ne sera plus dans la liste des partitions, mais restera dans la corbeille : vous pourrez la restaurer.') . '</p>'
            . ($sets['named'] !== [] ? '<p>' . t('Dans ces sets, elle sera marquée « supprimé du répertoire » :') . '</p>' . $list($sets['named']) : '')
            . ($sets['hidden'] > 0 ? '<p>' . t('Elle figure aussi dans le set privé d’un autre musicien, qui ne pourra plus la jouer.') . '</p>' : '')
            . '<div class="actions">' . song_trash_button($song['uuid'], 'trash', t('Mettre à la corbeille'), 'danger-btn') . ' ' . $back . '</div>';
    }
    layout(t('Supprimer') . ' ' . $song['title'], '<h1>' . t("Supprimer « %s\u{00a0}»\u{00a0}?", e($song['title'])) . '</h1>' . $body, $user,
        ['titre' => t('Supprimer'), 'retour' => '/songs/' . $song['uuid']]);
    exit;
}

if (preg_match('#^/songs/([0-9a-f-]{36})/(untrash|purge)$#', $path, $m) && $method === 'POST') {
    $user = $m[2] === 'purge' ? require_admin() : require_login();
    csrf_check();
    $song = trashed_song_or_404($m[1], $user);
    if ($m[2] === 'purge') {
        flash(purge_song($song, $user)
            ? t('« %s » est supprimée définitivement.', $song['title'])
            : t('Suppression définitive impossible : un set contient encore « %s ».', $song['title']));
        redirect('/songs/trash');
    }
    db()->prepare('UPDATE partitions_songs SET deleted_at = NULL WHERE uuid = ?')->execute([$song['uuid']]);
    journal((int)$user['id'], 'song.untrash', 'song', $song['uuid'], ['title' => $song['title']]);
    flash(t('« %s » est restaurée.', $song['title']));
    redirect('/songs/' . $song['uuid']);
}
