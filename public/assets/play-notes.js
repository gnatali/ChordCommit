// Notes personnelles en mode Jouer. « ✎ Notes » rend les lignes touchables ;
// la note écrite s'affiche au-dessus de la sienne. Sans réseau, rien n'est
// enregistré et le texte reste à l'écran. En-tête et partition sont remplacés
// à chaque morceau du set (play.js) : tout s'écoute depuis la page entière.
(function () {
  'use strict';
  var sheet = document.getElementById('sheet');
  var controls = document.getElementById('play-controls');
  if (!sheet || !controls || !document.getElementById('notes-btn')) return;
  var HIDDEN = 'play-notes-hidden-' + controls.dataset.account;
  var editing = false;
  var note = null;    // note ouverte : { id, line, text }
  var moving = null;  // note qui attend sa nouvelle ligne

  function el(id) { return document.getElementById(id); }
  function hidden() { return document.body.classList.contains('notes-hidden'); }
  function hide(on) {
    document.body.classList.toggle('notes-hidden', on);
    el('notes-hide').setAttribute('aria-pressed', on ? 'true' : 'false');
    el('notes-hide').textContent = on ? 'Afficher' : 'Masquer';
    try { localStorage.setItem(HIDDEN, on ? '1' : ''); } catch (e) { /* choix gardé pour cette page */ }
  }
  function help(text) {
    el('notes-bar').querySelector('p').textContent = text || 'Touchez une ligne pour y écrire. Vous seul voyez vos notes.';
  }
  function edit(on) {
    editing = on;
    moving = null;
    document.body.classList.toggle('notes-edit', on);
    el('notes-bar').hidden = !on;
    el('notes-btn').setAttribute('aria-expanded', on ? 'true' : 'false');
    help();
    if (on && hidden()) hide(false);
    Array.prototype.forEach.call(sheet.querySelectorAll('[data-line], .my-note'), function (line) {
      if (on) { line.tabIndex = 0; line.setAttribute('role', 'button'); }
      else { line.removeAttribute('tabindex'); line.removeAttribute('role'); }
    });
  }
  function noteAt(line) { return sheet.querySelector('.my-note[data-at="' + line + '"]'); }
  function lineAt(line) { return sheet.querySelector('[data-line="' + line + '"]'); }
  function open(line, text) {
    var there = noteAt(line), at = lineAt(line);
    note = { id: there ? there.dataset.note : '', line: line, text: there ? there.querySelector('span').textContent : '' };
    var form = el('note-dialog').querySelector('form');
    form.elements.note.value = text === undefined ? note.text : text;
    var words = at ? Array.prototype.map.call(at.querySelectorAll('.w'), function (w) { return w.lastChild.textContent; }).join(' ') : '';
    el('note-line').textContent = line === 'general' ? 'En haut de la partition' : at ? (words || at.textContent) : 'Sa ligne a été réécrite : déplacez-la.';
    el('note-delete').hidden = el('note-move').hidden = !there;
    el('note-error').hidden = true;
    el('note-dialog').showModal();
    form.elements.note.focus();
  }
  function place(html, line) {
    // La ligne du milieu ne bouge pas quand une note s'ajoute au-dessus.
    var mark = lineAt(line), top = mark ? mark.getBoundingClientRect().top : 0;
    [note.id && sheet.querySelector('.my-note[data-note="' + note.id + '"]'), noteAt(line)].forEach(function (old) {
      if (old) old.remove();
    });
    if (html && mark) mark.insertAdjacentHTML('beforebegin', html);
    else if (html) sheet.insertAdjacentHTML('afterbegin', html);
    if (mark && sheet.scrollTop > 0) sheet.scrollTop += mark.getBoundingClientRect().top - top;
  }
  function save(line, text) {
    var form = el('note-dialog').querySelector('form');
    if (form.getAttribute('aria-busy')) return;
    form.setAttribute('aria-busy', 'true');
    el('note-error').hidden = true;
    var body = new URLSearchParams({ csrf: form.elements.csrf.value, id: note.id, line: line, note: text });
    fetch(form.action, { method: 'POST', credentials: 'same-origin', body: body }).then(function (res) {
      if (res.redirected) throw new Error('Session expirée : copiez votre note, puis reconnectez-vous.');
      return res.json().then(function (data) {
        if (!res.ok) throw new Error(data.error);
        return data;
      }, function () { throw new Error('Note non enregistrée : rechargez la page après avoir copié votre texte.'); });
    }).then(function (data) {
      place(data.html, data.line);
      if (el('note-dialog').open) el('note-dialog').close();
      edit(true);
      // Copie hors-ligne de cette page : remplacée par celle avec la note.
      fetch(location.href, { credentials: 'same-origin' }).catch(function () {});
    }).catch(function (e) {
      if (!el('note-dialog').open) el('note-dialog').showModal();
      el('note-error').textContent = e instanceof TypeError ? 'Note non enregistrée : pas de réseau. Votre texte est encore là.' : e.message;
      el('note-error').hidden = false;
    }).then(function () { form.removeAttribute('aria-busy'); });
  }

  document.addEventListener('click', function (e) {
    var target = e.target;
    if (target.closest('#notes-btn')) edit(!editing);
    else if (target.closest('#notes-done') || target.closest('#fs-btn')) { if (editing) edit(false); }
    else if (target.closest('#notes-general')) { moving ? drop('general') : open('general'); }
    else if (target.closest('#notes-hide')) hide(!hidden());
    else if (target.closest('#note-cancel')) el('note-dialog').close();
    else if (target.closest('#note-delete')) save(note.line, '');
    else if (target.closest('#note-move')) {
      moving = el('note-dialog').querySelector('form').elements.note.value.trim();
      el('note-dialog').close();
      help('Touchez la ligne où poser la note.');
    } else if (editing) touch(target);
  });
  function drop(line) { var text = moving; moving = null; help(); save(line, text); }
  function touch(target) {
    var at = target.closest('#sheet [data-line], #sheet .my-note');
    if (!at) return;
    var line = at.dataset.line || at.dataset.at;
    if (moving && (at.dataset.line || lineAt(line) || line === 'general')) drop(line);
    else if (!moving) open(line);
  }
  document.addEventListener('keydown', function (e) {
    if (editing && (e.key === 'Enter' || e.key === ' ') && e.target.closest('#sheet [role="button"]')) {
      e.preventDefault();
      touch(e.target);
    }
  });
  document.addEventListener('submit', function (e) {
    if (!e.target.closest('#note-dialog')) return;
    e.preventDefault();
    save(note.line, e.target.elements.note.value.trim());
  });
  // Échap ne perd pas un texte commencé.
  document.addEventListener('cancel', function (e) {
    if (e.target.id === 'note-dialog' && e.target.querySelector('textarea').value.trim() !== note.text) e.preventDefault();
  }, true);

  function restore() {
    var saved = '';
    try { saved = localStorage.getItem(HIDDEN); } catch (e) { /* notes visibles */ }
    editing = false;
    document.body.classList.remove('notes-edit');
    if (el('notes-hide')) hide(saved === '1');
  }
  window.addEventListener('play-song-change', restore);
  restore();
})();
