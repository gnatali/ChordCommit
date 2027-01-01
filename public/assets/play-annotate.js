// Mode Répétition : même écran que Jouer, où toucher un mot, un accord ou un
// titre ouvre la saisie d'une annotation. S'y ajoutent les réglages du menu
// (play_menu.php) : afficher ou masquer accords et annotations, étiquettes ou
// texte dans la ligne. Le serveur pose sur la
// partition les repères (data-line, data-at) et les annotations ; sans réseau,
// rien n'est enregistré et le texte reste à l'écran. En-tête et partition sont
// remplacés à chaque morceau du set (play.js) : tout s'écoute depuis la page.
(function () {
  'use strict';
  var sheet = document.getElementById('sheet');
  var controls = document.getElementById('play-controls');
  var menu = document.getElementById('play-menu');
  if (!sheet || !controls || !menu) return;
  var body = document.body;
  function el(id) { return document.getElementById(id); }
  function each(list, f) { Array.prototype.forEach.call(list, f); }

  // La ligne au milieu y reste quand le texte ou la zone de lecture change de hauteur.
  function middle() { return sheet.getBoundingClientRect().top + sheet.clientHeight / 2; }
  function keepLine(change) {
    var mark = null, before = 0;
    if (sheet.scrollTop > 0) {
      Array.prototype.some.call(sheet.querySelectorAll('[data-line]:not(.chord-line)'), function (line) {
        before = line.getBoundingClientRect().bottom - middle();
        if (before <= 0) return false;
        mark = line;
        return true;
      });
    }
    change();
    window.dispatchEvent(new Event('resize')); // play-text-size.js, play.js : vitesse et position
    if (!mark) return;
    var now = mark.getBoundingClientRect(); // plus basse sans ses accords : ne pas glisser à la précédente
    sheet.scrollTop += now.bottom - middle() - Math.min(before, now.height);
  }

  // ---------- Étiquettes reliées au mot ----------
  // Chaque étiquette prend la place libre la plus basse au-dessus de sa rangée,
  // de droite à gauche : celles de gauche passent au-dessus et leur trait ne
  // traverse pas les autres. Appelée par play-text-size.js à chaque changement
  // de taille ou de largeur.
  window.placeAnnotations = function () {
    each(sheet.querySelectorAll('.an-stem'), function (stem) { stem.remove(); });
    each(sheet.querySelectorAll('[data-at][style]'), function (t) { t.style.paddingTop = ''; });
    if (!body.classList.contains('an-labels')) {
      each(sheet.querySelectorAll('.an[style]'), function (a) { a.removeAttribute('style'); });
      return;
    }
    var style = getComputedStyle(sheet), edge = sheet.getBoundingClientRect().left;
    var min = edge + parseFloat(style.paddingLeft), max = edge + sheet.clientWidth - parseFloat(style.paddingRight);
    var rows = {};
    each(sheet.querySelectorAll('[data-at]'), function (t) {
      var labels = Array.prototype.filter.call(t.querySelectorAll('.an'), function (a) { return a.getClientRects().length; });
      if (!labels.length) return;
      var r = t.getBoundingClientRect(), row = Math.round(r.bottom);
      (rows[row] = rows[row] || []).push({ target: t, rect: r, labels: labels.reverse() });
    });
    Object.keys(rows).forEach(function (row) {
      var placed = [];
      rows[row].sort(function (a, b) { return b.rect.left - a.rect.left; }).forEach(function (word) {
        var top = 0;
        word.labels.forEach(function (label) {
          label.style.maxWidth = Math.min(max - min, 14 * parseFloat(getComputedStyle(label).fontSize)) + 'px';
          var w = label.offsetWidth, h = label.offsetHeight, x = Math.max(min, Math.min(word.rect.left, max - w)), y = 3;
          for (var i = 0; i < placed.length; i++) {
            var p = placed[i];
            if (x < p.x + p.w + 4 && p.x < x + w + 4 && y < p.y + p.h + 3 && p.y < y + h + 3) { y = p.y + p.h + 3; i = -1; }
          }
          placed.push({ x: x, y: y, w: w, h: h });
          label.style.left = (x - word.rect.left) + 'px';
          label.style.bottom = (word.rect.height + y) + 'px';
          // Sans accord au-dessus du mot, le trait descend jusqu'au mot.
          var chord = word.target.querySelector('.ch'), gap = chord && !chord.textContent ? chord.offsetHeight : 0;
          var stem = document.createElement('span');
          stem.className = 'an-stem' + (label.classList.contains('shared') ? ' shared' : '');
          stem.style.bottom = (word.rect.height - gap) + 'px';
          stem.style.height = (y + gap + 2) + 'px';
          word.target.prepend(stem);
          top = Math.max(top, y + h);
        });
        word.target.style.paddingTop = (top + 3) + 'px';
      });
    });
  };

  // ---------- Options du mode Jouer ----------
  var DISPLAYS = ['all', 'no-chords', 'no-annotations', 'lyrics'];
  var setting = window.playSetting('play-display', 'display', menu.dataset.display,
    function (v) { return DISPLAYS.indexOf(v) !== -1; });
  var styleSetting = window.playSetting('play-annotation-style', 'style', menu.dataset.style,
    function (v) { return v === 'labels' || v === 'inline'; });
  function showDisplay() {
    var v = setting.get(), chords = v === 'all' || v === 'no-annotations', annotations = v === 'all' || v === 'no-chords';
    body.classList.toggle('no-chords', !chords);
    body.classList.toggle('no-annotations', !annotations);
    body.classList.toggle('an-labels', styleSetting.get() === 'labels');
    if (!el('show-chords')) return; // en-tête d'une page gardée hors-ligne par une version antérieure
    el('show-chords').setAttribute('aria-checked', chords ? 'true' : 'false');
    el('show-annotations').setAttribute('aria-checked', annotations ? 'true' : 'false');
    each(document.querySelectorAll('[data-annotation-style]'), function (b) {
      b.setAttribute('aria-pressed', b.dataset.annotationStyle === styleSetting.get() ? 'true' : 'false');
    });
  }
  function toggleDisplay(what) {
    var chords = !body.classList.contains('no-chords'), annotations = !body.classList.contains('no-annotations');
    if (what === 'chords') chords = !chords; else annotations = !annotations;
    setting.set(DISPLAYS[(chords ? 0 : 1) + (annotations ? 0 : 2)]);
    keepLine(showDisplay);
  }

  // ---------- Endroits de la partition ----------
  function lineAt(key) { return sheet.querySelector('[data-line="' + key + '"]'); }
  function targets(line) { return line.dataset.at ? [line] : Array.prototype.slice.call(line.querySelectorAll('[data-at]')); }
  function targetAt(place) {
    var line = lineAt(place.line);
    return line && targets(line).filter(function (t) { return Number(t.dataset.at) <= place.pos; }).pop();
  }
  function placeOf(target) { return { line: target.closest('[data-line]').dataset.line, pos: Number(target.dataset.at) }; }
  // Mot de la partition, recollé si un accord le coupe en deux.
  function wordAt(target) {
    var text = target.lastChild.textContent, near;
    if (target.classList.contains('w')) {
      for (near = target.previousSibling; near && near.nodeType === 1; near = near.previousSibling) text = near.lastChild.textContent + text;
      for (near = target.nextSibling; near && near.nodeType === 1; near = near.nextSibling) text += near.lastChild.textContent;
    }
    return text.trim();
  }
  function aim(target) {
    each(sheet.querySelectorAll('.an-target'), function (t) { t.classList.remove('an-target'); });
    if (target) target.classList.add('an-target');
  }

  // ---------- Mode Répétition ----------
  var rehearsing = false;
  var current = null; // annotation ouverte : { id, line, pos, text, shared }
  var moving = null;  // annotation qui attend son nouvel endroit
  function help(text) {
    if (!el('annotate-bar')) return;
    el('annotate-bar').querySelector('p').textContent = text || T('Touchez un mot, un accord ou une annotation.');
    el('annotate-cancel').hidden = !moving;
  }
  // Clavier : une seule tabulation pour la partition, puis les flèches ; chaque
  // annotation se tabule.
  function focusable() {
    var first = sheet.querySelector('[data-at]');
    each(sheet.querySelectorAll('[data-at]'), function (t) {
      if (rehearsing) t.tabIndex = t === first ? 0 : -1; else t.removeAttribute('tabindex');
    });
    each(sheet.querySelectorAll('.an'), function (a) {
      if (rehearsing) { a.tabIndex = 0; a.setAttribute('role', 'button'); }
      else { a.removeAttribute('tabindex'); a.removeAttribute('role'); }
    });
  }
  function address() {
    history.replaceState(history.state, '', location.pathname + location.search + (rehearsing ? '#repeter' : ''));
  }
  function rehearse(on) {
    if (on && !el('annotate-bar')) return;
    rehearsing = on;
    moving = null;
    keepLine(function () {
      body.classList.toggle('rehearse', on);
      if (el('annotate-bar')) el('annotate-bar').hidden = !on;
      help();
      focusable();
    });
    address();
  }

  // ---------- Fenêtre de saisie ----------
  function field(name) { return el('an-dialog').querySelector('form').elements[name]; }
  function show(annotation, author) {
    var scroll = el('scroll-btn');
    if (scroll.getAttribute('aria-pressed') === 'true') scroll.click();
    current = annotation;
    var target = annotation.line === 'general' ? null : targetAt(annotation);
    var where = el('an-where');
    el('an-title').textContent = author ? T('Annotation de %s', author) : annotation.id ? T('Modifier l’annotation') : T('Nouvelle annotation');
    where.textContent = target ? T('Sur') + ' ' : annotation.line === 'general' ? T('En haut de la partition') : T('Sa ligne a été réécrite : déplacez-la.');
    if (author && annotation.line !== 'general' && !target) where.textContent = T('Sa ligne a été réécrite.');
    if (target) where.appendChild(document.createElement('b')).textContent = wordAt(target) || T('la fin de la ligne');
    aim(target);
    el('an-read').hidden = !author;
    el('an-read').textContent = author ? annotation.text : '';
    el('an-edit').hidden = el('an-save').hidden = !!author;
    el('an-move').hidden = !annotation.id || !!author;
    el('an-delete').hidden = !annotation.id || (author && !('admin' in controls.dataset));
    // Pas d'endroit où ajouter la sienne quand la ligne n'existe plus.
    el('an-mine').hidden = !author || (annotation.line !== 'general' && !target);
    el('an-cancel').textContent = author ? T('Fermer') : T('Annuler');
    field('text').value = author ? '' : annotation.text;
    field('shared').value = annotation.shared ? '1' : '0';
    el('an-error').hidden = true;
    if (!el('an-dialog').open) el('an-dialog').showModal();
    if (!author) field('text').focus();
  }
  function create(place) { show({ id: '', line: place.line, pos: place.pos, text: '', shared: false }); }
  function open(a) {
    var who = a.querySelector('.an-who');
    show({ id: a.dataset.an, line: a.dataset.key, pos: Number(a.dataset.pos), text: a.querySelector('.an-text').textContent,
      shared: a.classList.contains('shared') }, who ? who.textContent : '');
  }

  // Remplace l'annotation affichée par sa version enregistrée, ou l'enlève.
  function draw(id, html) {
    keepLine(function () {
      var old = id && sheet.querySelector('.an[data-an="' + id + '"]'), top = sheet.querySelector('.an-top');
      if (old) old.remove();
      if (html) {
        var box = document.createElement('template');
        box.innerHTML = html;
        var a = box.content.firstChild;
        var target = targetAt({ line: a.dataset.key, pos: Number(a.dataset.pos) });
        if (target) {
          var others = target.querySelectorAll('.an');
          if (others.length) others[others.length - 1].after(a); else target.prepend(a);
        } else {
          if (!top) {
            top = document.createElement('div');
            top.className = 'an-top';
            el('sheet-text').prepend(top);
          }
          top.append(a);
        }
      }
      if (top && !top.children.length) top.remove();
      focusable();
    });
  }
  var busy = false;
  function save(a) {
    if (busy) return;
    busy = true;
    var dialog = el('an-dialog'), form = dialog.querySelector('form'), song = form.action;
    form.setAttribute('aria-busy', 'true');
    el('an-error').hidden = true;
    fetch(song, { method: 'POST', credentials: 'same-origin', body: new URLSearchParams({
      csrf: form.elements.csrf.value, id: a.id, line: a.line, pos: a.pos, text: a.text, shared: a.shared ? '1' : '0' }) }).then(function (res) {
      if (res.redirected) throw new Error(T('Session expirée : copiez votre texte, puis reconnectez-vous.'));
      return res.json().then(function (data) {
        if (!res.ok) throw new Error(data.error);
        return data;
      }, function () { throw new Error(T('Annotation non enregistrée : rechargez la page après avoir copié votre texte.')); });
    }).then(function (data) {
      if (form.isConnected) {
        draw(a.id, data.html);
        if (dialog.open) dialog.close();
        if (!a.text) removed(a);
      }
      // Copie hors-ligne de cette page : remplacée par celle avec l'annotation.
      fetch(location.href, { credentials: 'same-origin' }).catch(function () {});
    }).catch(function (e) {
      if (!form.isConnected) return; // morceau suivant déjà ouvert
      if (!dialog.open) show(a);
      if (a.text) field('text').value = a.text;
      el('an-error').textContent = e instanceof TypeError ? T('Rien n’est enregistré : pas de réseau.') + ' '
        + (a.text ? T('Votre texte est encore là.') : T('L’annotation est toujours là.')) : e.message;
      el('an-error').hidden = false;
    }).then(function () { busy = false; form.removeAttribute('aria-busy'); });
  }

  // Suppression : quelques secondes pour revenir dessus.
  var toast = body.appendChild(document.createElement('div')), toastTimer = null;
  toast.id = 'an-toast';
  toast.hidden = true;
  toast.setAttribute('role', 'status');
  function removed(a) {
    toast.textContent = T('Annotation supprimée');
    toast.style.bottom = (controls.offsetHeight + 12) + 'px';
    toast.hidden = false;
    if (a.undo) {
      var undo = toast.appendChild(document.createElement('button'));
      undo.type = 'button';
      undo.textContent = T('Annuler');
      undo.addEventListener('click', function () { toast.hidden = true; save(a.undo); });
    }
    clearTimeout(toastTimer);
    toastTimer = setTimeout(function () { toast.hidden = true; }, 6000);
  }
  function remove() {
    var known = current.line === 'general' || lineAt(current.line), mine = !el('an-edit').hidden;
    save({ id: current.id, line: current.line, pos: current.pos, text: '', shared: current.shared,
      // Sans sa ligne, ou écrite par un autre, elle ne pourrait pas être recréée telle quelle.
      undo: known && mine ? { id: '', line: current.line, pos: current.pos, text: current.text, shared: current.shared } : null });
  }

  function choose(place) {
    if (!moving) return create(place);
    var a = moving;
    moving = null;
    help();
    save({ id: a.id, line: place.line, pos: place.pos, text: a.text, shared: a.shared });
  }
  function touch(e) {
    var a = e.target.closest('.an');
    if (a && !moving) return open(a);
    var line = e.target.closest('[data-line]'), best = null, distance = Infinity;
    if (!line) return;
    if (e.type === 'keydown') best = e.target.closest('[data-at]');
    // Entre deux mots : le plus proche, dans la même rangée si possible.
    else targets(line).forEach(function (t) {
      var r = t.getBoundingClientRect();
      var d = Math.max(r.left - e.clientX, 0, e.clientX - r.right) + 3 * Math.max(r.top - e.clientY, 0, e.clientY - r.bottom);
      if (d < distance) { distance = d; best = t; }
    });
    if (best) choose(placeOf(best));
  }

  document.addEventListener('click', function (e) {
    var at = function (selector) { return e.target.closest(selector); };
    if (at('[data-annotation-style]')) {
      styleSetting.set(at('[data-annotation-style]').dataset.annotationStyle);
      keepLine(showDisplay);
    } else if (at('#show-chords')) toggleDisplay('chords');
    else if (at('#show-annotations')) toggleDisplay('annotations');
    else if (at('#rehearse-btn')) rehearse(true);
    else if (at('#rehearse-end')) rehearse(false);
    else if (at('#annotate-cancel')) { moving = null; help(); }
    else if (at('#annotate-top')) choose({ line: 'general', pos: 0 });
    else if (at('#an-cancel')) el('an-dialog').close();
    else if (at('#an-mine')) create(current);
    else if (at('#an-delete')) remove();
    else if (at('#an-move')) {
      moving = { id: current.id, text: field('text').value.trim() || current.text, shared: field('shared').value === '1' };
      el('an-dialog').close();
      help(T('Touchez le nouvel endroit de l’annotation.'));
    } else if (rehearsing && at('#sheet') && String(window.getSelection()) === '') touch(e);
  });
  document.addEventListener('keydown', function (e) {
    if (!rehearsing || !e.target.closest('#sheet :is([data-at], .an)')) return;
    if (e.key === 'Enter' || e.key === ' ') {
      e.preventDefault();
      touch(e);
      return;
    }
    var step = { ArrowRight: 1, ArrowLeft: -1, ArrowDown: 1, ArrowUp: -1 }[e.key], from = e.target.closest('[data-at]');
    if (!step || !from) return;
    e.preventDefault();
    var places = Array.prototype.slice.call(sheet.querySelectorAll('[data-at]')), next = places.indexOf(from) + step;
    if (/Up|Down/.test(e.key)) { // premier endroit de la ligne voisine
      while (places[next] && places[next].closest('[data-line]') === from.closest('[data-line]')) next += step;
      if (places[next]) next = places.indexOf(targets(places[next].closest('[data-line]'))[0]);
    }
    if (!places[next]) return;
    from.tabIndex = -1;
    places[next].tabIndex = 0;
    places[next].focus();
  });
  document.addEventListener('submit', function (e) {
    if (!e.target.closest('#an-dialog')) return;
    e.preventDefault();
    var text = field('text').value.trim();
    if (!text) {
      if (current.id) remove(); else field('text').focus();
      return;
    }
    save({ id: current.id, line: current.line, pos: current.pos, text: text, shared: field('shared').value === '1' });
  });
  // Échap ne perd pas un texte commencé.
  document.addEventListener('cancel', function (e) {
    if (e.target.id === 'an-dialog' && el('an-read').hidden && field('text').value.trim() !== current.text) e.preventDefault();
  }, true);
  document.addEventListener('close', function (e) { if (e.target.id === 'an-dialog') aim(null); }, true);

  // Autre morceau du set : nouvel en-tête, nouvelles annotations, même mode.
  window.addEventListener('play-song-change', function () {
    toast.hidden = true;
    showDisplay();
    rehearse(rehearsing);
  });
  keepLine(showDisplay);
  if (document.fonts) document.fonts.ready.then(function () { window.dispatchEvent(new Event('resize')); });
  if (location.hash === '#repeter') rehearse(true);
})();
