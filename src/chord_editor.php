<?php
declare(strict_types=1);
require_once __DIR__ . '/i18n.php';

// Éditeur visuel d'accord (POC validé par Guillaume le 22/12/2026) :
// crayon sur chaque diagramme du cadre Accords, uniquement dans
// l'écran d'édition de la partition (jamais en lecture ni en Jouer),
// manche interactif de 5 cases, aux cordes de l'instrument. Enregistrement en arrière-plan
// sans navigation : les modifications en cours de l'éditeur B sont
// conservées. Portée : doigté propre au morceau par
// défaut, bibliothèque partagée du groupe réservée à l'admin.
// Priorité d'affichage : morceau > partagée > standard intégré.

/**
 * Doigtés déjà lus pendant la requête : une fiche en affiche des dizaines,
 * on lit une fois ceux du morceau et une fois la bibliothèque partagée.
 * Toute écriture doit passer par les fonctions de ce fichier, qui vident
 * ce cache.
 * Clés : instrument, puis nom d'accord.
 * @return array{shared: ?array, song: array<string, array<string, array>>}
 */
function &chord_fingering_cache(): array
{
    static $cache = ['shared' => null, 'song' => []];
    return $cache;
}

/** Charge en une requête les doigtés propres de plusieurs morceaux. */
function preload_song_chord_fingerings(array $songUuids): void
{
    $cache = &chord_fingering_cache();
    $missing = array_values(array_diff(array_unique($songUuids), array_keys($cache['song'])));
    foreach (array_chunk($missing, 200) as $chunk) {
        $cache['song'] += array_fill_keys($chunk, []);
        $st = db()->prepare(
            'SELECT * FROM partitions_song_chord_fingerings
              WHERE song_uuid IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')
              ORDER BY chord_name');
        $st->execute($chunk);
        foreach ($st->fetchAll() as $r) {
            $cache['song'][$r['song_uuid']][instrument_name($r['instrument'] ?? null)][$r['chord_name']] = $r;
        }
    }
}

/** Doigtés propres à un morceau, par instrument : nom d'accord => ligne. */
function song_chord_fingerings_by_instrument(string $songUuid): array
{
    preload_song_chord_fingerings([$songUuid]);
    return chord_fingering_cache()['song'][$songUuid];
}

/** Doigtés propres à un morceau pour un instrument : nom d'accord => ligne. */
function song_chord_fingerings(string $songUuid, string $instrument = 'guitar'): array
{
    return song_chord_fingerings_by_instrument($songUuid)[$instrument] ?? [];
}

/** Supprime, pour tous les instruments, un doigté propre au morceau, ou tous si $chord est null. */
function delete_song_chord_fingerings(string $songUuid, ?string $chord = null): void
{
    db()->prepare('DELETE FROM partitions_song_chord_fingerings WHERE song_uuid = ?'
            . ($chord !== null ? ' AND chord_name = ?' : ''))
        ->execute($chord !== null ? [$songUuid, $chord] : [$songUuid]);
    $cache = &chord_fingering_cache();
    unset($cache['song'][$songUuid]);
}

/** Bibliothèque partagée du groupe : nom d'accord => ligne. */
function shared_chord_fingerings(string $instrument = 'guitar'): array
{
    $cache = &chord_fingering_cache();
    if ($cache['shared'] === null) {
        $cache['shared'] = [];
        foreach (db()->query('SELECT * FROM partitions_shared_chord_fingerings')->fetchAll() as $r) {
            $cache['shared'][instrument_name($r['instrument'] ?? null)][$r['chord_name']] = $r;
        }
    }
    return $cache['shared'][$instrument] ?? [];
}

/**
 * Accords définis mais pas placés dans les paroles : doigtés propres
 * au morceau, puis bibliothèque partagée du groupe, hors accords déjà
 * placés. Ils vivent en palette et en tuile éditable « pas encore
 * placé », mais ne comptent pas comme accords du morceau tant qu'ils
 * ne sont pas placés sur un mot. La bibliothèque partagée relève donc
 * de la palette, jamais de la liste du morceau.
 */
function defined_unused_chords(string $songUuid, array $placedChords, string $instrument = 'guitar'): array
{
    $placed = editor_expand_chord_names($placedChords);
    $unused = [];
    // Un doigté enregistré sous un nom collé (« C G ») ne définit pas un
    // accord : la suite collée relève de « À corriger », pas de la
    // palette ni des tuiles.
    foreach (array_merge(array_keys(song_chord_fingerings($songUuid, $instrument)),
                         array_keys(shared_chord_fingerings($instrument))) as $chord) {
        $chord = trim((string)$chord);
        if ($chord !== '' && editor_chord_split_parts($chord) === null
            && !in_array($chord, $placed, true)
            && !in_array($chord, $unused, true)) {
            $unused[] = $chord;
        }
    }
    return $unused;
}

/**
 * Accords définis proposés dans la palette de l'éditeur B : accords
 * actuellement placés dans les paroles (modifications non enregistrées
 * comprises, éclatés en accords individuels — aucun composite collé),
 * puis accords définis non placés. Aucun accord générique.
 * Un accord retiré de toutes les paroles reste donc proposé tant qu'il
 * est défini par un doigté du morceau ou de la bibliothèque partagée ;
 * côté navigateur, il reste aussi proposé pendant la session d'édition.
 */
function defined_song_chords(string $songUuid, array $placedChords, string $instrument = 'guitar'): array
{
    return array_merge(editor_expand_chord_names($placedChords),
                       defined_unused_chords($songUuid, $placedChords, $instrument));
}

/**
 * Doigté effectif d'un accord affiché.
 * En transposition, le nom affiché n'est plus celui des paroles : le
 * doigté propre au morceau (clé = nom d'origine) ne s'applique pas, on
 * retombe sur partagée/standard du nom transposé.
 * @return array{fingering:?string, base:?int, scope:?string}
 */
function effective_chord_fingering(string $chord, ?string $songUuid = null,
                                  int $transpose = 0, string $instrument = 'guitar'): array
{
    if ($songUuid !== null && $transpose === 0) {
        if ($r = song_chord_fingerings($songUuid, $instrument)[$chord] ?? null) {
            return ['fingering' => $r['fingering'],
                    'base' => (int)$r['base_fret'], 'scope' => 'song'];
        }
    }
    if ($r = shared_chord_fingerings($instrument)[$chord] ?? null) {
        return ['fingering' => $r['fingering'],
                'base' => (int)$r['base_fret'], 'scope' => 'shared'];
    }
    $standard = standard_chord_fingering($chord, $instrument);
    if ($standard !== null) {
        $tokens = fingering_tokens($standard, $instrument) ?? [];
        $played = array_filter(array_map(
            fn($t) => ctype_digit($t) ? (int)$t : 0, $tokens));
        $base = ($played && max($played) > 5) ? min(array_filter($played)) : 1;
        return ['fingering' => $standard, 'base' => $base, 'scope' => 'standard'];
    }
    return ['fingering' => null, 'base' => null, 'scope' => null];
}

/**
 * Ligne « Accords : Em7 022030 · … » pour l'export PDF (doigté
 * effectif). Même extraction canonique que lecture/Jouer/édition :
 * accords individuels du morceau, un collé [G Em] contribue G et Em
 * avec leurs doigtés, jamais le composite « à compléter ».
 */
function pdf_chord_fingerings_line(string $lyrics, ?string $songUuid,
                                  int $transpose = 0, string $instrument = 'guitar'): ?string
{
    $parts = [];
    foreach (editor_song_chords($lyrics) as $c) {
        $eff = effective_chord_fingering($c, $songUuid, $transpose, $instrument);
        $parts[] = $c . ' ' . ($eff['fingering'] ?? t('à compléter'));
    }
    return $parts === [] ? null : t('Accords :') . ' ' . implode(' · ', $parts);
}

/** Enregistre (upsert) un doigté propre au morceau. */
function save_song_chord_fingering(string $songUuid, string $chord,
                                   string $fingering, int $base,
                                   ?int $memberId, string $instrument = 'guitar'): void
{
    $sql = is_sqlite()
        ? 'INSERT INTO partitions_song_chord_fingerings
               (song_uuid, instrument, chord_name, fingering, base_fret, updated_by_member_id, created_at, updated_at)
           VALUES (?,?,?,?,?,?,?,?)
           ON CONFLICT(song_uuid, instrument, chord_name) DO UPDATE SET
               fingering=excluded.fingering, base_fret=excluded.base_fret,
               updated_by_member_id=excluded.updated_by_member_id,
               updated_at=excluded.updated_at'
        : 'INSERT INTO partitions_song_chord_fingerings
               (song_uuid, instrument, chord_name, fingering, base_fret, updated_by_member_id, created_at, updated_at)
           VALUES (?,?,?,?,?,?,?,?)
           ON DUPLICATE KEY UPDATE fingering=VALUES(fingering),
               base_fret=VALUES(base_fret),
               updated_by_member_id=VALUES(updated_by_member_id),
               updated_at=VALUES(updated_at)';
    db()->prepare($sql)->execute(
        [$songUuid, $instrument, $chord, $fingering, $base, $memberId, now(), now()]);
    $cache = &chord_fingering_cache();
    unset($cache['song'][$songUuid]);
}

/** Enregistre (upsert) un doigté de la bibliothèque partagée. */
function save_shared_chord_fingering(string $chord, string $fingering,
                                     int $base, ?int $memberId, string $instrument = 'guitar'): void
{
    $sql = is_sqlite()
        ? 'INSERT INTO partitions_shared_chord_fingerings
               (instrument, chord_name, fingering, base_fret, updated_by_member_id, created_at, updated_at)
           VALUES (?,?,?,?,?,?,?)
           ON CONFLICT(instrument, chord_name) DO UPDATE SET
               fingering=excluded.fingering, base_fret=excluded.base_fret,
               updated_by_member_id=excluded.updated_by_member_id,
               updated_at=excluded.updated_at'
        : 'INSERT INTO partitions_shared_chord_fingerings
               (instrument, chord_name, fingering, base_fret, updated_by_member_id, created_at, updated_at)
           VALUES (?,?,?,?,?,?,?)
           ON DUPLICATE KEY UPDATE fingering=VALUES(fingering),
               base_fret=VALUES(base_fret),
               updated_by_member_id=VALUES(updated_by_member_id),
               updated_at=VALUES(updated_at)';
    db()->prepare($sql)->execute([$instrument, $chord, $fingering, $base, $memberId, now(), now()]);
    $cache = &chord_fingering_cache();
    $cache['shared'] = null;
}

/**
 * Feuille d'édition visuelle d'accord (une par fiche) + script.
 * Reprend l'interaction du POC : manche de 5 cases, ○/×, case de départ,
 * aperçu/doigté/notes en direct, suggestion de nom jamais imposée,
 * sillet gras sur la bordure supérieure de la case 1.
 */
function chord_editor_html(string $songUuid, bool $isAdmin, string $instrument = 'guitar'): string
{
    $strings = array_map(t(...), INSTRUMENTS[$instrument]['strings']);
    $sharedDisabled = $isAdmin ? '' : ' disabled';
    $sharedNote = $isAdmin
        ? t('Devient le doigté de référence pour tous les morceaux et musiciens.')
        : t('Réservée à l’administrateur.');
    return '<div class="chord-overlay" id="chord-overlay" role="dialog" aria-modal="true"'
        . ' aria-labelledby="chord-ed-title" data-open-midi="' . e(json_encode(INSTRUMENTS[$instrument]['midi']))
        . '" style="--strings:' . count($strings) . '" hidden>'
        . '<form class="chord-sheet" method="post" id="chord-ed-form" action="/songs/'
        . e($songUuid) . '/chord-fingering">' . csrf_field()
        . '<input type="hidden" name="original_name" id="chord-original">'
        . '<input type="hidden" name="fingering" id="chord-fingering">'
        . '<input type="hidden" name="base_fret" id="chord-base">'
        . '<input type="hidden" name="instrument" value="' . $instrument . '">'
        . '<h2 id="chord-ed-title">' . t('Éditer l’accord') . ' '
        . hint_html(t('Éditer l’accord'),
            t('Toucher une case pour poser ou retirer un doigt. La rangée du haut bascule corde à vide ○ / étouffée ×. Cordes : %s.', implode(' · ', $strings)))
        . '</h2>'
        . '<div class="chord-row">'
        . '<label class="chord-fld">' . t('Nom de l’accord')
        . '<input type="text" name="name" id="chord-name" placeholder="' . t('ex. F#m7') . '"'
        . ' autocomplete="off" spellcheck="false"></label>'
        . '<label class="chord-fld">' . t('Case de départ')
        . '<select id="chord-base-select"></select></label></div>'
        . '<div class="chord-flex"><div class="chord-board-wrap">'
        . '<div class="chord-board" id="chord-board"></div>'
        . '</div>'
        . '<div class="chord-preview-wrap"><div class="chord-cap">' . t('Aperçu') . '</div>'
        . '<div id="chord-preview"></div>'
        . '<div class="chord-fing-live" id="chord-fing-live">' . str_repeat('–', count($strings)) . '</div>'
        . '<div class="chord-notes-live" id="chord-notes-live"></div>'
        . '<div class="chord-suggest" id="chord-suggest"></div></div></div>'
        . '<label class="chord-rename" id="chord-rename-row"><input type="checkbox" name="rename_lyrics" value="1"'
        . ' id="chord-rename"> ' . t('Renommer aussi toutes les occurrences dans les paroles')
        . hint_html(t('Renommer aussi toutes les occurrences'),
            t('Sans cette case, le nom doit rester celui de la partition : seul le doigté change.'))
        . '</label>'
        . '<fieldset class="chord-scope"><legend>' . t('Portée du doigté enregistré') . '</legend>'
        . '<label><input type="radio" name="scope" value="song" checked>'
        . '<span>' . t('Ce morceau seulement')
        . hint_html(t('Ce morceau seulement'),
            t('Le doigté ne change que dans cette partition, et part dans l’historique des versions.'))
        . '</span></label>'
        . '<label><input type="radio" name="scope" value="shared"' . $sharedDisabled . '>'
        . '<span>' . t('Bibliothèque partagée du groupe')
        . hint_html(t('Bibliothèque partagée du groupe'), $sharedNote)
        . '</span></label></fieldset>'
        . '<p class="chord-error" id="chord-error" role="alert" hidden></p>'
        . '<div class="chord-actions">'
        . '<button type="button" id="chord-reset">' . t('Réinitialiser') . '</button>'
        . '<button type="button" id="chord-cancel">' . t('Annuler') . '</button>'
        . '<button type="submit" class="primary" id="chord-save">' . t('Enregistrer') . '</button>'
        . '</div></form></div>'
        . '<script>' . chord_editor_js() . '</script>';
}

/** Script de l'éditeur visuel d'accord (adapté du POC validé). */
function chord_editor_js(): string
{
    return <<<'JS'
(function(){
"use strict";
var NOTE_EN=["C","C#","D","D#","E","F","F#","G","G#","A","A#","B"];
var NOTE_NAMES=document.documentElement.lang==="en"?NOTE_EN
  :["Do","Do#","Ré","Ré#","Mi","Fa","Fa#","Sol","Sol#","La","La#","Si"];
function $(id){return document.getElementById(id);}
var overlay=$("chord-overlay"),board=$("chord-board"),form=$("chord-ed-form");
if(!overlay||!board||!form)return;
// Cordes de l'instrument de la partition, de gauche à droite.
var OPEN_MIDI=JSON.parse(overlay.dataset.openMidi);
function mutedStrings(){return OPEN_MIDI.map(function(){return"x";});}
var draft=null,original=null;
var baseSelect=$("chord-base-select");
for(var b=1;b<=12;b++){var o=document.createElement("option");o.value=b;
  o.textContent=b===1?T("1 (sillet)"):String(b);baseSelect.appendChild(o);}
function parseFingering(text,base){
  var tokens=!text?[]:(text.indexOf("-")>=0?text.split("-"):text.split(""));
  if(tokens.length!==OPEN_MIDI.length)return mutedStrings();
  return tokens.map(function(t){
    if(t==="x"||t==="X")return"x";
    var fret=parseInt(t,10);
    if(fret===0)return 0;
    return Math.min(5,Math.max(1,fret-base+1));
  });
}
function fingeringText(c){
  var parts=c.strings.map(function(s){
    if(s==="x")return"x"; if(s===0)return"0"; return String(c.base+s-1);});
  return parts.some(function(p){return p.length>1;})?parts.join("-"):parts.join("");
}
function playedNotes(c){
  var notes=[];
  c.strings.forEach(function(s,i){
    if(s==="x")return;
    var fret=s===0?0:c.base+s-1;
    notes.push({string:i,pc:(OPEN_MIDI[i]+fret)%12});
  });
  return notes;
}
// Géométrie strictement identique au diagramme serveur
// chord_diagram_svg() (src/bootstrap.php) : même viewBox 54x66, mêmes
// coordonnées, rayon et couleurs. Les tuiles resynchronisées en
// arrière-plan (séparation, création, renommage) ont ainsi exactement
// le même rendu qu'après rechargement ; l'aperçu de l'éditeur visuel
// ne fait qu'agrandir le même dessin via width/height. Ne pas
// réintroduire de marges ou de rayon fixes non proportionnels : à
// 54 px, un rayon de 6,5 pour un pas de cordes de 6 fusionnait les
// points de doigts (bug signalé le 22/12/2026 après séparation).
// Barrés déduits, même règle que chord_barres() côté serveur :
// extrêmes pressés en F, cordes entre eux en F ou plus haut, corde
// à vide/étouffée/plus basse casse la zone ; zone déduite d'au
// moins 4 cordes si seuls les extrêmes sont en F (pas de barré
// inventé sur xx0232), 3 doigts alignés = barré dès 3 cordes.
// Cas de référence : x13331, barré en 1 de La à mi aigu.
function chordBarres(strings){
  var frets=[];
  strings.forEach(function(st){
    if(typeof st==="number"&&st>0&&frets.indexOf(st)<0)frets.push(st);});
  frets.sort(function(a,b){return a-b;});
  var barres=[];
  frets.forEach(function(fret){
    var segment=[];
    function flush(){
      if(segment.length>=2){
        var first=segment[0],last=segment[segment.length-1];
        if(last-first+1>=4||segment.length>=3)
          barres.push([fret,first,last]);
      }
      segment=[];
    }
    strings.forEach(function(st,i){
      if(st==="x"||typeof st!=="number"||st<fret)flush();
      else if(st===fret)segment.push(i);
    });
    flush();
  });
  return barres;
}
function diagramSVG(c,w){
  var W=w||54,H=Math.round(W*66/54),y0=14,dx=8,dy=10,rows=5;
  var n=c.strings.length,x0=7+(6-n)*dx/2,x1=x0+(n-1)*dx;
  var s='<svg class="chord-svg" width="'+W+'" height="'+H
    +'" viewBox="0 0 54 66" role="img">';
  for(var i=0;i<n;i++){
    var x=x0+i*dx,st=c.strings[i];
    s+='<line x1="'+x+'" y1="'+y0+'" x2="'+x+'" y2="'+(y0+rows*dy)
      +'" stroke="#999" stroke-width="1"/>';
    if(st==="x")
      s+='<text x="'+x+'" y="10" text-anchor="middle" font-size="8" fill="#b00020">×</text>';
    else if(st===0)
      s+='<circle cx="'+x+'" cy="7" r="3" fill="none" stroke="#666"/>';
  }
  for(var f=0;f<=rows;f++){
    var y=y0+f*dy,nut=(f===0&&c.base===1);
    // Sillet : trait gras sur la bordure supérieure de la case 1.
    s+='<line x1="'+x0+'" y1="'+y+'" x2="'+x1+'" y2="'+y
      +'" stroke="#999" stroke-width="'+(nut?3:1)+'"/>';
  }
  if(c.base>1)
    s+='<text x="'+(x1+3)+'" y="'+(y0+8)+'" font-size="8" fill="#666">'
      +c.base+"</text>";
  chordBarres(c.strings).forEach(function(b){
    var cy=y0+(b[0]-1)*dy+5;
    s+='<rect x="'+(x0+b[1]*dx-3.4)+'" y="'+(cy-3.4)
      +'" width="'+((b[2]-b[1])*dx+6.8)
      +'" height="6.8" rx="3.4" fill="#8a3b00" opacity="0.85"/>';
  });
  c.strings.forEach(function(st,i){
    if(typeof st==="number"&&st>0){
      s+='<circle cx="'+(x0+i*dx)+'" cy="'+(y0+(st-1)*dy+5)
        +'" r="3.4" fill="#8a3b00"/>';
    }
  });
  return s+"</svg>";
}
function suggestName(c){
  var notes=playedNotes(c);
  if(notes.length<2)return null;
  var pcs=[];notes.forEach(function(n){if(pcs.indexOf(n.pc)<0)pcs.push(n.pc);});
  // Sol aigu du ukulélé : la première corde n'est pas une basse.
  var bass=OPEN_MIDI[0]<OPEN_MIDI[1]?notes[0].pc:null;
  var qualities=[["",[0,4,7]],["m",[0,3,7]],["7",[0,4,7,10]],["maj7",[0,4,7,11]],
    ["m7",[0,3,7,10]],["mMaj7",[0,3,7,11]],["6",[0,4,7,9]],["m6",[0,3,7,9]],
    ["sus4",[0,5,7]],["sus2",[0,2,7]],["add9",[0,4,7,14]],["9",[0,4,7,10,14]],
    ["dim",[0,3,6]],["dim7",[0,3,6,9]],["m7b5",[0,3,6,10]],["aug",[0,4,8]],
    ["5",[0,7]],["maj7(#11)",[0,4,7,11,18]]];
  var best=null;
  for(var root=0;root<12;root++){
    var rel=pcs.map(function(p){return(p-root+12)%12;});
    qualities.forEach(function(q){
      var want=q[1].map(function(t){return t%12;});
      var missing=want.filter(function(t){return rel.indexOf(t)<0;}).length;
      var extra=rel.filter(function(t){return want.indexOf(t)<0;}).length;
      var score=missing*3+extra*2;
      if(rel.indexOf(0)<0)score+=5;
      if(root===bass)score-=1;
      if(!best||score<best.score)best={score:score,root:root,suffix:q[0]};
    });
  }
  if(!best||best.score>4)return null;
  var name=NOTE_EN[best.root]+best.suffix;
  if(bass!==null&&bass!==best.root)name+="/"+NOTE_EN[bass];
  return name;
}
function escHtml(s){
  return String(s).replace(/[&<>"']/g,function(c){
    return{"&":"&amp;","<":"&lt;",">":"&gt;",'"':"&quot;","'":"&#39;"}[c];});
}
function validChordName(name){
  return /^[A-G](?:#|b)?(?:maj|min|dim|aug|sus|add|m|°|ø)?\d{0,2}(?:[#b+\-]\d{1,2})?(?:sus[24]?)?(?:add\d{1,2})?(?:\([^()\s]{1,12}\))?(?:\/[A-G](?:#|b)?)?$/.test(name);
}
function splitParts(name){
  var parts=String(name).trim().split(/\s+/);
  if(parts.length<2)return null;
  for(var i=0;i<parts.length;i++)if(!validChordName(parts[i]))return null;
  return parts;
}
// Trois notions distinctes, comme côté serveur : accords du morceau
// placés (comptés), définis pas encore placés (palette + tuile, hors
// compteur), suites collées à corriger (splitInfo, hors compteur et
// hors palette).
var fingeringMap={},songChords=[],definedUnused=[],splitInfo={},splitChords=[];
try{
  var boxEl=$("editor-chords-box");
  if(boxEl&&boxEl.dataset.fingeringMap)
    fingeringMap=JSON.parse(boxEl.dataset.fingeringMap)||{};
  if(boxEl&&boxEl.dataset.songChords)
    songChords=JSON.parse(boxEl.dataset.songChords)||[];
  if(boxEl&&boxEl.dataset.definedUnused)
    definedUnused=JSON.parse(boxEl.dataset.definedUnused)||[];
  if(boxEl&&boxEl.dataset.splitInfo)
    splitInfo=JSON.parse(boxEl.dataset.splitInfo)||{};
  if(boxEl&&boxEl.dataset.splitChords)
    splitChords=JSON.parse(boxEl.dataset.splitChords)||[];
}catch(e){fingeringMap={};songChords=[];definedUnused=[];splitInfo={};splitChords=[];}
function paletteChords(){
  var out=songChords.slice();
  definedUnused.forEach(function(n){if(out.indexOf(n)<0)out.push(n);});
  return out;
}
function expandChordNames(names){
  var out=[];
  (names||[]).forEach(function(n){
    if(!n)return;
    String(n).split("|").forEach(function(part){
      part=part.trim();if(!part)return;
      (splitParts(part)||[part]).forEach(function(chord){
        if(out.indexOf(chord)<0)out.push(chord);});
    });
  });
  return out;
}
function cardHTML(name,notPlaced){
  var eff=fingeringMap[name]||{fingering:null,base:1,scope:""};
  var scopeLabel=eff.scope==="song"?T("doigté du morceau")
    :(eff.scope==="shared"?T("bibliothèque partagée"):"");
  var visual=eff.fingering
    ?diagramSVG({base:eff.base||1,
        strings:parseFingering(eff.fingering,eff.base||1)},54)
      +'<span class="chord-fingering">'+escHtml(eff.fingering)+"</span>"
    :'<span class="chord-unknown">'+T("doigté à compléter")+"</span>";
  return '<figure class="chord-card" data-chord-card="'+escHtml(name)+'">'
    +"<figcaption>"+escHtml(name)+"</figcaption>"+visual
    +(scopeLabel?'<span class="chord-scope">'+scopeLabel+"</span>":"")
    +(notPlaced?'<span class="chord-not-placed">'+T("pas encore placé")+"</span>":"")
    +'<button type="button" class="chord-pencil" data-chord="'+escHtml(name)
    +'" data-fingering="'+escHtml(eff.fingering||"")+'" data-base="'
    +(eff.base||1)+'" data-scope="'+escHtml(eff.scope||"")
    +'" aria-label="'+T("Éditer le doigté de")+" "+escHtml(name)
    +'" title="'+T("Éditer le doigté de")+" "+escHtml(name)+'">'
    +'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"'
    +' stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
    +'<path d="M17 3a2.8 2.8 0 1 1 4 4L7.5 20.5 2 22l1.5-5.5Z"/></svg></button>'
    +"</figure>";
}
function addTileHTML(){
  return '<button type="button" class="chord-card chord-add" id="chord-add"'
    +' aria-label="'+T("Ajouter un accord")+'">'
    +'<span class="chord-add-plus" aria-hidden="true">+</span>'
    +"<span>"+T("Ajouter un accord")+"</span></button>";
}
function correctionsHTML(){
  var names=Object.keys(splitInfo);
  if(!names.length)return "";
  return '<h4>'+T("À corriger")+' <span class="hint">'
    +'<button type="button" class="hint-btn" aria-expanded="false" '
    +'aria-label="'+T("Aide :")+" "+T("À corriger")+'">?</button>'
    +'<span class="hint-pop" role="tooltip">'
    +T("Suites d’accords collées par l’analyse : ce ne sont pas des accords du morceau. Séparez-les pour les placer comme accords distincts.")+"</span></span></h4>"
    +'<ul class="chord-corrections-list">'
    +names.map(function(name){
      var info=splitInfo[name]||{};
      var parts=info.parts||splitParts(name)||[];
      var occ=info.occurrences||0;
      var before=info.before||("["+name+"]");
      var after=parts.map(function(part){return "["+part+"]";}).join("");
      return '<li class="chord-correction" data-correction="'+escHtml(name)+'">'
        +'<span class="chord-correction-name">'+escHtml(name)+"</span>"
        +'<span class="chord-correction-detail">'+escHtml(before)
        +" → "+escHtml(after)
        +(occ>0?" · "+occ+" "+T("occurrence")+(occ>1?"s":""):"")+"</span>"
        +'<button type="button" class="chord-split" data-split="'+escHtml(name)
        +'" data-parts="'+escHtml(JSON.stringify(parts))
        +'" data-occurrences="'+occ
        +'" data-before="'+escHtml(before)
        +'" aria-label="'+T("Séparer %s en",escHtml(name))+" "
        +escHtml(parts.join(" "+T("et")+" "))
        +'" title="'+T("Séparer %s en",escHtml(name))+" "
        +escHtml(parts.join(" + "))+'">'
        +'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"'
        +' stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
        +'<path d="M12 21v-7"/><path d="M12 14 5 6"/><path d="m12 14 7-8"/>'
        +'<path d="M2 6h6"/><path d="M16 6h6"/></svg>'
        +"<span>"+T("Séparer")+"</span></button></li>";
    }).join("")+"</ul>";
}
function renderChordBox(){
  var grid=$("chords-grid");if(!grid)return;
  grid.innerHTML=songChords.map(function(n){return cardHTML(n,false);}).join("")
    +addTileHTML();
  var count=$("chords-count");if(count)count.textContent=songChords.length;
  var unusedSection=$("chords-unused"),unusedGrid=$("chords-unused-grid");
  if(unusedSection&&unusedGrid){
    unusedSection.hidden=definedUnused.length===0;
    unusedGrid.innerHTML=definedUnused.map(function(n){
      return cardHTML(n,true);}).join("");
    var unusedCount=$("chords-unused-count");
    if(unusedCount)unusedCount.textContent=definedUnused.length;
  }
  var corrections=$("chords-corrections");
  if(corrections){
    corrections.innerHTML=correctionsHTML();
    corrections.hidden=Object.keys(splitInfo).length===0;
  }
}
function paletteOrderHTML(name,active){
  var positions=[];
  (active||[]).forEach(function(part,i){
    if(part===name)positions.push(i+1);});
  return positions.length
    ?'<span class="palette-order" aria-label="'
      +T("position %s dans la suite",positions.join(T(" et ")))+'">'
      +positions.join("·")+"</span>"
    :"";
}
function refreshPalette(activeChord){
  var palette=$("edit-palette");if(!palette)return;
  var active=activeChord;
  if(active===undefined){
    active=[];
    palette.querySelectorAll("button.on").forEach(function(b){
      var badge=b.querySelector(".palette-order");
      var positions=badge?badge.textContent.split("·").map(Number):[1];
      positions.forEach(function(pos){active[pos-1]=b.dataset.palette;});
    });
    active=active.filter(Boolean);
  }else if(!Array.isArray(active)){
    active=active?[active]:[];
  }
  // Palette : accords du morceau puis définis non placés, jamais un
  // composite collé (il vit dans « À corriger »).
  palette.innerHTML=paletteChords().map(function(name){
    return '<button type="button" data-palette="'+escHtml(name)+'"'
      +(active.indexOf(name)>=0?' class="on"':"")+">"+escHtml(name)
      +paletteOrderHTML(name,active)+"</button>";
  }).join("");
}
window.refreshEditorPalette=refreshPalette;
// Resynchronise grilles, compteur et palette sur les accords placés
// dans l'éditeur B, modifications non enregistrées comprises. Un
// accord retiré de toutes les paroles passe en « pas encore placé »
// pendant la session ; un défini non placé rejoint les accords du
// morceau, et le compteur, dès qu'il est placé sur un mot.
window.refreshEditorChordCards=function(names,activeChord){
  var placed=expandChordNames(names);
  songChords.forEach(function(n){
    if(placed.indexOf(n)<0&&definedUnused.indexOf(n)<0)
      definedUnused.push(n);});
  definedUnused=definedUnused.filter(function(n){
    return placed.indexOf(n)<0;});
  songChords=placed;
  renderChordBox();
  refreshPalette(activeChord);
};
function editorChordNames(){
  var names=[];
  document.querySelectorAll("#editor-form input[name^='chords[']")
    .forEach(function(h){
      if(!h.value)return;
      var parts=h.value.indexOf("|")>=0?h.value.split("|"):[h.value];
      parts.forEach(function(part){
        if(part&&names.indexOf(part)<0)names.push(part);});
    });
  return names;
}
// Ancre déjà séparée ([C][G]mot) : sa valeur d'éditeur reste « C G »,
// mais l'affichage doit proposer C et G distincts. L'éditeur B s'en
// sert pour la sélection et le surlignage de la palette.
window.editorSplitChordParts=function(name){
  return splitChords.indexOf(name)>=0?splitParts(name):null;
};
window.editorChordSplitParts=splitParts;
window.editorValidChordName=validChordName;
// Suite d'une valeur d'éditeur : « C|G » codée, ancienne ancre séparée
// « C G » connue, accord seul ou accord collé encore à séparer (un seul
// élément, avec espace). L'ordre est celui des clics.
window.editorChordSequence=function(value){
  if(!value)return[];
  if(value.indexOf("|")>=0)return value.split("|").filter(Boolean);
  var legacy=window.editorSplitChordParts(value);
  return legacy||[value];
};
// Resynchronise l'affichage de l'éditeur B après une opération en
// arrière-plan (séparation, renommage, création) : ancres affichées,
// texte de sélection et surlignage de la palette. Sans cela, les
// tuiles étaient à jour mais les paroles affichées et la sélection
// gardaient l'ancien accord collé jusqu'au rechargement (bug signalé
// par Guillaume le 22/12/2026 sur Brown Eyed Girl). Les valeurs des
// champs cachés ne sont pas touchées ici : les modifications en
// cours non enregistrées restent exactement en l'état.
function syncEditorSelectionDisplay(){
  document.querySelectorAll("#editor-form input[name^='chords[']")
    .forEach(function(h){
      var m=h.name.match(/\[(\d+)\]/);if(!m)return;
      var btn=document.querySelector('#edit-sheet [data-anchor="'+m[1]+'"]');
      if(!btn)return;
      var parts=window.editorChordSequence(h.value);
      var ch=btn.querySelector(".ch");
      if(ch){
        ch.innerHTML=parts.length
          ?parts.map(function(p){
              return '<span class="ch-part">'+escHtml(p)+"</span>";}).join(" ")
          :"\u00a0";
      }else{
        btn.textContent=parts.length?parts.join(" "):"—";
      }
    });
  var sel=document.querySelector("#edit-sheet .sel");
  var info=$("edit-sel");
  if(sel&&info){
    var hidden=document.querySelector(
      "#editor-form input[name='chords["+sel.dataset.anchor+"]']");
    var parts=window.editorChordSequence(hidden?hidden.value:"");
    info.textContent=parts.length
      ?T("Sélection : « %s » — accord actuel : %s. Choisissez un accord ci-dessous.",sel.dataset.label,parts.join(" + "))
      :T("Sélection : « %s » — aucun accord. Choisissez un accord ci-dessous.",sel.dataset.label);
    refreshPalette(parts);
  }
  // Les chips de retrait unitaire vivent dans le script de l'éditeur B.
  if(window.editorRefreshSelectionDisplay)
    window.editorRefreshSelectionDisplay();
}
function showError(msg){
  var e=$("chord-error");
  e.textContent=msg||"";e.hidden=!msg;
}
function openEditor(btn){
  var base=parseInt(btn.dataset.base||"1",10)||1;
  original={name:btn.dataset.chord,base:base,
    strings:parseFingering(btn.dataset.fingering,base),scope:btn.dataset.scope||""};
  draft=JSON.parse(JSON.stringify(original));
  $("chord-ed-title").textContent=T("Éditer")+" "+draft.name;
  $("chord-original").value=draft.name;
  $("chord-name").value=draft.name;
  $("chord-rename").checked=false;
  $("chord-rename-row").hidden=false;
  $("chord-save").textContent=T("Enregistrer");
  baseSelect.value=draft.base;
  var shared=document.querySelector('input[name="scope"][value="shared"]');
  var song=document.querySelector('input[name="scope"][value="song"]');
  if(draft.scope==="shared"&&shared&&!shared.disabled){shared.checked=true;}
  else{song.checked=true;}
  showError("");
  renderBoard();renderPreview();
  overlay.hidden=false;
  $("chord-name").focus();
}
function openCreate(){
  original={name:"",base:1,strings:mutedStrings(),scope:""};
  draft=JSON.parse(JSON.stringify(original));
  $("chord-ed-title").textContent=T("Nouvel accord");
  $("chord-original").value="";
  $("chord-name").value="";
  $("chord-rename").checked=false;
  $("chord-rename-row").hidden=true;
  $("chord-save").textContent=T("Créer l’accord");
  baseSelect.value=1;
  document.querySelector('input[name="scope"][value="song"]').checked=true;
  showError("");
  renderBoard();renderPreview();
  overlay.hidden=false;
  $("chord-name").focus();
}
function closeEditor(){overlay.hidden=true;draft=null;original=null;}
function renderBoard(){
  board.innerHTML="";
  var corner=document.createElement("div");corner.className="chord-corner";board.appendChild(corner);
  draft.strings.forEach(function(st,i){
    var cell=document.createElement("div");cell.className="chord-openrow";
    var btn=document.createElement("button");btn.type="button";
    btn.textContent=st==="x"?"×":(st===0?"○":"·");
    btn.setAttribute("aria-label",T("Corde %s :",i+1)+" "+(st==="x"?T("étouffée"):st===0?T("à vide"):T("doigt posé"))+T(", toucher pour basculer"));
    btn.addEventListener("click",function(){
      draft.strings[i]=draft.strings[i]==="x"?0:"x";
      renderBoard();renderPreview();
    });
    cell.appendChild(btn);board.appendChild(cell);
  });
  for(var f=1;f<=5;f++){
    (function(f){
      var num=document.createElement("div");num.className="chord-fretnum";
      num.textContent=draft.base+f-1;board.appendChild(num);
      for(var i=0;i<OPEN_MIDI.length;i++){
        (function(i){
          var cell=document.createElement("button");cell.type="button";
          cell.className="chord-cell"+(f===1&&draft.base===1?" nut":"")+(draft.strings[i]===f?" on":"");
          cell.innerHTML='<span class="chord-dot"></span>';
          cell.setAttribute("aria-label",T("Corde %s, case %s",i+1,draft.base+f-1));
          cell.addEventListener("click",function(){
            draft.strings[i]=draft.strings[i]===f?0:f;
            renderBoard();renderPreview();
          });
          board.appendChild(cell);
        })(i);
      }
    })(f);
  }
}
function renderPreview(){
  $("chord-preview").innerHTML=diagramSVG(draft,110);
  $("chord-fing-live").textContent=fingeringText(draft);
  var notes=playedNotes(draft);
  $("chord-notes-live").textContent=notes.length
    ?T("Notes :")+" "+notes.map(function(n){return NOTE_NAMES[n.pc];}).join(" · ")
    :T("Aucune corde jouée");
  var sug=suggestName(draft),box=$("chord-suggest");
  box.innerHTML="";box.style.color="";
  if(sug&&sug!==$("chord-name").value.trim()){
    var b=document.createElement("button");b.type="button";
    b.textContent=T("Nom suggéré : %s",sug);
    b.addEventListener("click",function(){$("chord-name").value=sug;renderPreview();});
    box.appendChild(b);
  }else if(sug){
    box.textContent=T("Nom cohérent avec les notes ✓");
    box.style.color="#177245";
  }
}
document.addEventListener("click",function(e){
  if(!e.target.closest)return;
  var splitBtn=e.target.closest(".chord-split");
  if(splitBtn){requestSplit(splitBtn);return;}
  var btn=e.target.closest(".chord-pencil");
  if(btn){openEditor(btn);return;}
  if(e.target.closest("#chord-add"))openCreate();
});
$("chord-name").addEventListener("input",renderPreview);
baseSelect.addEventListener("change",function(){
  draft.base=Number(baseSelect.value);renderBoard();renderPreview();
});
$("chord-reset").addEventListener("click",function(){
  draft=JSON.parse(JSON.stringify(original));
  $("chord-name").value=draft.name;baseSelect.value=draft.base;
  $("chord-rename").checked=false;showError("");
  renderBoard();renderPreview();
});
$("chord-cancel").addEventListener("click",closeEditor);
overlay.addEventListener("click",function(e){if(e.target===overlay)closeEditor();});
document.addEventListener("keydown",function(e){
  if(e.key==="Escape"&&!overlay.hidden)closeEditor();});
function applySaved(data){
  updateBaseHash(data);
  fingeringMap[data.name]={fingering:data.fingering,base:data.base,scope:data.scope};
  if(data.renamed){
    if(data.original_effective)fingeringMap[data.original_name]=data.original_effective;
    // Reporter le renommage dans l'éditeur B sans toucher aux autres
    // modifications en cours : occurrences encore à l'ancien nom,
    // affichages et palette.
    document.querySelectorAll("#editor-form input[name^='chords[']")
      .forEach(function(h){
        if(h.value===data.original_name){h.value=data.name;return;}
        if(h.value.indexOf("|")>=0){
          h.value=h.value.split("|").map(function(part){
            return part===data.original_name?data.name:part;
          }).join("|");
        }
      });
    var wasPlaced=songChords.indexOf(data.original_name)>=0;
    songChords=songChords.map(function(n){
      return n===data.original_name?data.name:n;});
    definedUnused=definedUnused.filter(function(n){
      return n!==data.original_name&&n!==data.name;});
    if(!wasPlaced&&definedUnused.indexOf(data.name)<0)
      definedUnused.push(data.name);
    // L'ancien nom ne survit que s'il garde un doigté défini
    // (morceau ou partagée) : il passe alors en « pas encore placé ».
    if(data.original_effective
        &&(data.original_effective.scope==="song"
          ||data.original_effective.scope==="shared")
        &&definedUnused.indexOf(data.original_name)<0)
      definedUnused.push(data.original_name);
  }else if(songChords.indexOf(data.name)<0
      &&definedUnused.indexOf(data.name)<0){
    // Accord créé via la tuile + : défini, palette et tuile éditable
    // « pas encore placé », compté accord du morceau seulement une
    // fois placé sur un mot.
    definedUnused.push(data.name);
  }
  window.refreshEditorChordCards(editorChordNames());
  syncEditorSelectionDisplay();
  var status=$("chord-save-status");
  if(status)status.textContent=data.message
    +" "+T("Vos modifications de la partition en cours sont conservées.");
}
// Champ base_hash du formulaire de la partition : empreinte des paroles
// enregistrées sur lesquelles les ancres de cette page sont numérotées.
function baseHashField(){
  return document.querySelector("#editor-form input[name='base_hash']");}
// Paroles venues du mode texte, pas encore enregistrées : les ancres ne
// correspondent plus à la base, renommer ou séparer partout est refusé.
function sentBaseHash(){
  return document.querySelector("#editor-form input[name='draft_lyrics']")
    ?"brouillon":baseHashField().value;}
function updateBaseHash(data){
  var field=baseHashField();
  if(field&&data.base_hash)field.value=data.base_hash;
}
// Sur une ligne d'accords seule, [C G] était une ancre, [C][G] en fait
// deux : dédoubler ces ancres et décaler toutes les suivantes, sinon
// l'enregistrement poserait les accords sur les mauvais mots.
function expandAnchors(ids,original,parts){
  if(!ids||!ids.length)return;
  var delta=0;
  function number(btn,h,id){
    btn.dataset.anchor=id;h.name="chords["+id+"]";}
  Array.prototype.slice.call(
    document.querySelectorAll("#edit-sheet [data-anchor]")).forEach(function(btn){
    var id=Number(btn.dataset.anchor),h=btn.nextElementSibling;
    number(btn,h,id+delta);
    if(ids.indexOf(id)<0)return;
    // Ancre modifiée entre-temps : sa valeur en cours reste entière sur
    // la première, les suivantes sont vides (accords retirés).
    var values=h.value===original?parts:[h.value],after=h;
    h.value=values[0];
    for(var i=1;i<parts.length;i++){
      delta++;
      var b=btn.cloneNode(true),c=h.cloneNode(true);
      b.classList.remove("sel");
      number(b,c,id+delta);
      c.value=values[i]||"";
      after.after(b,c);after=c;
    }
  });
}
function applySplit(data){
  updateBaseHash(data);
  expandAnchors(data.expanded_anchors,data.original_name,data.parts);
  if(splitChords.indexOf(data.original_name)<0)
    splitChords.push(data.original_name);
  // Les ancres séparées passent à la valeur codée « C|G » : la suite
  // peut ensuite être prolongée ou réduite clic par clic.
  document.querySelectorAll("#editor-form input[name^='chords[']")
    .forEach(function(h){
      if(h.value===data.original_name)h.value=data.parts.join("|");
    });
  delete splitInfo[data.original_name];
  delete fingeringMap[data.original_name];
  // Les parties comptaient déjà comme accords du morceau : compteur
  // inchangé, la correction disparaît de « À corriger ».
  data.parts.forEach(function(part){
    if(data.fingerings&&data.fingerings[part])
      fingeringMap[part]=data.fingerings[part];
  });
  window.refreshEditorChordCards(editorChordNames());
  syncEditorSelectionDisplay();
  var status=$("chord-save-status");
  if(status)status.textContent=data.message
    +" "+T("Vos modifications de la partition en cours sont conservées.");
}
function requestSplit(btn){
  var name=btn.dataset.split;
  var parts=splitParts(name);if(!parts)return;
  var after=parts.map(function(p){return "["+p+"]";}).join("");
  var occurrences=parseInt(btn.dataset.occurrences||"0",10)||0;
  var text=T("Séparer « %s » en %s ?",name,parts.join(" "+T("et")+" "))+"\n\n"
    +T("Avant : %s",btn.dataset.before||("["+name+"]"))+"\n"
    +T("Après : %s",after)+"\n\n"
    +(occurrences>0
      ?T("%s occurrence%s dans les paroles enregistrées, à la même position.",
          occurrences,occurrences>1?"s":"")+" "
      :"")
    +T("La version d’avant part dans l’historique. Vos modifications de la partition en cours, même non enregistrées, sont conservées.");
  if(!confirm(text))return;
  var csrf=form.querySelector('input[name="csrf"]');
  var body=new FormData();
  if(csrf)body.append("csrf",csrf.value);
  body.append("name",name);
  if(baseHashField())body.append("base_hash",sentBaseHash());
  btn.disabled=true;
  var label=btn.querySelector("span");
  if(label)label.textContent=T("Séparation…");
  // En arrière-plan, sans navigation : comme l'enregistrement d'un
  // doigté, les modifications en cours de l'éditeur B restent en l'état.
  fetch(form.action.replace(/chord-fingering$/,"chord-split"),
    {method:"POST",body:body,
     headers:{"Accept":"application/json","X-Requested-With":"fetch"},
     credentials:"same-origin"})
  .then(function(r){
    return r.text().then(function(t){
      var data=null;try{data=JSON.parse(t);}catch(err){}
      if(!r.ok||!data||!data.ok)
        throw new Error((data&&data.error)||t
          ||T("Séparation impossible, réessayez."));
      return data;
    });
  })
  .then(function(data){applySplit(data);})
  .catch(function(err){
    btn.disabled=false;
    if(label)label.textContent=T("Séparer");
    var status=$("chord-save-status");
    if(status)status.textContent=err.message;
    alert(err.message);
  });
}
form.addEventListener("submit",function(e){
  e.preventDefault();
  var name=$("chord-name").value.trim();
  if(!name){showError(T("Le nom de l'accord ne peut pas être vide."));return;}
  if(playedNotes(draft).length===0){
    showError(T("Pose au moins une corde jouée, ou Annuler."));return;}
  if(original.name===""&&paletteChords().indexOf(name)>=0){
    showError(T("L’accord « %s » est déjà défini : utilisez son crayon pour modifier son doigté.",name));
    return;}
  if(original.name!==""&&name!==original.name&&!$("chord-rename").checked){
    showError(T("Le nom a changé : cochez « Renommer aussi toutes les occurrences dans les paroles », ou remettez le nom « %s » pour ne changer que le doigté.",original.name));
    return;}
  $("chord-fingering").value=fingeringText(draft);
  $("chord-base").value=draft.base;
  // Enregistrement en arrière-plan, sans quitter l'édition de la
  // partition : les modifications en cours de l'éditeur B, même non
  // enregistrées, restent exactement en l'état.
  var saveBtn=$("chord-save");
  saveBtn.disabled=true;saveBtn.textContent=T("Enregistrement…");showError("");
  var body=new FormData(form);
  if(baseHashField())body.append("base_hash",sentBaseHash());
  fetch(form.action,{method:"POST",body:body,
    headers:{"Accept":"application/json","X-Requested-With":"fetch"},
    credentials:"same-origin"})
  .then(function(r){
    return r.text().then(function(t){
      var data=null;try{data=JSON.parse(t);}catch(err){}
      if(!r.ok||!data||!data.ok)
        throw new Error((data&&data.error)||t
          ||T("Enregistrement impossible, réessayez."));
      return data;
    });
  })
  .then(function(data){applySaved(data);closeEditor();})
  .catch(function(err){showError(err.message);})
  .finally(function(){
    saveBtn.disabled=false;
    saveBtn.textContent=original&&original.name===""?T("Créer l’accord"):T("Enregistrer");});
});
})();
JS;
}
