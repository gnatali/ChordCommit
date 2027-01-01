'use strict';
// Défilement automatique sans tremblement, dans un vrai Chromium (Playwright
// requis, voir README) : le texte avance à chaque image, à vitesse constante,
// alors que Chrome arrondit scrollTop au pixel.
const { avecSite, verifier } = require('./site_navigateur.js');

const SEMIS = String.raw`
  $n=date('Y-m-d H:i:s');
  $l="Couplet 1\n".implode("\n",array_map(fn($j)=>"[G]Ligne $j avec [D]paroles",range(1,60)));
  $p->prepare("INSERT INTO partitions_songs (uuid,title,author,song_key,lyrics,content_hash,published_at,visibility) VALUES (?,?,?,?,?,?,?,'public')")
    ->execute(['00000001-1111-4111-8111-111111111111','Morceau','Auteur','G',$l,'h',$n]);`;

avecSite('Défilement fluide navigateur', Number(process.env.CHORDCOMMIT_PORT || 8833), SEMIS, async ({ page, base }) => {
  await page.setViewportSize({ width: 1280, height: 800 });
  await page.goto(`${base}/songs/00000001-1111-4111-8111-111111111111/play`);
  const decalage = () => page.locator('#sheet-text').evaluate((t) => t.style.transform);

  for (const [vitesse, attendu] of [[1, 9], [3, 27], [10, 90]]) {
    await page.locator('#scroll-speed').evaluate((i, v) => { i.value = v; i.dispatchEvent(new Event('input')); }, vitesse);
    await page.click('#scroll-btn');
    // Position réelle d'une ligne et heure de chaque image, une fois lancé.
    const m = await page.evaluate(() => new Promise((ok) => {
      const ligne = document.getElementById('sheet-text').children[20], r = [];
      requestAnimationFrame(function image(ts) {
        r.push([ts, ligne.getBoundingClientRect().top]);
        if (r.length < 100) requestAnimationFrame(image); else ok(r.slice(10));
      });
    }));
    await page.click('#scroll-btn');
    const ecart = Math.max(...m.map(([ts, y]) => Math.abs(m[0][1] - y - attendu * (ts - m[0][0]) / 1000)));
    if (ecart >= 0.1) console.log(`  écart ${ecart.toFixed(3)} px`);
    verifier(`vitesse ${vitesse} : position exacte à chaque image`, ecart < 0.1);
    verifier(`vitesse ${vitesse} : texte calé sur les pixels à la pause`, await decalage(), '');
  }

  // Le décalage d'une fraction de pixel change bien l'image affichée.
  const zone = { x: 0, y: 150, width: 700, height: 450 };
  const images = [];
  await page.locator('#sheet').evaluate((s) => { s.scrollTop = 400; s.classList.add('auto-scroll'); });
  for (const d of [0, 0.25, 0.5, 0.75]) {
    await page.locator('#sheet-text').evaluate((t, v) => { t.style.transform = `translateY(-${v}px)`; }, d);
    images.push((await page.screenshot({ clip: zone })).toString('base64'));
  }
  verifier('fraction de pixel visible à l’écran', new Set(images).size, 4);
});
