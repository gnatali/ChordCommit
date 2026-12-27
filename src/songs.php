<?php
declare(strict_types=1);

// Partitions : tri, doublons, droits, versions et enregistrement du contenu.

/** Clé de tri texte : minuscules, accents retirés (É -> e, ç -> c…). */
function sort_key_text(string $text): string
{
    $text = mb_strtolower(trim($text));
    if (class_exists('Normalizer')) {
        $decomposed = Normalizer::normalize($text, Normalizer::FORM_D);
        if ($decomposed !== false) {
            $text = preg_replace('/\p{Mn}/u', '', $decomposed) ?? $text;
        }
    }
    // Repli sans ext-intl + ligatures que la décomposition ne traite pas.
    return strtr($text, ['à'=>'a','á'=>'a','â'=>'a','ä'=>'a','ã'=>'a','å'=>'a',
        'è'=>'e','é'=>'e','ê'=>'e','ë'=>'e','ì'=>'i','í'=>'i','î'=>'i','ï'=>'i',
        'ò'=>'o','ó'=>'o','ô'=>'o','ö'=>'o','õ'=>'o','ù'=>'u','ú'=>'u','û'=>'u','ü'=>'u',
        'ý'=>'y','ÿ'=>'y','ç'=>'c','ñ'=>'n','œ'=>'oe','æ'=>'ae']);
}

/**
 * Clé de tri d'un titre : accents/casse ignorés et article initial écarté
 * (Le/La/Les/L'/The) — « La ballade… » se range à B, « L'été » à E.
 */
function song_title_sort_key(string $title): string
{
    $key = sort_key_text($title);
    return preg_replace("/^(?:le|la|les|the)\\s+|^l'/u", '', $key) ?? $key;
}

/** Lettre de l'ascenseur alphabétique pour une clé de tri (A-Z, sinon '#'). */
function sort_key_letter(string $key): string
{
    $first = mb_substr($key, 0, 1);
    return ($first >= 'a' && $first <= 'z') ? strtoupper($first) : '#';
}

/**
 * Clé de comparaison doublons : casse/accents/articles ignorés,
 * ponctuation et espaces multiples réduits. « L'Été ! » = « ete ».
 */
function similar_title_key(string $title): string
{
    $key = song_title_sort_key(str_replace(['’', '‘', '`'], "'", $title));
    $key = preg_replace('/[^a-z0-9]+/', ' ', $key) ?? $key;
    return trim(preg_replace('/\s+/', ' ', $key) ?? $key);
}

/**
 * Partitions similaires à un titre déposé : fiches publiées non supprimées
 * et dépôts « à relire » (en attente ou en relecture). Comparaison sur le
 * titre seul (auteur différent ou absent ne bloque pas la détection).
 * Chaque similaire : origin song|deposit, uuid ou deposit_id, title, author.
 */
function find_similar_partitions(string $title, ?int $excludeDepositId = null, ?int $viewerMemberId = null, bool $viewerIsAdmin = false): array
{
    $key = similar_title_key($title);
    if ($key === '') {
        return [];
    }
    $similars = [];
    // Restreint aux fiches visibles du déposant : publiques + ses privées
    // (admin : tout). Jamais révéler la privée d'autrui.
    foreach (db()->query('SELECT uuid, title, author, owner_member_id, visibility FROM partitions_songs
                           WHERE deleted_at IS NULL')->fetchAll() as $s) {
        if (($s['visibility'] ?? 'public') === 'private' && !$viewerIsAdmin
            && (int)($s['owner_member_id'] ?? 0) !== (int)$viewerMemberId) {
            continue;
        }
        if (similar_title_key($s['title']) === $key) {
            $similars[] = ['origin' => 'song', 'uuid' => $s['uuid'], 'deposit_id' => null,
                           'title' => $s['title'], 'author' => $s['author'] ?? ''];
        }
    }
    $st = db()->query("SELECT d.id, d.member_id, d.title, d.author, d.retrieved_at,
                              m.display_name AS depositor
                         FROM partitions_deposits d
                         LEFT JOIN partitions_users u ON u.id = d.user_id
                         JOIN partitions_members m ON m.id = COALESCE(d.member_id, u.member_id)
                        WHERE d.status = 'a_relire' ORDER BY d.deposited_at");
    foreach ($st->fetchAll() as $d) {
        if ($excludeDepositId !== null && (int)$d['id'] === $excludeDepositId) {
            continue;
        }
        // Dépôts en attente : seulement les siens.
        if ($viewerMemberId === null || (int)($d['member_id'] ?? 0) !== $viewerMemberId) {
            continue;
        }
        if (similar_title_key($d['title']) === $key) {
            $similars[] = ['origin' => 'deposit', 'uuid' => null,
                           'deposit_id' => (int)$d['id'], 'title' => $d['title'],
                           'author' => $d['author'],
                           // Nom du déposant seulement pour son propre dépôt :
                           // un dépôt en attente d'autrui reste anonyme ici.
                           'depositor' => ($viewerMemberId !== null && (int)($d['member_id'] ?? 0) === $viewerMemberId)
                               ? $d['depositor'] : null,
                           'retrieved' => !empty($d['retrieved_at'])];
        }
    }
    return $similars;
}

function can_view_song(array $song, array $user): bool
{
    return ($song['visibility'] ?? 'public') !== 'private'
        || $user['role'] === 'admin'
        || (int)($song['owner_member_id'] ?? 0) === (int)$user['member_id'];
}

function song_visibility_badge(array $song, array $user): string
{
    if (($song['visibility'] ?? 'public') !== 'private') {
        return '';
    }
    $label = t('Privée');
    if ($user['role'] === 'admin'
        && (int)($song['owner_member_id'] ?? 0) !== (int)$user['member_id']) {
        $name = $song['owner_name'] ?? null;
        if ($name === null && !empty($song['owner_member_id'])) {
            $st = db()->prepare('SELECT display_name FROM partitions_members WHERE id = ?');
            $st->execute([(int)$song['owner_member_id']]);
            $name = $st->fetchColumn() ?: null;
        }
        if ($name) {
            $label .= ' — ' . $name;
        }
    }
    return '<span class="badge badge-private">' . e($label) . '</span> ';
}

function song_or_404(string $uuid, ?array $user = null): array
{
    $st = db()->prepare('SELECT s.*, m.display_name AS owner_name FROM partitions_songs s
                           LEFT JOIN partitions_members m ON m.id = s.owner_member_id
                          WHERE s.uuid = ? AND s.deleted_at IS NULL');
    $st->execute([$uuid]);
    $song = $st->fetch();
    if (!$song || ($user !== null && !can_view_song($song, $user))) {
        http_response_code(404);
        exit(t('Partition introuvable.'));
    }
    return $song;
}

/** Édition du contenu : propriétaire ou admin (décision 21/12/2026),
 *  publique comme privée. En impersonation, le musicien propriétaire
 *  édite les siennes ; un autre membre reste en lecture seule. */
function can_edit_song(array $song, array $user): bool
{
    return $user['role'] === 'admin'
        || (!empty($song['owner_member_id'])
            && (int)$song['owner_member_id'] === (int)$user['member_id']);
}

/** Erreur de saisie des informations d'une partition (texte brut), ou null. */
function song_fields_error(array $values): ?string
{
    return match (true) {
        $values['song_key'] !== '' && !editor_valid_chord($values['song_key'])
            => t('Tonalité non reconnue : « %s » (ex. G, Em, F#).', $values['song_key']),
        $values['capo'] !== '' && (!ctype_digit($values['capo']) || (int)$values['capo'] > 12)
            => t('Capo : un nombre de 0 à 12, ou vide pour aucun capo.'),
        $values['tempo'] !== '' && (!ctype_digit($values['tempo'])
            || (int)$values['tempo'] < 20 || (int)$values['tempo'] > 300)
            => t('Tempo : un nombre de 20 à 300 bpm, ou vide.'),
        ($values['video_url'] ?? '') !== '' && !preg_match('#^https?://#i', $values['video_url'])
            => t('Vidéo : une adresse commençant par http:// ou https://, ou vide.'),
        $values['duration'] !== '' && parse_duration($values['duration']) === null
            => t('Durée : minutes:secondes (ex. 3:30), ou vide.'),
        default => null,
    };
}

/**
 * Verrouille la fiche jusqu'à la fin de la transaction en cours. Une
 * écriture sans effet, première requête de la transaction, vaut aussi bien
 * sous MySQL (verrou de ligne) que sous SQLite (verrou d'écriture).
 */
function lock_song(string $uuid): void
{
    db()->prepare('UPDATE partitions_songs SET uuid = uuid WHERE uuid = ?')->execute([$uuid]);
}

function new_song_uuid(): string
{
    $b = random_bytes(16);
    $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
    $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
}

function song_group_duration(string $uuid): ?int
{
    $st = db()->prepare(
        'SELECT duration_seconds FROM partitions_song_group WHERE song_uuid = ?');
    $st->execute([$uuid]);
    $v = $st->fetchColumn();
    return ($v === false || $v === null) ? null : (int)$v;
}

/** Doigtés du morceau, tous instruments, tels que l'historique les conserve. */
function song_fingerings_snapshot(string $uuid): array
{
    $rows = [];
    foreach (song_chord_fingerings_by_instrument($uuid) as $instrument => $fingerings) {
        foreach ($fingerings as $r) {
            $rows[] = ['chord_name' => $r['chord_name'], 'fingering' => $r['fingering'],
                       'base_fret' => (int)$r['base_fret'], 'instrument' => $instrument];
        }
    }
    return $rows;
}

/** Enregistre le contenu actuel comme version restaurable (avant écriture). */
function snapshot_song_version(array $song, array $user): void
{
    db()->prepare(
        'INSERT INTO partitions_song_versions
            (song_uuid, editor_user_id, editor_member_id, editor_name, title,
             author, song_key, capo, tempo, duration_seconds, video_url,
             lyrics, tablature, chords, chord_fingerings, instrument, created_at)
         VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
        ->execute([$song['uuid'],
                   !empty($user['id']) ? (int)$user['id'] : null,
                   !empty($user['member_id']) ? (int)$user['member_id'] : null,
                   $user['display_name'],
                   $song['title'], $song['author'], $song['song_key'],
                   $song['capo'], $song['tempo'],
                   song_group_duration($song['uuid']), $song['video_url'],
                   $song['lyrics'], $song['tablature'], $song['chords'],
                   json_encode(song_fingerings_snapshot($song['uuid']), JSON_UNESCAPED_UNICODE),
                   song_instrument($song),
                   now()]);
}

/**
 * Écrit le contenu édité sur le site. content_hash n'est volontairement
 * pas touché : pendant la transition, une publication espace au contenu
 * inchangé reste « unchanged » et n'écrase pas l'édition du site (une
 * publication au contenu modifié dans l'espace écraserait encore —
 * dissociation complète aux étapes suivantes).
 */
function apply_song_content(string $uuid, array $f): void
{
    db()->prepare(
        'UPDATE partitions_songs SET title=?, author=?, song_key=?, capo=?,
                tempo=?, lyrics=?, tablature=?, video_url=?, chords=?, instrument=?
          WHERE uuid=?')
        ->execute([$f['title'], $f['author'], $f['song_key'], $f['capo'],
                   $f['tempo'], $f['lyrics'], $f['tablature'], $f['video_url'],
                   editor_chords_list((string)$f['lyrics']), $f['instrument'], $uuid]);
    $st = db()->prepare(
        'SELECT comments, added_year FROM partitions_song_group WHERE song_uuid = ?');
    $st->execute([$uuid]);
    $group = $st->fetch() ?: ['comments' => null, 'added_year' => null];
    $upsert = is_sqlite()
        ? 'INSERT INTO partitions_song_group (song_uuid, duration_seconds, comments, added_year, updated_at)
           VALUES (?,?,?,?,?) ON CONFLICT(song_uuid) DO UPDATE SET duration_seconds=excluded.duration_seconds,
           updated_at=excluded.updated_at'
        : 'INSERT INTO partitions_song_group (song_uuid, duration_seconds, comments, added_year, updated_at)
           VALUES (?,?,?,?,?) ON DUPLICATE KEY UPDATE duration_seconds=VALUES(duration_seconds),
           updated_at=VALUES(updated_at)';
    db()->prepare($upsert)->execute(
        [$uuid, $f['duration_seconds'], $group['comments'],
         $group['added_year'], now()]);
}
