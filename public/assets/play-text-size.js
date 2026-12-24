// Taille du texte des partitions en mode Jouer : boutons, curseur et
// enregistrement dans le profil. Chargé avant play.js.
//
// La page porte la taille du profil au moment où le serveur l'a produite
// (data-rendered). Une page gardée hors-ligne peut donc être en retard : la
// dernière taille connue de l'appareil est gardée à côté, avec son heure côté
// serveur, et la plus récente des deux s'applique. Un réglage fait sans réseau
// reste marqué « pending » et repart à la prochaine occasion.
(function () {
  'use strict';
  var sheet = document.getElementById('sheet');
  var controls = document.getElementById('play-controls');
  var group = document.getElementById('text-size');
  if (!sheet || !controls || !group) return;
  var toggle = document.getElementById('text-size-btn');
  var range = document.getElementById('text-size-range');
  var label = document.getElementById('text-size-label');
  var steps = group.querySelectorAll('[data-step]');
  var MIN = Number(range.min), MAX = Number(range.max);
  var key = 'play-text-size-' + group.dataset.account;
  var size = Number(group.dataset.size);
  var known = Number(group.dataset.rendered); // heure serveur de la taille connue
  var pending = false, sending = false, timer = null;

  // ---------- Dernière taille connue sur cet appareil ----------
  function remember() {
    try {
      localStorage.setItem(key, JSON.stringify({ size: size, known: known, pending: pending }));
    } catch (e) { /* stockage refusé : le profil suffit tant qu'il y a du réseau */ }
  }
  try {
    var saved = JSON.parse(localStorage.getItem(key));
    if (saved && saved.size >= MIN && saved.size <= MAX && (saved.pending || saved.known >= known)) {
      size = saved.size;
      known = saved.known;
      pending = !!saved.pending;
    }
  } catch (e) { /* rien de lisible : taille de la page */ }

  // ---------- Affichage ----------
  // Sans les demi-hauteurs vides du début et de la fin, qui ne grandissent pas.
  function textHeight() {
    var last = sheet.lastElementChild;
    return last ? last.getBoundingClientRect().bottom - sheet.firstElementChild.getBoundingClientRect().top : 0;
  }
  // Un texte agrandi est plus haut : play.js défile d'autant plus vite, pour
  // que le morceau dure autant qu'à la taille normale.
  function apply() {
    var top = sheet.scrollTop;
    sheet.style.setProperty('--text-size', 1);
    var normal = textHeight();
    sheet.style.setProperty('--text-size', size / 100);
    window.playScrollFactor = normal > 0 ? textHeight() / normal : 1;
    sheet.scrollTop = top;
  }
  function show() {
    label.textContent = size + ' %';
    range.value = size;
    range.style.setProperty('--speed-fill', ((size - MIN) / (MAX - MIN) * 100).toFixed(3) + '%');
    Array.prototype.forEach.call(steps, function (b) {
      b.disabled = Number(b.dataset.step) < 0 ? size <= MIN : size >= MAX;
    });
  }
  function middle() { return sheet.getBoundingClientRect().top + sheet.clientHeight / 2; }
  // Ligne au milieu, gardée en place quand le texte change de taille.
  function middleLine() {
    var y = middle();
    for (var i = 0; i < sheet.children.length; i++) {
      var r = sheet.children[i].getBoundingClientRect();
      if (r.height && r.bottom > y) return { line: sheet.children[i], part: (y - r.top) / r.height };
    }
    return null;
  }
  function change(value) {
    value = Math.min(MAX, Math.max(MIN, value));
    if (value === size) return;
    var mark = sheet.scrollTop > 0 ? middleLine() : null;
    size = value;
    apply();
    show();
    if (mark) {
      var r = mark.line.getBoundingClientRect();
      sheet.scrollTop += r.top + mark.part * r.height - middle();
    }
    pending = true;
    remember();
    clearTimeout(timer);
    timer = setTimeout(send, 400); // plusieurs touchers de suite : un seul envoi
  }

  // ---------- Enregistrement dans le profil ----------
  function send() {
    clearTimeout(timer);
    timer = null;
    if (!pending || sending) return;
    sending = true;
    var sent = size;
    fetch('/profile/play-text-size', {
      method: 'POST', credentials: 'same-origin', keepalive: true,
      headers: { 'Accept': 'application/json' },
      body: new URLSearchParams({ csrf: group.dataset.csrf, size: sent })
    }).then(function (res) {
      // Connexion expirée : la redirection mène à une page HTML.
      return res.ok ? res.json() : null;
    }).then(function (data) {
      sending = false;
      if (!data || data.size !== sent) return; // renvoyé au prochain morceau
      known = data.time;
      pending = size !== sent;
      remember();
      if (pending) send();
    }).catch(function () { sending = false; });
  }
  window.addEventListener('online', send);
  window.addEventListener('pagehide', send);

  // ---------- Commandes ----------
  Array.prototype.forEach.call(steps, function (b) {
    b.addEventListener('click', function () { change(size + Number(b.dataset.step)); });
  });
  range.addEventListener('input', function () { change(Number(range.value)); });
  document.getElementById('text-size-reset').addEventListener('click', function () { change(100); });
  toggle.addEventListener('click', function () {
    var open = group.classList.toggle('open');
    toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
  });
  // La largeur change les retours à la ligne, donc la hauteur du texte.
  window.addEventListener('resize', apply);
  // Autre morceau du set ouvert dans la même page (play.js).
  window.addEventListener('play-song-change', apply);

  apply();
  show();
  remember();
  send();
})();
