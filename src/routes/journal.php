<?php
declare(strict_types=1);

// Routes : journal des modifications. Inclus par public/index.php.

// ---------- Journal ----------
if ($path === '/journal' && $method === 'GET') {
    $user = require_login();
    // Journal réservé à l'administrateur (décision 21/12/2026).
    if ($user['role'] !== 'admin') {
        http_response_code(403);
        exit('Journal réservé à l’administrateur.');
    }
    $rows = db()->query('SELECT j.*, m.display_name FROM partitions_journal j
                           LEFT JOIN partitions_users u ON u.id = j.user_id
                           LEFT JOIN partitions_members m ON m.id = u.member_id
                          ORDER BY j.id DESC LIMIT 200')->fetchAll();
    $html = '';
    foreach ($rows as $r) {
        $detail = json_decode($r['detail'] ?? '', true) ?: [];
        $actor = $r['display_name'] ?? ($detail['impersonated_member_name'] ?? 'système');
        $via = !empty($detail['impersonated_by_name'])
            ? ' (en tant que, par admin ' . $detail['impersonated_by_name'] . ')' : '';
        $html .= '<li><span class="muted">' . e($r['created_at']) . '</span> '
               . e($actor . $via) . ' — ' . e($r['action'])
               . ' <span class="muted">' . e($r['entity_type'] . ' ' . ($r['entity_id'] ?? '')) . '</span></li>';
    }
    layout('Journal', '<h1>Journal des modifications</h1><ul class="songs">' . $html . '</ul>', $user);
    exit;
}
