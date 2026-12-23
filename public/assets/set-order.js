/* Ordre des morceaux d'un set par glisser-déposer (v59).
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
  var historique = [];   // ordres précédents, pour « Annuler »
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
    if (historique.length) afficher(texte, 'Annuler', annuler);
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
    historique.push(avant);
    numeroter();
    enregistrer('« ' + li.dataset.title + ' » : ' + liste.dataset.label + ', position '
      + (morceaux(liste).indexOf(li) + 1));
  }
  function annuler() {
    if (bloque || glisse || !historique.length) return;
    var parId = {};
    listes.forEach(function (liste) {
      morceaux(liste).forEach(function (li) { parId[li.dataset.item] = li; });
    });
    historique.pop().forEach(function (partie, n) {
      partie.items.forEach(function (id, rang) { placer(parId[id], listes[n], rang); });
    });
    numeroter();
    enregistrer('Déplacement annulé');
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
        reponse = await fetch(config.dataset.url, {
          method: 'POST', credentials: 'same-origin',
          headers: { 'Accept': 'application/json', 'Content-Type': 'application/json' },
          body: JSON.stringify({ csrf: config.dataset.csrf, revision: revision, parts: lireOrdre() })
        });
      } catch (e) {
        aEnregistrer = true;
        afficher('Pas de réseau : l’ordre n’est pas encore enregistré.', 'Réessayer', vider, true);
        return;
      }
      // Connexion expirée : la redirection mène à une page HTML.
      donnees = await reponse.json().catch(function () { return {}; });
      if (reponse.ok && donnees.revision) {
        revision = donnees.revision;
        Object.keys(donnees.durations).forEach(function (id) {
          var duree = document.querySelector('[data-duration="' + id + '"]');
          if (duree) duree.textContent = donnees.durations[id];
        });
        if (!aEnregistrer) afficherEtat(texteFait + ' · enregistré');
      } else if (reponse.status >= 500) {
        aEnregistrer = true;
        afficher('Le serveur n’a pas répondu : l’ordre n’est pas enregistré.', 'Réessayer', vider, true);
        return;
      } else {
        bloque = true;
        aEnregistrer = false;
        arreter(false);
        document.body.classList.add('set-order-blocked');
        afficher((donnees.error || 'Connexion expirée.') + ' Votre dernier déplacement n’est pas enregistré.',
          'Recharger la page', function () { location.reload(); }, true);
      }
    }
  }

  // Un formulaire ou un lien quitte la page : l'ordre part d'abord.
  function attendre(evenement, suite) {
    if (bloque || (!aEnregistrer && !envoi)) return;
    evenement.preventDefault();
    evenement.stopImmediatePropagation();
    vider().then(function () { if (!aEnregistrer && !bloque) suite(); });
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
    if (aEnregistrer || envoi) e.preventDefault();
  });

  // ---------- Glisser ----------
  function commencer() {
    glisse.actif = true;
    document.body.classList.add('set-dragging');
    glisse.li.classList.add('set-moving');
    glisse.fantome = document.createElement('div');
    glisse.fantome.className = 'set-ghost';
    glisse.fantome.textContent = glisse.li.dataset.title;
    document.body.appendChild(glisse.fantome);
    glisse.barre = document.createElement('li');
    glisse.barre.className = 'set-drop-bar';
    glisse.barre.setAttribute('aria-hidden', 'true');
    requestAnimationFrame(defiler);
  }
  function defiler() {
    if (!glisse || !glisse.actif) return;
    var nav = document.querySelector('nav'); // reste collé en haut de l'écran
    var haut = (nav ? nav.getBoundingClientRect().bottom : 0) + 40;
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
    g.li.classList.remove('set-moving');
    g.fantome.remove();
    g.barre.remove();
    if (deposer && g.liste) deplacer(g.li, g.liste, g.rang);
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
  listes.forEach(function (liste) {
    morceaux(liste).forEach(function (li) {
      var poignee = document.createElement('button');
      poignee.type = 'button';
      poignee.className = 'set-grip';
      poignee.setAttribute('aria-label', 'Déplacer ' + li.dataset.title + ' : glisser, ou flèches haut et bas');
      poignee.innerHTML = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M9 5h.01M15 5h.01M9 12h.01M15 12h.01M9 19h.01M15 19h.01"/></svg>';
      poignee.addEventListener('pointerdown', function (e) {
        if (e.button || bloque || glisse) return;
        e.preventDefault();
        poignee.focus({ preventScroll: true });
        glisse = { li: li, pointeur: e.pointerId, x0: e.clientX, y0: e.clientY, x: e.clientX, y: e.clientY, actif: false };
      });
      poignee.addEventListener('contextmenu', function (e) { e.preventDefault(); });
      poignee.addEventListener('keydown', function (e) { auClavier(e, li); });
      li.insertBefore(poignee, li.firstChild);
    });
  });
  document.body.classList.add('set-order-on');
})();
