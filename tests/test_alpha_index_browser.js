'use strict';
// Index alphabétique des partitions : sur ordinateur, le cadre contient toutes
// les lettres quelle que soit la hauteur de la fenêtre, et la lettre survolée
// grossit. Au doigt, tablette ou téléphone, aucun agrandissement.
const { avecSite, verifier } = require('./site_navigateur');

// Un titre par lettre, sauf E, Q, X et Z ; pas de chiffre non plus.
const SEMIS = `$n=date('Y-m-d H:i:s');
  foreach (array_diff(range('A','Z'),['E','Q','X','Z']) as $i=>$l) foreach ([1,2] as $k)
    $p->prepare("INSERT INTO partitions_songs (uuid,title,author,song_key,lyrics,content_hash,published_at,visibility) VALUES (?,?,'Auteur','G','[G]Texte','h',?,'public')")
      ->execute([sprintf('%08d',$i*2+$k).'-1111-4111-8111-111111111111',$l.'ob '.$k,$n]);`;

const CASES = 'nav.alpha-index > *';
// Échelle de chaque lettre affichée, une fois les transitions finies.
const echelles = async (page) => {
  await page.waitForFunction(() => document.getAnimations().every((a) => a.playState === 'finished'));
  return page.$$eval(CASES + ' > b', (els) => Object.fromEntries(els.map((b) => {
    const t = getComputedStyle(b).transform;
    return [b.textContent, t === 'none' ? 1 : Number(t.match(/[\d.]+/)[0])];
  }).filter(([, e]) => e !== 1)));
};

avecSite('Index alphabétique navigateur', Number(process.env.CHORDCOMMIT_PORT || 8833), SEMIS, async ({ page, contexte, base, capture }) => {
  const cookies = await contexte.cookies();
  const ouvrir = async (options) => {
    const c = await contexte.browser().newContext({ deviceScaleFactor: Number(process.env.ECHELLE || 1), locale: 'fr-FR', serviceWorkers: 'block', ...options });
    await c.addCookies(cookies);
    const p = await c.newPage();
    await p.goto(base + '/songs');
    return p;
  };

  const ordi = await ouvrir({ viewport: { width: 1280, height: 720 } });
  for (const [width, height] of [[1280, 480], [1280, 600], [1280, 720], [1536, 730], [1920, 1080], [700, 720]]) {
    await ordi.setViewportSize({ width, height });
    const m = await ordi.evaluate((s) => {
      const r = (e) => e.getBoundingClientRect();
      const cadre = r(document.querySelector('nav.alpha-index'));
      const cases = [...document.querySelectorAll(s)].map(r);
      const menu = r(document.querySelector('nav.hors-app'));
      return { nombre: cases.length,
        dedans: cases.every((c) => c.top >= cadre.top && c.bottom <= cadre.bottom + 0.5),
        ajuste: cadre.bottom - cases.at(-1).bottom < 6,
        sousLeMenu: cadre.top >= menu.bottom, dansLaFenetre: cadre.bottom <= innerHeight };
    }, CASES);
    verifier(`ordinateur ${width} × ${height} : lettres dans le cadre`, m,
      { nombre: 27, dedans: true, ajuste: true, sousLeMenu: true, dansLaFenetre: true });
  }

  await ordi.setViewportSize({ width: 1280, height: 720 });
  verifier('sans survol : aucune lettre agrandie', await echelles(ordi), {});
  await capture('index-page');
  const lettre = (p, l) => p.locator(CASES).filter({ hasText: new RegExp(`^${l}$`) });
  const avant = await lettre(ordi, 'K').boundingBox();
  await lettre(ordi, 'K').hover();
  verifier('survol de K : loupe sur K, voisines un peu agrandies', await echelles(ordi), { J: 1.25, K: 2, L: 1.25 });
  verifier('survol : les cases ne bougent pas', await lettre(ordi, 'K').boundingBox(), avant);
  if (process.env.CAPTURES) await ordi.screenshot({ path: process.env.CAPTURES + '/index-survol.png' });
  // La lettre agrandie déborde sur sa voisine sans lui prendre la souris.
  const l = await lettre(ordi, 'L').boundingBox();
  await ordi.mouse.move(l.x + l.width / 2, l.y + 1);
  verifier('bord de L : loupe sur L', (await echelles(ordi)).L, 2);
  await ordi.mouse.click(l.x + l.width / 2, l.y + 1);
  // L'adresse suit le clic avec un léger retard.
  await ordi.waitForURL('**#lettre-L', { timeout: 3000 }).catch(() => {});
  verifier('clic au bord de L : va à L', new URL(ordi.url()).hash, '#lettre-L');
  await ordi.mouse.move(300, 300);
  verifier('souris partie : tout reprend sa taille', await echelles(ordi), {});

  for (const [nom, viewport] of [['tablette', { width: 1024, height: 768 }], ['téléphone', { width: 390, height: 844 }]]) {
    const tactile = await ouvrir({ viewport, hasTouch: true, isMobile: true });
    await lettre(tactile, 'K').tap();
    verifier(`${nom} : pas de loupe au doigt`, await echelles(tactile), {});
    verifier(`${nom} : la lettre touchée répond`, new URL(tactile.url()).hash, '#lettre-K');
  }
  // Fenêtre étroite avec souris : présentation du téléphone, sans loupe.
  await ordi.setViewportSize({ width: 600, height: 844 });
  await lettre(ordi, 'K').hover();
  verifier('fenêtre étroite : pas de loupe', await echelles(ordi), {});
});
