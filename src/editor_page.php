<?php
declare(strict_types=1);

// Écran d'édition d'une partition (modèle sans perte : editor.php).

/**
 * Affiche l'éditeur, mot à mot ou en texte ($text).
 * $draft : paroles pas encore enregistrées, transmises d'un mode à l'autre
 * (null : celles de la fiche). $baseHash : empreinte à conserver après un
 * conflit, pour qu'un second envoi n'écrase pas la version de l'autre.
 * $merge : rapprochement de la saisie et de la fiche (edit_merge()), dont
 * $values est alors issu.
 */
function editor_render_page(array $song, array $user, array $values,
                            array $chordOverrides, ?string $error,
                            ?string $draft = null, bool $text = false,
                            ?string $baseHash = null, ?array $merge = null): void
{
    $stored = (string)($song['lyrics'] ?? '');
    $lyrics = $draft ?? $stored;
    $unsaved = $lyrics !== $stored;
    $dirty = $unsaved || $chordOverrides !== [] || $values !== editor_values_from_song($song);
    $v = fn(string $k): string => e((string)($values[$k] ?? ''));
    $body = '<h1>' . t('Éditer :') . ' ' . e($song['title']) . '</h1>'
        . '<p class="hors-app"><span class="badge">' . t('Édition réservée au propriétaire et à l’admin') . '</span> '
        . song_visibility_badge($song, $user) . '</p>'
        . ($error ? '<p class="flash flash-error" role="alert">' . e($error) . '</p>' : '')
        . '<form method="post" action="/songs/' . e($song['uuid']) . '/edit" id="editor-form">'
        // La touche Entrée active le premier bouton du formulaire : sans
        // celui-ci, elle changerait de mode au lieu d'enregistrer.
        . '<button class="edit-default" tabindex="-1" aria-hidden="true">' . t('Enregistrer') . '</button>'
        . csrf_field()
        . '<input type="hidden" name="base_hash" value="'
        . e($baseHash ?? editor_base_hash($stored)) . '">'
        . edit_merge_html($merge['base'] ?? edit_base($values), $merge['conflicts'] ?? [], $values)
        . '<section class="annot-section"><h3>' . t('Informations du morceau') . ' '
        . hint_html(t('Informations du morceau'),
            t('Chaque enregistrement conserve la version d’avant dans l’historique : on peut revenir en arrière.'))
        . '</h3>'
        . '<div class="edit-fields">'
        . '<label class="edit-half">' . t('Titre') . ' <input name="title" required value="' . $v('title') . '"></label>'
        . '<label class="edit-half">' . t('Auteur') . ' <input name="author" value="' . $v('author') . '"></label>'
        . '<label>' . t('Instrument') . ' ' . hint_html(t('Instrument'), t('Les accords écrits ne changent pas : seuls les diagrammes suivent l’instrument, une fois la partition enregistrée.'))
        . ' <select name="instrument">' . instrument_options((string)$values['instrument']) . '</select></label>'
        . '<label>' . t('Tonalité') . ' <input name="song_key" placeholder="' . t('ex. G, Em') . '" value="' . $v('song_key') . '"></label>'
        . '<label>Capo <input name="capo" inputmode="numeric" placeholder="' . t('vide = aucun') . '" value="' . $v('capo') . '"></label>'
        . '<label>Tempo (bpm) <input name="tempo" inputmode="numeric" value="' . $v('tempo') . '"></label>'
        . '<label>' . t('Durée') . ' <input name="duration" placeholder="' . t('m:ss, ex. 3:30') . '" value="' . $v('duration') . '"></label>'
        . '<label class="field-wide">' . t('Vidéo (adresse)') . ' <input name="video_url" inputmode="url" placeholder="https://…" value="' . $v('video_url') . '"></label>'
        . '</div></section>'
        . editor_mode_html($song['uuid'], $text)
        . ($text ? editor_text_html($lyrics)
            : ($unsaved ? '<input type="hidden" name="draft_lyrics" value="' . e($lyrics) . '">' : '')
              . editor_words_html($song, $user, $lyrics, $chordOverrides))
        . (!empty($song['tablature'])
            ? '<section class="annot-section"><h3>' . t('Tablature') . '</h3>'
              . '<label>' . t('Tablature (texte simple)') . ' <textarea name="tablature" rows="8" '
              . 'class="edit-tab">' . "\n" . $v('tablature') . '</textarea></label></section>'
            : '')
        . '<p class="actions hors-app"><button class="primary">' . t('Enregistrer') . '</button> '
        . '<a class="button" href="/songs/' . e($song['uuid']) . '" id="edit-cancel">' . t('Annuler') . '</a> '
        . '<a class="button" href="/songs/' . e($song['uuid']) . '/versions">' . t('Historique des versions') . '</a></p>'
        . '</form>'
        // Feuille d'édition du doigté hors du formulaire de la partition :
        // son enregistrement part en arrière-plan, sans navigation, donc
        // sans perdre les modifications en cours de l'éditeur B.
        . ($text ? '' : chord_editor_html($song['uuid'], $user['role'] === 'admin', song_instrument($song)))
        . editor_unsaved_js($dirty)
        . ($text ? '' : editor_words_js());
    layout(t('Éditer') . ' ' . $song['title'], $body, $user, [
        'titre' => $song['title'], 'retour' => '/songs/' . $song['uuid'], 'modale' => true, 'classe' => 'sans-h1',
        'actions' => '<button class="tb" form="editor-form">' . t('Enregistrer') . '</button>']);
}

/** Choix du mode. Changer de mode transmet la saisie en cours, sans l'enregistrer. */
function editor_mode_html(string $uuid, bool $text): string
{
    $button = fn(string $mode, string $label, bool $on): string => $on
        ? '<button type="button" class="on" aria-pressed="true">' . $label . '</button>'
        : '<button name="switch" value="' . $mode . '" formnovalidate aria-pressed="false" formaction="/songs/'
          . e($uuid) . '/edit#edit-mode">' . $label . '</button>';
    return '<div class="edit-mode" id="edit-mode" role="group" aria-label="' . t('Mode d’édition') . '">'
        . $button('words', t('Mot à mot'), !$text) . $button('text', t('Texte'), $text) . '</div>';
}

/** Mode texte : paroles et accords entre crochets, tels qu'enregistrés. */
function editor_text_html(string $lyrics): string
{
    return '<input type="hidden" name="mode" value="text">'
        . '<section class="annot-section"><h3>' . t('Paroles et accords, en texte') . ' '
        . hint_html(t('Paroles et accords, en texte'),
            t('Chaque accord s’écrit entre crochets, collé à la lettre au-dessus de laquelle il tombe : [G]matin, re[D]tourne. Un titre de section commence par « ## ». Repassez en « Mot à mot » pour voir le rendu : votre saisie est conservée.'))
        . '</h3><p class="muted">' . t('Exemple : <code>[G]Le vent re[D]tourne</code>, <code>## Refrain</code>') . '</p>'
        // Le navigateur ignore le premier saut de ligne d'un textarea.
        . '<textarea name="lyrics" id="edit-text" class="edit-text" rows="24" spellcheck="false"'
        . ' autocapitalize="off" autocorrect="off" aria-label="' . t('Paroles et accords') . '">' . "\n" . e($lyrics)
        . '</textarea></section>';
}

/** Mode mot à mot : cadre des accords, partition touchable et palette. */
function editor_words_html(array $song, array $user, string $lyrics, array $chordOverrides): string
{
    $parsed = editor_parse_lyrics($lyrics);
    $sheet = '';
    foreach ($parsed['lines'] as $line) {
        if ($line['type'] === 'blank') {
            $sheet .= '<div class="edit-blank"></div>';
            continue;
        }
        if ($line['type'] === 'section') {
            $sheet .= '<div class="section">' . e($line['text']) . '</div>';
            continue;
        }
        $sheet .= '<div class="line' . ($line['type'] === 'chords' ? ' chord-line' : '') . '">';
        foreach ($line['items'] as $item) {
            if ($item['kind'] === 'space') {
                $sheet .= ' ';
            } elseif ($item['kind'] === 'bar') {
                $sheet .= '<span class="bar">' . e($item['text']) . '</span>';
            } elseif ($item['kind'] === 'chordonly') {
                $a = $parsed['anchors'][$item['anchor']];
                $chord = $chordOverrides[$a['id']] ?? editor_anchor_value($a);
                $sheet .= '<button type="button" class="edit-chordonly" data-anchor="'
                    . $a['id'] . '" data-label="' . t('accord de la ligne d’accords') . '">'
                    . e($chord !== '' ? str_replace('|', ' ', $chord) : '—') . '</button>'
                    . '<input type="hidden" name="chords[' . $a['id'] . ']" value="'
                    . e($chord) . '">';
            } else {
                $a = $parsed['anchors'][$item['anchor']];
                $chord = $chordOverrides[$a['id']] ?? editor_anchor_value($a);
                $chordHtml = $chord === '' ? "\u{00a0}"
                    : (str_contains($chord, '|')
                        ? implode(' ', array_map(
                            fn($part) => '<span class="ch-part">' . e($part) . '</span>',
                            explode('|', $chord)))
                        : e($chord));
                $sheet .= '<button type="button" class="edit-word'
                    . (!empty($item['cont']) ? ' edit-cont' : '')
                    . '" data-anchor="' . $a['id'] . '" data-label="' . e($a['label']) . '">'
                    . '<span class="ch">' . $chordHtml . '</span>'
                    . '<span class="wd">' . e($item['text']) . '</span></button>'
                    . '<input type="hidden" name="chords[' . $a['id'] . ']" value="'
                    . e($chord) . '">';
            }
        }
        $sheet .= '</div>';
    }
    // Trois notions distinctes (alignement validé par Guillaume) :
    // accords du morceau placés (modifications non enregistrées
    // comprises, ex. re-rendu après erreur), éclatés en accords
    // individuels comme en lecture ; suites collées à corriger ;
    // accords définis non placés. La palette propose placés + définis
    // non placés, aucun générique, aucun composite collé.
    $placedNames = [];
    $splitChords = [];
    foreach ($parsed['anchors'] as $a) {
        $override = $chordOverrides[$a['id']] ?? null;
        // Ancre déjà séparée ([C][G]mot) : valeur d'éditeur « C|G ».
        // Ancre collée ([C G]mot ou [C] [G]mot) : valeur « C G »,
        // correction « À corriger » avec bouton « Séparer », mais ses
        // parties comptent déjà comme accords individuels du morceau.
        $flat = editor_anchor_flat_parts($a);
        $alreadySplit = $flat !== null && ($a['chords'] ?? []) === $flat
            && !empty($a['adjacent']);
        if ($alreadySplit && !in_array($a['chord'], $splitChords, true)) {
            $splitChords[] = $a['chord'];
        }
        $override = $override === null ? null : trim((string)$override);
        $names = ($override === null || $override === $a['chord']
                || $override === editor_anchor_value($a))
            ? [$a['chord']]
            : [$override];
        foreach ($names as $c) {
            if ($c !== '') {
                $placedNames[] = $c;
            }
        }
    }
    $currentChords = editor_expand_chord_names($placedNames);
    $splitInfo = editor_chord_split_info($lyrics);
    $definedUnused = defined_unused_chords($song['uuid'], $currentChords, song_instrument($song));
    $paletteNames = defined_song_chords($song['uuid'], $currentChords, song_instrument($song));
    $palette = '';
    foreach ($paletteNames as $c) {
        $palette .= '<button type="button" data-palette="' . e($c) . '">' . e($c) . '</button>';
    }
    $chordsBoxLyrics = implode(' ', array_map(
        fn($c) => '[' . $c . ']', $currentChords));
    return chords_box_html($chordsBoxLyrics, $song['uuid'], true,
            $user['role'] === 'admin', 0, true, $definedUnused,
            $splitInfo, $splitChords, song_instrument($song))
        . '<p class="muted" id="chord-save-status" aria-live="polite"></p>'
        . '<section class="annot-section"><h3>' . t('Accords, mot à mot') . ' '
        . hint_html(t('Accords, mot à mot'),
            t('Touchez un mot : il se surligne. Chaque clic sur un accord défini de la palette l’ajoute à la suite du mot, dans l’ordre des clics ; recliquer le dernier accord le retire. Créez un nouvel accord depuis le cadre Accords ci-dessus. Les titres de section ne s’éditent pas ici ; les lignes d’accords seuls se touchent accord par accord. L’aperçu, c’est le rendu lui-même : l’alignement ne peut pas casser.'))
        . '</h3>'
        . '<div class="sheet edit-sheet" id="edit-sheet">' . $sheet . '</div>'
        . '<div class="edit-palette-bar" id="edit-palette-bar" hidden>'
        . '<button type="button" class="edit-palette-close" id="edit-palette-close"'
        . ' aria-label="' . t('Désélectionner le mot et fermer le sélecteur d’accords') . '"'
        . ' title="' . t('Désélectionner et fermer') . '">×</button>'
        . '<p class="edit-sel"><span id="edit-sel">' . t('Aucun mot sélectionné.') . '</span>'
        . hint_html(t('Sélecteur d’accords'),
            t('Chaque clic ajoute un accord à la suite, dans l’ordre. Recliquer le dernier accord le retire ; touchez × sur un accord de la suite pour retirer seulement celui-là.'))
        . '</p>'
        . '<div class="edit-sequence" id="edit-sequence" aria-label="' . t('Suite d’accords du mot sélectionné') . '"></div>'
        . '<div class="edit-palette" id="edit-palette">' . $palette . '</div>'
        . '<div class="edit-custom">'
        . '<button type="button" id="edit-remove">' . t('Retirer l’accord') . '</button></div>'
        . '</div></section>';
}

/** Alerte avant de quitter la page avec une saisie non enregistrée. */
function editor_unsaved_js(bool $dirty): string
{
    return '<script>(function(){'
        . 'var form=document.getElementById("editor-form"),dirty=' . ($dirty ? 'true' : 'false') . ';'
        . 'window.editorMarkDirty=function(){dirty=true;};'
        . 'form.addEventListener("input",window.editorMarkDirty);'
        . 'window.addEventListener("beforeunload",function(ev){'
        . '  if(dirty){ev.preventDefault();ev.returnValue="";}});'
        . 'form.addEventListener("submit",function(){dirty=false;});'
        // « Annuler » et la croix du téléphone : iPhone ignore beforeunload.
        . 'document.querySelectorAll("#edit-cancel,#barre a").forEach(function(a){a.addEventListener("click",function(ev){'
        . '  if(!dirty)return;'
        . '  if(confirm(T("Des modifications ne sont pas enregistrées. Quitter sans enregistrer ?")))dirty=false;'
        . '  else ev.preventDefault();});});'
        . '})();</script>';
}

function editor_words_js(): string
{
    return '<script>(function(){'
        . 'var form=document.getElementById("editor-form"),sel=null;'
        . 'var info=document.getElementById("edit-sel");'
        . 'var paletteBar=document.getElementById("edit-palette-bar");'
        . 'var sequenceEl=document.getElementById("edit-sequence");'
        . 'function hidden(id){return form.querySelector("input[name=\'chords["+id+"]\']");}'
        . 'function escHtml(v){return String(v).replace(/[&<>"\']/g,function(c){'
        . '  return{"&":"&amp;","<":"&lt;",">":"&gt;",\'"\':"&quot;","\'":"&#39;"}[c];});}'
        . 'function sequenceOf(value){'
        . '  if(window.editorChordSequence)return window.editorChordSequence(value);'
        . '  if(!value)return[];'
        . '  return value.indexOf("|")>=0?value.split("|").filter(Boolean):[value];'
        . '}'
        . 'function currentParts(){return sel?sequenceOf(hidden(sel.dataset.anchor).value):[];}'
        . 'function editableParts(){'
        . '  var parts=currentParts();'
        . '  if(parts.length===1){'
        . '    var split=window.editorChordSplitParts'
        . '      ?window.editorChordSplitParts(parts[0]):null;'
        . '    if(split)return split;'
        . '    if(window.editorValidChordName'
        . '        &&!window.editorValidChordName(parts[0]))return[];'
        . '  }'
        . '  return parts;}'
        . 'function displayAnchor(btn,parts){'
        . '  var ch=btn.querySelector(".ch");'
        . '  if(ch){'
        . '    ch.innerHTML=parts.length?parts.map(function(part){'
        . '      return \'<span class="ch-part">\'+escHtml(part)+"</span>";}).join(" ")'
        . '      :"\\u00a0";'
        . '  }else{'
        . '    btn.textContent=parts.length?parts.join(" "):"—";'
        . '  }'
        . '}'
        . 'function renderPaletteState(parts){'
        . '  if(window.refreshEditorPalette){window.refreshEditorPalette(parts);return;}'
        . '  document.querySelectorAll("#edit-palette button").forEach(function(b){'
        . '    b.classList.toggle("on",parts.indexOf(b.dataset.palette)>=0);});'
        . '}'
        . 'function renderSequence(parts){'
        . '  if(!sequenceEl)return;'
        . '  if(!sel||!parts.length){sequenceEl.innerHTML="";return;}'
        . '  sequenceEl.innerHTML=\'<span class="edit-sequence-label">\'+T("Suite :")+"</span>"'
        . '    +parts.map(function(part,i){'
        . '      return \'<span class="edit-sequence-chip"><span class="edit-sequence-pos">\''
        . '        +(i+1)+\'</span>\'+escHtml(part)'
        . '        +\'<button type="button" data-remove-index="\'+i'
        . '        +\'" aria-label="\'+T("Retirer %s de la suite, position %s",escHtml(part),i+1)'
        . '        +\'" title="\'+T("Retirer %s",escHtml(part))+\'">×</button></span>\';'
        . '    }).join("");'
        . '}'
        . 'function renderSelection(){'
        . '  if(!sel){if(paletteBar)paletteBar.hidden=true;return;}'
        . '  if(paletteBar)paletteBar.hidden=false;'
        . '  var parts=currentParts();'
        . '  info.textContent=parts.length'
        . '    ?T("Sélection : « %s » — accord actuel : %s. Choisissez un accord ci-dessous.",sel.dataset.label,parts.join(" + "))'
        . '    :T("Sélection : « %s » — aucun accord. Choisissez un accord ci-dessous.",sel.dataset.label);'
        . '  renderSequence(editableParts().length?editableParts():parts);'
        . '  renderPaletteState(editableParts());'
        . '}'
        . 'window.editorRefreshSelectionDisplay=renderSelection;'
        . 'function deselect(){'
        . '  if(sel)sel.classList.remove("sel");'
        . '  sel=null;'
        . '  info.textContent=T("Aucun mot sélectionné.");'
        . '  if(sequenceEl)sequenceEl.innerHTML="";'
        . '  renderPaletteState([]);'
        . '  if(paletteBar)paletteBar.hidden=true;'
        . '}'
        . 'var paletteClose=document.getElementById("edit-palette-close");'
        . 'if(paletteClose)paletteClose.addEventListener("click",deselect);'
        . 'document.addEventListener("keydown",function(ev){'
        . '  if(ev.key!=="Escape"||!sel)return;'
        . '  var overlay=document.querySelector(".chord-overlay");'
        . '  if(overlay&&!overlay.hidden)return;'
        . '  var t=ev.target;'
        . '  if(t&&(t.tagName==="INPUT"||t.tagName==="TEXTAREA"'
        . '      ||t.tagName==="SELECT"))return;'
        . '  deselect();});'
        . 'function select(btn){'
        . '  if(sel)sel.classList.remove("sel");'
        . '  sel=btn;btn.classList.add("sel");'
        . '  renderSelection();'
        . '}'
        // Délégation : vaut aussi pour les ancres dédoublées par « Séparer ».
        . 'document.getElementById("edit-sheet").addEventListener("click",function(ev){'
        . '  var btn=ev.target.closest(".edit-word,.edit-chordonly");if(btn)select(btn);});'
        // Un champ par mot dépasserait max_input_vars (1000 par défaut) sur
        // un long texte, et PHP tronquerait en silence : un seul champ JSON.
        . 'form.addEventListener("formdata",function(ev){'
        . '  var chords={};'
        . '  form.querySelectorAll("input[name^=\'chords[\']").forEach(function(h){'
        . '    chords[h.name.slice(7,-1)]=h.value;ev.formData.delete(h.name);});'
        . '  ev.formData.set("chords_json",JSON.stringify(chords));});'
        . 'function collectNames(){'
        . '  var names=[];'
        . '  form.querySelectorAll("input[name^=\'chords[\']").forEach(function(h){'
        . '    sequenceOf(h.value).forEach(function(part){'
        . '      if(part&&names.indexOf(part)<0)names.push(part);});'
        . '  });'
        . '  return names;'
        . '}'
        . 'function setSequence(parts){'
        . '  if(!sel){info.textContent=T("Touchez d’abord un mot dans la partition.");return;}'
        . '  hidden(sel.dataset.anchor).value=parts.join("|");'
        . '  window.editorMarkDirty();'
        . '  displayAnchor(sel,parts);'
        . '  renderSelection();'
        . '  if(window.refreshEditorChordCards)'
        . '    window.refreshEditorChordCards(collectNames(),parts);'
        . '  renderPaletteState(parts);'
        . '  renderSequence(parts);'
        . '}'
        . 'function togglePaletteChord(name){'
        . '  if(!sel){info.textContent=T("Touchez d’abord un mot dans la partition.");return;}'
        . '  var parts=editableParts();'
        . '  var block=window.editorChordSplitParts'
        . '    ?(window.editorChordSplitParts(name)||[name]):[name];'
        . '  var suffix=parts.slice(parts.length-block.length);'
        . '  var isSuffix=parts.length>=block.length'
        . '    &&suffix.every(function(part,i){return part===block[i];});'
        . '  if(isSuffix){'
        . '    parts=parts.slice(0,parts.length-block.length);'
        . '  }else{'
        . '    parts=parts.concat(block);'
        . '  }'
        . '  setSequence(parts);'
        . '}'
        . 'document.getElementById("edit-palette").addEventListener("click",function(ev){'
        . '  var b=ev.target.closest?ev.target.closest("button[data-palette]"):null;'
        . '  if(b)togglePaletteChord(b.dataset.palette);});'
        . 'if(sequenceEl)sequenceEl.addEventListener("click",function(ev){'
        . '  var b=ev.target.closest?ev.target.closest("button[data-remove-index]"):null;'
        . '  if(!b||!sel)return;'
        . '  var parts=editableParts().length?editableParts():currentParts();'
        . '  parts.splice(Number(b.dataset.removeIndex),1);'
        . '  setSequence(parts);});'
        . 'document.getElementById("edit-remove").addEventListener("click",function(){'
        . '  setSequence([]);});'
        . '})();</script>';
}

/**
 * Les paroles sont-elles celles sur lesquelles la page a été construite ?
 * Sans empreinte transmise (page ouverte avant cette protection), accepté.
 */
function editor_base_unchanged(array $song): bool
{
    $base = (string)($_POST['base_hash'] ?? '');
    return $base === '' || hash_equals(editor_base_hash($song['lyrics']), $base);
}

const EDITOR_BASE_CHANGED = 'Les paroles de cette partition ont changé depuis '
    . 'l’ouverture de la page (autre onglet ou autre personne). '
    . 'Rien n’a été enregistré : rechargez la page, puis recommencez.';

/** Pourquoi renommer ou séparer un accord dans toute la partition est refusé. */
function editor_base_error(): string
{
    return ($_POST['base_hash'] ?? '') === 'brouillon'
        ? t('Des paroles modifiées en mode texte ne sont pas encore enregistrées : enregistrez la partition, puis recommencez.')
        : t(EDITOR_BASE_CHANGED);
}

function editor_values_from_song(array $song): array
{
    $duration = song_group_duration($song['uuid']);
    return [
        'title' => $song['title'], 'author' => $song['author'] ?? '',
        'song_key' => $song['song_key'] ?? '',
        'capo' => $song['capo'] === null ? '' : (string)(int)$song['capo'],
        'tempo' => $song['tempo'] === null ? '' : (string)(int)$song['tempo'],
        'duration' => $duration === null ? '' : fmt_duration($duration),
        'video_url' => $song['video_url'] ?? '',
        'tablature' => $song['tablature'] ?? '',
        'instrument' => song_instrument($song),
    ];
}
