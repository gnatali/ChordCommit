// Taille du texte des partitions en mode Jouer : boutons et curseur. Chargé
// après play-setting.js, qui l'enregistre dans le profil, et avant play.js.
(function () {
  'use strict';
  var sheet = document.getElementById('sheet');
  var text = document.getElementById('sheet-text');
  var controls = document.getElementById('play-controls');
  var group = document.getElementById('text-size');
  if (!sheet || !controls || !group) return;
  var toggle = document.getElementById('text-size-btn');
  var range = document.getElementById('text-size-range');
  var label = document.getElementById('text-size-label');
  var steps = group.querySelectorAll('[data-step]');
  var MIN = Number(range.min), MAX = Number(range.max);
  var setting = window.playSetting('play-text-size', 'size', Number(group.dataset.size),
    function (v) { return v >= MIN && v <= MAX; });
  var size = setting.get();

  // ---------- Affichage ----------
  // Sans les demi-hauteurs vides du début et de la fin, qui ne grandissent pas.
  function textHeight() {
    // Accords ou annotations masqués : la première ligne peut ne pas être affichée.
    var lines = Array.prototype.filter.call(text.children, function (l) { return l.getClientRects().length; });
    return lines.length ? lines[lines.length - 1].getBoundingClientRect().bottom - lines[0].getBoundingClientRect().top : 0;
  }
  // Un texte agrandi est plus haut : play.js défile d'autant plus vite, pour
  // que le morceau dure autant qu'à la taille normale.
  function apply() {
    var top = sheet.scrollTop;
    sheet.style.setProperty('--text-size', 1);
    if (window.placeAnnotations) window.placeAnnotations(); // leur hauteur suit la taille du texte
    var normal = textHeight();
    sheet.style.setProperty('--text-size', size / 100);
    if (window.placeAnnotations) window.placeAnnotations();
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
    for (var i = 0; i < text.children.length; i++) {
      var r = text.children[i].getBoundingClientRect();
      if (r.height && r.bottom > y) return { line: text.children[i], part: (y - r.top) / r.height };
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
    setting.set(size);
  }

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
})();
