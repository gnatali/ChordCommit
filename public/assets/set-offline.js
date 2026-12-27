/* Bouton « Préparer le set hors-ligne » : télécharge toutes les pages du set
 * dans le cache du service worker (public/sw.js), puis vérifie qu'elles y
 * sont vraiment. L'en-tête X-Preparation impose le réseau : une ancienne
 * copie n'est jamais annoncée comme fraîche. */
(function () {
  'use strict';
  var bloc = document.getElementById('set-offline');
  if (!bloc || !('serviceWorker' in navigator) || !window.caches) return;
  var btn = document.getElementById('set-offline-btn');
  var msg = document.getElementById('set-offline-msg');
  var set = JSON.parse(bloc.dataset.set);
  var CACHE = 'partitions-pages-' + set.compte;
  var total = set.morceaux.length;
  var enCours = false;
  bloc.hidden = false;

  function morceaux(n) { return n + ' ' + (n > 1 ? T('morceaux') : T('morceau')); }
  function copie(url) {
    return caches.match(new URL(url, location.href).href, { cacheName: CACHE, ignoreVary: true });
  }
  // Morceaux absents du cache, et date de la plus ancienne copie.
  async function etat() {
    var manquants = [], ancienne = null;
    async function presentes(urls) {
      var ok = true;
      for (var url of urls) {
        var r = await copie(url);
        if (!r) { ok = false; continue; }
        var date = Date.parse(r.headers.get('Date') || '');
        if (date && (ancienne === null || date < ancienne)) ancienne = date;
      }
      return ok;
    }
    var pages = await presentes(set.pages);
    for (var m of set.morceaux) if (!await presentes(m.urls)) manquants.push(m.titre);
    return { pret: pages && !manquants.length, manquants: manquants, ancienne: ancienne };
  }
  function quand(ms) {
    return ms === null ? '' : T(', copie du') + ' ' + new Date(ms).toLocaleString(document.documentElement.lang === 'en' ? 'en-GB' : 'fr-FR',
      { day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' });
  }

  async function telecharger(url) {
    var statut = 0;
    for (var essai = 0; essai < 2; essai++) {
      var arret = new AbortController();
      var minuterie = setTimeout(function () { arret.abort(); }, 30000);
      try {
        var res = await fetch(url, { headers: { 'X-Preparation': '1' }, signal: arret.signal });
        var html = await res.text();
        if (res.ok) return html;
        statut = res.status;
        if (statut === 401 || statut === 404 || statut === 507) break; // réessayer n'y changerait rien
      } catch (e) { statut = 0; } finally { clearTimeout(minuterie); }
    }
    var err = new Error('page non téléchargée');
    err.statut = statut;
    throw err;
  }
  // La page doit être pilotée par le service worker pour remplir son cache.
  async function attendrePilote() {
    if (navigator.serviceWorker.controller) return;
    await new Promise(function (ok, non) {
      setTimeout(non, 10000, new Error('service worker absent'));
      navigator.serviceWorker.addEventListener('controllerchange', ok, { once: true });
      if (navigator.serviceWorker.controller) ok();
    });
  }

  async function preparer() {
    if (enCours) return;
    enCours = true;
    btn.disabled = true;
    msg.textContent = T('Préparation…');
    try {
      await attendrePilote();
      // Demander au navigateur de ne pas purger ces copies ; sans attendre.
      if (navigator.storage && navigator.storage.persist) navigator.storage.persist().catch(function () {});
      var photos = new Set(), rates = [];
      async function page(url) {
        var html = await telecharger(url);
        new DOMParser().parseFromString(html, 'text/html')
          .querySelectorAll('img[src^="/members/"]')
          .forEach(function (img) { photos.add(img.getAttribute('src')); });
      }
      for (var p of set.pages) await page(p);
      for (var i = 0; i < total; i++) {
        msg.textContent = T('Préparation : %s sur %s…', i + 1, total);
        try {
          for (var u of set.morceaux[i].urls) await page(u);
        } catch (e) {
          if (e.statut === 401 || e.statut === 507) throw e;
          rates.push(set.morceaux[i].titre);
        }
      }
      // Une photo manquante ne gêne pas le concert.
      for (var photo of photos) await telecharger(photo).catch(function () {});
      var fin = await etat();
      if (rates.length || !fin.pret) {
        var liste = rates.length ? rates : fin.manquants;
        msg.textContent = T('Set incomplet, à refaire avec un meilleur réseau.')
          + (liste.length ? ' ' + T('Non mis à jour : %s.', liste.join(', ')) : '');
      } else {
        msg.textContent = T('Set prêt hors-ligne : %s.', morceaux(total) + quand(fin.ancienne));
      }
    } catch (e) {
      msg.textContent = e.statut === 401 ? T('Session expirée : reconnectez-vous, puis relancez la préparation.')
        : e.statut === 507 ? T('Impossible d’enregistrer les pages : l’espace de stockage du navigateur est peut-être plein.')
          : T('Préparation impossible : vérifiez le réseau, puis réessayez.');
    } finally {
      enCours = false;
      btn.disabled = false;
    }
  }
  btn.addEventListener('click', preparer);

  etat().then(function (e) {
    if (enCours) return;
    if (e.pret) msg.textContent = T('Déjà prêt hors-ligne%s. À relancer si le set a changé.', quand(e.ancienne));
    else if (e.manquants.length < total) msg.textContent = T('Pas encore prêt : %s à télécharger.', morceaux(e.manquants.length));
  }).catch(function () {});
})();
