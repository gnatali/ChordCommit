// Capo personnel en mode Jouer : liste des choix, enregistrée sans quitter la
// page tant que le réseau n'a pas répondu. L'en-tête est remplacé à chaque
// morceau du set (play.js) : tout s'écoute depuis la page entière.
(function () {
  'use strict';
  document.addEventListener('click', function (e) {
    var dialog = document.getElementById('capo-dialog');
    if (!dialog) return;
    if (e.target.closest('#capo-btn')) {
      dialog.showModal();
      var current = dialog.querySelector('[aria-current]');
      if (current) { current.scrollIntoView({ block: 'center' }); current.focus({ preventScroll: true }); }
    } else if (e.target === dialog || e.target.closest('#capo-close')) {
      dialog.close();
    }
  });
  document.addEventListener('submit', function (e) {
    if (!e.target.closest('#capo-dialog')) return;
    e.preventDefault();
    var form = e.target, error = document.getElementById('capo-error');
    if (form.getAttribute('aria-busy')) return;
    var body = new URLSearchParams(new FormData(form));
    body.set('capo', e.submitter.value);
    form.setAttribute('aria-busy', 'true');
    error.hidden = true;
    fetch(form.action, { method: 'POST', credentials: 'same-origin', body: body }).then(function (res) {
      // Session expirée : la redirection mène à la page de connexion.
      if (!res.ok || new URL(res.url).pathname === '/login') throw new Error('refus');
      location.reload();
    }).catch(function () {
      form.removeAttribute('aria-busy');
      error.textContent = 'Capo non enregistré : vérifiez le réseau, puis réessayez.';
      error.hidden = false;
      error.scrollIntoView({ block: 'nearest' });
    });
  });
})();
