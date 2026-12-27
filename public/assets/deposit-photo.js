// Dépôt d'une partition par photo : pages, cadrage, brouillon local, envoi.
// Chaque page garde sa photo d'origine (source), ses quatre coins et ses
// quarts de tour ; l'image redressée (sortie) en est recalculée.
(function () {
  'use strict';
  const form = document.getElementById('photo-form');
  if (!form) return;
  const $ = (id) => document.getElementById(id);
  const limites = { pages: +form.dataset.pages, page: +form.dataset.pageBytes, total: +form.dataset.totalBytes };
  const COTE_SOURCE = 3000; // les canvas d'iPhone plafonnent vers 16 millions de pixels
  const COTE_SORTIE = 2600;
  const ENTIERE = [[0, 0], [1, 0], [1, 1], [0, 1]]; // haut gauche, haut droit, bas droit, bas gauche
  const liste = $('photo-pages');
  const camera = $('photo-camera');
  const galerie = $('photo-gallery');
  const envoyer = $('photo-send');
  let pages = [];
  let aReprendre = null; // page remplacée par la prochaine photo
  let occupe = true;
  let attente; // enregistrement différé des champs saisis

  function dire(texte, erreur) {
    $('photo-status').textContent = texte;
    $('photo-status').classList.toggle('error', !!erreur);
  }
  function occuper(oui) {
    occupe = oui;
    camera.disabled = galerie.disabled = oui || (pages.length >= limites.pages && !aReprendre);
    envoyer.disabled = oui || pages.length === 0;
    liste.querySelectorAll('button').forEach((b) => { b.disabled = oui || b.dataset.bout === '1'; });
  }

  // ---------- Images ----------
  function toile(l, h) {
    const c = document.createElement('canvas');
    c.width = Math.max(1, Math.round(l));
    c.height = Math.max(1, Math.round(h));
    return c;
  }
  function enJpeg(c, qualite) {
    return new Promise((ok, non) => c.toBlob((b) => (b ? ok(b) : non(new Error('jpeg'))), 'image/jpeg', qualite));
  }
  // Dessine l'image d'un fichier, tournée de quarts de tour, plus grand côté borné.
  async function dessiner(blob, tour, cote) {
    const url = URL.createObjectURL(blob);
    try {
      const img = new Image();
      await new Promise((ok, non) => { img.onload = ok; img.onerror = () => non(new Error('illisible')); img.src = url; });
      const l0 = img.naturalWidth;
      const h0 = img.naturalHeight;
      const k = Math.min(1, cote / Math.max(l0, h0));
      const l = l0 * k;
      const h = h0 * k;
      const c = tour % 2 ? toile(h, l) : toile(l, h);
      const x = c.getContext('2d', { willReadFrequently: true });
      x.fillStyle = '#fff'; // fond des images transparentes
      x.fillRect(0, 0, c.width, c.height);
      x.translate(c.width / 2, c.height / 2);
      x.rotate(tour * Math.PI / 2);
      x.drawImage(img, -l / 2, -h / 2, l, h);
      return c;
    } finally {
      URL.revokeObjectURL(url);
    }
  }

  // Coins de la feuille : plus grande zone claire et peu colorée. Au moindre
  // doute, la photo entière est proposée.
  function trouverCoins(c) {
    const k = 240 / Math.max(c.width, c.height);
    const p = toile(c.width * k, c.height * k);
    const x = p.getContext('2d', { willReadFrequently: true });
    x.drawImage(c, 0, 0, p.width, p.height);
    const { data } = x.getImageData(0, 0, p.width, p.height);
    const n = p.width * p.height;
    const clarte = new Uint8Array(n);
    const histo = new Array(256).fill(0);
    let somme = 0;
    for (let i = 0; i < n; i++) {
      const max = Math.max(data[4 * i], data[4 * i + 1], data[4 * i + 2]);
      const min = Math.min(data[4 * i], data[4 * i + 1], data[4 * i + 2]);
      clarte[i] = Math.max(0, min - Math.max(0, max - min - 40)); // le papier est clair et presque gris
      histo[clarte[i]]++;
      somme += clarte[i];
    }
    // Seuil d'Otsu : sépare au mieux la feuille de son fond.
    let seuil = 128;
    let meilleur = -1;
    for (let t = 0, nb = 0, s = 0; t < 255; t++) {
      nb += histo[t];
      s += t * histo[t];
      if (!nb || nb === n) continue;
      const ecart = s / nb - (somme - s) / (n - nb);
      const v = nb * (n - nb) * ecart * ecart;
      if (v > meilleur) { meilleur = v; seuil = t; }
    }
    const vu = new Uint8Array(n);
    let feuille = null;
    for (let d = 0; d < n; d++) {
      if (vu[d] || clarte[d] <= seuil) continue;
      const zone = [d];
      vu[d] = 1;
      for (let j = 0; j < zone.length; j++) {
        const i = zone[j];
        const col = i % p.width;
        for (const v of [col ? i - 1 : -1, col < p.width - 1 ? i + 1 : -1, i - p.width, i + p.width]) {
          if (v >= 0 && v < n && !vu[v] && clarte[v] > seuil) { vu[v] = 1; zone.push(v); }
        }
      }
      if (!feuille || zone.length > feuille.length) feuille = zone;
    }
    if (!feuille) return ENTIERE;
    // Bords de la zone : par ligne à gauche et à droite, par colonne en haut
    // et en bas. Une droite par côté, suivie par le plus de points possible :
    // un sol clair qui touche la feuille n'en déplace alors que quelques-uns.
    const parLigne = Array.from({ length: p.height }, () => [Infinity, -Infinity]);
    const parColonne = Array.from({ length: p.width }, () => [Infinity, -Infinity]);
    for (const i of feuille) {
      const a = i % p.width;
      const b = Math.floor(i / p.width);
      parLigne[b] = [Math.min(parLigne[b][0], a), Math.max(parLigne[b][1], a)];
      parColonne[a] = [Math.min(parColonne[a][0], b), Math.max(parColonne[a][1], b)];
    }
    const droite = (bords, cote) => {
      const pts = bords.map((v, i) => [i, v[cote]]).filter((v) => isFinite(v[1]));
      let choisie = null;
      for (let i = 0; i < pts.length; i += 3) {
        for (let j = i + Math.ceil(pts.length / 5); j < pts.length; j += 3) {
          const pente = (pts[j][1] - pts[i][1]) / (pts[j][0] - pts[i][0]);
          if (Math.abs(pente) > 0.6) continue;
          const origine = pts[i][1] - pente * pts[i][0];
          let suivis = 0;
          for (const v of pts) if (Math.abs(v[1] - pente * v[0] - origine) < 1.5) suivis++;
          if (!choisie || suivis > choisie.suivis) choisie = { pente, origine, suivis };
        }
      }
      return choisie;
    };
    const gauche = droite(parLigne, 0), aDroite = droite(parLigne, 1);
    const haut = droite(parColonne, 0), bas = droite(parColonne, 1);
    if (!gauche || !aDroite || !haut || !bas) return ENTIERE;
    const borne = (v) => Math.min(1, Math.max(0, v));
    const croiser = (v, h) => { // x = v(y), y = h(x)
      const y = (h.pente * v.origine + h.origine) / (1 - h.pente * v.pente);
      return [borne((v.pente * y + v.origine + 0.5) / p.width), borne((y + 0.5) / p.height)];
    };
    const coins = [croiser(gauche, haut), croiser(aDroite, haut), croiser(aDroite, bas), croiser(gauche, bas)];
    const surface = aire(coins);
    if (!convexe(coins) || surface < 0.25 || surface > 0.97 || feuille.length / n / surface < 0.7) return ENTIERE;
    return coins;
  }
  function aire(q) {
    return Math.abs(q.reduce((s, a, i) => s + a[0] * q[(i + 1) % 4][1] - q[(i + 1) % 4][0] * a[1], 0)) / 2;
  }
  function convexe(q) {
    return aire(q) > 0.01 && q.every((a, i) => {
      const b = q[(i + 1) % 4];
      const c = q[(i + 2) % 4];
      return (b[0] - a[0]) * (c[1] - b[1]) - (b[1] - a[1]) * (c[0] - b[0]) > 0;
    });
  }

  // Redresse le quadrilatère en rectangle (projection inverse, bilinéaire).
  function redresser(c, coins) {
    if (coins.every((p, i) => p[0] === ENTIERE[i][0] && p[1] === ENTIERE[i][1])) {
      const k0 = Math.min(1, COTE_SORTIE / Math.max(c.width, c.height));
      const r = toile(c.width * k0, c.height * k0);
      r.getContext('2d').drawImage(c, 0, 0, r.width, r.height);
      return r;
    }
    const q = coins.map((p) => [p[0] * (c.width - 1), p[1] * (c.height - 1)]);
    const d = (a, b) => Math.hypot(q[a][0] - q[b][0], q[a][1] - q[b][1]);
    let l = Math.max(d(0, 1), d(3, 2));
    let h = Math.max(d(0, 3), d(1, 2));
    const k = Math.min(1, COTE_SORTIE / Math.max(l, h));
    const s = toile(Math.max(60, l * k), Math.max(60, h * k));
    l = s.width;
    h = s.height;
    // Carré unité vers quadrilatère : x = (a u + b v + c) / (g u + h v + 1).
    const [[x0, y0], [x1, y1], [x2, y2], [x3, y3]] = q;
    const dx1 = x1 - x2, dx2 = x3 - x2, sx = x0 - x1 + x2 - x3;
    const dy1 = y1 - y2, dy2 = y3 - y2, sy = y0 - y1 + y2 - y3;
    const det = dx1 * dy2 - dx2 * dy1;
    const g = (sx * dy2 - dx2 * sy) / det;
    const m = (dx1 * sy - sx * dy1) / det;
    const ax = x1 - x0 + g * x1, bx = x3 - x0 + m * x3;
    const ay = y1 - y0 + g * y1, by = y3 - y0 + m * y3;
    const e = c.getContext('2d').getImageData(0, 0, c.width, c.height).data;
    const contexte = s.getContext('2d');
    const image = contexte.createImageData(l, h);
    const o = image.data;
    for (let y = 0, j = 0; y < h; y++) {
      const v = y / (h - 1);
      for (let x = 0; x < l; x++, j += 4) {
        const u = x / (l - 1);
        const w = g * u + m * v + 1;
        const px = Math.min(c.width - 1.001, Math.max(0, (ax * u + bx * v + x0) / w));
        const py = Math.min(c.height - 1.001, Math.max(0, (ay * u + by * v + y0) / w));
        const ix = px | 0, iy = py | 0, fx = px - ix, fy = py - iy;
        const i = 4 * (iy * c.width + ix), b = i + 4 * c.width;
        for (let n = 0; n < 3; n++) {
          o[j + n] = (e[i + n] * (1 - fx) + e[i + 4 + n] * fx) * (1 - fy)
            + (e[b + n] * (1 - fx) + e[b + 4 + n] * fx) * fy + 0.5;
        }
        o[j + 3] = 255;
      }
    }
    contexte.putImageData(image, 0, 0);
    return s;
  }
  async function calculer(page) {
    const s = redresser(await dessiner(page.source, page.tour, COTE_SOURCE), page.coins);
    page.sortie = await enJpeg(s, 0.85);
    const k = 240 / Math.max(s.width, s.height);
    const v = toile(s.width * k, s.height * k);
    v.getContext('2d').drawImage(s, 0, 0, v.width, v.height);
    page.vignette = v.toDataURL('image/jpeg', 0.7);
    return page;
  }

  // ---------- Brouillon gardé sur l'appareil jusqu'à l'envoi ----------
  // Le téléphone peut recharger la page pendant la prise de vue. Le brouillon
  // appartient à un compte ; sw.js l'efface aussi à la déconnexion.
  let base = null;
  function ouvrirBase() {
    return new Promise((ok) => {
      let r;
      try { r = indexedDB.open('depot-photos', 1); } catch (e) { ok(null); return; }
      r.onupgradeneeded = () => { r.result.createObjectStore('pages'); r.result.createObjectStore('brouillon'); };
      r.onsuccess = () => {
        r.result.onversionchange = () => { r.result.close(); base = null; };
        ok(r.result);
      };
      r.onerror = () => ok(null);
    });
  }
  function transaction(mode, agir) {
    return new Promise((ok, non) => {
      if (!base) { non(new Error('base')); return; }
      const t = base.transaction(['pages', 'brouillon'], mode);
      const r = agir(t.objectStore('pages'), t.objectStore('brouillon'));
      t.oncomplete = () => ok(r);
      t.onerror = t.onabort = () => non(t.error);
    });
  }
  function champs() {
    const r = {};
    new FormData(form).forEach((v, n) => { if (typeof v === 'string' && n !== 'csrf') r[n] = v; });
    return r;
  }
  // Octets plutôt que Blob : certains Safari perdent les Blob enregistrés.
  async function garder(page) {
    const lignes = page && { source: await page.source.arrayBuffer(), sortie: await page.sortie.arrayBuffer(),
      vignette: page.vignette, tour: page.tour, coins: page.coins };
    try {
      await transaction('readwrite', (p, b) => {
        if (page) p.put(lignes, page.id);
        b.put({ compte: form.dataset.account, champs: champs(), ordre: pages.map((x) => x.id) }, 'courant');
      });
      return true;
    } catch (e) {
      return false;
    }
  }
  function oublier(id) {
    return transaction('readwrite', (p, b) => { if (id) p.delete(id); else { p.clear(); b.clear(); } }).catch(() => {});
  }
  async function retrouver() {
    base = await ouvrirBase();
    let lu;
    try {
      lu = await transaction('readonly', (p, b) => ({ b: b.get('courant'), cles: p.getAllKeys(), pages: p.getAll() }));
    } catch (e) {
      return;
    }
    const brouillon = lu.b.result;
    if (!brouillon) return;
    if (brouillon.compte !== form.dataset.account) { await oublier(); return; }
    const jpeg = (octets) => new Blob([octets], { type: 'image/jpeg' });
    pages = brouillon.ordre.map((id) => {
      const p = lu.pages.result[lu.cles.result.indexOf(id)];
      return p && Object.assign({}, p, { id, source: jpeg(p.source), sortie: jpeg(p.sortie) });
    }).filter(Boolean);
    Object.entries(brouillon.champs).forEach(([n, v]) => {
      const champ = form.elements[n];
      if (champ && 'value' in champ) champ.value = v;
    });
    if (pages.length) dire(T('Vos photos non envoyées ont été retrouvées.'));
  }

  // ---------- Liste des pages ----------
  function bouton(texte, nom, agir, bout) {
    const b = document.createElement('button');
    b.type = 'button';
    b.textContent = texte;
    b.setAttribute('aria-label', nom);
    if (bout) b.dataset.bout = '1';
    b.addEventListener('click', agir);
    return b;
  }
  function afficher() {
    liste.replaceChildren(...pages.map((page, i) => {
      const li = document.createElement('li');
      const img = document.createElement('img');
      img.src = page.vignette;
      img.alt = T('Page %s', i + 1);
      const titre = document.createElement('strong');
      titre.textContent = T('Page %s', i + 1);
      const actions = document.createElement('div');
      actions.className = 'actions';
      actions.append(
        bouton('↑', T('Monter la page %s', i + 1), () => deplacer(i, -1), i === 0),
        bouton('↓', T('Descendre la page %s', i + 1), () => deplacer(i, 1), i === pages.length - 1),
        bouton(T('Cadrer'), T('Cadrer la page %s', i + 1), () => recadrer(page)),
        bouton(T('Reprendre'), T('Reprendre la photo de la page %s', i + 1), () => {
          aReprendre = page;
          camera.disabled = false; // même quand le maximum de pages est atteint
          camera.click();
        }),
        bouton(T('Supprimer'), T('Supprimer la page %s', i + 1), () => supprimer(page, i)));
      const corps = document.createElement('div');
      corps.append(titre, actions);
      li.append(img, corps);
      return li;
    }));
    $('photo-camera-label').textContent = pages.length ? T('Ajouter une page') : T('Prendre une photo');
    occuper(occupe);
  }
  function deplacer(i, pas) {
    pages.splice(i + pas, 0, pages.splice(i, 1)[0]);
    afficher();
    dire(T('Page déplacée en position %s.', i + pas + 1));
    garder();
  }
  function supprimer(page, i) {
    if (!confirm(T('Supprimer la page %s ?', i + 1))) return;
    pages.splice(i, 1);
    afficher();
    dire(T('Page supprimée.'));
    garder().then(() => oublier(page.id));
  }
  async function recadrer(page) {
    occuper(true);
    try {
      const choix = await cadrer(page);
      if (choix) {
        dire(T('Préparation de la page…'));
        await calculer(Object.assign(page, choix));
        await garder(page);
        afficher();
        dire(T('Page cadrée.'));
      }
    } catch (e) {
      dire(T('Cette page n’a pas pu être cadrée.'), true);
    }
    occuper(false);
    afficher();
  }

  // ---------- Ajout de photos ----------
  async function ajouter(fichiers) {
    const remplacee = aReprendre;
    aReprendre = null;
    if (!fichiers.length) { occuper(false); return; }
    const place = remplacee ? 1 : limites.pages - pages.length;
    const trop = fichiers.length > place;
    const seule = fichiers.length === 1;
    const rates = [];
    let garde = true;
    occuper(true);
    for (const [i, fichier] of fichiers.slice(0, place).entries()) {
      dire(T('Préparation de la photo %s sur %s…', i + 1, Math.min(place, fichiers.length)));
      try {
        const c = await dessiner(fichier, 0, COTE_SOURCE);
        // Le passage par le canvas retire aussi la date et le lieu de la photo.
        const page = { id: Date.now() + '-' + Math.random().toString(36).slice(2),
          source: await enJpeg(c, 0.9), tour: 0, coins: trouverCoins(c) };
        if (seule) {
          const choix = await cadrer(page);
          if (!choix) { dire(T('Photo abandonnée.')); occuper(false); return; }
          Object.assign(page, choix);
        }
        await calculer(page);
        if (remplacee) pages[pages.indexOf(remplacee)] = page; else pages.push(page);
        afficher();
        garde = await garder(page) && garde;
        if (remplacee) await oublier(remplacee.id);
      } catch (e) {
        rates.push(fichier.name || 'photo ' + (i + 1));
      }
    }
    occuper(false);
    if (rates.length) dire(T('Photo illisible : %s. Essayez en JPEG ou reprenez-la.', rates.join(', ')), true);
    else if (trop) dire(T('%s pages au plus : les photos suivantes n’ont pas été ajoutées.', limites.pages), true);
    else if (!garde) dire(T('Page ajoutée. Cet appareil ne peut pas garder les photos : ne quittez pas cette page avant l’envoi.'));
    else dire(seule ? T('Page ajoutée.') : T('Pages ajoutées. Vérifiez leur ordre et leur cadrage.'));
  }
  [camera, galerie].forEach((champ) => {
    champ.addEventListener('change', () => {
      const fichiers = Array.from(champ.files); // chaque prise de vue remplace champ.files
      champ.value = '';
      ajouter(fichiers);
    });
  });
  camera.addEventListener('cancel', () => { aReprendre = null; occuper(occupe); });
  // « Reprendre » puis annuler sur un ancien navigateur, sans événement cancel :
  // un appui direct sur le bouton ajoute bien une page.
  camera.closest('label').addEventListener('click', (e) => { if (e.isTrusted && e.target !== camera) aReprendre = null; });

  // ---------- Cadrage ----------
  const dialogue = $('photo-dialog');
  const cadre = $('photo-crop');
  const apercu = cadre.querySelector('canvas');
  const loupe = $('photo-loupe');
  const poignees = Array.from(cadre.querySelectorAll('.photo-corner'));
  let coins = ENTIERE;
  // Loupe sur le coin déplacé, affichée du côté opposé : le doigt ne la cache pas.
  function grossir(i) {
    const [x, y] = coins[i];
    const r = cadre.getBoundingClientRect();
    const taille = 130; // comme dans style.css
    loupe.style.left = (x < 0.5 ? r.width - taille : 0) + 'px';
    loupe.style.top = Math.min(r.height - taille, Math.max(0, y * r.height - taille / 2)) + 'px';
    loupe.hidden = false;
    const c = loupe.getContext('2d');
    const l = loupe.width;
    // Trois fois la taille de la photo à l'écran.
    const k = 3 * r.width / apercu.width * (l / taille);
    const versLoupe = (p) => [(p[0] - x) * apercu.width * k + l / 2, (p[1] - y) * apercu.height * k + l / 2];
    c.fillStyle = '#14161a';
    c.fillRect(0, 0, l, l);
    c.drawImage(apercu, ...versLoupe([0, 0]), apercu.width * k, apercu.height * k);
    c.strokeStyle = '#ff9d00';
    c.lineWidth = 5;
    c.beginPath();
    c.moveTo(...versLoupe(coins[(i + 3) % 4]));
    c.lineTo(l / 2, l / 2);
    c.lineTo(...versLoupe(coins[(i + 1) % 4]));
    c.stroke();
  }
  function placer() {
    poignees.forEach((b, i) => { b.style.left = coins[i][0] * 100 + '%'; b.style.top = coins[i][1] * 100 + '%'; });
    cadre.querySelector('polygon').setAttribute('points', coins.map((p) => p[0] * 100 + ',' + p[1] * 100).join(' '));
    cadre.classList.toggle('invalid', !convexe(coins));
    $('photo-ok').disabled = !convexe(coins);
  }
  function bouger(i, x, y) {
    const borne = (v) => Math.min(1, Math.max(0, v));
    coins = coins.map((p, n) => (n === i ? [borne(x), borne(y)] : p));
    $('photo-crop-status').textContent = '';
    placer();
    grossir(i);
  }
  poignees.forEach((b, i) => {
    let prise = null;
    b.addEventListener('pointerdown', (e) => {
      const r = cadre.getBoundingClientRect();
      prise = { r, dx: coins[i][0] - (e.clientX - r.left) / r.width, dy: coins[i][1] - (e.clientY - r.top) / r.height };
      b.setPointerCapture(e.pointerId);
      grossir(i);
    });
    b.addEventListener('pointermove', (e) => {
      if (prise) bouger(i, (e.clientX - prise.r.left) / prise.r.width + prise.dx, (e.clientY - prise.r.top) / prise.r.height + prise.dy);
    });
    ['pointerup', 'pointercancel'].forEach((n) => b.addEventListener(n, () => { prise = null; loupe.hidden = true; }));
    b.addEventListener('blur', () => { loupe.hidden = true; });
    b.addEventListener('keydown', (e) => {
      const pas = { ArrowLeft: [-1, 0], ArrowRight: [1, 0], ArrowUp: [0, -1], ArrowDown: [0, 1] }[e.key];
      if (!pas) return;
      e.preventDefault();
      bouger(i, coins[i][0] + pas[0] * 0.01, coins[i][1] + pas[1] * 0.01);
    });
  });
  // Résout avec { tour, coins }, ou null si la personne annule.
  async function cadrer(page) {
    let tour = page.tour;
    coins = page.coins;
    loupe.hidden = true;
    $('photo-crop-status').textContent = '';
    const montrer = async () => {
      const c = await dessiner(page.source, tour, 1600);
      apercu.width = c.width;
      apercu.height = c.height;
      apercu.getContext('2d').drawImage(c, 0, 0);
      cadre.style.setProperty('--ratio', c.width / c.height);
      placer();
    };
    await montrer();
    dialogue.returnValue = '';
    dialogue.showModal();
    return new Promise((ok) => {
      $('photo-rotate').onclick = async () => {
        $('photo-rotate').disabled = true;
        $('photo-crop-status').textContent = '';
        tour = (tour + 1) % 4;
        const t = coins.map((p) => [1 - p[1], p[0]]);
        coins = [t[3], t[0], t[1], t[2]];
        await montrer();
        $('photo-rotate').disabled = false;
      };
      $('photo-detect').onclick = () => {
        const trouves = trouverCoins(apercu);
        // Sans feuille repérée, garder les coins déjà placés à la main.
        if (trouves !== ENTIERE) { coins = trouves; placer(); }
        $('photo-crop-status').textContent = trouves !== ENTIERE ? T('Coins détectés.')
          : T('Feuille non repérée : placez les coins à la main.');
      };
      $('photo-full').onclick = () => { coins = ENTIERE; $('photo-crop-status').textContent = ''; placer(); };
      $('photo-cancel').onclick = () => dialogue.close();
      $('photo-ok').onclick = () => dialogue.close('ok');
      dialogue.onclose = () => ok(dialogue.returnValue === 'ok' ? { tour, coins } : null);
    });
  }

  // ---------- Envoi ----------
  // Allège les pages seulement si le serveur refuserait leur poids.
  async function alleger() {
    // Part de chaque page : celles qui pèsent peu laissent leur place aux autres.
    let reste = limites.total * 0.98;
    let part = limites.page;
    pages.map((p) => p.sortie.size).sort((a, b) => a - b).forEach((taille, i) => {
      const egale = reste / (pages.length - i);
      if (taille > egale) part = Math.min(part, egale);
      reste -= Math.min(taille, egale);
    });
    const envois = [];
    for (const page of pages) {
      let blob = page.sortie;
      for (const [cote, qualite] of [[2600, 0.7], [2200, 0.65], [2000, 0.55], [1700, 0.5], [1400, 0.45]]) {
        if (blob.size <= part) break;
        blob = await enJpeg(await dessiner(page.sortie, 0, cote), qualite);
      }
      if (blob.size > part) throw new Error(T('Photos trop lourdes : retirez une page.'));
      envois.push(blob);
    }
    return envois;
  }
  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    if (occupe || !pages.length) return;
    occuper(true);
    clearTimeout(attente); // ne pas réécrire le brouillon après l’envoi
    dire(T('Envoi des photos…'));
    let message = T('Envoi impossible : vérifiez le réseau. Vos photos restent ici, réessayez.');
    try {
      const envois = await alleger().catch((err) => { message = err.message; throw err; });
      const donnees = new FormData(form);
      const csrf = donnees.get('csrf');
      donnees.delete('csrf');
      envois.forEach((b, i) => donnees.append('photos[]', b, 'page-' + (i + 1) + '.jpg'));
      const reponse = await fetch('/deposits/photo', { method: 'POST', body: donnees, headers: { 'X-CSRF-Token': csrf } });
      const type = reponse.headers.get('Content-Type') || '';
      if (!type.includes('json')) {
        message = reponse.redirected
          ? T('Votre session a expiré. Reconnectez-vous puis revenez sur cette page : vos photos y seront encore.')
          : T('Le serveur n’a pas pu recevoir les photos. Elles restent ici, réessayez.');
        throw new Error(message);
      }
      const resultat = await reponse.json();
      if (!reponse.ok || !resultat.location) {
        message = resultat.error || message;
        throw new Error(message);
      }
      await oublier();
      location.assign(resultat.location);
    } catch (err) {
      occuper(false);
      dire(message, true);
    }
  });
  form.addEventListener('input', () => { clearTimeout(attente); if (!occupe) attente = setTimeout(() => garder(), 300); });
  window.addEventListener('pageshow', (e) => { if (e.persisted) location.reload(); });

  retrouver().catch(() => {}).then(() => { occuper(false); afficher(); });
})();
