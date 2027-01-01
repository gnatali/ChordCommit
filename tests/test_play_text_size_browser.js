'use strict';
// Taille du texte en mode Jouer dans un vrai Chromium (Playwright requis, voir
// README) : « Aa » sur téléphone, A− et A+ ailleurs, enregistrement au profil.
const { avecSite, verifier } = require('./site_navigateur.js');

const SEMIS = String.raw`
  $n=date('Y-m-d H:i:s');
  $p->exec("INSERT INTO partitions_sets (name,visibility,status,created_by,created_by_member_id,created_at,updated_at) VALUES ('Concert','shared','draft',1,1,'$n','$n')");
  $p->exec("INSERT INTO partitions_set_parts (set_id,label,sort_order,kind,duration_seconds) VALUES (1,'Set 1',0,'set',NULL)");
  for($i=1;$i<=2;$i++){$u=sprintf('%08d-1111-4111-8111-111111111111',$i);$l="[Am] [G]\n";
    for($j=1;$j<=60;$j++)$l.="[G]Ligne $j avec des paroles assez [D]longues pour revenir à la ligne\n";
    $p->prepare("INSERT INTO partitions_songs (uuid,title,author,song_key,lyrics,content_hash,published_at,visibility) VALUES (?,?,?,?,?,?,?,'public')")
      ->execute([$u,"Morceau $i",'Auteur','G',$l,'h',$n]);
    $p->exec("INSERT INTO partitions_set_items (set_id,part_id,position,song_uuid) VALUES (1,1,$i,'$u')");
  }`;

avecSite('Taille du texte navigateur', Number(process.env.CHORDCOMMIT_PORT || 8813), SEMIS, async ({ page, base, sql, php, capture }) => {
  const url = (i) => `${base}/songs/0000000${i}-1111-4111-8111-111111111111/play?set=1&item=${i}`;
  const police = (sel) => page.locator(sel).first().evaluate((e) => parseFloat(getComputedStyle(e).fontSize));
  const profil = () => Number(sql('SELECT play_text_size FROM partitions_members WHERE id=1')[0][0]);
  const attendreProfil = async (t) => { for (let i = 0; i < 40 && profil() !== t; i++) await page.waitForTimeout(100); return profil(); };
  const visible = (sel) => page.locator(sel).isVisible();
  const tient = () => page.evaluate(() => {
    const c = document.getElementById('play-controls');
    return document.documentElement.scrollWidth <= innerWidth && [...c.querySelectorAll('button, input, a')].every((e) => {
      const r = e.getBoundingClientRect();
      return !r.width || (r.left >= 0 && r.right <= innerWidth && r.bottom <= innerHeight);
    });
  });
  const auMilieu = () => page.evaluate(() => {
    const s = document.getElementById('sheet'), r0 = s.getBoundingClientRect(), y = r0.top + r0.height / 2;
    return [...s.querySelector('#sheet-text').children].find((e) => { const r = e.getBoundingClientRect(); return r.height && r.bottom > y; }).textContent;
  });
  const plus = '#text-size [data-step="10"]', moins = '#text-size [data-step="-10"]';

  // Téléphone : tailles d'origine à 100 %, réglage derrière « Aa »
  await page.goto(url(1));
  verifier('100 % : tailles d’origine', [await police('#sheet'), await police('#sheet .ch'), await police('#sheet .chord-only')], [22, 17, 19]);
  verifier('téléphone : seul « Aa » est visible', [await visible('#text-size-btn'), await visible('#text-size')], [true, false]);
  await page.click('#text-size-btn');
  verifier('téléphone : réglage ouvert, tout tient à 390 px', [await visible(plus), await visible('#text-size-range'), await tient()], [true, true, true]);
  await page.setViewportSize({ width: 360, height: 740 });
  verifier('téléphone : tout tient à 360 px', await tient());
  await page.setViewportSize({ width: 390, height: 844 });

  // Ligne lue gardée, accords proportionnels, un seul envoi
  let envois = 0;
  page.on('request', (r) => { if (r.url().endsWith('/profile/play-text-size')) envois++; });
  await page.locator('#sheet').evaluate((s) => { s.scrollTop = 900; });
  const lue = await auMilieu();
  for (let i = 0; i < 3; i++) await page.click(plus);
  verifier('130 % : paroles et accords', [await police('#sheet'), await police('#sheet .ch')], [28.6, 22.1]);
  verifier('la ligne au milieu y reste', await auMilieu(), lue);
  verifier('enregistré dans le profil', await attendreProfil(130), 130);
  await page.waitForTimeout(600); // un envoi de trop aurait le temps de partir
  verifier('trois touchers, un seul envoi', envois, 1);
  verifier('le texte défile plus vite, comme il s’allonge', await page.evaluate(() => window.playScrollFactor > 1.2));
  await capture('taille-telephone');

  // Morceau suivant ouvert aussitôt après un réglage
  await page.click(plus);
  await page.click('.play-next');
  await page.waitForURL('**item=2');
  verifier('morceau suivant : la taille suit sans attendre', await page.locator('#text-size-label').textContent(), '140 %');
  verifier('morceau suivant : police à 140 %', await police('#sheet'), 30.8);
  verifier('morceau suivant : profil à 140 %', await attendreProfil(140), 140);

  // Le profil passe devant la mémoire de l'appareil, plus ancienne
  await page.waitForTimeout(1100);
  php('$p->exec("UPDATE partitions_members SET play_text_size=80 WHERE id=1");');
  await page.waitForTimeout(1100);
  await page.goto(url(1));
  verifier('réglé sur un autre appareil : le profil gagne', await police('#sheet'), 17.6);

  // Plein écran : la pause reste au-dessus de la barre agrandie
  await page.click('#fs-btn');
  await page.touchscreen.tap(150, 300);
  await page.click('#text-size-btn');
  await page.waitForTimeout(100);
  verifier('plein écran : pause au-dessus du réglage', await page.evaluate(() =>
    document.getElementById('float-pause').getBoundingClientRect().bottom <= document.getElementById('play-controls').getBoundingClientRect().top));
  await capture('taille-plein-ecran');
  await page.click('#text-size-reset');
  verifier('« Normal » ramène à 100 %', [await police('#sheet'), await attendreProfil(100)], [22, 100]);

  await page.click('#reduce-btn');
  await page.waitForFunction(() => !document.fullscreenElement);
  // Ailleurs que sur téléphone : A− et A+ visibles, sans « Aa »
  for (const [nom, width, height] of [['tablette', 820, 1180], ['ordinateur', 1280, 800]]) {
    await page.setViewportSize({ width, height });
    await page.goto(url(1));
    verifier(`${nom} : A− et A+ visibles, pas de « Aa »`,
      [await visible(plus), await visible(moins), await visible('#text-size-btn'), await tient()], [true, true, false, true]);
    await capture('taille-' + nom);
  }
  verifier('ordinateur : 23 px à 100 %', await police('#sheet'), 23);
  for (let i = 0; i < 10; i++) await page.click(plus);
  verifier('200 % : A+ s’arrête', [await page.locator(plus).isDisabled(), await police('#sheet'), await attendreProfil(200)], [true, 46, 200]);
  await page.setViewportSize({ width: 844, height: 390 });
  verifier('téléphone couché : « Aa »', [await visible('#text-size-btn'), await visible(plus)], [true, false]);

  // Mon profil
  await page.setViewportSize({ width: 390, height: 844 });
  await page.goto(base + '/profile');
  verifier('Mon profil : taille enregistrée', await page.locator('#play-text-size-value').innerText(), '200 %');
  await page.locator('#play-text-size').evaluate((e) => { e.value = 120; e.dispatchEvent(new Event('input')); });
  verifier('Mon profil : exemple à la taille choisie', [await page.locator('#play-text-size-value').innerText(), await police('#play-sample')], ['120 %', 26.4]);
  await page.click('[data-panneau="panneau-jouer"]');
  await page.locator('#play-text-size').scrollIntoViewIfNeeded();
  await capture('taille-profil');
  await page.waitForTimeout(1100);
  await page.click('#panneau-jouer button.primary');
  await page.waitForLoadState();
  verifier('Mon profil : enregistré', profil(), 120);
  await page.goto(url(1));
  verifier('Mon profil : appliqué au mode Jouer', await police('#sheet'), 26.4);
});
