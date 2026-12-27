// Menu de l'en-tête du mode Jouer (play_menu.php) : ouverture, page du capo, et
// choix du capo ou de l'instrument, enregistrés sans quitter la page tant que le
// réseau n'a pas répondu. L'en-tête est remplacé à chaque morceau du set
// (play.js) : tout s'écoute depuis la page entière.
(function () {
  'use strict';
  function el(id) { return document.getElementById(id); }
  function isOpen() { return el('play-menu') && !el('play-menu').hidden; }
  function showCapo(on) {
    el('menu-main').hidden = on;
    el('menu-capo').hidden = !on;
  }
  function open(on) {
    el('play-menu').hidden = !on;
    el('menu-btn').setAttribute('aria-expanded', on ? 'true' : 'false');
    showCapo(false);
  }
  // Toucher ailleurs ferme le menu ; sur la partition, sans rien faire d'autre.
  document.addEventListener('click', function (e) {
    if (!isOpen() || e.target.closest('#play-menu, #menu-btn')) return;
    open(false);
    if (e.target.closest('#sheet')) {
      e.preventDefault();
      e.stopPropagation();
    }
  }, true);
  document.addEventListener('click', function (e) {
    if (e.target.closest('#menu-btn')) open(!isOpen());
    else if (e.target.closest('#capo-btn')) {
      showCapo(true);
      var current = el('menu-capo').querySelector('[aria-current]');
      current.scrollIntoView({ block: 'nearest' });
      current.focus({ preventScroll: true });
    } else if (e.target.closest('#menu-back')) {
      showCapo(false);
      el('capo-btn').focus();
    }
  });
  document.addEventListener('keydown', function (e) {
    if (e.key !== 'Escape' || !isOpen()) return;
    open(false);
    el('menu-btn').focus();
  });
  document.addEventListener('submit', function (e) {
    if (!e.target.closest('.play-choice')) return;
    e.preventDefault();
    var form = e.target, error = form.querySelector('[role="alert"]');
    if (form.getAttribute('aria-busy')) return;
    var body = new URLSearchParams(new FormData(form));
    body.set(e.submitter.name, e.submitter.value);
    form.setAttribute('aria-busy', 'true');
    error.hidden = true;
    fetch(form.action, { method: 'POST', credentials: 'same-origin', body: body }).then(function (res) {
      // Session expirée : la redirection mène à la page de connexion.
      if (!res.ok || new URL(res.url).pathname === '/login') throw new Error('refus');
      location.reload();
    }).catch(function () {
      form.removeAttribute('aria-busy');
      error.textContent = form.dataset.error;
      error.hidden = false;
      error.scrollIntoView({ block: 'nearest' });
    });
  });
})();
