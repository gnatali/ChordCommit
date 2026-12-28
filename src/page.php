<?php
declare(strict_types=1);

// Réponses communes : page HTML du site et réponses JSON.

// ---------- Présentation ----------
/** $app : réglages de la présentation sur téléphone, voir app_bar_html() ; classe : classe du corps. */
function layout(string $title, string $body, ?array $user = null, array $app = []): void
{
    $flash = take_flash();
    $nav = '';
    if ($user !== null) {
        $tab = app_tab_of($GLOBALS['path'] ?? '/songs');
        $nav = '<nav class="hors-app"><a href="/songs">' . t('Partitions') . '</a><a href="/sets">' . t('Sets') . '</a>'
             . '<a href="/deposits">' . t('Dépôts') . '</a>'
             . ($user['role'] === 'admin' ? '<a href="/journal">' . t('Journal') . '</a><a href="/admin">Admin</a>' : '')
             . '<a class="who avatar-profile-link" href="/profile"'
             . ' aria-label="' . t('Éditer mon profil (%s)', e($user['display_name'])) . '"'
             . ' title="' . t('Éditer mon profil') . ' — ' . e($user['display_name']) . '">'
             . avatar_html(['id' => $user['member_id'],
                    'display_name' => $user['display_name'],
                    'avatar_path' => $user['avatar_path'] ?? null,
                    'avatar_updated_at' => $user['avatar_updated_at'] ?? null,
                    'avatar_initials' => $user['avatar_initials'] ?? null,
                    'avatar_color' => $user['avatar_color'] ?? null], 'md')
             . '</a>'
             . '<form method="post" action="/logout" class="inline">' . csrf_field()
             . '<button>' . (!empty($user['impersonating'])
                    ? t('Sortir (retour admin)') : t('Sortir')) . '</button></form></nav>'
             . (!empty($user['impersonating'])
                    ? '<p class="impersonation-banner hors-app" role="status">' . t('Vous naviguez en tant que <strong>%s</strong> (admin %s). « Sortir (retour admin) » vous ramène à votre compte.', e($user['display_name']), e($user['impersonator_name'] ?? '')) . '</p>'
                      . '<div class="entant app-only" role="status"><span>' . t('En tant que') . ' ' . e($user['display_name']) . '</span>'
                      . '<form method="post" action="/logout" class="inline">' . csrf_field() . '<button>' . t('Quitter') . '</button></form></div>'
                    : '')
             . app_bar_html($title, $app);
    }
    echo '<!DOCTYPE html><html lang="' . language() . '"><head><meta charset="utf-8">'
       . https_upgrade_js(config())
       . '<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">'
       . '<meta name="theme-color" content="#14161a">'
       . '<meta name="robots" content="noindex, nofollow">'
       . '<title>' . e($title) . ' — ' . t('Partitions du groupe') . '</title>'
       . '<link rel="stylesheet" href="/assets/style.css?v=81">'
       . '<link rel="stylesheet" href="/assets/app.css?v=81">'
       . '<script src="/assets/lang.js?v=81"></script>'
       // Dans l'en-tête : la page s'affiche tout de suite dans sa présentation finale.
       . '<script src="/assets/app.js?v=81"></script>'
       . '<link rel="icon" href="/assets/favicon.svg" type="image/svg+xml">'
       . '<link rel="manifest" href="/manifest.webmanifest">'
       . '</head><body class="app' . ($user === null ? ' public' : '') . (!empty($app['modale']) ? ' modale' : '')
       . (isset($app['classe']) ? ' ' . e($app['classe']) : '') . '">' . $nav . '<main>'
       . ($flash ? '<p class="flash">' . e($flash) . '</p>' : '')
       . ($user === null ? '<img class="logo app-only" src="/assets/favicon.svg" alt="">' : '') . $body . ($user === null ? language_links_html() : '') . '</main>'
       . ($user !== null && empty($app['modale']) ? app_tabs_html($user, $tab) : '')
       . hints_js()
       . '<script>if("serviceWorker" in navigator){navigator.serviceWorker.register("/sw.js?v=81").catch(function(){});}</script>'
       . '</body></html>';
}

function json_out(array $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function json_body(): array
{
    $data = json_decode(file_get_contents('php://input') ?: '', true);
    return is_array($data) ? $data : [];
}

function json_csrf_check(array $body): void
{
    start_session();
    $token = (string)($body['csrf'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''));
    if (!hash_equals($_SESSION['csrf'] ?? '', $token)) {
        json_out(['error' => t('Jeton CSRF invalide, rechargez la page.')], 419);
    }
}
