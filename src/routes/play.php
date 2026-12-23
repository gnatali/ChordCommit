<?php
declare(strict_types=1);

// Routes : mode Jouer. Inclus par public/index.php.

// ---------- Mode Jouer (plein écran, métronome, défilement auto, enchaînement set) ----------
if (preg_match('#^/songs/([0-9a-f-]{36})/play$#', $path, $m)) {
    $user = require_login();
    $song = song_or_404($m[1], $user);
    $transpose = (int)($_GET['transpose'] ?? 0);
    $capo = $song['capo'];
    $annotations = '';
    $prev = $next = null;
    if (!empty($_GET['set']) && !empty($_GET['item'])) {
        $set = set_or_404((int)$_GET['set'], $user);
        $items = set_items((int)$set['id'], $user);
        foreach ($items as $idx => $it) {
            if ((int)$it['id'] === (int)$_GET['item']) {
                $transpose = (int)$it['transpose_semitones'];
                $capo = $it['capo'] !== null ? (int)$it['capo'] : $capo;
                $badges = [];
                foreach ($it['configs'] as $c) {
                    $badges[] = '<span class="badge badge-member" style="background:'
                              . e($c['color'] ?: '#444') . '">' . avatar_html($c)
                              . e($c['display_name'] . ' : ' . $c['label']) . '</span>';
                }
                if ($it['choir_level'] > 0) {
                    $badges[] = '<span class="badge">' . e('Chœurs ' . str_repeat('🧡', (int)$it['choir_level'])) . '</span>';
                }
                if ($it['note']) {
                    $badges[] = '<span class="badge">' . e($it['note']) . '</span>';
                }
                $annotations = '<p class="play-annotations">' . implode(' ', $badges) . '</p>';
                if (isset($items[$idx - 1])) {
                    $p = $items[$idx - 1];
                    $prev = '/songs/' . $p['song_uuid'] . '/play?set=' . $set['id'] . '&item=' . $p['id'];
                }
                if (isset($items[$idx + 1])) {
                    $n = $items[$idx + 1];
                    $next = '/songs/' . $n['song_uuid'] . '/play?set=' . $set['id'] . '&item=' . $n['id'];
                }
            }
        }
    }
    $tempo = (int)($song['tempo'] ?: 80);
    echo '<!DOCTYPE html><html lang="fr"><head><meta charset="utf-8">'
       . '<meta name="viewport" content="width=device-width, initial-scale=1">'
       . '<meta name="robots" content="noindex, nofollow">'
       . '<title>' . e($song['title']) . ' — Jouer</title>'
       . '<link rel="stylesheet" href="/assets/style.css?v=60">'
       . '<link rel="icon" href="/assets/favicon.svg" type="image/svg+xml"></head><body class="play">'
       . '<header class="play-head"><div class="play-title"><strong>' . e($song['title']) . '</strong> '
       . '<span class="muted">' . e($song['author'] ?? '') . '</span></div>'
       . '<div class="play-badges">'
       . ($song['song_key'] ? '<span class="badge">' . e(transpose_chord($song['song_key'], $transpose)) . '</span>' : '')
       . ($capo !== null ? '<span class="badge">Capo ' . (int)$capo . '</span>' : '')
       . '<span class="badge">' . $tempo . ' bpm</span></div>'
       . '<a class="button play-icon-btn" href="/songs/' . e($song['uuid']) . '" aria-label="Fermer le mode Jouer" title="Fermer">✕</a></header>'
       . (!empty($user['impersonating'])
            ? '<p class="impersonation-banner" role="status">Vous naviguez en tant que '
              . '<strong>' . e($user['display_name']) . '</strong> (admin '
              . e($user['impersonator_name'] ?? '') . ').</p>' : '')
       . $annotations
       . chords_box_html(transpose_lyrics($song['lyrics'] ?? '', $transpose),
            $song['uuid'], false, false, $transpose)
       . '<div id="sheet" class="sheet play-sheet">'
       . render_lyrics(transpose_lyrics($song['lyrics'] ?? '', $transpose)) . '</div>'
       . '<div id="metro-dots" aria-hidden="true"><span></span><span></span><span></span><span></span></div>'
       . '<button id="float-pause" class="float-pause" type="button" aria-label="Faire défiler tout seul" title="Faire défiler tout seul" aria-pressed="false">▶</button>'
       . '<button id="reduce-btn" class="reduce-btn" type="button" aria-label="Quitter le plein écran" title="Quitter le plein écran">'
       . '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
       . '<path d="M9 4v5H4M15 4v5h5M9 20v-5H4M15 20v-5h5"/></svg></button>'
       . '<footer class="play-controls" id="play-controls">'
       . '<div class="play-group">'
       . ($prev ? '<a class="button play-icon-btn" href="' . e($prev) . '" aria-label="Morceau précédent du set" title="Précédent">⏮</a>' : '')
       . '<button id="scroll-btn" class="play-icon-btn primary" type="button" aria-label="Faire défiler tout seul" title="Faire défiler tout seul" aria-pressed="false">▶</button>'
       . '<button id="speed-down" class="play-icon-btn" type="button" aria-label="Vitesse de défilement plus lente" title="Plus lent">−</button>'
       . '<input id="scroll-speed" style="--speed-fill:22.222%" type="range" min="1" max="10" step="1" value="3" aria-label="Vitesse de défilement">'
       . '<button id="speed-up" class="play-icon-btn" type="button" aria-label="Vitesse de défilement plus rapide" title="Plus rapide">+</button>'
       . '<span id="speed-label" class="play-value" aria-live="polite">3/10</span>'
       . ($next ? '<a class="button play-icon-btn" href="' . e($next) . '" aria-label="Morceau suivant du set" title="Suivant">⏭</a>' : '')
       . '</div>'
       . '<div class="play-group play-metro">'
       . '<button id="metro-btn" class="play-icon-btn" type="button" aria-label="Démarrer le métronome" title="Métronome" aria-pressed="false">♩</button>'
       . '<button id="tempo-down" class="play-icon-btn" type="button" aria-label="Tempo du métronome plus lent" title="Tempo −">−</button>'
       . '<input id="metro-tempo" type="number" value="' . $tempo . '" min="30" max="240" aria-label="Tempo du métronome en bpm">'
       . '<button id="tempo-up" class="play-icon-btn" type="button" aria-label="Tempo du métronome plus rapide" title="Tempo +">+</button>'
       . '<span class="play-unit">bpm</span>'
       . '<button id="fs-btn" class="play-icon-btn" type="button" aria-label="Plein écran, masquer les contrôles" title="Plein écran">⛶</button>'
       . '</div>'
       . '</footer>'
       . '<script src="/assets/play.js?v=60"></script></body></html>';
    exit;
}
