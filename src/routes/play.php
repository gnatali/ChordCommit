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
    $setBar = $setList = $setFloat = '';
    $duration = song_group_duration($song['uuid']);
    $close = '/songs/' . $song['uuid'];
    if (!empty($_GET['set']) && !empty($_GET['item'])) {
        $set = set_or_404((int)$_GET['set'], $user);
        $items = set_items((int)$set['id'], $user);
        $close = '/sets/' . (int)$set['id'];
        foreach ($items as $it) {
            if ((int)$it['id'] === (int)$_GET['item']) {
                $transpose = (int)$it['transpose_semitones'];
                $capo = $it['capo'] !== null ? (int)$it['capo'] : $capo;
                $duration = $it['effective_duration'];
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
                $sections = set_sections((int)$set['id'], $items);
                $setBar = set_play_bar_html((int)$set['id'], $items, $sections, $it);
                $setList = set_play_list_html($set, $sections, $it);
                $setFloat = set_play_float_html();
            }
        }
    }
    $tempo = (int)($song['tempo'] ?: 80);
    $member = member_or_404((int)$user['member_id']);
    $textSize = (int)($member['play_text_size'] ?? 100);
    echo '<!DOCTYPE html><html lang="fr"><head><meta charset="utf-8">'
       . '<meta name="viewport" content="width=device-width, initial-scale=1">'
       . '<meta name="robots" content="noindex, nofollow">'
       . '<title>' . e($song['title']) . ' — Jouer</title>'
       . '<link rel="stylesheet" href="/assets/style.css?v=73">'
       . '<link rel="icon" href="/assets/favicon.svg" type="image/svg+xml"></head><body class="play">'
       . '<header class="play-head"><div class="play-title"><strong>' . e($song['title']) . '</strong> '
       . '<span class="muted">' . e($song['author'] ?? '') . '</span></div>'
       . '<div class="play-badges">'
       . ($song['song_key'] ? '<span class="badge">' . e(transpose_chord($song['song_key'], $transpose)) . '</span>' : '')
       . ($capo !== null ? '<span class="badge">Capo ' . (int)$capo . '</span>' : '')
       . '<span class="badge tempo-badge">' . $tempo . ' bpm</span></div>'
       . '<button id="fs-btn" class="play-icon-btn" type="button" aria-label="Plein écran, masquer les contrôles" title="Plein écran">⛶</button>'
       . '<a class="button play-icon-btn" href="' . e($close) . '" aria-label="Fermer le mode Jouer" title="Fermer">✕</a></header>'
       . (!empty($user['impersonating'])
            ? '<p class="impersonation-banner" role="status">Vous naviguez en tant que '
              . '<strong>' . e($user['display_name']) . '</strong> (admin '
              . e($user['impersonator_name'] ?? '') . ').</p>' : '')
       . $annotations
       . chords_box_html(transpose_lyrics($song['lyrics'] ?? '', $transpose),
            $song['uuid'], false, false, $transpose)
       . '<div id="sheet" class="sheet play-sheet" style="--text-size:' . $textSize / 100 . '" data-duration="' . $duration . '">'
       . render_lyrics(transpose_lyrics($song['lyrics'] ?? '', $transpose)) . '</div>'
       . '<div id="metro-dots" aria-hidden="true"><span></span><span></span><span></span><span></span></div>'
       . $setFloat
       . '<button id="float-pause" class="float-pause" type="button" aria-label="Faire défiler tout seul" title="Faire défiler tout seul" aria-pressed="false">▶</button>'
       . '<button id="reduce-btn" class="reduce-btn" type="button" aria-label="Quitter le plein écran" title="Quitter le plein écran">'
       . '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
       . '<path d="M9 4v5H4M15 4v5h5M9 20v-5H4M15 20v-5h5"/></svg></button>'
       . '<footer class="play-controls" id="play-controls" data-rendered="' . time()
       . '" data-account="' . e(offline_account_key($user)) . '" data-csrf="' . e(csrf_token()) . '">' . $setBar
       . '<div class="play-group">'
       . '<button id="scroll-btn" class="play-icon-btn primary" type="button" aria-label="Faire défiler tout seul" title="Faire défiler tout seul" aria-pressed="false">▶</button>'
       . '<button id="speed-down" class="play-icon-btn by-speed" type="button" aria-label="Vitesse de défilement plus lente" title="Plus lent">−</button>'
       // Selon la durée du morceau : temps écoulé et position à la place de la vitesse (play.js).
       . '<span id="scroll-elapsed" class="play-value by-time"></span>'
       . '<input id="scroll-position" class="by-time" type="range" min="0" step="1" value="0" aria-label="Position dans le morceau">'
       . '<input id="scroll-speed" class="by-speed" style="--speed-fill:22.222%" type="range" min="1" max="10" step="1" value="3" aria-label="Vitesse de défilement">'
       . '<button id="speed-up" class="play-icon-btn by-speed" type="button" aria-label="Vitesse de défilement plus rapide" title="Plus rapide">+</button>'
       . '<button id="scroll-mode" type="button" data-mode="' . e(play_scroll_mode($member)) . '"><small id="scroll-mode-name">Vitesse</small>'
       . '<span id="speed-label" aria-live="polite">3/10</span><span id="duration-label" hidden></span></button>'
       . '<button id="text-size-btn" class="play-icon-btn" type="button" aria-expanded="false" aria-controls="text-size" aria-label="Taille du texte" title="Taille du texte">Aa</button>'
       . '<button id="metro-open" class="play-icon-btn" type="button" aria-expanded="false" aria-controls="metro" title="Métronome">'
       . '<small aria-hidden="true">♩</small><span id="metro-open-tempo">' . $tempo . '</span></button>'
       . '</div>'
       // Sur téléphone, ce groupe s'ouvre avec le bouton « Aa » ; ailleurs, A− et A+ restent visibles.
       . '<div class="play-group" id="text-size" role="group" aria-label="Taille du texte" data-size="' . $textSize . '">'
       . '<button class="play-icon-btn" type="button" data-step="-' . PLAY_TEXT_SIZE_STEP . '" aria-label="Réduire le texte" title="Réduire le texte">A−</button>'
       . play_text_size_range($textSize, 'id="text-size-range" aria-label="Taille du texte"')
       . '<span id="text-size-label" class="play-value" aria-live="polite">' . $textSize . ' %</span>'
       . '<button class="play-icon-btn" type="button" data-step="' . PLAY_TEXT_SIZE_STEP . '" aria-label="Agrandir le texte" title="Agrandir le texte">A+</button>'
       . '<button id="text-size-reset" type="button" aria-label="Revenir à la taille normale">Normal</button>'
       . '</div>'
       // Même modèle que la taille du texte : rangée ouverte par ♩ sur téléphone, visible ailleurs.
       . '<div class="play-group" id="metro" role="group" aria-label="Métronome">'
       . '<button id="metro-btn" class="play-icon-btn" type="button" aria-label="Lancer le métronome" title="Métronome" aria-pressed="false">'
       . '<span class="metro-note">♩</span><span id="metro-word">Lancer</span></button>'
       . '<button id="tempo-down" class="play-icon-btn" type="button" aria-label="Tempo du métronome plus lent" title="Tempo −">−</button>'
       . '<input id="metro-range" type="range" value="' . $tempo . '" min="30" max="240" aria-label="Tempo du métronome">'
       . '<span class="tempo-value"><input id="metro-tempo" type="number" value="' . $tempo . '" min="30" max="240" aria-label="Tempo du métronome en bpm">'
       . '<span class="play-unit">bpm</span></span>'
       . '<button id="tempo-up" class="play-icon-btn" type="button" aria-label="Tempo du métronome plus rapide" title="Tempo +">+</button>'
       . '</div>'
       . '</footer>' . $setList
       . '<script src="/assets/play-setting.js?v=73"></script>'
       . '<script src="/assets/play-text-size.js?v=73"></script>'
       . '<script src="/assets/play.js?v=73"></script></body></html>';
    exit;
}
