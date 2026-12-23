/* Impression d'un set (v60) : choix de la présentation et des éléments,
   gardé dans ce navigateur. L'affiche et chaque page de scène tiennent sur
   une feuille A4 : la taille des caractères descend jusqu'à ce qu'elles y
   entrent. Le conducteur se poursuit sur plusieurs pages. */
(function () {
  'use strict';
  var form = document.getElementById('set-print-form');
  var pages = document.querySelector('.print-pages');
  if (!form || !pages) return;
  var CLE = 'set-print', MM = 96 / 25.4;
  // Hauteur utile d'une feuille (297 mm moins les marges), avec une réserve
  // pour les écarts d'arrondi entre l'écran et l'imprimante.
  var HAUTEUR = (297 - 24 - 6) * MM;
  var choix = { format: 'affiche', options: {} };
  try {
    var lu = JSON.parse(localStorage.getItem(CLE));
    if (lu && lu.options) choix = lu;
  } catch (e) { /* stockage illisible ou interdit : choix par défaut */ }

  function groupe(format) { return form.querySelector('fieldset[data-format="' + format + '"]'); }
  form.querySelectorAll('fieldset').forEach(function (g) {
    var garde = choix.options[g.dataset.format] || {};
    g.querySelectorAll('input').forEach(function (c) { if (c.value in garde) c.checked = garde[c.value]; });
  });
  var radio = form.querySelector('[name=format][value="' + CSS.escape(choix.format) + '"]');
  if (radio) radio.checked = true;

  function ajuster(feuille) {
    var zone = feuille.querySelector('.fit');
    var marge = parseFloat(getComputedStyle(feuille).paddingTop);
    function depasse() {
      return zone.getBoundingClientRect().bottom - feuille.getBoundingClientRect().top - marge > HAUTEUR;
    }
    var taille = Number(feuille.dataset.max);
    zone.style.fontSize = taille + 'px';
    while (taille > 7 && depasse()) zone.style.fontSize = (taille -= 0.5) + 'px';
  }
  function echelle() {
    var cadre = pages.parentNode, style = getComputedStyle(cadre);
    var place = cadre.clientWidth - parseFloat(style.paddingLeft) - parseFloat(style.paddingRight);
    pages.style.zoom = Math.min(1, place / (210 * MM));
  }
  function appliquer() {
    var format = form.elements.format.value, coches = {};
    form.querySelectorAll('fieldset').forEach(function (g) { g.hidden = g.dataset.format !== format; });
    groupe(format).querySelectorAll('input').forEach(function (c) { coches[c.value] = c.checked; });
    var visibles = [];
    pages.querySelectorAll('.sheet-a4').forEach(function (f) {
      f.hidden = f.dataset.format !== format;
      f.classList.remove('derniere');
      if (!f.hidden) visibles.push(f);
    });
    if (visibles.length) visibles[visibles.length - 1].classList.add('derniere');
    pages.querySelectorAll('[data-opt]').forEach(function (el) { el.hidden = !coches[el.dataset.opt]; });
    pages.classList.toggle('gris', !!coches.gris);
    pages.querySelector('.affiche .fit').classList.toggle('deux', !!coches.colonnes);
    pages.style.zoom = 1; // les mesures se font à l'échelle du papier
    if (format !== 'conducteur') visibles.forEach(ajuster);
    echelle();
    choix.format = format;
    choix.options[format] = Object.assign(choix.options[format] || {}, coches);
  }
  form.addEventListener('change', function () {
    appliquer();
    try { localStorage.setItem(CLE, JSON.stringify(choix)); } catch (e) { /* choix non gardé */ }
  });
  form.addEventListener('submit', function (e) { e.preventDefault(); window.print(); });
  window.addEventListener('resize', echelle);
  appliquer();
})();
