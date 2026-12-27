'use strict';
// Partition de ukulélé et choix de l'instrument, dans un vrai Chromium
// (Playwright requis, voir README) : fiche, éditeur d'accord, mode Jouer.
const { avecSite, verifier } = require('./site_navigateur.js');

const SEMIS = String.raw`
  $n=date('Y-m-d H:i:s');
  $p->exec("INSERT INTO partitions_sets (name,visibility,status,created_by,created_by_member_id,created_at,updated_at) VALUES ('Concert de test','shared','draft',1,1,'$n','$n')");
  $p->exec("INSERT INTO partitions_set_parts (set_id,label,sort_order,kind) VALUES (1,'Set 1',0,'set')");
  foreach([['ukulele','Le petit bateau de papier'],['guitar','Second morceau']] as $i=>[$ins,$t]){$u=sprintf('%08d-1111-4111-8111-111111111111',$i+1);
    $p->prepare("INSERT INTO partitions_songs (uuid,title,author,song_key,capo,tempo,lyrics,content_hash,published_at,visibility,instrument) VALUES (?,?,?,?,?,?,?,?,?,'public',?)")
      ->execute([$u,$t,'Auteur inventé','C',2,96,
        "## Couplet 1\n[C]Petit bateau de [Am]papier\n[F]Vogue au fil de [G7]l'eau\n\n## Refrain\n".implode("\n",array_map(fn($l)=>"[C]Ligne $l au fil de [F]l'eau",range(1,30))),'h',$n,$ins]);
    $p->exec("INSERT INTO partitions_set_items (set_id,part_id,position,song_uuid) VALUES (1,1,$i,'$u')");
  }`;

avecSite('Instrument navigateur', Number(process.env.CHORDCOMMIT_PORT || 8823), SEMIS, async ({ page, base, sql, capture: photo }) => {
  // Laisse finir les transitions de page avant une capture.
  const capture = async (image) => { if (process.env.CAPTURES) { await page.waitForTimeout(500); await photo(image); } };
  const fiche = base + '/songs/00000001-1111-4111-8111-111111111111';
  const url = fiche + '/play?set=1&item=1';
  const dansEcran = (sel) => page.locator(sel).evaluate((e) => {
    const r = e.getBoundingClientRect();
    return r.width > 0 && r.left >= 0 && r.right <= innerWidth && r.top >= 0 && r.bottom <= innerHeight;
  });
  const accords = () => page.locator('#sheet .ch').evaluateAll((l) => l.map((e) => e.textContent).filter(Boolean).slice(0, 4).join(' '));
  const sansDebord = () => page.evaluate(() => document.documentElement.scrollWidth <= innerWidth);

  // Liste et fiche
  await capture('liste-telephone');
  await page.goto(fiche);
  verifier('fiche : rien ne déborde', await sansDebord());
  verifier('fiche : ukulélé affiché', await page.locator('.instrument-switch [aria-pressed="true"]').textContent(), 'Ukulélé');
  await page.locator('.chords-box').evaluate((e) => { e.open = true; });
  await capture('fiche-ukulele');
  await page.click('.instrument-switch button[value="guitar"]');
  await page.locator('.instrument-switch button[value="guitar"][aria-pressed="true"]').waitFor();
  verifier('fiche : accords de guitare qui s’entendent', (await page.locator('.sheet .ch').first().textContent()), 'D');
  await page.locator('.chords-box').evaluate((e) => { e.open = true; });
  await capture('fiche-guitare');
  await page.click('.instrument-switch button[value="ukulele"]');
  await page.locator('.instrument-switch button[value="ukulele"][aria-pressed="true"]').waitFor();

  // Mode Jouer : en-tête
  for (const [nom, width, height] of [['petit téléphone', 340, 640], ['téléphone', 390, 844], ['téléphone couché', 844, 390], ['tablette', 820, 1180]]) {
    await page.setViewportSize({ width, height });
    await page.goto(url);
    verifier(`${nom} : tout tient`, [await dansEcran('#instrument-btn'), await dansEcran('#capo-btn'), await dansEcran('#rehearse-btn'), await dansEcran('#fs-btn'),
      await dansEcran('#scroll-btn'), await sansDebord()], [true, true, true, true, true, true]);
  }
  await page.setViewportSize({ width: 390, height: 844 });
  verifier('téléphone : en-tête sur deux rangées', await page.locator('.play-head').evaluate((e) => e.getBoundingClientRect().height < 115));
  await capture('jouer-ukulele');

  // Choix de l'instrument
  await page.click('#instrument-btn');
  verifier('liste ouverte sur l’instrument en cours', [await dansEcran('#instrument-dialog'), await page.locator('#instrument-dialog [aria-current]').getAttribute('value')], [true, 'ukulele']);
  await capture('jouer-choix-instrument');
  await page.context().setOffline(true);
  await page.click('#instrument-dialog button[value="guitar"]');
  await page.locator('#instrument-dialog .flash-error').waitFor();
  verifier('sans réseau : dit, et la partition reste', [await page.locator('#instrument-dialog').isVisible(), await accords()], [true, 'C Am F G7']);
  await page.context().setOffline(false);
  await page.click('#instrument-dialog button[value="guitar"]');
  await page.waitForFunction(() => document.querySelector('#instrument-btn')?.textContent.includes('Guitare'));
  verifier('guitare : accords sans capo, même son', await accords(), 'D Bm G A7');
  verifier('guitare : toujours dans le set', new URL(page.url()).search, '?set=1&item=1');
  await capture('jouer-guitare');
  await page.click('#capo-btn');
  await page.click('#capo-dialog button[value="2"]');
  await page.waitForFunction(() => document.querySelector('#capo-btn')?.textContent.includes('Capo 2'));
  verifier('guitare : son propre capo', [await accords(), sql('SELECT instrument, capo FROM partitions_member_capos')], ['C Am F G7', [['guitar', 2]]]);
  await page.click('#instrument-btn');
  await page.click('#instrument-dialog .choice-close');
  verifier('liste fermée sans rien changer', await page.locator('#instrument-dialog').isVisible(), false);

  // Éditeur d'accord à 4 cordes
  await page.goto(fiche + '/edit');
  verifier('éditeur : rien ne déborde', await sansDebord());
  await page.locator('.chords-box').evaluate((e) => { e.open = true; });
  await page.click('.chord-pencil[data-chord="C"]');
  verifier('éditeur : doigté et notes du ukulélé', [await page.textContent('#chord-fing-live'), await page.locator('#chord-board').evaluate((e) =>
    getComputedStyle(e).gridTemplateColumns.split(' ').length <= 5), (await page.textContent('#chord-notes-live')).includes('Do')], ['0003', true, true]);
  verifier('éditeur : tient à l’écran', await sansDebord());
  await capture('editeur-accord-ukulele');
});
