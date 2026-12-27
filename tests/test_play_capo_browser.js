'use strict';
// Capo personnel en mode Jouer, dans un vrai Chromium (Playwright
// requis, voir README) : téléphone, tablette, plein écran, perte de réseau.
const { avecSite, verifier } = require('./site_navigateur.js');

const SEMIS = String.raw`
  $n=date('Y-m-d H:i:s');
  $p->exec("INSERT INTO partitions_sets (name,visibility,status,created_by,created_by_member_id,created_at,updated_at) VALUES ('Concert de test','shared','draft',1,1,'$n','$n')");
  $p->exec("INSERT INTO partitions_set_parts (set_id,label,sort_order,kind) VALUES (1,'Set 1',0,'set')");
  for($i=1;$i<=2;$i++){$u=sprintf('%08d-1111-4111-8111-111111111111',$i);
    $p->prepare("INSERT INTO partitions_songs (uuid,title,author,song_key,capo,tempo,lyrics,content_hash,published_at,visibility) VALUES (?,?,?,?,?,?,?,?,?,'public')")
      ->execute([$u,$i===1?'La rivière endormie au bout du chemin':'Second morceau','Auteur inventé','G',2,96,
        "## Couplet 1\n[G]Les barques [D/F#]dorment sur la rive\n[Em7]Le vent se [C]tait dans les roseaux\n\n## Refrain\n".implode("\n",array_map(fn($l)=>"[G]Ligne $l au fil de [D]l'eau",range(1,40))),'h',$n]);
    $p->exec("INSERT INTO partitions_set_items (set_id,part_id,position,song_uuid) VALUES (1,1,$i,'$u')");
  }`;

avecSite('Capo navigateur', Number(process.env.CHORDCOMMIT_PORT || 8821), SEMIS, async ({ page, base, capture }) => {
  const url = base + '/songs/00000001-1111-4111-8111-111111111111/play?set=1&item=1';
  const dansEcran = (sel) => page.locator(sel).evaluate((e) => {
    const r = e.getBoundingClientRect();
    return r.width > 0 && r.left >= 0 && r.right <= innerWidth && r.top >= 0 && r.bottom <= innerHeight;
  });
  const accords = () => page.locator('#sheet .ch').evaluateAll((l) => l.map((e) => e.textContent).filter(Boolean).slice(0, 4).join(' '));

  for (const [nom, width, height] of [['petit téléphone', 340, 640], ['téléphone', 390, 844], ['téléphone couché', 844, 390], ['tablette', 820, 1180]]) {
    await page.setViewportSize({ width, height });
    await page.goto(url);
    verifier(`${nom} : tout tient`, [await dansEcran('#menu-btn'), await dansEcran('#rehearse-btn'), await dansEcran('#fs-btn'), await dansEcran('#scroll-btn'),
      await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)], [true, true, true, true, true]);
  }
  await capture('capo-tablette');
  await page.setViewportSize({ width: 390, height: 844 });
  verifier('téléphone : en-tête sur une rangée, titre lisible', await page.evaluate(() => {
    const y = (s) => document.querySelector(s).getBoundingClientRect();
    return y('.play-title').width > 150 && y('.play-head').height < 70;
  }));
  await page.setViewportSize({ width: 390, height: 844 });

  // Capo
  await page.click('#menu-btn');
  await page.click('#capo-btn');
  verifier('liste des capos ouverte sur le choix en cours', [await dansEcran('#play-menu'), await page.locator('#menu-capo [aria-current]').getAttribute('value')], [true, '2']);
  await capture('capo-liste');
  await page.context().setOffline(true);
  await page.click('#menu-capo button[value="5"]');
  await page.locator('#menu-capo [role=alert]').waitFor();
  verifier('sans réseau : dit, et la partition reste', [await page.locator('#menu-capo').isVisible(), await accords()], [true, 'G D/F# Em7 C']);
  await page.context().setOffline(false);
  await Promise.all([page.waitForEvent('load'), page.click('#menu-capo button[value="5"]')]);
  verifier('capo 5 : autres positions', await accords(), 'E B/D# C#m7 A');
  verifier('capo 5 : sous le titre', await page.locator('.play-summary').innerText(), 'E · Guitare · capo 5 · sonne en A');
  verifier('capo 5 : point sur le bouton', await page.locator('#menu-btn').evaluate((e) => getComputedStyle(e, '::after').content), '""');

  // Fermer le menu : bouton retour, Échap, toucher la partition
  await page.click('#menu-btn');
  await page.click('#capo-btn');
  await page.click('#menu-back');
  verifier('retour au menu', [await page.locator('#menu-main').isVisible(), await page.locator('#capo-btn .v').innerText()], [true, 'Case 5']);
  await page.keyboard.press('Escape');
  verifier('Échap ferme le menu', [await page.locator('#play-menu').isVisible(), await page.evaluate(() => document.activeElement.id)], [false, 'menu-btn']);
  await page.click('#rehearse-btn');
  await page.click('#menu-btn');
  await page.mouse.click(60, 650);
  verifier('toucher la partition ferme le menu, sans annoter', [await page.locator('#play-menu').isVisible(), await page.locator('#an-dialog').isVisible()], [false, false]);
  await page.setViewportSize({ width: 844, height: 390 });
  await page.click('#menu-btn');
  verifier('téléphone couché : menu entier', await dansEcran('#play-menu'));
});
