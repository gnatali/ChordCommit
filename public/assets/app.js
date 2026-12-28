'use strict';
// Allure d'application sur téléphone : feuilles du bas, confirmations, aides,
// parties d'écran, panneaux de réglages, barre du haut, recherche en direct et
// transposition sans rechargement. Chargé dans l'en-tête, avant le corps de la
// page ; les écouteurs sont posés sur le document. Au-delà de 640 px de large,
// rien ne change. HTML : src/app_shell.php ; style : app.css.
{
  const D = document, racine = D.documentElement;
  racine.classList.add('appli');
  const $ = (s, r = D) => r.querySelector(s), $$ = (s, r = D) => [...r.querySelectorAll(s)];
  const mobile = matchMedia('screen and (max-width: 640px)');
  const el = (nom, classe = '', texte = '') => {
    const x = D.createElement(nom);
    if (classe) x.className = classe;
    if (texte) x.textContent = texte;
    return x;
  };
  const arreter = (e) => { e.preventDefault(); e.stopImmediatePropagation(); };

  // ---------- Feuilles du bas ----------
  function feuille(titre, texte, boutons) {
    const d = el('dialog', 'feuille'), pied = el('div', 'deux');
    d.append(el('h2', '', titre));
    if (texte) d.append(el('p', '', texte));
    for (const [nom, classe, action] of boutons) {
      const b = el('button', classe, nom);
      b.type = 'button';
      b.addEventListener('click', () => { d.close(); action?.(); });
      pied.append(b);
    }
    d.append(pied);
    d.addEventListener('close', () => d.remove());
    D.body.append(d);
    d.showModal();
  }
  // « Annuler ce dépôt ? Le fichier sera supprimé. » : question en titre, suite dessous.
  function demander(question, bouton, oui) {
    const i = question.indexOf('?') + 1 || question.length;
    const grave = !!bouton?.closest('.danger, .danger-btn, .non, .trash-btn, .passkey-revoke-btn');
    const nom = bouton && ($('strong', bouton)?.textContent || bouton.textContent.trim() || bouton.getAttribute('aria-label'));
    feuille(question.slice(0, i), question.slice(i).trim(),
      [[nom && nom.length > 1 ? nom : T('Confirmer'), grave ? 'danger-btn' : 'primary', oui], [T('Annuler'), '']]);
  }

  // ---------- Panneaux de réglages : le bouton Retour du téléphone les ferme ----------
  function ouvrirPanneau(p) {
    if (p.classList.contains('ouvert')) return;
    p.classList.add('ouvert');
    racine.classList.add('fige');
    if (history.state?.panneau !== p.id) history.pushState({ panneau: p.id }, '');
    $('[data-ferme-panneau]', p)?.focus({ preventScroll: true });
  }
  function suivrePanneau() {
    const id = history.state?.panneau;
    for (const p of $$('.panneau.ouvert')) {
      if (p.id === id) continue;
      p.classList.remove('ouvert');
      $(`[data-panneau="${p.id}"]`)?.focus({ preventScroll: true });
    }
    racine.classList.toggle('fige', !!$('.panneau.ouvert'));
  }
  addEventListener('popstate', suivrePanneau);

  // ---------- Parties d'écran ----------
  function choisir(bouton) {
    for (const b of $$('button', bouton.parentElement)) {
      const actif = b === bouton;
      b.setAttribute('aria-pressed', actif);
      D.getElementById(b.dataset.partie)?.classList.toggle('partie-cachee', !actif);
    }
  }
  // Un champ, une ancre : montre la partie ou le panneau qui le contient.
  function montrer(cible) {
    const partie = cible.closest('.partie-cachee');
    if (partie) choisir($(`[data-partie="${partie.id}"]`));
    const p = cible.closest('.panneau');
    if (p) ouvrirPanneau(p);
  }
  function suivreAncre() {
    let cible = null;
    try { cible = location.hash.length > 1 && D.getElementById(decodeURIComponent(location.hash.slice(1))); } catch { /* ancre illisible */ }
    if (cible && mobile.matches && cible.closest('.partie-cachee, .panneau')) {
      montrer(cible);
      cible.scrollIntoView();
    }
  }

  // ---------- Transposition : seule la partition est remplacée ----------
  let demande = 0;
  async function transposer(lien) {
    const n = ++demande;
    try {
      const reponse = await fetch(lien.href);
      const page = new DOMParser().parseFromString(await reponse.text(), 'text/html');
      const neufs = $$('[data-transpose]', page), anciens = $$('[data-transpose]');
      if (!reponse.ok || neufs.length !== anciens.length) throw new Error('page inattendue');
      if (n !== demande) return;
      const accords = $('details.chords-box')?.open, focus = lien.getAttribute('aria-label');
      anciens.forEach((x, i) => x.replaceWith(D.adoptNode(neufs[i])));
      if ($('details.chords-box')) $('details.chords-box').open = !!accords;
      $(`.pas a[aria-label="${focus}"]`)?.focus({ preventScroll: true });
      history.replaceState(history.state, '', lien.href);
    } catch { location.href = lien.href; }
  }

  // ---------- Filtres et tri des partitions : la feuille reste ouverte ----------
  async function appliquerFiltre(lien) {
    const n = ++demande, groupe = lien.parentElement.getAttribute('aria-label'), nom = lien.textContent;
    try {
      const reponse = await fetch(lien.href);
      const page = new DOMParser().parseFromString(await reponse.text(), 'text/html');
      const neufs = $$('[data-remplace]', page), anciens = $$('[data-remplace]');
      if (!reponse.ok || neufs.length !== anciens.length) throw new Error('page inattendue');
      if (n !== demande) return;
      anciens.forEach((x, i) => x.replaceWith(D.adoptNode(neufs[i])));
      history.replaceState(history.state, '', lien.href);
      // Texte déjà tapé dans la recherche : il réduit aussi la nouvelle liste.
      const champ = $('[data-filtre]');
      if (champ) filtrer(champ);
      // Le focus reste sur le même choix, sinon sur un bouton encore présent.
      const f = $('#filtres[open]');
      const meme = f && $$('.segments a', f).find((x) => x.textContent === nom && x.parentElement.getAttribute('aria-label') === groupe);
      (meme || $(f ? '#filtres [data-ferme-feuille]' : '[data-feuille="filtres"]'))?.focus({ preventScroll: true });
    } catch { if (n === demande) location.href = lien.href; }
  }

  // ---------- Recherche en direct dans la liste affichée ----------
  const cle = (s) => s.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();
  function filtrer(champ) {
    const liste = $(champ.dataset.filtre), q = cle(champ.value.trim());
    let groupe = null, vus = 0;
    for (const li of liste.children) {
      if (li.matches('.lettre, .year-group')) { groupe = li; li.hidden = true; continue; }
      if (li.matches('.vide')) continue;
      li.hidden = !cle(li.dataset.cherche ?? li.textContent).includes(q);
      if (!li.hidden) { vus++; if (groupe) groupe.hidden = false; }
    }
    racine.classList.toggle('filtre', q !== '');
    let vide = $('.vide', liste);
    if (!vide) liste.append(vide = el('li', 'vide', T('Aucun résultat.')));
    vide.hidden = vus > 0;
    const compte = $('[data-compte]'), nb = $$('.song-row:not([hidden])', liste).length;
    if (compte) compte.textContent = nb > 1 ? T('Voir les %s partitions', nb) : nb ? T('Voir la partition') : T('Aucune partition');
  }

  // ---------- Écouteurs ----------
  let accepte = null; // envoi ou bouton que la personne vient de confirmer
  addEventListener('click', (e) => {
    if (!mobile.matches || !e.target.closest) return;
    const vers = (s) => e.target.closest(s);
    let x;
    if ((x = vers('.hint-btn'))) {
      arreter(e);
      feuille((x.getAttribute('aria-label') || T('Aide')).replace(/^(Aide|Help)\s*:\s*/, ''),
        $('.hint-pop', x.parentElement).textContent, [[T('Compris'), '']]);
    } else if ((x = vers('button[data-confirm]')) && x !== accepte) {
      arreter(e);
      demander(x.dataset.confirm, x, () => {
        const garde = x.onclick;
        accepte = x; x.onclick = null;
        x.click();
        accepte = null; x.onclick = garde;
      });
    } else if ((x = vers('[data-feuille]'))) {
      arreter(e);
      D.getElementById(x.dataset.feuille).showModal();
    } else if ((x = vers('[data-panneau]'))) {
      arreter(e);
      ouvrirPanneau(D.getElementById(x.dataset.panneau));
    } else if (vers('[data-ferme-panneau]')) {
      history.back();
    } else if ((x = vers('[data-partie]'))) {
      choisir(x);
    } else if ((x = vers('[data-clic]'))) {
      x.closest('dialog')?.close();
      $(x.dataset.clic)?.click();
    } else if ((x = vers('[data-filtrage]'))) {
      arreter(e);
      appliquerFiltre(x);
    } else if ((x = vers('[data-ferme-feuille]'))) {
      x.closest('dialog').close();
    } else if ((x = vers('.pas a'))) {
      arreter(e);
      transposer(x);
    } else if (e.target.matches('dialog.feuille') && e.clientY < e.target.getBoundingClientRect().top) {
      e.target.close(); // toucher à côté de la feuille
    }
  }, true);

  addEventListener('submit', (e) => {
    const f = e.target, question = f.dataset.confirm;
    if (!mobile.matches) return;
    if (question && f !== accepte && f.requestSubmit) {
      arreter(e);
      const b = e.submitter;
      f.closest('dialog.feuille')?.close();
      demander(question, b, () => {
        const garde = f.onsubmit;
        accepte = f; f.onsubmit = null;
        f.requestSubmit(b);
        accepte = null; f.onsubmit = garde;
      });
      return;
    }
    // Après l'enregistrement, la même partie d'écran est rouverte.
    const partie = $$('[data-partie]').find((b) => D.getElementById(b.dataset.partie)?.contains(f));
    try {
      if (partie) sessionStorage.setItem('partie', location.pathname + '#' + partie.dataset.partie);
    } catch { /* stockage refusé : première partie */ }
  }, true);

  addEventListener('input', (e) => { if (mobile.matches && e.target.matches('[data-filtre]')) filtrer(e.target); });
  // Champ refusé dans une partie ou un panneau fermé : le montrer d'abord.
  addEventListener('invalid', (e) => { if (mobile.matches) montrer(e.target); }, true);
  // Le bouton d'ouverture a pu être remplacé : le focus revient au nouveau.
  addEventListener('close', (e) => { if (e.target.id === 'filtres') $('[data-feuille="filtres"]')?.focus({ preventScroll: true }); }, true);
  addEventListener('hashchange', suivreAncre);

  function suivreDefilement() {
    const b = $('#barre');
    b?.classList.toggle('defile', scrollY > 8);
    b?.classList.toggle('passe', scrollY > 44);
  }
  addEventListener('scroll', suivreDefilement, { passive: true });

  D.addEventListener('DOMContentLoaded', () => {
    try {
      const [page, id] = (sessionStorage.getItem('partie') || '').split('#');
      sessionStorage.removeItem('partie');
      if (id && page === location.pathname) choisir($(`[data-partie="${id}"]`));
    } catch { /* stockage refusé, ou partie absente de cette page */ }
    // Page rechargée : le panneau noté dans l'historique n'est plus ouvert.
    if (history.state?.panneau) history.replaceState(null, '');
    suivreAncre();
    suivreDefilement();
  });
}
