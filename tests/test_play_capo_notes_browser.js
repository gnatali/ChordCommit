'use strict';
// Capo et notes personnels en mode Jouer, dans un vrai Chromium (Playwright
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

avecSite('Capo et notes navigateur', Number(process.env.CHORDCOMMIT_PORT || 8821), SEMIS, async ({ page, base, php, capture }) => {
  const url = base + '/songs/00000001-1111-4111-8111-111111111111/play?set=1&item=1';
  const dansEcran = (sel) => page.locator(sel).evaluate((e) => {
    const r = e.getBoundingClientRect();
    return r.width > 0 && r.left >= 0 && r.right <= innerWidth && r.top >= 0 && r.bottom <= innerHeight;
  });
  const accords = () => page.locator('#sheet .ch').evaluateAll((l) => l.map((e) => e.textContent).filter(Boolean).slice(0, 4).join(' '));
  const ligne = (texte) => page.locator('#sheet [data-line]', { hasText: texte }).first();
  const noteDe = (texte) => ligne(texte).evaluate((e) => e.previousElementSibling.classList.contains('my-note') ? e.previousElementSibling.innerText : null);

  for (const [nom, width, height] of [['petit téléphone', 340, 640], ['téléphone', 390, 844], ['téléphone couché', 844, 390], ['tablette', 820, 1180]]) {
    await page.setViewportSize({ width, height });
    await page.goto(url);
    verifier(`${nom} : tout tient`, [await dansEcran('#capo-btn'), await dansEcran('#notes-btn'), await dansEcran('#fs-btn'), await dansEcran('#scroll-btn'),
      await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)], [true, true, true, true, true]);
  }
  await capture('capo-notes-tablette');
  await page.setViewportSize({ width: 390, height: 844 });
  verifier('téléphone : titre et boutons sur une ligne, capo et notes dessous', await page.evaluate(() => {
    const y = (s) => document.querySelector(s).getBoundingClientRect();
    return y('.play-title').bottom <= y('#capo-btn').top && y('#fs-btn').bottom <= y('#capo-btn').top && y('.play-head').height < 115;
  }));
  await page.setViewportSize({ width: 390, height: 844 });

  // Capo
  await page.click('#capo-btn');
  verifier('liste des capos ouverte sur le choix en cours', [await dansEcran('#capo-dialog'), await page.locator('#capo-dialog [aria-current]').getAttribute('value')], [true, '2']);
  await capture('capo-liste');
  await page.context().setOffline(true);
  await page.click('#capo-dialog button[value="5"]');
  await page.locator('#capo-error').waitFor();
  verifier('sans réseau : dit, et la partition reste', [await page.locator('#capo-dialog').isVisible(), await accords()], [true, 'G D/F# Em7 C']);
  await page.context().setOffline(false);
  await Promise.all([page.waitForEvent('load'), page.click('#capo-dialog button[value="5"]')]);
  verifier('capo 5 : autres positions', await accords(), 'E B/D# C#m7 A');
  verifier('capo 5 : bouton', (await page.locator('#capo-btn').innerText()).trim(), 'Capo 5 · sonne en A ▾');

  // Notes
  await page.locator('#sheet').evaluate((e) => { e.scrollTop = 200; });
  await ligne('Le vent').click();
  verifier('hors du mode notes, toucher une ligne ne fait rien', await page.locator('#note-dialog').isVisible(), false);
  await page.click('#notes-btn');
  await ligne('Le vent').scrollIntoViewIfNeeded();
  const avant = (await ligne('Le vent').boundingBox()).y;
  await ligne('Le vent').click();
  verifier('ligne rappelée dans la fenêtre', await page.locator('#note-line').innerText(), 'Le vent se tait dans les roseaux');
  await page.fill('#note-dialog textarea', 'Arpège doux, sans médiator');
  await page.context().setOffline(true);
  await page.click('#note-dialog button.primary');
  await page.locator('#note-error').waitFor();
  verifier('sans réseau : texte gardé', await page.inputValue('#note-dialog textarea'), 'Arpège doux, sans médiator');
  await page.keyboard.press('Escape');
  verifier('Échap ne perd pas le texte', await page.locator('#note-dialog').isVisible());
  await page.context().setOffline(false);
  await capture('note-saisie');
  await page.click('#note-dialog button.primary');
  await page.locator('.my-note').waitFor();
  verifier('note au-dessus de sa ligne', await noteDe('Le vent'), 'Arpège doux, sans médiator');
  verifier('la ligne ne bouge pas', Math.abs((await ligne('Le vent').boundingBox()).y - avant) < 3);
  await page.click('#notes-general');
  await page.fill('#note-dialog textarea', 'Guitare folk, accordage normal');
  await page.click('#note-dialog button.primary');
  await page.locator('#sheet > .my-note:first-child').waitFor();
  await page.locator('.my-note', { hasText: 'Arpège' }).click();
  await page.click('#note-move');
  await ligne('Les barques').click();
  // Ces deux conditions sont déjà vraies avant le déplacement : attendre aussi la note à sa nouvelle place.
  for (let i = 0; i < 50 && await noteDe('Les barques') === null; i++) await page.waitForTimeout(100);
  await page.waitForFunction(() => !document.querySelector('#note-dialog').open && document.querySelectorAll('.my-note').length === 2);
  verifier('note déplacée', [await noteDe('Les barques'), await noteDe('Le vent')], ['Arpège doux, sans médiator', null]);
  await page.locator('#sheet').evaluate((e) => { e.scrollTop = 120; });
  await capture('notes');
  await page.click('#notes-hide');
  verifier('notes masquées', await page.locator('.my-note').first().isVisible(), false);
  await page.click('#notes-done');
  await page.reload();
  verifier('masquage gardé', await page.locator('.my-note').first().isVisible(), false);
  await page.click('#notes-btn');
  verifier('le mode notes les montre', await page.locator('.my-note').first().isVisible());

  // Plein écran : lecture seule, notes et capo du morceau suivant
  await page.click('#fs-btn');
  verifier('plein écran : mode notes quitté', await page.locator('#notes-bar').isVisible(), false);
  verifier('plein écran : notes visibles', await page.locator('.my-note').first().isVisible());
  await page.click('#float-next');
  await page.waitForFunction(() => document.title.startsWith('Second'));
  verifier('morceau suivant : ses accords, sans note', [await accords(), await page.locator('.my-note').count()], ['G D/F# Em7 C', 0]);
  await page.click('#reduce-btn');
  await page.click('#notes-btn');
  await ligne('Les barques').click();
  await page.fill('#note-dialog textarea', 'Second');
  await page.click('#note-dialog button.primary');
  await page.locator('.my-note').waitFor();
  verifier('morceau suivant : note au bon morceau', php("echo $p->query(\"SELECT song_uuid FROM partitions_member_notes WHERE note='Second'\")->fetchColumn();"),
    '00000002-1111-4111-8111-111111111111');
});
