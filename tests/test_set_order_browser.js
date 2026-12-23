'use strict';
// Glisser-déposer des morceaux d'un set dans un vrai Chromium (Playwright
// requis, voir README) : souris, doigt, clavier, annulation, panne réseau et
// modification simultanée. Site complet dans une copie temporaire.
const { avecSite, verifier } = require('./site_navigateur.js');

const SEMIS = String.raw`
  $n=date('Y-m-d H:i:s');
  $p->exec("INSERT INTO partitions_sets (name,visibility,status,created_by,created_by_member_id,created_at,updated_at) VALUES ('Concert','shared','draft',1,1,'$n','$n')");
  foreach(['Set 1','Set 2','Rappel'] as $k=>$l) $p->exec("INSERT INTO partitions_set_parts (set_id,label,sort_order) VALUES (1,'$l',$k)");
  foreach([1,2,3,4,5,6] as $i){$u=str_repeat((string)$i,8).'-1111-4111-8111-111111111111';
    $p->prepare("INSERT INTO partitions_songs (uuid,title,author,song_key,lyrics,content_hash,published_at,visibility) VALUES (?,?,?,?,?,?,?,'public')")
      ->execute([$u,"Morceau $i",'Auteur','G',"[G]Paroles",'h',$n]);
    $p->exec("INSERT INTO partitions_song_group (song_uuid,duration_seconds) VALUES ('$u',60)");
    if($i<6) $p->exec("INSERT INTO partitions_set_items (set_id,part_id,position,song_uuid) VALUES (1,".($i<4?1:2).",".($i<4?$i-1:$i-4).",'$u')");
  }`;

avecSite('Ordre du set navigateur', Number(process.env.CHORDCOMMIT_PORT || 8797), SEMIS, async ({ page, contexte, base, sql, capture }) => {
  // [[morceaux du Set 1], [du Set 2], [du Rappel]], lus en base
  const ordre = () => [1, 2, 3].map((p) => sql(`SELECT id FROM partitions_set_items WHERE part_id=${p} ORDER BY position`).map((r) => Number(r[0])));

  await page.goto(base + '/sets/1/edit');

  const poignee = (id) => page.locator(`[data-item="${id}"] > .set-grip`);
  const etat = (texte) => page.waitForFunction((t) => document.querySelector('.set-order-bar').textContent.includes(t), texte, { timeout: 5000 });
  const centre = async (loc) => { const b = await loc.boundingBox(); return { x: b.x + b.width / 2, y: b.y + b.height / 2, h: b.height }; };
  // Dépose le morceau au-dessus (avant) ou au-dessous d'un autre élément.
  const glisser = async (id, cible, avant, nom) => {
    await poignee(id).scrollIntoViewIfNeeded();
    const a = await centre(poignee(id));
    await page.mouse.move(a.x, a.y);
    await page.mouse.down();
    await page.mouse.move(a.x + 10, a.y + 10);
    let b = await centre(cible);
    for (let i = 0; i < 50 && b.y > 700; i++) { // hors de vue : le bord fait défiler
      await page.mouse.move(a.x, 800 + i % 2);
      await page.waitForTimeout(50);
      b = await centre(cible);
    }
    await page.mouse.move(b.x, b.y + (avant ? -b.h / 3 : b.h / 3), { steps: 5 });
    if (nom) await capture(nom);
    await page.mouse.up();
  };
  const ligne = (id) => page.locator(`[data-item="${id}"]`);
  await capture('edition');
  verifier('sans débordement à 390 px', await page.evaluate(() => document.documentElement.scrollWidth <= 390));
  verifier('flèches de secours masquées avec JavaScript', await page.locator('.set-move:visible').count(), 0);

  await glisser(3, ligne(1), true, 'glisser');
  await etat('enregistré');
  verifier('souris : déplacé dans sa partie', ordre(), [[3, 1, 2], [4, 5], []]);
  verifier('numéros à jour', await page.locator('[data-part="1"] .pos').allInnerTexts(), ['1', '2', '3']);
  await glisser(1, ligne(4), false);
  await etat('Set 2, position 2 · enregistré');
  verifier('souris : déplacé vers une autre partie', ordre(), [[3, 2], [4, 1, 5], []]);
  verifier('durées des parties à jour', await page.locator('.set-part .muted').allInnerTexts(), ['2:00', '3:00', '']);
  await glisser(5, page.locator('[data-part="3"]'), true);
  await etat('Rappel, position 1 · enregistré');
  verifier('souris : déposé dans une partie vide', ordre(), [[3, 2], [4, 1], [5]]);
  verifier('partie remplie : plus de « Aucun morceau »', await page.locator('[data-part="3"] .set-empty').isVisible(), false);

  // Annulations successives
  for (let i = 0; i < 3; i++) await page.click('.set-order-bar button');
  await etat('Déplacement annulé · enregistré');
  verifier('annulation : ordre de départ retrouvé', ordre(), [[1, 2, 3], [4, 5], []]);
  verifier('annulation : bouton masqué ensuite', await page.locator('.set-order-bar button').isVisible(), false);

  // Échap pendant le glisser
  let a = await centre(poignee(1));
  await page.mouse.move(a.x, a.y);
  await page.mouse.down();
  await page.mouse.move(a.x, a.y + 200, { steps: 4 });
  await page.keyboard.press('Escape');
  await page.mouse.up();
  verifier('Échap : rien de déplacé', ordre(), [[1, 2, 3], [4, 5], []]);

  // Clavier : dans la partie, puis vers la suivante, le focus reste
  await poignee(2).focus();
  await page.keyboard.press('ArrowDown');
  await page.keyboard.press('ArrowDown');
  await etat('Set 2, position 1 · enregistré');
  verifier('clavier : change de partie', ordre(), [[1, 3], [2, 4, 5], []]);
  verifier('clavier : focus conservé', await page.evaluate(() => document.activeElement.closest('[data-item]')?.dataset.item), '2');
  await page.keyboard.press('Control+z');
  await page.keyboard.press('Control+z');
  await etat('Déplacement annulé · enregistré');
  verifier('Ctrl+Z : annulé', ordre(), [[1, 2, 3], [4, 5], []]);

  // Doigt : vrais événements tactiles de Chromium
  const cdp = await contexte.newCDPSession(page);
  await poignee(1).scrollIntoViewIfNeeded();
  a = await centre(poignee(1));
  const b = await centre(ligne(3));
  const defilement = await page.evaluate(() => scrollY);
  const doigt = (type, x, y) => cdp.send('Input.dispatchTouchEvent', { type, touchPoints: type === 'touchEnd' ? [] : [{ x, y }] });
  await doigt('touchStart', a.x, a.y);
  for (let i = 1; i <= 6; i++) await doigt('touchMove', a.x, a.y + (b.y + b.h / 3 - a.y) * i / 6);
  await doigt('touchEnd');
  await etat('Set 1, position 3 · enregistré');
  verifier('doigt : déplacé', ordre(), [[2, 3, 1], [4, 5], []]);
  verifier('doigt : la page n’a pas défilé', await page.evaluate(() => scrollY), defilement);

  // Réseau coupé puis revenu
  await page.route('**/order', (r) => r.abort());
  await poignee(4).focus();
  await page.keyboard.press('ArrowDown');
  await etat('Pas de réseau');
  await capture('sans-reseau');
  verifier('réseau coupé : rien en base', ordre(), [[2, 3, 1], [4, 5], []]);
  await page.unroute('**/order');
  await page.click('text="Réessayer"');
  await etat('enregistré');
  verifier('réseau revenu : enregistré', ordre(), [[2, 3, 1], [5, 4], []]);

  // Un formulaire envoyé pendant l'enregistrement : le déplacement n'est pas perdu
  await page.route('**/order', async (r) => { await new Promise((ok) => setTimeout(ok, 500)); await r.continue(); });
  await poignee(4).focus();
  await page.keyboard.press('ArrowUp');
  await page.selectOption('[name=part_id]', '2');
  await page.fill('.song-picker-input', 'morceau 6');
  await page.keyboard.press('Enter');
  await Promise.all([page.waitForURL('**ajoute=6**'), page.click('.set-add-song-form button[type=submit]')]);
  await page.unroute('**/order');
  verifier('ajout pendant l’enregistrement : tout est gardé', ordre(), [[2, 3, 1], [4, 5, 6], []]);
  verifier('ajout : confirmé', await page.locator('.set-added').innerText(), '« Morceau 6 » ajouté à Set 2.');
  verifier('ajout suivant : même partie, champ prêt', await page.evaluate(() =>
    document.querySelector('[name=part_id]').value + document.activeElement.className), '2song-picker-input');
  await capture('ajout');
  await page.keyboard.press('Escape');

  // Set modifié par quelqu'un d'autre pendant que la page est ouverte
  sql('UPDATE partitions_sets SET revision = revision + 1');
  await poignee(5).focus();
  await page.keyboard.press('ArrowUp');
  await etat('modifié ailleurs');
  await capture('conflit');
  verifier('conflit : rien d’écrasé', ordre(), [[2, 3, 1], [4, 5, 6], []]);
  verifier('conflit : poignées retirées', await poignee(5).isVisible(), false);
  await Promise.all([page.waitForEvent('load'), page.click('text="Recharger la page"')]);
  await page.locator('[data-item="4"] summary').click();
  verifier('toucher un morceau ouvre ses réglages', await page.locator('[data-item="4"] [name=note]').isVisible());
  await capture('reglages');
  await page.setViewportSize({ width: 1200, height: 900 });
  await page.evaluate(() => scrollTo(0, 0));
  await capture('large');
});
