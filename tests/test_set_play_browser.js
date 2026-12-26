'use strict';
// Mode Jouer d'un set dans un vrai Chromium (Playwright requis, voir README) :
// liste par-dessus la partition, titre suivant, plein écran, croix.
const { avecSite, verifier } = require('./site_navigateur.js');

const SEMIS = String.raw`
  $n=date('Y-m-d H:i:s');
  $p->exec("INSERT INTO partitions_sets (name,visibility,status,created_by,created_by_member_id,created_at,updated_at) VALUES ('Concert de test','shared','draft',1,1,'$n','$n')");
  $p->exec("INSERT INTO partitions_set_parts (set_id,label,sort_order,kind,duration_seconds) VALUES (1,'Set 1',0,'set',NULL),(1,'Pause fraîcheur',1,'pause',900),(1,'Set 2',2,'set',NULL)");
  for($i=1;$i<=24;$i++){$u=sprintf('%08d-1111-4111-8111-111111111111',$i);
    $t=$i===3?"Un titre vraiment très long pour vérifier qu'il ne pousse rien hors de l'écran":"Morceau $i";
    $p->prepare("INSERT INTO partitions_songs (uuid,title,author,song_key,lyrics,content_hash,published_at,visibility) VALUES (?,?,?,?,?,?,?,'public')")
      ->execute([$u,$t,'Auteur','G',str_repeat("[G]Une ligne de [D]paroles\n",60),'h',$n]);
    $p->exec("INSERT INTO partitions_set_items (set_id,part_id,position,song_uuid) VALUES (1,".($i<=12?1:3).",$i,'$u')");
  }`;

avecSite('Mode Jouer du set navigateur', Number(process.env.CHORDCOMMIT_PORT || 8801), SEMIS, async ({ page, base, php, capture }) => {
  const dansEcran = (sel) => page.locator(sel).evaluate((e) => {
    const r = e.getBoundingClientRect();
    return r.left >= 0 && r.right <= innerWidth && r.top >= 0 && r.bottom <= innerHeight;
  });
  await page.goto(base + '/sets/1');
  await page.click('text="Jouer le set" >> visible=true');
  verifier('position dans le set', (await page.locator('#set-list-btn').innerText()).includes('1/24'));
  await page.click('.play-next');
  await page.waitForURL('**item=2');
  verifier('titre suivant très long : tout tient à 390 px', [await dansEcran('.play-next'), await dansEcran('#fs-btn'),
    await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)], [true, true, true]);
  await capture('jouer');

  // La liste s'ouvre sur le morceau en cours, le défilement continue dessous
  await page.goto(base + '/songs/00000012-1111-4111-8111-111111111111/play?set=1&item=12');
  verifier('pause et partie suivante annoncées', (await page.locator('.play-next').innerText()).replace(/\s+/g, ' '),
    'Pause fraîcheur · Set 2 Morceau 13 ⏭');
  await page.click('#scroll-btn');
  await page.click('#set-list-btn');
  verifier('liste ouverte', await page.locator('#set-list').isVisible());
  verifier('morceau en cours visible et marqué', [await dansEcran('#set-list [aria-current]'),
    await page.locator('#set-list [aria-current] .t').innerText()], [true, 'Morceau 12']);
  const avant = await page.locator('#sheet').evaluate((e) => e.scrollTop);
  await page.waitForTimeout(500);
  verifier('la partition défile sous la liste', await page.locator('#sheet').evaluate((e) => e.scrollTop) > avant);
  await capture('jouer-liste');
  await page.mouse.click(380, 400);
  verifier('toucher à côté ferme la liste', await page.locator('#set-list').isVisible(), false);
  await page.click('#set-list-btn');
  await page.keyboard.press('Escape');
  verifier('Échap ferme la liste', await page.locator('#set-list').isVisible(), false);

  // Plein écran : repères avec les commandes, bouton pause au-dessus d'elles
  await page.click('#fs-btn');
  verifier('plein écran : commandes masquées', await page.locator('.play-set').isVisible(), false);
  await page.touchscreen.tap(150, 300);
  verifier('plein écran : commandes au toucher', await page.locator('.play-set').isVisible());
  verifier('plein écran : pause au-dessus de la barre', await page.evaluate(() =>
    document.getElementById('float-pause').getBoundingClientRect().bottom <= document.getElementById('play-controls').getBoundingClientRect().top));
  await page.click('#set-list-btn');
  verifier('plein écran : liste ouverte', await dansEcran('#set-list'));
  await capture('jouer-plein-ecran');

  // Autres morceaux du set sans quitter le plein écran (natif compris)
  const natif = () => page.evaluate(() => !!document.fullscreenElement && document.body.classList.contains('play-immersive'));
  const titre = () => page.locator('.play-title strong').textContent();
  const statut = (t) => page.waitForFunction((x) => document.getElementById('play-status').textContent.includes(x), t);
  await page.evaluate(() => { window.memePage = true; });
  await page.click('#set-list >> text="Morceau 11"');
  await page.waitForURL('**item=11');
  verifier('plein écran : morceau choisi dans la liste', [await natif(), await titre(), await page.locator('#set-list').isVisible()],
    [true, 'Morceau 11', false]);
  await page.click('.play-next');
  await page.waitForURL('**item=12');
  verifier('plein écran : suivant de la barre', [await natif(), await titre()], [true, 'Morceau 12']);
  verifier('plein écran : boutons au-dessus de jouer/pause, sans se chevaucher', await page.evaluate(() => {
    const r = (id) => document.getElementById(id).getBoundingClientRect();
    return r('reduce-btn').bottom <= r('float-prev').top && r('float-prev').bottom <= r('float-next').top
      && r('float-next').bottom <= r('float-pause').top;
  }));
  await capture('jouer-boutons-commandes');
  await page.touchscreen.tap(150, 300);
  await page.click('#float-pause');
  await page.waitForFunction(() => document.getElementById('sheet').scrollTop > 5);
  php('$p->exec("UPDATE partitions_songs SET tempo=133, lyrics=\'[Am]Paroles du treize\' WHERE title=\'Morceau 13\'");'
    + '$p->exec("UPDATE partitions_set_items SET note=\'Entrée de Zoé\' WHERE id=13");');
  await page.click('#float-next');
  await page.waitForURL('**item=13');
  verifier('plein écran : bouton suivant', [await natif(), await titre(), await page.title()], [true, 'Morceau 13', 'Morceau 13 — Jouer']);
  verifier('plein écran : partition, tempo et annotations du nouveau morceau', [
    (await page.locator('#sheet').textContent()).includes('Paroles du treize'), await page.locator('#metro-tempo').inputValue(),
    (await page.locator('.play-annotations').textContent()).includes('Entrée de Zoé'),
    await page.locator('details.chords-box').count()], [true, '133', true, 1]);
  verifier('plein écran : défilement arrêté, en haut', [await page.locator('#sheet').evaluate((e) => e.scrollTop),
    await page.locator('#float-pause').getAttribute('aria-pressed')], [0, 'false']);
  await statut('13/24 · Morceau 13');
  verifier('plein écran : commandes toujours masquées', await page.locator('.play-set').isVisible(), false);
  await page.click('#float-prev');
  await page.waitForURL('**item=12');
  verifier('plein écran : bouton précédent', [await natif(), await titre()], [true, 'Morceau 12']);
  await capture('jouer-boutons');

  // Réseau coupé sans copie locale : on reste sur le morceau, en plein écran
  await page.route('**/play?**', (r) => r.abort());
  await page.click('#float-next');
  await statut('Morceau non ouvert');
  verifier('plein écran : morceau inaccessible, on y reste', [await natif(), await titre(), page.url().endsWith('item=12')],
    [true, 'Morceau 12', true]);
  await page.unroute('**/play?**');
  await page.click('#float-next');
  await page.waitForURL('**item=13');
  await page.click('#float-prev');
  await page.waitForURL('**item=12');

  verifier('plein écran : page jamais rechargée', await page.evaluate(() => window.memePage === true));
  await page.click('#reduce-btn');
  await page.waitForFunction(() => !document.fullscreenElement);
  verifier('sortie : boutons du set masqués', await page.locator('#float-set').isVisible(), false);

  // Téléphone couché, commandes affichées : tout reste atteignable
  await page.setViewportSize({ width: 844, height: 390 });
  await page.click('#fs-btn');
  await page.touchscreen.tap(150, 150);
  await page.waitForTimeout(150);
  await capture('jouer-boutons-couche');
  verifier('plein écran couché : aucun bouton recouvert', await page.evaluate(() =>
    ['reduce-btn', 'float-prev', 'float-next', 'float-pause'].every((id) => {
      const b = document.getElementById(id), r = b.getBoundingClientRect();
      return b.contains(document.elementFromPoint(r.x + r.width / 2, r.y + r.height / 2));
    })));
  await page.click('#reduce-btn');
  await page.waitForFunction(() => !document.fullscreenElement);
  await page.setViewportSize({ width: 390, height: 844 });
  await page.click('.play-next');
  await page.waitForURL('**item=13');
  verifier('hors plein écran : navigation habituelle', await page.evaluate(() => window.memePage === undefined));
  await page.click('[aria-label="Fermer le mode Jouer"]');
  await page.waitForURL('**/sets/1');
  verifier('la croix ramène au set', await page.locator('h1').innerText(), 'Concert de test');

  await page.setViewportSize({ width: 1200, height: 800 });
  await page.goto(base + '/songs/00000024-1111-4111-8111-111111111111/play?set=1&item=24');
  verifier('dernier morceau annoncé', await page.locator('.play-next').innerText(), 'Dernier morceau du set');
  await page.click('#fs-btn');
  verifier('dernier morceau : suivant grisé', [await page.locator('#float-prev').isDisabled(), await page.locator('#float-next').isDisabled()], [false, true]);
  await page.click('#reduce-btn');
  await page.click('#set-list-btn');
  await capture('jouer-large');
});
