/* Composition d'un set par glisser-déposer (v62) : ordre des morceaux et,
   sur grand écran, ajout depuis le répertoire.
   Événements pointeur : même code pour la souris, le doigt et le stylet ;
   flèches haut et bas sur la poignée au clavier. Chaque déplacement est
   enregistré aussitôt et peut être annulé. Le serveur refuse l'ordre si le
   set a changé ailleurs. Sans JavaScript, les flèches ↑ ↓ restent. */
(function () {
  'use strict';
  var config = document.getElementById('set-order');
  var listes = Array.prototype.slice.call(document.querySelectorAll('ol.setlist[data-part]'));
  if (!config || !listes.length) return;

  var revision = Number(config.dataset.revision);
  // Pour « Annuler » : { ordre } avant un déplacement, { ajout } d'un morceau.
  // Toujours défait dans l'ordre inverse : un ordre gardé reste valable.
  var historique = [];
  var aEnregistrer = false, envoi = null, bloque = false;
  var glisse = null;     // déplacement en cours

  // ---------- Bandeau d'état ----------
  var bandeau = document.createElement('div');
  bandeau.className = 'set-order-bar';
  bandeau.hidden = true;
  var message = document.createElement('span');
  message.setAttribute('role', 'status');
  var bouton = document.createElement('button');
  bouton.type = 'button';
  bandeau.append(message, bouton);
  document.body.appendChild(bandeau);
  var action = null;
  bouton.addEventListener('click', function () { if (action) action(); });

  function afficher(texte, libelle, faire, erreur) {
    bandeau.hidden = false;
    document.body.classList.add('set-order-shown');
    bandeau.classList.toggle('erreur', !!erreur);
    message.textContent = texte;
    bouton.hidden = !faire;
    bouton.textContent = libelle || '';
    action = faire || null;
  }
  function afficherEtat(texte) {
    if (historique.length) afficher(texte, T('Annuler'), annuler);
    else afficher(texte);
  }

  // ---------- Ordre ----------
  function morceaux(liste) {
    return Array.prototype.slice.call(liste.querySelectorAll('li[data-item]'));
  }
  function lireOrdre() {
    return listes.map(function (liste) {
      return { id: Number(liste.dataset.part),
        items: morceaux(liste).map(function (li) { return Number(li.dataset.item); }) };
    });
  }
  function placer(li, liste, rang) {
    liste.insertBefore(li, morceaux(liste).filter(function (x) { return x !== li; })[rang]
      || liste.querySelector('.set-empty'));
  }
  function numeroter() {
    listes.forEach(function (liste) {
      morceaux(liste).forEach(function (li, i) { li.querySelector('.pos').textContent = i + 1; });
    });
  }
  function deplacer(li, liste, rang) {
    var avant = lireOrdre();
    placer(li, liste, rang);
    if (JSON.stringify(avant) === JSON.stringify(lireOrdre())) return;
    historique.push({ ordre: avant });
    numeroter();
    enregistrer(T('« %s » : %s, position %s', li.dataset.title, liste.dataset.label,
      morceaux(liste).indexOf(li) + 1));
  }
  function annuler() {
    if (bloque || glisse || enFile || !historique.length) return;
    var derniere = historique.pop();
    if (derniere.ajout) { aLaSuite(function () { return retirer(derniere); }); return; }
    var parId = {};
    listes.forEach(function (liste) {
      morceaux(liste).forEach(function (li) { parId[li.dataset.item] = li; });
    });
    derniere.ordre.forEach(function (partie, n) {
      // Un morceau retiré entre-temps (ajout annulé) n'est plus à placer.
      partie.items.filter(function (id) { return parId[id]; })
        .forEach(function (id, rang) { placer(parId[id], listes[n], rang); });
    });
    numeroter();
    enregistrer(T('Déplacement annulé'));
  }

  // ---------- Enregistrement : un envoi à la fois, toujours le dernier ordre ----------
  var texteFait = '';
  function enregistrer(texte) {
    texteFait = texte;
    aEnregistrer = true;
    afficherEtat(texte + '…');
    return vider();
  }
  function vider() {
    if (!envoi) envoi = envoyer().finally(function () { envoi = null; });
    return envoi;
  }
  async function envoyer() {
    while (aEnregistrer && !bloque) {
      aEnregistrer = false;
      var reponse, donnees;
      try {
        reponse = await fetch(config.dataset.url + '/order', {
          method: 'POST', credentials: 'same-origin',
          headers: { 'Accept': 'application/json', 'Content-Type': 'application/json' },
          body: JSON.stringify({ csrf: config.dataset.csrf, revision: revision, parts: lireOrdre() })
        });
      } catch (e) {
        aEnregistrer = true;
        afficher(T('Pas de réseau : l’ordre n’est pas encore enregistré.'), T('Réessayer'), vider, true);
        return;
      }
      // Connexion expirée : la redirection mène à une page HTML.
      donnees = await reponse.json().catch(function () { return {}; });
      if (reponse.ok && donnees.revision) {
        rafraichir(donnees);
        if (!aEnregistrer) afficherEtat(texteFait + T(' · enregistré'));
      } else if (reponse.status >= 500) {
        aEnregistrer = true;
        afficher(T('Le serveur n’a pas répondu : l’ordre n’est pas enregistré.'), T('Réessayer'), vider, true);
        return;
      } else {
        refuser(reponse, donnees, T('Votre dernier déplacement n’est pas enregistré.'));
      }
    }
  }

  function rafraichir(donnees) {
    revision = donnees.revision;
    document.getElementById('set-summary').textContent = donnees.infos;
    Object.keys(donnees.durations).forEach(function (id) {
      var duree = document.querySelector('[data-duration="' + id + '"]');
      if (duree) duree.textContent = donnees.durations[id];
    });
    Object.keys(donnees.confirms).forEach(function (id) {
      var form = document.querySelector('[data-part-delete="' + id + '"]');
      if (form) form.dataset.confirm = donnees.confirms[id];
    });
  }
  // Refus définitif : la page ne correspond plus au set, il faut recharger.
  function refuser(reponse, donnees, perdu) {
    bloque = true;
    aEnregistrer = false;
    arreter(false);
    document.body.classList.add('set-order-blocked');
    afficher((donnees.error || (reponse.status === 403 ? T('Ce set est figé ou non modifiable.')
      : reponse.status === 404 ? T('Morceau ou set introuvable.') : T('Connexion expirée.'))) + ' ' + perdu,
      T('Recharger la page'), function () { location.reload(); }, true);
  }
  // Attend la fin de tous les envois ; faux si quelque chose n'a pas pu partir.
  async function toutEnvoyer() {
    while (!bloque && (envoi || aEnregistrer)) {
      await vider();
      if (aEnregistrer && !envoi) return false;
    }
    return !bloque;
  }

  // ---------- Ajouter et retirer sans recharger ----------
  // L'un après l'autre, dans l'ordre des gestes : chacun a besoin de la
  // révision laissée par le précédent.
  var file = Promise.resolve(), enFile = 0;
  function aLaSuite(travail) {
    enFile++;
    // Une erreur ne doit pas retenir les gestes suivants.
    file = file.then(travail).catch(function (e) { console.error(e); })
      .finally(function () { enFile--; });
    return file;
  }
  async function modifier(chemin, champs, perdu) {
    if (!await toutEnvoyer()) return null;
    var fini, resultat = null;
    envoi = new Promise(function (ok) { fini = ok; });
    try {
      var reponse = await fetch(config.dataset.url + chemin, {
        method: 'POST', credentials: 'same-origin',
        headers: { 'Accept': 'application/json', 'X-Requested-With': 'fetch' },
        body: new URLSearchParams(Object.assign({ csrf: config.dataset.csrf, revision: revision }, champs))
      });
      var donnees = await reponse.json().catch(function () { return {}; });
      if (reponse.ok && donnees.revision) {
        rafraichir(donnees);
        resultat = donnees;
      } else if (reponse.status >= 500) {
        afficher(T('Le serveur n’a pas répondu.') + ' ' + perdu, null, null, true);
      } else {
        refuser(reponse, donnees, perdu);
      }
    } catch (e) {
      afficher(T('Pas de réseau.') + ' ' + perdu, null, null, true);
    }
    envoi = null;
    fini();
    return resultat;
  }
  function ajouter(chanson, liste, rang) {
    return aLaSuite(function () { return ajouterUn(chanson, liste, rang); });
  }
  async function ajouterUn(chanson, liste, rang) {
    afficher(T('« %s » : ajout…', chanson.titre));
    var donnees = await modifier('/items', { song_uuid: chanson.uuid, part_id: liste.dataset.part },
      T('« %s » n’est pas ajouté.', chanson.titre));
    if (!donnees) return;
    var modele = document.createElement('template');
    modele.innerHTML = donnees.html;
    var li = modele.content.firstElementChild;
    equiper(li);
    var fin = morceaux(liste).length;
    placer(li, liste, rang);
    historique.push({ ajout: li, titre: chanson.titre });
    numeroter();
    marquer();
    var texte = T('« %s » ajouté : %s, position %s', chanson.titre, liste.dataset.label, morceaux(liste).indexOf(li) + 1);
    // Ajouté en fin de partie par le serveur ; ailleurs, l'ordre suit.
    if (rang < fin || aEnregistrer) enregistrer(texte);
    else afficherEtat(texte + T(' · enregistré'));
  }
  async function retirer(entree) {
    afficher(T('Annulation…'));
    var donnees = await modifier('/items/' + entree.ajout.dataset.item + '/remove', {},
      T('« %s » est toujours dans le set.', entree.titre));
    if (!donnees) {
      historique.push(entree);
      return;
    }
    entree.ajout.remove();
    numeroter();
    marquer();
    if (aEnregistrer) enregistrer(T('Ajout annulé'));
    else afficherEtat(T('Ajout annulé') + T(' · enregistré'));
  }

  // Un formulaire ou un lien quitte la page : les changements partent d'abord.
  function attendre(evenement, suite) {
    if (bloque || (!aEnregistrer && !envoi && !enFile)) return;
    evenement.preventDefault();
    evenement.stopImmediatePropagation();
    (async function () {
      while (enFile) await file;
      if (await toutEnvoyer()) suite();
    })();
  }
  document.addEventListener('submit', function (e) {
    var form = e.target, par = e.submitter;
    attendre(e, function () { form.requestSubmit(par); });
  }, true);
  document.addEventListener('click', function (e) {
    var lien = e.target.closest('a[href]');
    if (!lien || e.button || e.ctrlKey || e.metaKey || e.shiftKey || e.altKey || lien.target) return;
    attendre(e, function () { location.href = lien.href; });
  }, true);
  window.addEventListener('beforeunload', function (e) {
    if (aEnregistrer || envoi || enFile) e.preventDefault();
  });

  // ---------- Glisser ----------
  function commencer() {
    glisse.actif = true;
    document.body.classList.add('set-dragging');
    glisse.source.classList.add('set-moving');
    glisse.fantome = document.createElement('div');
    glisse.fantome.className = 'set-ghost';
    glisse.fantome.textContent = glisse.titre;
    document.body.appendChild(glisse.fantome);
    glisse.barre = document.createElement('li');
    glisse.barre.className = 'set-drop-bar';
    glisse.barre.setAttribute('aria-hidden', 'true');
    requestAnimationFrame(defiler);
  }
  function defiler() {
    if (!glisse || !glisse.actif) return;
    // Barre collée en haut de l'écran : menu, ou barre de titre sur téléphone.
    var haut = 40 + Math.max.apply(null, [].map.call(document.querySelectorAll('nav.hors-app, #barre'),
      function (b) { return b.getBoundingClientRect().bottom; }).concat(0));
    var bas = window.innerHeight - 90, pas = 0;
    if (glisse.y < haut) pas = -(haut - glisse.y) / 6;
    else if (glisse.y > bas) pas = (glisse.y - bas) / 6;
    if (pas) { window.scrollBy(0, pas); viser(); }
    requestAnimationFrame(defiler);
  }
  // Partie la plus proche en hauteur : même une partie vide se vise facilement.
  function viser() {
    var y = glisse.y, proche = null, ecart = Infinity;
    glisse.fantome.style.left = Math.max(0, Math.min(glisse.x + 14, window.innerWidth - glisse.fantome.offsetWidth - 8)) + 'px';
    glisse.fantome.style.top = (y - 22) + 'px';
    // Venu du répertoire et encore au-dessus de lui : pas de dépôt.
    if (glisse.chanson && glisse.x < listes[0].getBoundingClientRect().left - 12) {
      glisse.liste = null;
      glisse.barre.remove();
      return;
    }
    listes.forEach(function (liste) {
      var r = liste.getBoundingClientRect();
      var d = y < r.top ? r.top - y : (y > r.bottom ? y - r.bottom : 0);
      if (d < ecart) { ecart = d; proche = liste; }
    });
    var autres = morceaux(proche).filter(function (li) { return li !== glisse.li; });
    var rang = autres.findIndex(function (li) {
      var r = li.getBoundingClientRect();
      return y < r.top + r.height / 2;
    });
    if (rang < 0) rang = autres.length;
    glisse.liste = proche;
    glisse.rang = rang;
    proche.insertBefore(glisse.barre, autres[rang] || proche.querySelector('.set-empty'));
  }
  function arreter(deposer) {
    if (!glisse) return;
    var g = glisse;
    glisse = null;
    if (!g.actif) return;
    document.body.classList.remove('set-dragging');
    g.source.classList.remove('set-moving');
    g.fantome.remove();
    g.barre.remove();
    if (!deposer || !g.liste) return;
    if (g.chanson) ajouter(g.chanson, g.liste, g.rang);
    else deplacer(g.li, g.liste, g.rang);
  }

  document.addEventListener('pointermove', function (e) {
    if (!glisse || e.pointerId !== glisse.pointeur) return;
    glisse.x = e.clientX;
    glisse.y = e.clientY;
    if (!glisse.actif) {
      if (Math.hypot(e.clientX - glisse.x0, e.clientY - glisse.y0) < 5) return;
      commencer();
    }
    viser();
  });
  document.addEventListener('pointerup', function (e) {
    if (glisse && e.pointerId === glisse.pointeur) arreter(true);
  });
  document.addEventListener('pointercancel', function (e) {
    if (glisse && e.pointerId === glisse.pointeur) arreter(false);
  });
  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') arreter(false);
    else if ((e.ctrlKey || e.metaKey) && !e.shiftKey && e.key.toLowerCase() === 'z'
        && !/^(INPUT|TEXTAREA|SELECT)$/.test(e.target.tagName) && historique.length) {
      e.preventDefault();
      annuler();
    }
  });

  // ---------- Poignées ----------
  function auClavier(e, li) {
    if (e.key !== 'ArrowUp' && e.key !== 'ArrowDown') return;
    e.preventDefault();
    if (bloque || glisse) return;
    var liste = li.closest('ol'), n = listes.indexOf(liste);
    var rang = morceaux(liste).indexOf(li) + (e.key === 'ArrowUp' ? -1 : 1);
    if (rang < 0) {
      if (!n) return;
      liste = listes[n - 1];
      rang = morceaux(liste).length;
    } else if (rang >= morceaux(liste).length) {
      if (n === listes.length - 1) return;
      liste = listes[n + 1];
      rang = 0;
    }
    deplacer(li, liste, rang);
    li.querySelector('.set-grip').focus();
  }
  var POINTS = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M9 5h.01M15 5h.01M9 12h.01M15 12h.01M9 19h.01M15 19h.01"/></svg>';
  function saisir(e, quoi) {
    if (e.button || bloque || glisse) return;
    e.preventDefault();
    glisse = Object.assign({ pointeur: e.pointerId, x0: e.clientX, y0: e.clientY,
      x: e.clientX, y: e.clientY, actif: false }, quoi);
  }
  function equiper(li) {
    var poignee = document.createElement('button');
    poignee.type = 'button';
    poignee.className = 'set-grip';
    poignee.setAttribute('aria-label', T('Déplacer %s : glisser, ou flèches haut et bas', li.dataset.title));
    poignee.innerHTML = POINTS;
    poignee.addEventListener('pointerdown', function (e) {
      saisir(e, { li: li, source: li, titre: li.dataset.title });
      poignee.focus({ preventScroll: true });
    });
    poignee.addEventListener('contextmenu', function (e) { e.preventDefault(); });
    poignee.addEventListener('keydown', function (e) { auClavier(e, li); });
    li.insertBefore(poignee, li.firstChild);
  }
  listes.forEach(function (liste) { morceaux(liste).forEach(equiper); });
  document.body.classList.add('set-order-on');

  // ---------- Répertoire latéral ----------
  // Construit depuis la liste du formulaire d'ajout, qu'il remplace sur grand
  // écran (voir style.css) : mêmes partitions, mêmes droits.
  var panneau = document.getElementById('set-songs');
  var chansons = [];
  // Signale les morceaux déjà dans le set.
  function marquer() {
    var presents = {};
    listes.forEach(function (liste) {
      morceaux(liste).forEach(function (li) { presents[li.dataset.song] = true; });
    });
    chansons.forEach(function (c) { c.present.hidden = !presents[c.uuid]; });
  }
  (function construire() {
    var source = document.querySelector('.set-add-song-form');
    var cibles = listes.filter(function (l) { return l.dataset.part !== '0'; });
    if (!panneau || !source || !cibles.length || !window.SetSongPicker) return;
    panneau.innerHTML = '<h2>' + T('Répertoire') + '</h2>'
      + '<input type="search" placeholder="' + T('Titre ou auteur…') + '" autocomplete="off" aria-label="' + T('Rechercher dans le répertoire') + '">'
      + '<label>' + T('Le bouton + ajoute à') + ' <select></select></label>'
      + '<p class="muted" role="status"></p><ul></ul>';
    var recherche = panneau.querySelector('input'), choix = panneau.querySelector('select');
    var compte = panneau.querySelector('p'), ul = panneau.querySelector('ul');
    cibles.forEach(function (liste) { choix.add(new Option(liste.dataset.label, liste.dataset.part)); });
    source.querySelectorAll('[name=song_uuid] option').forEach(function (option) {
      if (!option.value) return;
      var texte = option.textContent.trim();
      var c = { uuid: option.value, titre: option.dataset.title, search: SetSongPicker.normalizeText(texte) };
      var li = c.li = document.createElement('li');
      var poignee = document.createElement('span');
      poignee.className = 'set-grip';
      poignee.innerHTML = POINTS;
      var nom = document.createElement('span');
      nom.className = 't';
      var auteur = document.createElement('small');
      auteur.textContent = texte.slice(c.titre.trim().length).replace(/^[\s—]+/, '');
      nom.append(c.titre, auteur);
      c.present = document.createElement('span');
      c.present.className = 'badge';
      c.present.textContent = T('dans le set');
      var plus = document.createElement('button');
      plus.type = 'button';
      plus.className = 'play-icon-btn';
      plus.textContent = '+';
      plus.setAttribute('aria-label', T('Ajouter %s', c.titre));
      plus.addEventListener('click', function () {
        if (bloque) return;
        var liste = cibles[choix.selectedIndex];
        ajouter(c, liste, Infinity);
      });
      // À la souris, toute la ligne se glisse ; au doigt, la poignée seule,
      // pour que la liste défile.
      li.addEventListener('pointerdown', function (e) {
        if (e.target.closest('button')) return;
        if (e.pointerType !== 'mouse' && !e.target.closest('.set-grip')) return;
        saisir(e, { chanson: c, source: li, titre: c.titre });
      });
      li.append(poignee, nom, c.present, plus);
      ul.appendChild(li);
      chansons.push(c);
    });
    function filtrer() {
      var vus = SetSongPicker.filterSongs(chansons, recherche.value);
      chansons.forEach(function (c) { c.li.hidden = vus.indexOf(c) === -1; });
      compte.textContent = vus.length ? vus.length + ' ' + (vus.length > 1 ? T('partitions') : T('partition')) : T('Aucune partition trouvée.');
    }
    recherche.addEventListener('input', filtrer);
    filtrer();
    marquer();
    panneau.hidden = false;
    document.body.classList.add('set-songs-on');
  })();
})();
