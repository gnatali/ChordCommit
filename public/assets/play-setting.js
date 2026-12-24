// Réglage du mode Jouer enregistré dans le profil (taille du texte, mode de
// défilement). Chargé avant play-text-size.js et play.js.
//
// La page porte le réglage du profil au moment où le serveur l'a produite
// (data-rendered). Une page gardée hors-ligne peut donc être en retard : la
// dernière valeur connue de l'appareil est gardée à côté, avec son heure côté
// serveur, et la plus récente des deux s'applique. Un réglage fait sans réseau
// reste marqué « pending » et repart à la prochaine occasion.
//
// name : clé sur l'appareil et adresse /profile/<name> ; field : nom de la
// valeur, envoyée et rendue par le serveur ; value : valeur portée par la page ;
// valid : reconnaît une valeur relue sur l'appareil.
window.playSetting = function (name, field, value, valid) {
  'use strict';
  var page = document.getElementById('play-controls').dataset;
  var key = name + '-' + page.account;
  var known = Number(page.rendered); // heure serveur de la valeur connue
  var pending = false, sending = false, timer = null;

  function remember() {
    var state = { known: known, pending: pending };
    state[field] = value;
    try { localStorage.setItem(key, JSON.stringify(state)); }
    catch (e) { /* stockage refusé : le profil suffit tant qu'il y a du réseau */ }
  }
  function send() {
    clearTimeout(timer);
    timer = null;
    if (!pending || sending) return;
    sending = true;
    var sent = value;
    var body = new URLSearchParams({ csrf: page.csrf });
    body.set(field, sent);
    fetch('/profile/' + name, {
      method: 'POST', credentials: 'same-origin', keepalive: true,
      headers: { 'Accept': 'application/json' }, body: body
    }).then(function (res) {
      // Connexion expirée : la redirection mène à une page HTML.
      return res.ok ? res.json() : null;
    }).then(function (data) {
      sending = false;
      if (!data || data[field] !== sent) return; // renvoyé au prochain morceau
      known = data.time;
      pending = value !== sent;
      remember();
      if (pending) send();
    }).catch(function () { sending = false; });
  }

  try {
    var saved = JSON.parse(localStorage.getItem(key));
    if (saved && valid(saved[field]) && (saved.pending || saved.known >= known)) {
      value = saved[field];
      known = saved.known;
      pending = !!saved.pending;
    }
  } catch (e) { /* rien de lisible : valeur de la page */ }
  remember();
  send();
  window.addEventListener('online', send);
  window.addEventListener('pagehide', send);

  return {
    get: function () { return value; },
    set: function (v) {
      value = v;
      pending = true;
      remember();
      clearTimeout(timer);
      timer = setTimeout(send, 400); // plusieurs touchers de suite : un seul envoi
    }
  };
};
