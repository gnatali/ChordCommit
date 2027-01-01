'use strict';
// Début et fin au milieu en mode Jouer, dans un vrai Chromium (Playwright
// requis, voir README) : première et dernière ligne, plein écran, rotation.
const { avecSite, verifier } = require('./site_navigateur.js');

// Morceau 1 : commence par un titre de section ; 2 : par des accords seuls et
// tient à l'écran ; 3 : sans paroles.
const SEMIS = String.raw`
  $n=date('Y-m-d H:i:s');
  $l="Couplet 1\n".implode("\n",array_map(fn($j)=>"[G]Ligne $j avec [D]paroles",range(1,40)));
  foreach([$l,"[Am] [G]\n[G]Une seule [D]ligne\n[Am] [G]",''] as $i=>$t)
    $p->prepare("INSERT INTO partitions_songs (uuid,title,author,song_key,lyrics,content_hash,published_at,visibility) VALUES (?,?,?,?,?,?,?,'public')")
      ->execute([sprintf('%08d-1111-4111-8111-111111111111',$i+1),'Morceau '.($i+1),'Auteur','G',$t,'h',$n]);`;

avecSite('Début et fin au milieu navigateur', Number(process.env.CHORDCOMMIT_PORT || 8823), SEMIS, async ({ page, base, capture }) => {
  const url = (i) => `${base}/songs/0000000${i}-1111-4111-8111-111111111111/play`;
  // Écart en pixels entre le centre d'une ligne et le milieu de la zone.
  const ecart = (bout) => page.evaluate((b) => {
    const s = document.getElementById('sheet'), z = s.getBoundingClientRect(), r = document.getElementById('sheet-text')[b].getBoundingClientRect();
    return Math.abs(r.top + r.height / 2 - z.top - z.height / 2);
  }, bout);
  const centree = async (bout) => (await ecart(bout)) <= 14;
  const aller = (y) => page.locator('#sheet').evaluate((s, v) => { s.scrollTop = v; }, y);
  const auMilieu = () => page.evaluate(() => {
    const s = document.getElementById('sheet'), z = s.getBoundingClientRect(), y = z.top + z.height / 2;
    return [...document.getElementById('sheet-text').children].find((e) => e.getBoundingClientRect().bottom > y).textContent;
  });
  const hauteur = () => page.locator('#sheet').evaluate((s) => s.clientHeight);

  for (const [nom, width, height] of [['téléphone', 390, 844], ['téléphone couché', 844, 390], ['tablette', 820, 1180], ['ordinateur', 1280, 800]]) {
    await page.setViewportSize({ width, height });
    for (const i of [1, 2]) {
      await page.goto(url(i));
      verifier(`${nom}, morceau ${i} : première ligne au milieu`, await centree('firstElementChild'));
      await aller(99999);
      verifier(`${nom}, morceau ${i} : dernière ligne au milieu`, await centree('lastElementChild'));
    }
  }

  // Défilement automatique : s'arrête seul, dernière ligne au milieu
  await page.setViewportSize({ width: 390, height: 844 });
  await page.goto(url(1));
  await page.locator('#sheet').evaluate((s) => { s.scrollTop = s.scrollHeight - s.clientHeight - 20; });
  await page.click('#scroll-btn');
  await page.waitForFunction(() => document.getElementById('scroll-btn').getAttribute('aria-pressed') === 'false', null, { timeout: 9000 });
  verifier('défilement : arrêté sur la dernière ligne', await centree('lastElementChild'));

  // Plein écran : la ligne au milieu y reste, à l'aller comme au retour
  await aller(700);
  const lue = await auMilieu(), avant = await hauteur();
  await page.click('#fs-btn');
  await page.waitForFunction(() => document.fullscreenElement && document.getElementById('sheet').clientHeight === innerHeight);
  verifier('plein écran : zone agrandie, même ligne au milieu', [await hauteur() > avant, await auMilieu()], [true, lue]);
  await capture('milieu-plein-ecran');
  await aller(0);
  verifier('plein écran : première ligne au milieu', await centree('firstElementChild'));
  await aller(700);
  await page.click('#reduce-btn');
  await page.waitForFunction((h) => !document.fullscreenElement && document.getElementById('sheet').clientHeight === h, avant);
  verifier('sortie : même ligne au milieu', await auMilieu(), lue);

  await page.goto(url(3));
  verifier('sans paroles : la page s’ouvre', await page.locator('#play-controls').isVisible());
});
