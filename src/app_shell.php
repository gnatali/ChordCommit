<?php
declare(strict_types=1);
require_once __DIR__ . '/i18n.php';

// Allure d'application sur téléphone : barre du haut, onglets du bas, feuilles
// d'actions, lignes et panneaux. Le style est dans public/assets/app.css, les
// interactions dans public/assets/app.js.
//
// Une seule page HTML pour tous les écrans. Classe « app-only » : visible
// seulement sur téléphone ; « hors-app » : partout ailleurs. Si app.js ne se
// charge pas, le téléphone garde la présentation de l'ordinateur.

const APP_ICONS = [
    'note' => 'M9 18V5l11-2v13 M9 18a3 3 0 1 1-6 0 3 3 0 0 1 6 0z M20 16a3 3 0 1 1-6 0 3 3 0 0 1 6 0z',
    'liste' => 'M8 6h13M8 12h13M8 18h13M3.5 6h.01M3.5 12h.01M3.5 18h.01',
    'boite' => 'M4 13l2.5-8h11L20 13v6H4z M4 13h5l1 2h4l1-2h5',
    'moi' => 'M12 12a4 4 0 1 0 0-8 4 4 0 0 0 0 8z M4 21c0-4 3.5-6 8-6s8 2 8 6',
    'groupe' => 'M9 11a3.5 3.5 0 1 0 0-7 3.5 3.5 0 0 0 0 7z M2 20c0-3.6 3-5.5 7-5.5s7 1.9 7 5.5 M16 4.5a3.5 3.5 0 0 1 0 6 M18.5 15c2 .8 3.5 2.4 3.5 5',
    'retour' => 'M15 5l-7 7 7 7',
    'croix' => 'M6 6l12 12M18 6L6 18',
    'plus' => 'M12 5v14M5 12h14',
    'points' => 'M12 5h.01M12 12h.01M12 19h.01',
    'loupe' => 'M11 18a7 7 0 1 0 0-14 7 7 0 0 0 0 14z M20 20l-4-4',
    'suite' => 'M9 5l7 7-7 7',
    'jeter' => 'M4 7h16M9 7V4h6v3M6 7l1 13h10l1-13M10 11v5M14 11v5',
    'crayon' => 'M4 20l1-4L16.5 4.5l3 3L8 19z',
    'tri' => 'M4 7h12M4 12h8M4 17h5M18 8v10M15 15l3 3 3-3',
    'verrou' => 'M6 11h12v9H6z M8.5 11V8a3.5 3.5 0 0 1 7 0v3',
    'horloge' => 'M12 21a9 9 0 1 0 0-18 9 9 0 0 0 0 18z M12 7v5l3 2',
    'coche' => 'M5 12.5l4.5 4.5L19 7.5',
    'photo' => 'M4 8h4l1.5-3h5L16 8h4v11H4z M12 16.5a3 3 0 1 0 0-6 3 3 0 0 0 0 6z',
    'images' => 'M4 5h16v14H4z M4 16l5-5 4 4 3-3 4 4 M15.5 9h.01',
    'fichier' => 'M6 3h8l4 4v14H6z M14 3v4h4 M12 11v6M9 14l3-3 3 3',
    'texte' => 'M5 6h14M5 11h14M5 16h9',
    'pdf' => 'M12 4v11M8 11l4 4 4-4M5 20h14',
    'joue' => 'M7 4l13 8-13 8z',
    'cercle' => 'M4 12a8 8 0 1 0 16 0 8 8 0 0 0-16 0z',
    'cle' => 'M8 16a4.5 4.5 0 1 0 0-9 4.5 4.5 0 0 0 0 9z M12.5 11.5H21v4M17 11.5v3',
    'regle' => 'M4 7h9M17 7h3M4 17h3M11 17h9 M15 9.5a2.5 2.5 0 1 0 0-5 2.5 2.5 0 0 0 0 5z M9 19.5a2.5 2.5 0 1 0 0-5 2.5 2.5 0 0 0 0 5z',
    'sortie' => 'M14 4H5v16h9 M10 12h11M17 8l4 4-4 4',
    'oeil' => 'M2 12s3.5-6.5 10-6.5S22 12 22 12s-3.5 6.5-10 6.5S2 12 2 12z M12 14.5a2.5 2.5 0 1 0 0-5 2.5 2.5 0 0 0 0 5z',
    'mail' => 'M3 6h18v12H3z M3 7l9 6 9-6',
    'langue' => 'M12 21a9 9 0 1 0 0-18 9 9 0 0 0 0 18z M3 12h18 M12 3c3 3 3 15 0 18 M12 3c-3 3-3 15 0 18',
    'imprime' => 'M7 8V3h10v5M5 8h14v8h-3M8 16H5V8 M8 14h8v7H8z',
    'nuage' => 'M7 18a4.5 4.5 0 0 1 0-9 6 6 0 0 1 11.5 1.5A4 4 0 0 1 18 18z',
];

function app_icon(string $name): string
{
    return '<svg class="i" viewBox="0 0 24 24" aria-hidden="true"><path d="' . APP_ICONS[$name] . '"/></svg>';
}

/** Pastille d'icône d'une ligne. $tone : '', 'ok' ou 'non'. */
function app_badge_icon(string $icon, string $tone = ''): string
{
    return '<span class="etat' . ($tone !== '' ? ' ' . $tone : '') . '">' . app_icon($icon) . '</span>';
}

/**
 * Ligne de liste touchable. $left et $right : HTML ; $title et $sub : texte.
 * Un lien si $url est donné. $right peut porter un bouton, donc reste hors du lien.
 */
function app_row_html(string $left, string $title, string $sub = '', string $right = '', ?string $url = null, bool $private = false): string
{
    $inner = $left . '<span class="c"><strong>' . e($title)
        . ($private ? '<span class="verrou" title="' . t('Privée') . '">' . app_icon('verrou') . '</span>' : '') . '</strong>'
        . ($sub !== '' ? '<span class="s">' . e($sub) . '</span>' : '') . '</span>';
    return '<div class="rang app-only">'
        . ($url !== null ? '<a class="rang-lien" href="' . e($url) . '">' . $inner . '</a>' : $inner)
        . $right . '</div>';
}

/** Bouton d'icône : ouvre une feuille ou un panneau ($target), ou suit un lien ($url). */
function app_icon_button(string $icon, string $label, ?string $url = null, string $target = ''): string
{
    $label = e($label);
    return $url !== null
        ? '<a class="ib" href="' . e($url) . '" aria-label="' . $label . '" title="' . $label . '">' . app_icon($icon) . '</a>'
        : '<button type="button" class="ib" ' . $target . ' aria-haspopup="dialog" aria-label="' . $label
            . '" title="' . $label . '">' . app_icon($icon) . '</button>';
}

/** Bouton ⋮ et sa feuille d'actions. */
function app_menu_button(string $id, string $title, array $items, ?string $label = null): string
{
    $items = array_filter($items);
    return $items === [] ? '' : app_icon_button('points', $label ?? t('Autres actions'), null, 'data-feuille="' . e($id) . '"')
        . app_sheet_html($id, $title, $items);
}

/**
 * Feuille d'actions, ouverte par data-feuille. Chaque action :
 * icone, nom, sous (facultatif), danger, actif, et l'une de ces cibles :
 *  - url : lien ;
 *  - post : adresse d'un envoi, avec champs (nom => valeur) et confirm ;
 *  - clic : sélecteur d'un bouton de la page, dont le texte est repris.
 */
function app_sheet_html(string $id, string $title, array $items): string
{
    $rows = '';
    foreach (array_filter($items) as $it) {
        $danger = !empty($it['danger']);
        $inner = app_badge_icon($it['icone'], $danger ? 'non' : '')
            . '<span class="c"><strong>' . e($it['nom']) . '</strong>'
            . (($it['sous'] ?? '') !== '' ? '<span class="s">' . e($it['sous']) . '</span>' : '') . '</span>';
        $class = 'rang' . ($danger ? ' danger' : '');
        if (isset($it['url'])) {
            $row = '<a class="' . $class . '" href="' . e($it['url']) . '"'
                . (!empty($it['actif']) ? ' aria-current="true"' : '')
                . (!empty($it['externe']) ? ' target="_blank" rel="noopener"' : '') . '>' . $inner . '</a>';
        } elseif (isset($it['post'])) {
            $fields = '';
            foreach ($it['champs'] ?? [] as $name => $value) {
                $fields .= '<input type="hidden" name="' . e($name) . '" value="' . e((string)$value) . '">';
            }
            $row = '<form method="post" action="' . e($it['post']) . '" class="inline"'
                . app_confirm_attr($it['confirm'] ?? '') . '>' . csrf_field() . $fields
                . '<button class="' . $class . '">' . $inner . '</button></form>';
        } else {
            $row = '<button type="button" class="' . $class . '" data-clic="' . e($it['clic']) . '">' . $inner . '</button>';
        }
        $rows .= '<li>' . $row . '</li>';
    }
    return '<dialog class="feuille app-only" id="' . e($id) . '" aria-labelledby="' . e($id) . '-titre">'
        . '<h2 id="' . e($id) . '-titre">' . e($title) . '</h2><ul class="groupe">' . $rows . '</ul></dialog>';
}

/**
 * Demande de confirmation d'un formulaire ou d'un bouton : boîte du
 * navigateur, remplacée sur téléphone par une feuille (app.js).
 */
function app_confirm_attr(string $question, string $event = 'onsubmit'): string
{
    return $question === '' ? ''
        : ' data-confirm="' . e($question) . '" ' . $event . '="return confirm(this.dataset.confirm)"';
}

/** Choix entre plusieurs parties de la page : [id => libellé]. Hors la première, chacune part avec la classe partie-cachee. */
function app_segments_html(array $parts, string $label): string
{
    $html = '';
    foreach ($parts as $id => $name) {
        $html .= '<button type="button" data-partie="' . e($id) . '" aria-pressed="' . ($html === '' ? 'true' : 'false') . '">' . e($name) . '</button>';
    }
    return '<div class="segments app-only" data-segments role="group" aria-label="' . e($label) . '">' . $html . '</div>';
}

/** Même apparence, mais chaque choix charge une page : [[adresse, libellé, actif]]. $attr : attribut ajouté à chaque lien. */
function app_segment_links_html(array $links, string $label, string $attr = ''): string
{
    $html = '';
    foreach ($links as [$url, $name, $on]) {
        $html .= '<a href="' . e($url) . '"' . ($on ? ' aria-current="true"' : '') . ($attr !== '' ? ' ' . $attr : '') . '>' . e($name) . '</a>';
    }
    return '<div class="segments app-only" role="group" aria-label="' . e($label) . '">' . $html . '</div>';
}

/** Partie de page qui devient sur téléphone un panneau ouvert par data-panneau. */
function app_panel_html(string $id, string $title, string $html): string
{
    return '<section class="panneau" id="' . e($id) . '" aria-label="' . e($title) . '">'
        . '<div class="barre defile app-only"><div class="g"><button type="button" class="ib" data-ferme-panneau'
        . ' aria-label="' . t('Retour') . '" title="' . t('Retour') . '">' . app_icon('retour') . '</button></div>'
        . '<div class="t">' . e($title) . '</div><div class="d"></div></div>' . $html . '</section>';
}

/**
 * Liste de réglages. Chaque ligne : icone, nom, valeur, danger, et panneau
 * (id à ouvrir) ou post / confirm (envoi).
 */
function app_settings_html(string $title, array $rows): string
{
    $html = '';
    foreach (array_filter($rows) as $r) {
        $danger = !empty($r['danger']);
        $button = '<button' . (isset($r['panneau']) ? ' type="button" data-panneau="' . e($r['panneau']) . '"' : '')
            . ' class="rang' . ($danger ? ' danger' : '') . '">' . app_badge_icon($r['icone'], $danger ? 'non' : '')
            . '<span class="c"><strong>' . e($r['nom']) . '</strong></span>'
            . '<span class="f">' . e($r['valeur'] ?? '') . '</span>'
            . (isset($r['panneau']) ? app_icon('suite') : '') . '</button>';
        $html .= '<li>' . (isset($r['post'])
            ? '<form method="post" action="' . e($r['post']) . '" class="inline"' . app_confirm_attr($r['confirm'] ?? '')
                . '>' . csrf_field() . $button . '</form>'
            : $button) . '</li>';
    }
    return '<section class="app-only">' . ($title !== '' ? '<h2 class="titre-groupe">' . e($title) . '</h2>' : '')
        . '<ul class="groupe">' . $html . '</ul></section>';
}

/** Bouton + flottant : un lien, qui ouvre la feuille ou le panneau $target si app.js est là. */
function app_fab_html(string $label, string $url, string $target = ''): string
{
    return '<a class="fab app-only" href="' . e($url) . '" ' . $target . ' aria-label="' . e($label) . '" title="'
        . e($label) . '">' . app_icon('plus') . '</a>';
}

/** Bouton + des partitions et des dépôts, avec les façons d'ajouter une partition. */
function app_add_song_html(array $user): string
{
    return app_fab_html(t('Ajouter une partition'), '/deposits/new', 'data-feuille="ajout"')
        . app_sheet_html('ajout', t('Ajouter une partition'), [
            ['icone' => 'photo', 'nom' => t('Photographier'), 'sous' => t('Une partition sur papier'), 'url' => '/deposits/photo'],
            ['icone' => 'fichier', 'nom' => t('Importer un fichier'), 'sous' => t('PDF ou DOCX'), 'url' => '/deposits/new'],
            ['icone' => 'crayon', 'nom' => t('Écrire'), 'sous' => t('Une fiche vide, puis l’éditeur'), 'url' => '/songs/new'],
            $user['role'] === 'admin'
                ? ['icone' => 'texte', 'nom' => t('Coller un texte'), 'sous' => t('Paroles et accords copiés'), 'url' => '/deposits/texte']
                : null,
        ]);
}

/** Onglet auquel appartient une adresse. */
function app_tab_of(string $path): string
{
    return match (true) {
        str_starts_with($path, '/sets') => '/sets',
        str_starts_with($path, '/deposits') => '/deposits',
        str_starts_with($path, '/admin'), $path === '/journal' => '/admin',
        str_starts_with($path, '/profile') => '/profile',
        default => '/songs',
    };
}

/**
 * Barre du haut. $app : titre, retour (adresse), modale (croix au lieu de la
 * flèche, sans onglets), actions (HTML à droite), fixe (titre toujours visible).
 */
function app_bar_html(string $title, array $app): string
{
    $modal = !empty($app['modale']);
    return '<header class="barre app-only" id="barre"' . (!empty($app['fixe']) || $modal ? ' data-fixe' : '') . '><div class="g">'
        . (isset($app['retour'])
            ? app_icon_button($modal ? 'croix' : 'retour', $modal ? t('Fermer') : t('Retour'), $app['retour']) : '')
        . '</div><div class="t">' . e($app['titre'] ?? $title) . '</div><div class="d">' . ($app['actions'] ?? '') . '</div></header>';
}

function app_tabs_html(array $user, string $current): string
{
    $tabs = ['/songs' => [t('Partitions'), 'note'], '/sets' => [t('Sets'), 'liste'], '/deposits' => [t('Dépôts'), 'boite']];
    $waiting = 0;
    if ($user['role'] === 'admin') {
        $tabs['/admin'] = [t('Gestion'), 'groupe'];
        $waiting = (int)db()->query("SELECT COUNT(*) AS c FROM partitions_deposits WHERE status = 'a_relire'")->fetch()['c'];
    }
    $tabs['/profile'] = [t('Profil'), 'moi'];
    $html = '';
    foreach ($tabs as $url => [$label, $icon]) {
        $html .= '<a href="' . $url . '"' . ($url === $current ? ' aria-current="page"' : '') . '><span class="p">'
            . app_icon($icon) . '</span>' . $label
            . ($url === '/deposits' && $waiting > 0
                ? '<span class="nb" title="' . t('Dépôts à relire') . '">' . min($waiting, 99) . '</span>' : '') . '</a>';
    }
    return '<nav class="onglets app-only" aria-label="' . t('Navigation principale') . '">' . $html . '</nav>';
}

/** Bouton d'enregistrement d'un panneau, quand l'ordinateur a le sien en bas du formulaire. */
function app_save_button(?string $label = null): string
{
    return '<button class="primary app-only">' . e($label ?? t('Enregistrer')) . '</button>';
}

/** Tête du profil et de la fiche d'un membre. */
function app_identity_html(array $member, string $detail): string
{
    return '<div class="identite app-only">' . avatar_html($member, 'lg') . '<strong>' . e($member['display_name'])
        . '</strong><span class="muted">' . e($detail) . '</span></div>';
}

/** Journal : icône et phrase d'une action. Une action inconnue garde son code. */
const APP_JOURNAL = [
    'song.create' => ['plus', 'a créé une partition'], 'song.edit' => ['crayon', 'a modifié une partition'],
    'song.restore' => ['horloge', 'a restauré une version'], 'song.visibility' => ['oeil', 'a changé la visibilité d’une partition'],
    'song.trash' => ['jeter', 'a mis une partition à la corbeille'], 'song.untrash' => ['retour', 'a sorti une partition de la corbeille'],
    'song.purge' => ['jeter', 'a supprimé une partition définitivement'],
    'song.deposit_create' => ['coche', 'a publié un dépôt'], 'song.deposit_replace' => ['coche', 'a mis à jour une partition par un dépôt'],
    'song.republish_create' => ['note', 'a reçu une partition de Muse'], 'song.republish_replace' => ['note', 'a mis à jour une partition depuis Muse'],
    'annotation.update' => ['crayon', 'a modifié les annotations d’une partition'], 'annotation.variant' => ['regle', 'a changé une variante de jeu'],
    'set.create' => ['plus', 'a créé un set'], 'set.update' => ['liste', 'a modifié un set'], 'set.duplicate' => ['liste', 'a dupliqué un set'],
    'set.delete' => ['jeter', 'a supprimé un set'], 'set.status' => ['verrou', 'a figé ou rouvert un set'], 'set.order' => ['liste', 'a réordonné un set'],
    'set.item.add' => ['plus', 'a ajouté un morceau à un set'], 'set.item.remove' => ['croix', 'a retiré un morceau d’un set'],
    'set.item.move' => ['liste', 'a déplacé un morceau d’un set'], 'set.item.update' => ['liste', 'a réglé un morceau d’un set'],
    'set.item.override_variant' => ['regle', 'a changé une variante dans un set'],
    'set.part.add' => ['plus', 'a ajouté une partie à un set'], 'set.part.rename' => ['liste', 'a modifié une partie d’un set'],
    'set.part.move' => ['liste', 'a déplacé une partie d’un set'], 'set.part.delete' => ['croix', 'a supprimé une partie d’un set'],
    'set.pause.add' => ['plus', 'a ajouté une pause à un set'],
    'deposit.create' => ['fichier', 'a déposé une partition'], 'deposit.declared_update' => ['fichier', 'a déposé une mise à jour'],
    'deposit.download' => ['pdf', 'a téléchargé un dépôt'], 'deposit.retrieved' => ['pdf', 'a récupéré un dépôt pour Muse'],
    'deposit.integre' => ['coche', 'a publié un dépôt'], 'deposit.refuse' => ['croix', 'a refusé un dépôt'],
    'deposit.cancel' => ['croix', 'a annulé un dépôt'], 'deposit.dismiss' => ['oeil', 'a retiré un dépôt de sa liste'],
    'profile.update' => ['moi', 'a modifié son profil'], 'avatar.set' => ['moi', 'a changé une photo'],
    'avatar.remove' => ['moi', 'a supprimé une photo'], 'avatar.style' => ['moi', 'a changé un avatar'],
    'member.create' => ['plus', 'a ajouté un membre'], 'member.update' => ['moi', 'a modifié un membre'], 'member.delete' => ['jeter', 'a supprimé un membre'],
    'invitation.send' => ['mail', 'a envoyé une invitation'], 'invitation.resend' => ['mail', 'a renvoyé une invitation'],
    'invitation.revoke' => ['croix', 'a révoqué une invitation'], 'invitation.accept' => ['mail', 'a accepté une invitation'],
    'user.update' => ['moi', 'a modifié un compte'], 'user.toggle' => ['verrou', 'a activé ou désactivé un compte'],
    'user.reset_password' => ['mail', 'a envoyé un lien de mot de passe'],
    'chord.shared_fingering' => ['note', 'a changé un doigté pour tout le groupe'],
    'chord.song_fingering' => ['note', 'a changé un doigté dans une partition'], 'chord.split' => ['note', 'a séparé des accords collés'],
    'variant.catalogue_create' => ['regle', 'a ajouté une variante'], 'variant.catalogue_update' => ['regle', 'a modifié une variante'],
    'variant.catalogue_delete' => ['regle', 'a supprimé une variante'], 'variant.member_selection' => ['regle', 'a choisi des variantes de jeu'],
    'passkey.register' => ['cle', 'a créé une clé d’accès'], 'passkey.revoke' => ['cle', 'a révoqué une clé d’accès'],
    'passkey.login' => ['cle', 'connexion par clé d’accès'], 'passkey.login_failed' => ['cle', 'connexion par clé refusée'],
    'passkey.client_error' => ['cle', 'erreur de clé d’accès'],
    'login.auto' => ['cle', 'connexion automatique'], 'login.remember' => ['cle', 'a choisi de rester connecté'],
    'remember.revoke' => ['sortie', 'fin de « rester connecté »'],
    'admin.impersonate_start' => ['oeil', 'a navigué en tant qu’un autre membre'], 'admin.impersonate_stop' => ['oeil', 'est revenu à son compte'],
];

/** « samedi 26 décembre 2026 », sans l'extension intl. */
function app_day_text(string $date): string
{
    $days = [t('dimanche'), t('lundi'), t('mardi'), t('mercredi'), t('jeudi'), t('vendredi'), t('samedi')];
    return $days[(int)date('w', (int)strtotime($date))] . ' ' . set_date_text($date);
}
