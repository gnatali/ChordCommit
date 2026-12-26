// Capo et instrument personnels en mode Jouer : listes de choix, enregistrées
// sans quitter la page tant que le réseau n'a pas répondu. L'en-tête est
// remplacé à chaque morceau du set (play.js) : tout s'écoute depuis la page entière.
(function () {
  'use strict';
  document.addEventListener('click', function (e) {
    var button = e.target.closest('[data-choice]');
    if (button) {
      var dialog = document.getElementById(button.dataset.choice);
      dialog.showModal();
      var current = dialog.querySelector('[aria-current]');
      if (current) { current.scrollIntoView({ block: 'center' }); current.focus({ preventScroll: true }); }
    } else if (e.target.matches('.play-choice') || e.target.closest('.choice-close')) {
      e.target.closest('.play-choice').close();
    }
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
