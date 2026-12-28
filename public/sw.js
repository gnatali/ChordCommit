// Service worker : le concert continue sans réseau, ou avec un réseau faible.
//
// Deux familles de caches, séparées pour qu'une mise à jour du site
// n'efface jamais les partitions gardées hors-ligne :
//  - partitions-assets : style et scripts, versionnés par ?v= ;
//  - partitions-pages-<compte> : pages privées (sets, fiches, mode Jouer,
//    PDF, avatars), conservées d'une version à l'autre et effacées à la
//    déconnexion ou quand un autre compte se connecte.
// Le compte vient de l'en-tête X-Hors-Ligne-Compte, posé par le serveur sur
// toute réponse faite à un membre connecté (voir require_login) : une page
// sans cet en-tête n'est jamais gardée.
//
// Pages : réseau d'abord ; si la page complète n'est pas là au bout de
// 3 secondes, la copie locale est affichée et mise à jour en arrière-plan.
// Les POST ne sont jamais mis en cache.
var VERSION = '81'; // à augmenter avec les ?v= de index.php
var DELAI_RESEAU = 3000;
var ASSETS = 'partitions-assets';
var PAGES = 'partitions-pages-';
var ETAT = 'partitions-etat';
var CLE_COMPTE = '/__compte-hors-ligne';
var EN_TETE_COMPTE = 'X-Hors-Ligne-Compte';
var VERSIONNES = ['/assets/style.css', '/assets/lang.js', '/assets/play.js', '/assets/play-setting.js', '/assets/play-text-size.js', '/assets/play-menu.js', '/assets/play-annotate.js', '/assets/set-song-picker.js', '/assets/set-offline.js', '/assets/set-order.js',
  '/assets/set-print.js', '/assets/set-print.css', '/assets/app.css', '/assets/app.js'];
var CORE = VERSIONNES.map(function (p) { return p + '?v=' + VERSION; })
  .concat(['/assets/favicon.svg', '/manifest.webmanifest']);
var VERSIONS_GARDEES = 5; // une page ancienne garde le style et le script de sa version

var compte;          // compte des pages gardées ; undefined = pas encore relu du cache
var epoque = 0;      // augmente à chaque changement de compte ou déconnexion
var ecriture = 0;    // heure du dernier envoi dont l'effet n'a pas encore été relu
var file = Promise.resolve(); // changements de compte, un à la fois

function estPageGardee(url) {
  return /^\/(sets|songs)$/.test(url.pathname) && url.search === ''
    || /^\/sets\/\d+(\/pdf|\/print)?$/.test(url.pathname)
    || /^\/songs\/[0-9a-f-]{36}(\/play|\/pdf)?$/.test(url.pathname)
    || /^\/members\/\d+\/avatar$/.test(url.pathname);
}
function cle(url) { return url.origin + url.pathname + url.search; }

// ---------- Compte propriétaire des pages gardées ----------
function lireCompte() {
  if (compte !== undefined) return Promise.resolve(compte);
  return caches.open(ETAT).then(function (c) { return c.match(CLE_COMPTE); })
    .then(function (r) { return r ? r.text() : null; })
    .then(function (v) {
      if (compte === undefined) compte = v;
      return compte;
    });
}
function ecrireCompte(valeur) {
  compte = valeur;
  epoque++;
  return caches.open(ETAT).then(function (c) {
    return valeur === null ? c.delete(CLE_COMPTE) : c.put(CLE_COMPTE, new Response(valeur));
  });
}
function supprimerPages(garder) {
  return caches.keys().then(function (noms) {
    return Promise.all(noms.filter(function (n) {
      return n.indexOf(PAGES) === 0 && !garder(n.slice(PAGES.length));
    }).map(function (n) { return caches.delete(n); }));
  });
}
function copierCache(source, destination, filtre) {
  return Promise.all([caches.open(source), caches.open(destination)]).then(function (c) {
    return c[0].keys().then(function (requetes) {
      return Promise.all(requetes.filter(filtre).map(function (r) {
        return Promise.all([c[0].match(r), c[1].match(r.url, { ignoreVary: true })]).then(function (x) {
          if (x[0] && !x[1]) return c[1].put(r.url, x[0]);
        });
      }));
    });
  });
}
// « u1-m3 » (administrateur 1 en tant que membre 3) relève de la même
// personne que « u1 » : ses propres pages restent gardées à côté.
function titulaire(c) { return c.split('-')[0]; }
function enchainer(action) {
  var resultat = file.then(action);
  file = resultat.catch(function () {}); // un échec ne bloque pas la suite
  return resultat;
}
function adopterCompte(nouveau, epoqueDepart) {
  return enchainer(function () { return lireCompte().then(function (actuel) {
    if (actuel === nouveau) return true;
    if (epoque !== epoqueDepart) return false; // réponse d'avant une déconnexion
    // Pages reprises d'une version sans notion de compte : au premier connecté.
    var reprise = actuel === 'inconnu'
      ? copierCache(PAGES + 'inconnu', PAGES + nouveau, function () { return true; })
      : Promise.resolve();
    return reprise.then(function () { return ecrireCompte(nouveau); })
      .then(function () {
        return supprimerPages(function (c) { return titulaire(c) === titulaire(nouveau); });
      }).then(function () { return true; });
  }); });
}
function effacerPages() {
  epoque++; // tout de suite : les réponses en route ne seront pas gardées
  return enchainer(function () {
    return ecrireCompte(null).then(function () { return supprimerPages(function () { return false; }); });
  });
}
// « Sortir » pendant une navigation « en tant que » ramène à
// l'administrateur : seules les pages du membre partent.
function apresSortie() {
  return lireCompte().then(function (c) {
    if (!c || c.indexOf('-') === -1) return effacerPages();
    return enchainer(function () {
      return ecrireCompte(titulaire(c)).then(function () { return caches.delete(PAGES + c); });
    });
  });
}

// ---------- Pages ----------
function copieLocale(url) {
  return lireCompte().then(function (c) {
    if (!c) return undefined;
    return caches.match(cle(url), { cacheName: PAGES + c, ignoreVary: true });
  }).catch(function () { return undefined; });
}
// Garde la réponse si elle est destinée au compte connecté. Résout à true
// une fois la page entièrement reçue et écrite.
function garder(url, res, epoqueDepart) {
  var proprietaire = res.headers.get(EN_TETE_COMPTE);
  if (proprietaire && (res.status === 404 || res.status === 403)) {
    // Partition supprimée ou devenue privée : ne plus la montrer.
    return lireCompte().then(function (c) {
      return c === proprietaire ? caches.open(PAGES + c).then(function (k) { return k.delete(cle(url)); }) : false;
    }).then(function () { return false; });
  }
  // Les avatars viennent parfois du cache HTTP du navigateur, avec
  // l'en-tête d'un compte précédent : ils suivent le compte en cours.
  var avatar = url.pathname.indexOf('/members/') === 0;
  if (!res.ok || res.redirected || (!avatar && !proprietaire)) return Promise.resolve(false);
  var copie = res.clone();
  var acces = avatar
    ? enchainer(lireCompte).then(function (c) { proprietaire = c; return !!c && epoque === epoqueDepart; })
    : adopterCompte(proprietaire, epoqueDepart);
  return acces.then(function (accepte) {
    if (!accepte) return false;
    return caches.open(PAGES + proprietaire).then(function (c) {
      return c.put(cle(url), copie);
    }).then(function () {
      if (compte === proprietaire) return true;
      // Déconnexion pendant l'écriture : ne rien laisser derrière.
      if (compte && titulaire(compte) === titulaire(proprietaire)) return true;
      return caches.delete(PAGES + proprietaire).then(function () { return false; });
    });
  });
}
// Les deux langues sont dans la page : le service worker ne connaît pas celle
// du membre, que assets/lang.js garde dans localStorage.
function reponseHorsLigne(francais, anglais) {
  return new Response('<!DOCTYPE html><html lang="fr"><head><meta charset="utf-8">'
    + '<meta name="viewport" content="width=device-width, initial-scale=1"><title>Hors-ligne</title>'
    + '<link rel="stylesheet" href="/assets/style.css?v=' + VERSION + '"></head><body>'
    + '<main id="fr"><h1>Hors-ligne</h1><p>' + francais + '</p>'
    + '<p><a class="button primary" href="/sets">Voir les sets</a></p></main>'
    + '<main id="en" hidden><h1>Offline</h1><p>' + anglais + '</p>'
    + '<p><a class="button primary" href="/sets">View the sets</a></p></main>'
    + '<script>try{if(localStorage.getItem("langue")==="en"){document.documentElement.lang="en";document.title="Offline";'
    + 'document.getElementById("fr").hidden=true;document.getElementById("en").hidden=false;}}catch(e){}</script></body></html>',
    { status: 503, headers: { 'Content-Type': 'text/html; charset=utf-8' } });
}
function pageHorsLigne() {
  return reponseHorsLigne('Hors-ligne : cette page n’a pas été mise en cache.', 'Offline: this page has not been saved on this device.');
}
function servirPage(e, url) {
  var depart = epoque, debut = Date.now();
  var reseau = fetch(e.request);
  var garde = reseau.then(function (res) {
    return garder(url, res, depart).catch(function () { return false; }).then(function (ok) {
      if (ok && ecriture < debut) ecriture = 0;
      return ok;
    });
  });
  // Au plus 30 s en arrière-plan : une requête bloquée retiendrait sinon
  // l'activation de la version suivante du service worker.
  e.waitUntil(Promise.race([garde.catch(function () {}),
    new Promise(function (ok) { setTimeout(ok, 30000); })]));
  return copieLocale(url).then(function (copie) {
    if (!copie) return reseau.catch(pageHorsLigne);
    // Page complète exigée : des en-têtes reçus puis plus rien, c'est
    // aussi un réseau faible.
    var complete = reseau.then(function (res) {
      if (!res.ok) return res;
      return garde.then(function (ok) {
        if (ok) return res;
        return res.clone().blob().then(function () { return res; });
      });
    });
    // Juste après un envoi (morceau ajouté, set réordonné…), attendre le
    // réseau : l'ancienne copie ferait croire que rien n'a été enregistré.
    if (ecriture && debut - ecriture < 120000) {
      return complete.catch(function () { return copie; });
    }
    var minuterie;
    var delai = new Promise(function (ok) {
      minuterie = setTimeout(function () { ok(copie); }, Math.max(0, DELAI_RESEAU - (Date.now() - debut)));
    });
    return Promise.race([complete, delai]).catch(function () { return copie; })
      .then(function (res) { clearTimeout(minuterie); return res; });
  });
}
// Bouton « Préparer le set hors-ligne » : réseau obligatoire, et réponse
// rendue seulement une fois la page écrite dans le cache.
function preparerPage(e, url) {
  var depart = epoque;
  return fetch(e.request).then(function (res) {
    if (res.redirected) return new Response('', { status: 401 }); // session expirée
    return garder(url, res, depart).then(function (ok) {
      return ok || !res.ok ? res : new Response('', { status: 507 });
    }, function () { return new Response('', { status: 507 }); });
  }).catch(function () { return new Response('', { status: 504 }); });
}

// ---------- Style et scripts ----------
// Une URL ?v= ne change jamais de contenu : cache d'abord, sans attente.
function servirAsset(e, url) {
  return caches.open(ASSETS).then(function (c) {
    return c.match(cle(url), { ignoreVary: true }).then(function (exact) {
      if (exact && url.search) return exact;
      return fetch(e.request).then(function (res) {
        if (res.ok) {
          var copie = res.clone();
          e.waitUntil(c.put(cle(url), copie).catch(function () {}));
        }
        return res;
      }).catch(function () {
        return exact || c.matchAll(cle(url), { ignoreSearch: true, ignoreVary: true })
          .then(function (autres) { return autres[autres.length - 1] || Response.error(); });
      });
    });
  });
}

// ---------- Cycle de vie ----------
self.addEventListener('install', function (e) {
  e.waitUntil(caches.open(ASSETS).then(function (c) {
    return c.addAll(CORE.map(function (u) { return new Request(u, { cache: 'reload' }); }));
  }));
  self.skipWaiting();
});
self.addEventListener('activate', function (e) {
  // Anciens caches « partitions-v56 » et antérieurs : tout y était mêlé.
  // Reprendre les pages et le style avant de les supprimer.
  var anciens = caches.keys().then(function (noms) {
    return noms.filter(function (n) { return /^partitions-v\d+$/.test(n); });
  });
  e.waitUntil(anciens.then(function (noms) {
    if (!noms.length) return;
    return lireCompte().then(function (c) {
      var cible = c || 'inconnu';
      return Promise.all(noms.map(function (n) {
        return copierCache(n, PAGES + cible, function (r) { return estPageGardee(new URL(r.url)); })
          .then(function () {
            return copierCache(n, ASSETS, function (r) {
              var u = new URL(r.url);
              return u.search !== '' && VERSIONNES.indexOf(u.pathname) !== -1;
            });
          });
      })).then(function () { return c ? null : ecrireCompte(cible); });
    }).then(function () {
      return Promise.all(noms.map(function (n) { return caches.delete(n); }));
    });
  }).then(function () {
    return caches.open(ASSETS).then(function (c) {
      return c.keys().then(function (requetes) {
        return Promise.all(VERSIONNES.map(function (chemin) {
          var versions = requetes.filter(function (r) { return new URL(r.url).pathname === chemin; })
            .sort(function (a, b) {
              return Number(new URL(a.url).searchParams.get('v')) - Number(new URL(b.url).searchParams.get('v'));
            });
          return Promise.all(versions.slice(0, -VERSIONS_GARDEES).map(function (r) { return c.delete(r); }));
        }));
      });
    });
  }).then(function () { return self.clients.claim(); }));
});
self.addEventListener('message', function (e) {
  if (e.data === 'effacer-pages') e.waitUntil(effacerPages());
});
self.addEventListener('fetch', function (e) {
  var url = new URL(e.request.url);
  if (url.origin !== location.origin) return;
  if (e.request.method !== 'GET') {
    // Les réglages du mode Jouer sont gardés sur l'appareil : inutile
    // d'attendre le réseau au morceau suivant, en plein concert.
    if (!/^\/profile\/play-(text-size|scroll-mode|display|annotation-style)$/.test(url.pathname)) ecriture = Date.now();
    if (url.pathname === '/logout' && e.request.mode === 'navigate') {
      // Redirection reçue = déconnexion faite. Sans réseau, le compte reste
      // connecté : ne pas perdre les partitions du concert.
      e.respondWith(fetch(e.request).then(function (res) {
        if (res.type !== 'opaqueredirect') return res;
        // Photos de partition pas encore envoyées (assets/deposit-photo.js).
        if (self.indexedDB) self.indexedDB.deleteDatabase('depot-photos');
        return apresSortie().catch(function () {}).then(function () { return res; });
      }).catch(function () {
        return reponseHorsLigne('Déconnexion impossible sans réseau : vous êtes toujours connecté, '
          + 'et vos partitions restent disponibles sur cet appareil.',
          'You cannot sign out without a network: you are still signed in, and your song sheets remain available on this device.');
      }));
    }
    return;
  }
  if (VERSIONNES.indexOf(url.pathname) !== -1 || CORE.indexOf(url.pathname) !== -1) {
    e.respondWith(servirAsset(e, url));
  } else if (estPageGardee(url)) {
    e.respondWith(e.request.headers.get('X-Preparation') ? preparerPage(e, url) : servirPage(e, url));
  } else if (e.request.mode === 'navigate') {
    e.respondWith(fetch(e.request).catch(pageHorsLigne));
  }
});
