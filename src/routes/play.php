<?php
declare(strict_types=1);

// Routes : mode Jouer. Inclus par public/index.php.

// ---------- Mode Jouer (plein écran, métronome, défilement auto, enchaînement set) ----------
if (preg_match('#^/songs/([0-9a-f-]{36})/play$#', $path, $m)) {
    $user = require_login();
    $song = song_or_404($m[1], $user);
    $transpose = (int)($_GET['transpose'] ?? 0);
    $capo = $song['capo'];
    $itemId = 0; // ligne du set jouée, 0 depuis la fiche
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
                $itemId = (int)$it['id'];
                $transpose = (int)$it['transpose_semitones'];
                $capo = $it['capo'] !== null ? (int)$it['capo'] : $capo;
                $duration = $it['effective_duration'];
                $badges = [];
                foreach ($it['configs'] as $c) {
                    $badges[] = '<span class="badge badge-member' . variant_text_class($c['color']) . '" style="background:'
                              . e($c['color'] ?: '#444') . '">' . avatar_html($c)
                              . e($c['display_name'] . t(' : ') . $c['label']) . '</span>';
                }
                if ($it['choir_level'] > 0) {
                    $badges[] = '<span class="badge">' . e(t('Chœurs') . ' ' . str_repeat('🧡', (int)$it['choir_level'])) . '</span>';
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
    // Capo personnel : autres positions, même hauteur entendue.
    $writtenCapo = (int)$capo;
    $sounding = $transpose + $writtenCapo;
    $instrument = shown_instrument((int)$member['id'], $song);
    $bandCapo = instrument_capo($song, $instrument, $writtenCapo);
    $capo = member_capo((int)$member['id'], $song['uuid'], $itemId, $instrument) ?? $bandCapo;
    $shift = $sounding - $capo;
    $lyrics = transpose_lyrics($song['lyrics'] ?? '', $shift, $song['song_key']);
    // Annotations privées : jamais montrées à un administrateur « en tant que ».
    $canAnnotate = empty($user['impersonating']);
    $annotated = visible_annotations((int)$member['id'], $song['uuid'], $canAnnotate);
    $display = play_display($member);
    $textSize = (int)($member['play_text_size'] ?? 100);
    echo '<!DOCTYPE html><html lang="' . language() . '"><head><meta charset="utf-8">'
       . '<meta name="viewport" content="width=device-width, initial-scale=1">'
       . '<meta name="robots" content="noindex, nofollow">'
       . '<title>' . e($song['title']) . ' — ' . t('Jouer') . '</title>'
       . '<link rel="stylesheet" href="/assets/style.css?v=82">'
       . '<script src="/assets/lang.js?v=82"></script>'
       . '<link rel="icon" href="/assets/favicon.svg" type="image/svg+xml"></head><body class="play' . PLAY_DISPLAYS[$display]
       . (play_annotation_style($member) === 'labels' ? ' an-labels' : '') . '">'
       . '<header class="play-head"><div class="play-title"><div><strong>' . e($song['title']) . '</strong> '
       . '<span class="muted">' . e($song['author'] ?? '') . '</span></div>'
       . '<div class="play-summary">' . e(play_summary($song, $sounding, $bandCapo, $capo, $instrument)) . '</div></div>'
       . play_menu_html($song, $member, $itemId, $sounding, $bandCapo, $capo, $instrument)
       . ($canAnnotate ? '<button id="rehearse-btn" type="button" aria-label="' . t('Mode Répétition') . '" title="' . t('Mode Répétition : annoter la partition') . '">✎<span> ' . t('Répéter') . '</span></button>'
            . '<button id="rehearse-end" class="primary" type="button">' . t('▶ Jouer') . '</button>' : '')
       . '<button id="fs-btn" class="play-icon-btn" type="button" aria-label="' . t('Plein écran, masquer les contrôles') . '" title="' . t('Plein écran') . '">⛶</button>'
       . '<a class="button play-icon-btn" href="' . e($close) . '" aria-label="' . t('Fermer le mode Jouer') . '" title="' . t('Fermer') . '">✕</a></header>'
       . (!empty($user['impersonating'])
            ? '<p class="impersonation-banner" role="status">' . t('Vous naviguez en tant que <strong>%s</strong> (admin %s).', e($user['display_name']), e($user['impersonator_name'] ?? '')) . '</p>' : '')
       . ($canAnnotate ? annotate_tools_html($song) : '')
       . $annotations
       . chords_box_html($lyrics, $song['uuid'], false, false, $shift, instrument: $instrument)
       . '<div id="sheet" class="sheet play-sheet" style="--text-size:' . $textSize / 100 . '" data-duration="' . $duration . '">'
       // Déplacé de moins d'un pixel pendant le défilement automatique (play.js).
       . '<div id="sheet-text">'
       . play_sheet_html((string)$song['lyrics'], $shift, $song['song_key'], $annotated, (int)$member['id']) . '</div></div>'
       . '<div id="metro-dots" aria-hidden="true"><span></span><span></span><span></span><span></span></div>'
       . $setFloat
       . '<button id="float-pause" class="float-pause" type="button" aria-label="' . t('Faire défiler tout seul') . '" title="' . t('Faire défiler tout seul') . '" aria-pressed="false">▶</button>'
       . '<button id="reduce-btn" class="reduce-btn" type="button" aria-label="' . t('Quitter le plein écran') . '" title="' . t('Quitter le plein écran') . '">'
       . '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
       . '<path d="M9 4v5H4M15 4v5h5M9 20v-5H4M15 20v-5h5"/></svg></button>'
       . '<footer class="play-controls" id="play-controls" data-rendered="' . time()
       . '" data-account="' . e(offline_account_key($user)) . '" data-csrf="' . e(csrf_token()) . '"' . ($user['role'] === 'admin' ? ' data-admin' : '') . '>' . $setBar
       . '<div class="play-group">'
       . '<button id="scroll-btn" class="play-icon-btn primary" type="button" aria-label="' . t('Faire défiler tout seul') . '" title="' . t('Faire défiler tout seul') . '" aria-pressed="false">▶</button>'
       . '<button id="speed-down" class="play-icon-btn by-speed" type="button" aria-label="' . t('Vitesse de défilement plus lente') . '" title="' . t('Plus lent') . '">−</button>'
       // Selon la durée du morceau : temps écoulé et position à la place de la vitesse (play.js).
       . '<span id="scroll-elapsed" class="play-value by-time"></span>'
       . '<input id="scroll-position" class="by-time" type="range" min="0" step="1" value="0" aria-label="' . t('Position dans le morceau') . '">'
       . '<input id="scroll-speed" class="by-speed" style="--speed-fill:22.222%" type="range" min="1" max="10" step="1" value="3" aria-label="' . t('Vitesse de défilement') . '">'
       . '<button id="speed-up" class="play-icon-btn by-speed" type="button" aria-label="' . t('Vitesse de défilement plus rapide') . '" title="' . t('Plus rapide') . '">+</button>'
       . '<button id="scroll-mode" type="button" data-mode="' . e(play_scroll_mode($member)) . '"><small id="scroll-mode-name">' . t('Vitesse') . '</small>'
       . '<span id="speed-label" aria-live="polite">3/10</span><span id="duration-label" hidden></span></button>'
       . '<button id="text-size-btn" class="play-icon-btn" type="button" aria-expanded="false" aria-controls="text-size" aria-label="' . t('Taille du texte') . '" title="' . t('Taille du texte') . '">Aa</button>'
       . '<button id="metro-open" class="play-icon-btn" type="button" aria-expanded="false" aria-controls="metro" title="' . t('Métronome') . '">'
       . '<small aria-hidden="true">♩</small><span id="metro-open-tempo">' . $tempo . '</span></button>'
       . '</div>'
       // Sur téléphone, ce groupe s'ouvre avec le bouton « Aa » ; ailleurs, A− et A+ restent visibles.
       . '<div class="play-group" id="text-size" role="group" aria-label="' . t('Taille du texte') . '" data-size="' . $textSize . '">'
       . '<button class="play-icon-btn" type="button" data-step="-' . PLAY_TEXT_SIZE_STEP . '" aria-label="' . t('Réduire le texte') . '" title="' . t('Réduire le texte') . '">A−</button>'
       . play_text_size_range($textSize, 'id="text-size-range" aria-label="' . t('Taille du texte') . '"')
       . '<span id="text-size-label" class="play-value" aria-live="polite">' . $textSize . ' %</span>'
       . '<button class="play-icon-btn" type="button" data-step="' . PLAY_TEXT_SIZE_STEP . '" aria-label="' . t('Agrandir le texte') . '" title="' . t('Agrandir le texte') . '">A+</button>'
       . '<button id="text-size-reset" type="button" aria-label="' . t('Revenir à la taille normale') . '">Normal</button>'
       . '</div>'
       // Même modèle que la taille du texte : rangée ouverte par ♩ sur téléphone, visible ailleurs.
       . '<div class="play-group" id="metro" role="group" aria-label="' . t('Métronome') . '">'
       . '<button id="metro-btn" class="play-icon-btn" type="button" aria-label="' . t('Lancer le métronome') . '" title="' . t('Métronome') . '" aria-pressed="false">'
       . '<span class="metro-note">♩</span><span id="metro-word">' . t('Lancer') . '</span></button>'
       . '<button id="tempo-down" class="play-icon-btn" type="button" aria-label="' . t('Tempo du métronome plus lent') . '" title="Tempo −">−</button>'
       . '<input id="metro-range" type="range" value="' . $tempo . '" min="30" max="240" aria-label="' . t('Tempo du métronome') . '">'
       . '<span class="tempo-value"><input id="metro-tempo" type="number" value="' . $tempo . '" min="30" max="240" aria-label="' . t('Tempo du métronome en bpm') . '">'
       . '<span class="play-unit">bpm</span></span>'
       . '<button id="tempo-up" class="play-icon-btn" type="button" aria-label="' . t('Tempo du métronome plus rapide') . '" title="Tempo +">+</button>'
       . '</div>'
       . '</footer>' . $setList
       . '<script src="/assets/play-setting.js?v=82"></script>'
       . '<script src="/assets/play-text-size.js?v=82"></script>'
       . '<script src="/assets/play-menu.js?v=82"></script>'
       . '<script src="/assets/play-annotate.js?v=82"></script>'
       . '<script src="/assets/play.js?v=82"></script></body></html>';
    exit;
}

// Instrument affiché, choisi par le membre pour ce morceau.
if (preg_match('#^/songs/([0-9a-f-]{36})/instrument$#', $path, $m) && $method === 'POST') {
    $user = require_login();
    csrf_check();
    $song = song_or_404($m[1], $user);
    $instrument = $_POST['instrument'] ?? null;
    if (!is_string($instrument) || !isset(INSTRUMENTS[$instrument])) {
        http_response_code(422);
        exit(t('Instrument inconnu.'));
    }
    save_shown_instrument((int)member_or_404((int)$user['member_id'])['id'], $song, $instrument);
    $back = '/songs/' . $song['uuid'];
    if (($_POST['from'] ?? '') === 'fiche') {
        $transpose = max(-11, min(11, (int)($_POST['transpose'] ?? 0)));
        redirect($back . ($transpose !== 0 ? '?transpose=' . $transpose : ''));
    }
    $st = db()->prepare('SELECT set_id FROM partitions_set_items WHERE id = ? AND song_uuid = ?');
    $st->execute([(int)($_POST['item'] ?? 0), $song['uuid']]);
    $setId = $st->fetchColumn();
    redirect($back . '/play' . ($setId === false ? '' : '?set=' . (int)$setId . '&item=' . (int)$_POST['item']));
}

// Capo personnel, pour ce morceau ou pour cette ligne d'un set.
if (preg_match('#^/songs/([0-9a-f-]{36})/capo$#', $path, $m) && $method === 'POST') {
    $user = require_login();
    csrf_check();
    $song = song_or_404($m[1], $user);
    $memberId = (int)member_or_404((int)$user['member_id'])['id'];
    $bandCapo = (int)$song['capo'];
    $back = '/songs/' . $song['uuid'] . '/play';
    $itemId = (int)($_POST['item'] ?? 0);
    if ($itemId > 0) {
        $st = db()->prepare('SELECT set_id, capo FROM partitions_set_items WHERE id = ? AND song_uuid = ?');
        $st->execute([$itemId, $song['uuid']]);
        $item = $st->fetch() ?: ['set_id' => 0, 'capo' => null];
        $set = set_or_404((int)$item['set_id'], $user);
        $bandCapo = (int)($item['capo'] ?? $bandCapo);
        $back .= '?set=' . (int)$set['id'] . '&item=' . $itemId;
    }
    $capo = $_POST['capo'] ?? '';
    if (!is_string($capo) || !ctype_digit($capo) || (int)$capo > CAPO_MAX) {
        http_response_code(422);
        exit(t('Capo : un nombre de 0 à %s.', CAPO_MAX));
    }
    // Capo du groupe : rien à retenir, pour suivre le groupe s'il en change,
    // sauf si le choix fait pour le morceau dit autre chose que ce set.
    $instrument = instrument_name($_POST['instrument'] ?? song_instrument($song));
    $bandCapo = instrument_capo($song, $instrument, $bandCapo);
    delete_member_capo($memberId, $song['uuid'], $itemId, $instrument);
    if ((member_capo($memberId, $song['uuid'], 0, $instrument) ?? $bandCapo) !== (int)$capo) {
        save_member_capo($memberId, $song['uuid'], $itemId, (int)$capo, $instrument);
    }
    redirect($back);
}

// Annotation : créée (id vide), modifiée, déplacée, ou effacée (texte vide).
if (preg_match('#^/songs/([0-9a-f-]{36})/play/annotations$#', $path, $m) && $method === 'POST') {
    $user = require_login();
    csrf_check();
    $song = song_or_404($m[1], $user);
    if (!empty($user['impersonating'])) {
        json_out(['error' => t('Impossible d’annoter à la place d’un autre membre.')], 403);
    }
    $memberId = (int)$user['member_id'];
    $id = (int)($_POST['id'] ?? 0);
    $text = is_string($_POST['text'] ?? null) ? trim(str_replace(["\r\n", "\r"], "\n", $_POST['text'])) : '';
    if (!mb_check_encoding($text, 'UTF-8') || mb_strlen($text) > ANNOTATION_MAX) {
        json_out(['error' => t('Annotation trop longue : %s caractères au plus.', ANNOTATION_MAX)], 422);
    }
    if ($text === '') {
        if ($id === 0) {
            json_out(['error' => t('Écrivez un texte.')], 422);
        }
        // Déjà effacée, sur un autre appareil par exemple : le résultat voulu est là.
        if (!delete_annotation($id, $memberId, $song['uuid'], $user['role'] === 'admin')) {
            $st = db()->prepare('SELECT 1 FROM partitions_annotations WHERE id = ?');
            $st->execute([$id]);
            if ($st->fetchColumn()) {
                json_out(['error' => t('Seul son auteur peut supprimer cette annotation.')], 403);
            }
        }
        json_out(['html' => '']);
    }
    $old = $id > 0 ? own_annotation($id, $memberId, $song['uuid']) : null;
    if ($id > 0 && $old === null) {
        json_out(['error' => t('Cette annotation n’existe plus. Copiez votre texte, puis rechargez la page.')], 409);
    }
    $key = is_string($_POST['line'] ?? null) ? $_POST['line'] : '';
    $lines = array_column(lyrics_line_keys((string)$song['lyrics']), null, 'key') + [ANNOTATION_GENERAL => ['text' => '', 'last' => 0]];
    // Une annotation à replacer garde son ancien repère tant qu'on ne la déplace pas.
    $lost = !isset($lines[$key]);
    if ($lost && ($old === null || $old['line_key'] !== $key)) {
        json_out(['error' => t('Cette ligne vient d’être modifiée. Copiez votre texte, puis rechargez la page.')], 409);
    }
    $line = $lines[$key] ?? ['text' => $old['line_text'], 'last' => (int)$old['char_pos']];
    $saved = in_transaction(function () use ($memberId, $song, $id, $key, $line, $text): array {
        lock_song($song['uuid']);
        return save_annotation($memberId, $song['uuid'], $id, $key, $line['text'],
            max(0, min($line['last'], (int)($_POST['pos'] ?? 0))), $text, ($_POST['shared'] ?? '') === '1');
    });
    json_out(['html' => annotation_html($saved, $memberId, $lost)]);
}
