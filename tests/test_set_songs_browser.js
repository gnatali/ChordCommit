'use strict';
// Répertoire à côté du set, sur grand écran, dans un vrai Chromium
// (Playwright requis, voir README) : glisser, bouton +, recherche, annulation.
const { avecSite, verifier } = require('./site_navigateur.js');

const SEMIS = String.raw`
  $n=date('Y-m-d H:i:s');
  $p->exec("INSERT INTO partitions_sets (name,visibility,status,created_by,created_by_member_id,created_at,updated_at) VALUES ('Concert','shared','draft',1,1,'$n','$n')");
  $p->exec("INSERT INTO partitions_set_parts (set_id,label,sort_order,kind) VALUES (1,'Set 1',0,'set'),(1,'Entracte',1,'pause'),(1,'Set 2',2,'set')");
  for($i=1;$i<=30;$i++){$u=sprintf('%08d-1111-4111-8111-111111111111',$i);
    $p->prepare("INSERT INTO partitions_songs (uuid,title,author,song_key,lyrics,content_hash,published_at,visibility) VALUES (?,?,?,?,?,?,?,'public')")
      ->execute([$u,$i===20?'Été indien':"Morceau $i",'Auteur','G',"[G]Paroles",'h',$n]);
    $p->exec("INSERT INTO partitions_song_group (song_uuid,duration_seconds) VALUES ('$u',60)");
    if($i<4) $p->exec("INSERT INTO partitions_set_items (set_id,part_id,position,song_uuid) VALUES (1,1,".($i-1).",'$u')");
  }`;

avecSite('Répertoire du set navigateur', Number(process.env.CHORDCOMMIT_PORT || 8803), SEMIS, async ({ page, base, sql, capture }) => {
  // Numéros des morceaux de chaque partie, lus en base
  const contenu = () => [1, 3].map((p) => sql(`SELECT song_uuid FROM partitions_set_items WHERE part_id=${p} ORDER BY position`).map((r) => parseInt(r[0], 10)));
  const etat = (texte) => page.waitForFunction((t) => document.querySelector('.set-order-bar').textContent.includes(t), texte, { timeout: 5000 });
  const ligne = (titre) => page.locator(`.set-songs li:has([aria-label="Ajouter ${titre}"])`);
  const centre = async (loc) => { const b = await loc.boundingBox(); return { x: b.x + b.width / 2, y: b.y + b.height / 2, h: b.height }; };
  const glisser = async (titre, x, y, nom) => {
    await ligne(titre).scrollIntoViewIfNeeded();
    const a = await centre(ligne(titre).locator('.t'));
    await page.mouse.move(a.x, a.y);
    await page.mouse.down();
    await page.mouse.move(a.x + 10, a.y + 5);
    await page.mouse.move(x, y, { steps: 5 });
    if (nom) await capture(nom);
    await page.mouse.up();
  };

  await page.goto(base + '/sets/1/edit');
  verifier('téléphone : formulaire d’ajout, pas de répertoire', [await page.locator('.set-songs').isVisible(),
    await page.locator('.set-add-song-form').isVisible()], [false, true]);
  await page.setViewportSize({ width: 1280, height: 800 });
  verifier('grand écran : répertoire à la place du formulaire', [await page.locator('.set-songs').isVisible(),
    await page.locator('.set-add-song-form').isVisible()], [true, false]);
  verifier('sans débordement', await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth));
  verifier('morceaux déjà dans le set signalés', await page.locator('.set-songs li .badge:visible').count(), 3);

  // Glisser à une place précise, sans recharger
  await page.evaluate(() => { window.temoin = 1; });
  let b = await centre(page.locator('[data-item="2"]'));
  await glisser('Morceau 10', b.x, b.y - b.h / 3, 'repertoire');
  await etat('ajouté : Set 1, position 2 · enregistré');
  verifier('glisser : ajouté à sa place', contenu(), [[1, 10, 2, 3], []]);
  b = await centre(page.locator('[data-part="3"]'));
  await glisser('Morceau 11', b.x, b.y);
  await etat('ajouté : Set 2, position 1 · enregistré');
  verifier('glisser : ajouté dans une partie vide', contenu(), [[1, 10, 2, 3], [11]]);
  verifier('résumé et durée à jour', [(await page.locator('#set-summary').innerText()).startsWith('5 morceaux · 5:00'),
    await page.locator('[data-duration="1"]').innerText()], [true, '4:00']);
  verifier('confirmation de suppression à jour', (await page.locator('[data-part-delete="1"]').getAttribute('data-confirm')).includes('ses 4 morceaux'));
  b = await centre(ligne('Morceau 12').locator('.t'));
  await glisser('Morceau 12', b.x + 30, b.y + 60);
  verifier('relâché sur le répertoire : rien d’ajouté', contenu(), [[1, 10, 2, 3], [11]]);

  // Recherche sans accent, bouton +
  await page.fill('.set-songs input', 'ete auteur');
  verifier('recherche : accents ignorés', await page.locator('.set-songs li:visible .t').allInnerTexts().then((t) => t.map((x) => x.split('\n')[0])), ['Été indien']);
  await page.selectOption('.set-songs select', '3');
  await page.click('[aria-label="Ajouter Été indien"]');
  await etat('« Été indien » ajouté : Set 2, position 2 · enregistré');
  verifier('bouton + : ajouté en fin de partie choisie', contenu(), [[1, 10, 2, 3], [11, 20]]);
  verifier('ajouté : signalé dans le répertoire', await page.locator('.set-songs li:visible .badge').isVisible());

  // Un morceau ajouté se déplace et se règle comme les autres
  const neuf = page.locator('.set-item', { hasText: 'Été indien' });
  await neuf.locator('.set-grip').focus();
  await page.keyboard.press('ArrowUp');
  await etat('Set 2, position 1 · enregistré');
  verifier('morceau ajouté : déplaçable', contenu(), [[1, 10, 2, 3], [20, 11]]);
  await neuf.locator('summary').click();
  await neuf.locator('.variant-member option').first().waitFor({ state: 'attached', timeout: 5000 });
  verifier('morceau ajouté : musiciens proposés', await neuf.locator('.variant-member option').allInnerTexts(), ['Admin']);
  await capture('repertoire-ajout');

  for (const attendu of ['Déplacement annulé · enregistré', 'Ajout annulé · enregistré']) {
    await page.click('.set-order-bar button');
    await etat(attendu);
  }
  verifier('annulation : déplacement puis ajout', contenu(), [[1, 10, 2, 3], [11]]);
  verifier('annulation : plus signalé dans le répertoire', await page.locator('.set-songs li:visible .badge:visible').count(), 0);

  // Déplacer un morceau pendant que l'annulation d'un ajout est en route
  await page.click('[aria-label="Ajouter Été indien"]');
  await etat('ajouté : Set 2, position 2 · enregistré');
  await page.route('**/remove', async (r) => { await new Promise((ok) => setTimeout(ok, 400)); await r.continue(); });
  await page.click('.set-order-bar button');
  await page.locator('[data-item="3"] .set-grip').focus();
  await page.keyboard.press('ArrowUp');
  await etat('Ajout annulé · enregistré');
  await page.unroute('**/remove');
  verifier('déplacement pendant une annulation : gardé', contenu(), [[1, 10, 3, 2], [11]]);
  await page.click('.set-order-bar button');
  await etat('Déplacement annulé · enregistré');
  verifier('déplacement pendant une annulation : annulable', contenu(), [[1, 10, 2, 3], [11]]);

  // Deux ajouts coup sur coup, et un départ de la page pendant l'envoi
  await page.fill('.set-songs input', '');
  await page.route('**/items', async (r) => { await new Promise((ok) => setTimeout(ok, 300)); await r.continue(); });
  await page.click('[aria-label="Ajouter Morceau 13"]');
  await page.click('[aria-label="Ajouter Morceau 14"]');
  verifier('page jamais rechargée jusque-là', await page.evaluate(() => window.temoin), 1);
  await page.click('text="Terminer" >> visible=true');
  await page.waitForURL('**/sets/1');
  await page.unroute('**/items');
  verifier('ajouts rapprochés puis Terminer : rien de perdu', contenu(), [[1, 10, 2, 3], [11, 13, 14]]);
  await page.goto(base + '/sets/1/edit');

  // Réseau coupé, puis set modifié ailleurs
  await page.route('**/items', (r) => r.abort());
  await page.click('[aria-label="Ajouter Morceau 15"]');
  await etat('« Morceau 15 » n’est pas ajouté');
  await page.unroute('**/items');
  sql('UPDATE partitions_sets SET revision = revision + 1');
  await page.click('[aria-label="Ajouter Morceau 15"]');
  await etat('modifié ailleurs');
  verifier('conflit : rien d’ajouté', contenu(), [[1, 10, 2, 3], [11, 13, 14]]);
  verifier('conflit : boutons retirés', await page.locator('[aria-label="Ajouter Morceau 15"]').isVisible(), false);
});
