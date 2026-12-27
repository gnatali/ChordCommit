<?php
declare(strict_types=1);

// Langues du site. Le français est la langue d'écriture : chaque texte affiché
// est écrit en français dans le code et passe par t(), qui le cherche dans
// src/lang/<langue>.php. Un texte absent de ce fichier reste en français.
// Côté navigateur, T() fait la même chose avec public/assets/lang.js.

const LANGUAGES = ['fr' => 'Français', 'en' => 'English'];
const LANGUAGE_COOKIE = 'partitions_langue';

/** Langue de la réponse en cours ; $set la change. Français par défaut (tâches, API). */
function language(?string $set = null): string
{
    static $current = 'fr';
    if ($set !== null) {
        $current = language_or_null($set) ?? 'fr';
    }
    return $current;
}

function language_or_null(mixed $value): ?string
{
    return is_string($value) && isset(LANGUAGES[$value]) ? $value : null;
}

/** Traductions d'une langue : texte français => texte traduit. */
function translations(string $language): array
{
    static $loaded = [];
    return $loaded[$language] ??= $language === 'fr' ? [] : require __DIR__ . '/lang/' . $language . '.php';
}

/**
 * Texte dans la langue en cours. Avec $values, le texte est un modèle de
 * sprintf : %s, ou %1$s si la traduction change l'ordre. Rien n'est échappé.
 */
function t(string $french, string|int|float ...$values): string
{
    $text = translations(language())[$french] ?? $french;
    return $values === [] ? $text : sprintf($text, ...$values);
}

/** Exécute $work dans une autre langue : e-mail destiné à quelqu'un d'autre. */
function in_language(string $language, callable $work): mixed
{
    $before = language();
    language($language);
    try {
        return $work();
    } finally {
        language($before);
    }
}

/** Langue d'un membre (SELECT * : la colonne arrive en production après le code). */
function member_language(int $memberId): string
{
    $st = db()->prepare('SELECT * FROM partitions_members WHERE id = ?');
    $st->execute([$memberId]);
    return language_or_null(($st->fetch() ?: [])['language'] ?? null) ?? 'fr';
}

/** Langue du membre lié à cette adresse, ou français. */
function email_language(string $email): string
{
    $st = db()->prepare('SELECT member_id FROM partitions_users WHERE email = ?');
    $st->execute([$email]);
    $memberId = $st->fetchColumn();
    return $memberId === false ? 'fr' : member_language((int)$memberId);
}

/** Première langue proposée par le site dans l'ordre de préférence du navigateur. */
function browser_language(string $header): ?string
{
    $best = null;
    $bestQuality = 0.0;
    foreach (explode(',', $header) as $entry) {
        if (preg_match('/^\s*([a-z]{2})(?:-[a-z0-9-]+)?\s*(?:;\s*q\s*=\s*([01](?:\.\d+)?))?\s*$/i', $entry, $m)) {
            $language = language_or_null(strtolower($m[1]));
            $quality = (float)($m[2] ?? 1);
            if ($language !== null && $quality > $bestQuality) {
                [$best, $bestQuality] = [$language, $quality];
            }
        }
    }
    return $best;
}

function save_language_cookie(string $language): void
{
    $_COOKIE[LANGUAGE_COOKIE] = $language;
    setcookie(LANGUAGE_COOKIE, $language, [
        'expires' => time() + 365 * 24 * 3600, 'path' => '/',
        'secure' => (bool)(config()['cookie_secure'] ?? true), 'httponly' => true, 'samesite' => 'Lax',
    ]);
}

/**
 * Langue de la page demandée. Membre connecté : celle de son profil (en « tant
 * que », celle du membre, comme tout le site). Visiteur : le lien de choix
 * (?lang=), sinon son dernier choix, sinon $invited, sinon celle du navigateur.
 */
function request_language(?string $invited = null): string
{
    start_session();
    $memberId = 0;
    if (!empty($_SESSION['user_id'])) {
        $memberId = (int)($_SESSION['impersonated_member_id'] ?? 0);
        if ($memberId === 0) {
            $st = db()->prepare('SELECT member_id FROM partitions_users WHERE id = ?');
            $st->execute([$_SESSION['user_id']]);
            $memberId = (int)$st->fetchColumn();
        }
    }
    if ($memberId > 0) {
        return member_language($memberId);
    }
    $chosen = language_or_null($_GET['lang'] ?? null);
    if ($chosen !== null) {
        save_language_cookie($chosen);
        return $chosen;
    }
    return language_or_null($_COOKIE[LANGUAGE_COOKIE] ?? null) ?? $invited
        ?? browser_language((string)($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '')) ?? 'fr';
}

/** N'écrit que si la langue change : rien à faire tant que la colonne n'existe pas. */
function save_member_language(int $memberId, string $language): void
{
    if ($language === member_language($memberId)) {
        return;
    }
    db()->prepare('UPDATE partitions_members SET language = ? WHERE id = ?')->execute([$language, $memberId]);
}

/** Choix de la langue, dans un formulaire. */
function language_select_html(string $selected, string $name = 'language'): string
{
    $options = '';
    foreach (LANGUAGES as $code => $label) {
        $options .= '<option value="' . $code . '" lang="' . $code . '"' . ($code === $selected ? ' selected' : '') . '>' . $label . '</option>';
    }
    return '<select name="' . $name . '">' . $options . '</select>';
}

/** Liens de choix de la langue, au bas des pages publiques. */
function language_links_html(): string
{
    $url = parse_url($_SERVER['REQUEST_URI'] ?? '/login');
    parse_str($url['query'] ?? '', $query);
    $links = [];
    foreach (LANGUAGES as $code => $label) {
        $links[] = $code === language() ? '<strong lang="' . $code . '">' . $label . '</strong>'
            : '<a lang="' . $code . '" hreflang="' . $code . '" href="'
                . e(($url['path'] ?? '/login') . '?' . http_build_query(['lang' => $code] + $query)) . '">' . $label . '</a>';
    }
    return '<nav class="langues muted" aria-label="' . t('Langue') . '">' . implode(' · ', $links) . '</nav>';
}
