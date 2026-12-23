<?php
declare(strict_types=1);

// Réponses communes : page HTML du site et réponses JSON.

// ---------- Présentation ----------
function layout(string $title, string $body, ?array $user = null): void
{
    $flash = take_flash();
    $nav = '';
    if ($user !== null) {
        $nav = '<nav><a href="/songs">Partitions</a><a href="/sets">Sets</a>'
             . '<a href="/deposits">Dépôts</a>'
             . ($user['role'] === 'admin' ? '<a href="/journal">Journal</a><a href="/admin">Admin</a>' : '')
             . '<a class="who avatar-profile-link" href="/profile"'
             . ' aria-label="Éditer mon profil (' . e($user['display_name']) . ')"'
             . ' title="Éditer mon profil — ' . e($user['display_name']) . '">'
             . avatar_html(['id' => $user['member_id'],
                    'display_name' => $user['display_name'],
                    'avatar_path' => $user['avatar_path'] ?? null,
                    'avatar_updated_at' => $user['avatar_updated_at'] ?? null,
                    'avatar_initials' => $user['avatar_initials'] ?? null,
                    'avatar_color' => $user['avatar_color'] ?? null], 'md')
             . '</a>'
             . '<form method="post" action="/logout" class="inline">' . csrf_field()
             . '<button>' . (!empty($user['impersonating'])
                    ? 'Sortir (retour admin)' : 'Sortir') . '</button></form></nav>'
             . (!empty($user['impersonating'])
                    ? '<p class="impersonation-banner" role="status">Vous naviguez en tant que '
                      . '<strong>' . e($user['display_name']) . '</strong> (admin '
                      . e($user['impersonator_name'] ?? '') . '). '
                      . '« Sortir (retour admin) » vous ramène à votre compte.</p>'
                    : '');
    }
    echo '<!DOCTYPE html><html lang="fr"><head><meta charset="utf-8">'
       . https_upgrade_js(config())
       . '<meta name="viewport" content="width=device-width, initial-scale=1">'
       . '<meta name="robots" content="noindex, nofollow">'
       . '<title>' . e($title) . ' — Partitions du groupe</title>'
       . '<link rel="stylesheet" href="/assets/style.css?v=61">'
       . '<link rel="icon" href="/assets/favicon.svg" type="image/svg+xml">'
       . '<link rel="manifest" href="/manifest.webmanifest">'
       . '</head><body>' . $nav . '<main>'
       . ($flash ? '<p class="flash">' . e($flash) . '</p>' : '')
       . $body . '</main>'
       . hints_js()
       . '<script>if("serviceWorker" in navigator){navigator.serviceWorker.register("/sw.js?v=61").catch(function(){});}</script>'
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
        json_out(['error' => 'Jeton CSRF invalide, rechargez la page.'], 419);
    }
}
