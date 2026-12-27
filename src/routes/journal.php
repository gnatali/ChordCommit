<?php
declare(strict_types=1);

// Routes : journal des modifications. Inclus par public/index.php.

// ---------- Journal ----------
if ($path === '/journal' && $method === 'GET') {
    $user = require_login();
    // Journal réservé à l'administrateur (décision 21/12/2026).
    if ($user['role'] !== 'admin') {
        http_response_code(403);
        exit(t('Journal réservé à l’administrateur.'));
    }
    $rows = db()->query('SELECT j.*, m.display_name FROM partitions_journal j
                           LEFT JOIN partitions_users u ON u.id = j.user_id
                           LEFT JOIN partitions_members m ON m.id = u.member_id
                          ORDER BY j.id DESC LIMIT 200')->fetchAll();
    $html = $mobile = $day = '';
    foreach ($rows as $r) {
        $detail = json_decode($r['detail'] ?? '', true) ?: [];
        $actor = $r['display_name'] ?? ($detail['impersonated_member_name'] ?? t('système'));
        $via = !empty($detail['impersonated_by_name'])
            ? ' (' . t('en tant que, par admin %s', $detail['impersonated_by_name']) . ')' : '';
        $html .= '<li><span class="muted">' . e($r['created_at']) . '</span> '
               . e($actor . $via) . ' — ' . e($r['action'])
               . ' <span class="muted">' . e($r['entity_type'] . ' ' . ($r['entity_id'] ?? '')) . '</span></li>';
        // Téléphone : par jour, en phrases.
        if ($day !== substr($r['created_at'], 0, 10)) {
            $day = substr($r['created_at'], 0, 10);
            $mobile .= '<h2 class="lettre">' . e(app_day_text($day)) . '</h2>';
        }
        [$icon, $text] = APP_JOURNAL[$r['action']] ?? ['regle', $r['action']];
        $text = t($text);
        $name = trim((string)($detail['title'] ?? $detail['name'] ?? $detail['member_name'] ?? $detail['label'] ?? ''));
        $mobile .= '<div class="acte">' . app_badge_icon($icon) . '<p><strong>' . e(mb_strtoupper(mb_substr($actor, 0, 1)) . mb_substr($actor, 1))
            . '</strong> ' . e($text) . '<br><small>' . e(substr($r['created_at'], 11, 5) . ($name !== '' ? ' · ' . $name : '') . $via)
            . '</small></p></div>';
    }
    layout(t('Journal'), '<h1>' . t('Journal des modifications') . '</h1><ul class="songs hors-app">' . $html . '</ul>'
        . '<div class="app-only">' . $mobile . '</div>', $user, ['titre' => t('Journal'), 'retour' => '/admin', 'fixe' => true, 'classe' => 'sans-h1']);
    exit;
}
