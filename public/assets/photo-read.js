// Lecture des photos d'un dépôt sur sa page de relecture : Tesseract, hébergé
// sur le site, lit chaque page dans le navigateur ; le serveur place ensuite
// les accords et remplit le brouillon. Aucune photo ne quitte le site.
(function () {
  'use strict';
  const zone = document.getElementById('photo-read');
  if (!zone) return;
  const OUTIL = '/assets/tesseract-7.0.0/';
  const LARGEUR = 1800; // largeur de page qui donne la meilleure lecture à l'essai
  const etat = zone.querySelector('[role=status]');
  const barre = zone.querySelector('progress');
  const relance = zone.querySelector('button');
  const formulaire = document.getElementById('review-form');
  let saisie = false;
  formulaire.addEventListener('input', () => { saisie = true; });

  function dire(texte) { if (etat.textContent !== texte) etat.textContent = texte; }
  function script(src) {
    return new Promise((ok, non) => {
      if (window.Tesseract) { ok(); return; }
      const s = document.createElement('script');
      s.src = src;
      s.onload = ok;
      s.onerror = () => { s.remove(); non(new Error('script')); };
      document.head.append(s);
    });
  }

  // Encre noire sur fond blanc. La composante la plus sombre de chaque point
  // garde les accords de couleur (l'orange disparaît en gris ordinaire), puis
  // la division par le fond efface les ombres et le jaune de la lumière.
  async function preparer(adresse) {
    const img = new Image();
    img.src = adresse;
    await img.decode();
    const k = LARGEUR / Math.min(img.naturalWidth, img.naturalHeight);
    const c = document.createElement('canvas');
    const l = c.width = Math.round(img.naturalWidth * k);
    const h = c.height = Math.round(img.naturalHeight * k);
    const x = c.getContext('2d', { willReadFrequently: true });
    x.imageSmoothingQuality = 'high';
    x.drawImage(img, 0, 0, l, h);
    const image = x.getImageData(0, 0, l, h);
    const p = image.data;
    const sombre = new Uint8Array(l * h);
    for (let i = 0; i < sombre.length; i++) sombre[i] = Math.min(p[4 * i], p[4 * i + 1], p[4 * i + 2]);

    // Fond au huitième : le plus clair de chaque voisinage, puis lissé.
    const fl = Math.ceil(l / 8);
    const fh = Math.ceil(h / 8);
    let fond = new Float32Array(fl * fh);
    for (let y = 0; y < fh; y++) {
      for (let a = 0; a < fl; a++) {
        let s = 0;
        let n = 0;
        for (let v = 8 * y; v < Math.min(h, 8 * y + 8); v++) {
          for (let u = 8 * a; u < Math.min(l, 8 * a + 8); u++) { s += sombre[v * l + u]; n++; }
        }
        fond[y * fl + a] = s / n;
      }
    }
    // Une passe par ligne puis par colonne : maximum ou moyenne sur 2 r + 1 points.
    const passer = (r, maximum) => {
      for (const [pas, saut, nb, lignes] of [[1, fl, fl, fh], [fl, 1, fh, fl]]) {
        const suite = new Float32Array(fond.length);
        for (let i = 0; i < lignes; i++) {
          for (let j = 0; j < nb; j++) {
            let v = 0;
            let n = 0;
            for (let q = Math.max(0, j - r); q <= Math.min(nb - 1, j + r); q++, n++) {
              const w = fond[i * saut + q * pas];
              v = maximum ? Math.max(v, w) : v + w;
            }
            suite[i * saut + j * pas] = maximum ? v : v / n;
          }
        }
        fond = suite;
      }
    };
    passer(4, true);
    passer(10, false);
    passer(10, false);
    for (let y = 0; y < h; y++) {
      const fy = Math.min(fh - 1.001, Math.max(0, (y - 3.5) / 8));
      const j = fy | 0;
      for (let a = 0; a < l; a++) {
        const fx = Math.min(fl - 1.001, Math.max(0, (a - 3.5) / 8));
        const i = fx | 0;
        const o = j * fl + i;
        const haut = fond[o] + (fond[o + 1] - fond[o]) * (fx - i);
        const bas = fond[o + fl] + (fond[o + fl + 1] - fond[o + fl]) * (fx - i);
        const n = y * l + a;
        const v = (sombre[n] / Math.max(1, haut + (bas - haut) * (fy - j)) - 0.35) / 0.5 * 255;
        p[4 * n] = p[4 * n + 1] = p[4 * n + 2] = v; // borné à 0-255 par le tableau
      }
    }
    x.putImageData(image, 0, 0);
    return c;
  }

  // Une feuille photographiée n'est jamais tout à fait plate : la pente des
  // lignes varie du haut en bas. Elle est estimée d'après une première lecture
  // (pente = a + b y), puis annulée pour la seconde. Null si c'est inutile.
  function aplanir(blocs, c) {
    const pts = [];
    for (const b of blocs || []) {
      for (const g of b.paragraphs) {
        for (const l of g.lines) {
          const { x0, x1, y0, y1 } = l.baseline;
          const pente = (y1 - y0) / (x1 - x0);
          if (x1 - x0 > c.width / 4 && l.confidence > 60 && Math.abs(pente) < 0.15) {
            pts.push({ y: (y0 + y1) / 2 / c.height - 0.5, pente, poids: x1 - x0 });
          }
        }
      }
    }
    if (pts.length < 4) return null;
    // Moindres carrés pondérés, refaits sans les lignes qui s'en écartent.
    let a = 0;
    let b = 0;
    let gardes = pts;
    for (let tour = 0; tour < 3; tour++) {
      let n = 0, sy = 0, sp = 0, syy = 0, syp = 0;
      for (const q of gardes) { n += q.poids; sy += q.poids * q.y; sp += q.poids * q.pente; syy += q.poids * q.y * q.y; syp += q.poids * q.y * q.pente; }
      const d = n * syy - sy * sy;
      b = d > 1e-6 * n * n ? (n * syp - sy * sp) / d : 0;
      a = (sp - b * sy) / n;
      const proches = pts.filter((q) => Math.abs(q.pente - a - b * q.y) < 0.012);
      if (proches.length < 4) break;
      gardes = proches;
    }
    if (Math.max(Math.abs(a - b / 2), Math.abs(a + b / 2)) < 0.006) return null;
    const r = document.createElement('canvas');
    r.width = c.width;
    r.height = c.height;
    const x = r.getContext('2d');
    const source = c.getContext('2d').getImageData(0, 0, c.width, c.height).data;
    const image = x.createImageData(c.width, c.height);
    for (let v = 0; v < c.height; v++) {
      const pente = a + b * (v / c.height - 0.5);
      for (let u = 0; u < c.width; u++) {
        const y = v + pente * (u - c.width / 2);
        const j = Math.floor(y);
        const f = y - j;
        const i = 4 * (v * c.width + u);
        const lire1 = (w) => (w < 0 || w >= c.height ? 255 : source[4 * (w * c.width + u)]);
        image.data[i] = image.data[i + 1] = image.data[i + 2] = lire1(j) * (1 - f) + lire1(j + 1) * f;
        image.data[i + 3] = 255;
      }
    }
    x.putImageData(image, 0, 0);
    return r;
  }
  // Somme des certitudes au-dessus de 50, par lettre : plus de texte sûr, mieux c'est.
  function note(page) {
    let s = 0;
    for (const l of page.lines) for (const m of l.words) s += (m.c - 50) * m.t.length;
    return s;
  }

  // Lignes et mots lus. Les positions des lettres de Tesseract ne sont pas
  // fiables : seules celles des mots et des lignes sont envoyées.
  function resume(blocs, c) {
    const lignes = [];
    for (const b of blocs || []) {
      for (const p of b.paragraphs) {
        for (const l of p.lines) {
          lignes.push({ y: Math.round((l.baseline.y0 + l.baseline.y1) / 2), h: l.bbox.y1 - l.bbox.y0,
            words: l.words.filter((m) => m.text.trim()).map((m) => (
              { t: m.text, c: Math.round(m.confidence), x0: m.bbox.x0, x1: m.bbox.x1 })) });
        }
      }
    }
    return { width: c.width, height: c.height, lines: lignes.filter((l) => l.words.length) };
  }

  async function lire() {
    const nombre = +zone.dataset.pages;
    let outil = null;
    let page = 0;
    relance.hidden = true;
    barre.hidden = false;
    barre.max = nombre;
    barre.value = 0;
    dire(T('Chargement de l’outil de lecture (environ 7 Mo la première fois)…'));
    try {
      await script(OUTIL + 'tesseract.min.js');
      // Tesseract attend sans fin si son worker ne se charge pas : essai avant.
      if (!(await fetch(OUTIL + 'worker.min.js')).ok) throw new Error('worker');
      let panne;
      const enPanne = new Promise((_, non) => { panne = non; });
      outil = await Promise.race([enPanne, window.Tesseract.createWorker(['fra', 'eng'], 1, {
        workerPath: OUTIL + 'worker.min.js', workerBlobURL: false,
        corePath: OUTIL + 'tesseract-core-simd-lstm.wasm.js',
        langPath: location.origin + OUTIL.slice(0, -1), cacheMethod: 'none',
        logger: (m) => { if (m.status === 'recognizing text') barre.value = Math.max(barre.value, page + m.progress * 0.9); },
        errorHandler: (e) => panne(new Error(String(e))),
      })]);
      await outil.setParameters({ preserve_interword_spaces: '1', tessedit_pageseg_mode: '6' });
      const pages = [];
      for (; page < nombre; page++) {
        dire(T('Lecture de la page %s sur %s…', page + 1, nombre));
        const c = await preparer(zone.dataset.url + '/photos/' + (page + 1));
        const reconnaitre = async (toile) => (
          await Promise.race([enPanne, outil.recognize(toile, {}, { blocks: true, text: false })])).data.blocks;
        const blocs = await reconnaitre(c);
        let lue = resume(blocs, c);
        const plate = aplanir(blocs, c);
        c.width = c.height = 0; // rend la mémoire tout de suite (iPhone)
        if (plate) {
          const seconde = resume(await reconnaitre(plate), plate);
          if (note(seconde) > note(lue)) lue = seconde;
          plate.width = plate.height = 0;
        }
        pages.push(lue);
      }
      if (saisie && !confirm(T('Les photos sont lues. Remplacer ce que vous avez saisi pendant la lecture ?'))) {
        dire(T('Lecture non reprise : votre saisie est gardée.'));
        barre.hidden = true;
        return;
      }
      dire(T('Placement des accords…'));
      const reponse = await fetch(zone.dataset.url + '/lecture', { method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': formulaire.elements.csrf.value },
        body: JSON.stringify({ revision: +formulaire.elements.revision.value, pages }) });
      const json = (reponse.headers.get('Content-Type') || '').includes('json') ? await reponse.json() : {};
      if (!reponse.ok || !json.location) {
        throw Object.assign(new Error('envoi'), { affichable: json.error || T('Session expirée ou réponse inattendue : rechargez la page.') });
      }
      location.replace(json.location);
    } catch (e) {
      console.warn('Lecture des photos :', e);
      dire(e.affichable || T('Les photos n’ont pas pu être lues. Vérifiez le réseau et réessayez, ou saisissez le texte à la main.'));
      barre.hidden = true;
      relance.hidden = false;
    } finally {
      if (outil) outil.terminate();
    }
  }
  relance.addEventListener('click', lire);
  lire();
})();
