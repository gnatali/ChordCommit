'use strict';
// Dépôt par photo dans un vrai Chromium (Playwright requis, voir README) :
// ajout, cadrage, rotation, ordre, rechargement, panne réseau, envoi.
// Les photos sont dessinées ici : feuille blanche de biais sur fond sombre,
// (et sol clair touchant un coin), avec un pavé de couleur en haut à gauche qui identifie la page.
const { avecSite, verifier } = require('./site_navigateur.js');

const SEMIS = "$p->exec(\"SELECT 1\");";

avecSite('Dépôt par photo navigateur', Number(process.env.CHORDCOMMIT_PORT || 8805), SEMIS, async ({ page, contexte, base, sql, php, capture }) => {
  const photo = async (couleur, type = 'image/jpeg') => Buffer.from(await page.evaluate(([c, t]) => {
    const toile = document.createElement('canvas');
    toile.width = 900; toile.height = 1200;
    const x = toile.getContext('2d');
    x.fillStyle = '#3a2a1c'; x.fillRect(0, 0, 900, 1200);
    x.beginPath(); x.moveTo(120, 100); x.lineTo(800, 160); x.lineTo(760, 1120); x.lineTo(80, 1040); x.closePath();
    x.fillStyle = '#fafafa'; x.fill();
    x.fillStyle = '#d8d0c4'; x.fillRect(0, 1035, 110, 165); // sol clair collé au coin bas gauche
    x.fillStyle = c; x.fillRect(170, 180, 200, 200);
    return toile.toDataURL(t).split(',')[1];
  }, [couleur, type]), 'base64');
  const fichier = async (nom, couleur, type) => ({ name: nom + '.jpg', mimeType: type || 'image/jpeg', buffer: await photo(couleur, type) });
  const etat = (texte) => page.waitForFunction((t) => document.getElementById('photo-status').textContent.includes(t), texte, { timeout: 15000 });
  const nombre = () => page.locator('.photo-pages li').count();
  // Lettre de la couleur dominante d'une image dans un de ses coins.
  const lire = (url, x, y) => page.evaluate(async ([u, a, b]) => {
    const i = new Image(); i.src = u; await i.decode();
    const c = document.createElement('canvas'); c.width = i.naturalWidth; c.height = i.naturalHeight;
    const t = c.getContext('2d'); t.drawImage(i, 0, 0);
    const [r, v, bl] = t.getImageData(a * c.width, b * c.height, 1, 1).data;
    if (Math.min(r, v, bl) > 200) return 'blanc';
    if (Math.max(r, v, bl) < 100) return 'fond';
    return r > v && r > bl ? 'rouge' : v > bl ? 'vert' : 'bleu';
  }, [url, x, y]);
  const vignettes = async () => {
    const urls = await page.locator('.photo-pages img').evaluateAll((l) => l.map((i) => i.src));
    return Promise.all(urls.map((u) => lire(u, 0.18, 0.16)));
  };

  await page.goto(base + '/deposits');
  await page.click('[aria-label="Ajouter une partition"]');
  await page.click('dialog[open] >> text="Photographier"');
  await page.waitForSelector('#photo-camera:not([disabled])', { state: 'attached' });
  verifier('appareil photo arrière demandé', await page.getAttribute('#photo-camera', 'capture'), 'environment');
  verifier('envoi impossible sans page', await page.isDisabled('#photo-send'));

  // Prise de vue : le cadrage proposé suit la feuille.
  await page.setInputFiles('#photo-camera', await fichier('a', '#c00000'));
  await page.waitForSelector('#photo-dialog[open]');
  const coin = await page.locator('.photo-corner').evaluateAll((l) => l.map((b) => [parseFloat(b.style.left), parseFloat(b.style.top)]));
  const attendus = [[13.3, 8.3], [88.9, 13.3], [84.4, 93.3], [8.9, 86.7]];
  verifier('coins de la feuille trouvés', coin.every((p, i) => Math.hypot(p[0] - attendus[i][0], p[1] - attendus[i][1]) < 2));
  const boite = await page.locator('#photo-dialog').boundingBox();
  verifier('cadrage : tient dans l’écran du téléphone', boite.x >= 0 && boite.x + boite.width <= 390 && boite.y >= 0 && boite.y + boite.height <= 844);
  await capture('photo-cadrage');
  await page.click('#photo-ok');
  await etat('Page ajoutée');
  verifier('page redressée : pavé en haut à gauche', await vignettes(), ['rouge']);
  verifier('page redressée : fond retiré', await lire(await page.getAttribute('.photo-pages img', 'src'), 0.98, 0.98), 'blanc');

  // Annuler le cadrage n'ajoute rien.
  await page.setInputFiles('#photo-camera', await fichier('x', '#c00000'));
  await page.waitForSelector('#photo-dialog[open]');
  await page.click('#photo-cancel');
  await etat('abandonnée');
  verifier('cadrage annulé : page non ajoutée', await nombre(), 1);

  // Aucune feuille visible : la détection le dit et garde les coins placés.
  await page.setInputFiles('#photo-camera', { name: 'noir.png', mimeType: 'image/png', buffer: Buffer.from(await page.evaluate(() => {
    const c = document.createElement('canvas'); c.width = 600; c.height = 800;
    c.getContext('2d').fillRect(0, 0, 600, 800);
    return c.toDataURL().split(',')[1];
  }), 'base64') });
  await page.waitForSelector('#photo-dialog[open]');
  await page.locator('.photo-corner').nth(0).press('ArrowRight');
  await page.click('#photo-detect');
  verifier('détection sans feuille : signalée, coins conservés', [await page.textContent('#photo-crop-status'),
    await page.locator('.photo-corner').nth(0).evaluate((b) => b.style.left)], ['Feuille non repérée : placez les coins à la main.', '1%']);
  await page.click('#photo-cancel');
  await etat('abandonnée');

  // Plusieurs photos de la galerie, puis changement d'ordre.
  await page.setInputFiles('#photo-gallery', [await fichier('b', '#00a000'), await fichier('c', '#0000c0', 'image/png')]);
  await etat('Pages ajoutées');
  verifier('galerie : pages à la suite', await vignettes(), ['rouge', 'vert', 'bleu']);
  await page.click('[aria-label="Monter la page 3"]');
  verifier('ordre modifié', await vignettes(), ['rouge', 'bleu', 'vert']);

  // Fichier illisible : signalé, sans perdre les autres.
  await page.setInputFiles('#photo-gallery', { name: 'faux.jpg', mimeType: 'image/jpeg', buffer: Buffer.from('pas une image') });
  await etat('illisible');
  verifier('photo illisible : pages conservées', await nombre(), 3);

  // Rotation : quatre quarts de tour reviennent au départ, un seul tourne la page.
  await page.click('[aria-label="Cadrer la page 1"]');
  await page.waitForSelector('#photo-dialog[open]');
  await page.click('#photo-rotate');
  await page.waitForSelector('#photo-rotate:not([disabled])');
  await page.click('#photo-ok');
  await etat('Page cadrée');
  verifier('rotation : pavé passé en haut à droite',
    await lire(await page.locator('.photo-pages img').first().getAttribute('src'), 0.84, 0.18), 'rouge');
  await page.click('[aria-label="Cadrer la page 1"]');
  await page.waitForSelector('#photo-dialog[open]');
  for (let i = 0; i < 3; i++) { await page.click('#photo-rotate'); await page.waitForSelector('#photo-rotate:not([disabled])'); }
  // Coin glissé au doigt ou à la souris, puis au clavier.
  const poignee = page.locator('.photo-corner').nth(2);
  const avant = await poignee.boundingBox();
  await page.mouse.move(avant.x + 24, avant.y + 24);
  await page.mouse.down();
  await page.mouse.move(avant.x + 4, avant.y - 6, { steps: 4 });
  const cote = async () => {
    const [l, c] = [await page.locator('#photo-loupe').boundingBox(), await page.locator('#photo-crop').boundingBox()];
    return l && (l.x + l.width / 2 < c.x + c.width / 2 ? 'gauche' : 'droite');
  };
  verifier('coin droit déplacé : loupe à gauche', await cote(), 'gauche');
  await page.mouse.up();
  verifier('coin relâché : loupe masquée', await page.isHidden('#photo-loupe'));
  const apres = await poignee.boundingBox();
  verifier('coin glissé', [Math.round(apres.x - avant.x), Math.round(apres.y - avant.y)], [-20, -30]);
  await poignee.press('ArrowRight');
  verifier('coin déplacé au clavier', (await poignee.boundingBox()).x > apres.x);
  // Coin gauche : la loupe montre l'endroit du coin, bord de feuille au centre.
  await page.click('#photo-detect');
  const places = () => page.locator('.photo-corner').evaluateAll((l) => l.map((b) => [parseFloat(b.style.left), parseFloat(b.style.top)]));
  verifier('détection relancée : coins retrouvés', (await places()).every((p, i) => Math.hypot(p[0] - attendus[i][0], p[1] - attendus[i][1]) < 2));
  const gauche = await page.locator('.photo-corner').nth(0).boundingBox();
  await page.mouse.move(gauche.x + 24, gauche.y + 24);
  await page.mouse.down();
  verifier('coin gauche déplacé : loupe à droite', await cote(), 'droite');
  const loupe = await page.evaluate(() => {
    const c = document.getElementById('photo-loupe').getContext('2d');
    return [c.getImageData(90, 90, 1, 1).data[0] < 100, c.getImageData(290, 290, 1, 1).data[0] > 200];
  });
  verifier('loupe centrée sur le coin de la feuille', loupe, [true, true]);
  await capture('photo-loupe');
  await page.mouse.up();
  await page.click('#photo-full');
  await page.click('#photo-ok');
  await page.waitForFunction(() => !document.getElementById('photo-dialog').open && !document.getElementById('photo-send').disabled);
  verifier('photo entière : fond conservé', await lire(await page.locator('.photo-pages img').first().getAttribute('src'), 0.02, 0.02), 'fond');

  // Rechargement par le téléphone : tout est retrouvé.
  await page.fill('[name=title]', 'Le Phare du Quai');
  await page.fill('[name=author]', 'Les Inventés');
  await page.waitForTimeout(600);
  await page.reload();
  await etat('retrouvées');
  verifier('rechargement : pages et ordre retrouvés', (await vignettes()).slice(1), ['bleu', 'vert']);
  verifier('rechargement : titre retrouvé', await page.inputValue('[name=title]'), 'Le Phare du Quai');
  await capture('photo-pages', { fullPage: true });

  // Panne de réseau, puis session expirée : rien n'est perdu.
  await contexte.setOffline(true);
  await page.click('#photo-send');
  await etat('vérifiez le réseau');
  await contexte.setOffline(false);
  verifier('panne réseau : pages conservées', await nombre(), 3);
  const cookies = await contexte.cookies();
  await contexte.clearCookies();
  await page.click('#photo-send');
  await etat('session a expiré');
  await contexte.addCookies(cookies);

  // Suppression puis envoi.
  page.once('dialog', (d) => d.accept());
  await page.click('[aria-label="Supprimer la page 1"]');
  verifier('page supprimée', await vignettes(), ['bleu', 'vert']);
  await Promise.all([page.waitForURL('**/deposits'), page.click('#photo-send')]);
  verifier('dépôt enregistré', sql('SELECT title, filename, visibility FROM partitions_deposits'), [['Le Phare du Quai', 'Le Phare du Quai.pdf', 'private']]);
  const pdf = await (await contexte.request.get(base + '/deposits/1/download')).body();
  const images = [];
  for (let i = pdf.indexOf('/DCTDecode'); i !== -1; i = pdf.indexOf('/DCTDecode', i)) {
    const debut = pdf.indexOf('stream\n', i) + 7;
    const taille = Number(/\/Length (\d+)/.exec(pdf.toString('latin1', i, debut))[1]);
    images.push('data:image/jpeg;base64,' + pdf.subarray(debut, debut + taille).toString('base64'));
    i = debut + taille;
  }
  verifier('PDF : pages dans l’ordre choisi', await Promise.all(images.map((u) => lire(u, 0.18, 0.16))), ['bleu', 'vert']);
  await page.goto(base + '/deposits/photo');
  await page.waitForSelector('#photo-camera:not([disabled])', { state: 'attached' });
  verifier('après l’envoi : brouillon effacé', [await nombre(), await page.inputValue('[name=title]')], [0, '']);

  // Partition similaire : même écran de choix que pour un fichier.
  await page.setInputFiles('#photo-gallery', [await fichier('b', '#00a000'), await fichier('c', '#0000c0')]);
  await etat('Pages ajoutées');
  await page.fill('[name=title]', 'le phare du quai');
  await page.fill('[name=author]', 'Les Inventés');
  await Promise.all([page.waitForURL('**/deposits/confirm'), page.click('#photo-send')]);
  await page.click('text="C’est une autre version / un autre morceau"');
  verifier('similaire : second dépôt enregistré', sql('SELECT COUNT(*) FROM partitions_deposits').flat().map(Number), [2]);

  // Brouillon d'un autre compte : jamais montré.
  await page.goto(base + '/deposits/photo');
  await page.waitForSelector('#photo-camera:not([disabled])', { state: 'attached' });
  await page.setInputFiles('#photo-gallery', [await fichier('b', '#00a000'), await fichier('c', '#0000c0')]);
  await etat('Pages ajoutées');
  await page.route('**/deposits/photo', async (r) => {
    const res = await r.fetch();
    await r.fulfill({ response: res, body: (await res.text()).replace('data-account="u1"', 'data-account="u2"') });
  });
  await page.reload();
  await page.waitForSelector('#photo-camera:not([disabled])', { state: 'attached' });
  verifier('autre compte : brouillon effacé', await nombre(), 0);
  await page.unroute('**/deposits/photo');

  // Limites du serveur : 12 pages au plus, photos lourdes allégées avant l'envoi.
  await page.reload();
  await page.waitForSelector('#photo-camera:not([disabled])', { state: 'attached' });
  const bruit = Buffer.from(await page.evaluate(() => {
    const c = document.createElement('canvas'); c.width = 1500; c.height = 2000;
    const x = c.getContext('2d'); const im = x.createImageData(1500, 2000);
    for (let i = 0; i < im.data.length; i++) im.data[i] = i % 4 === 3 ? 255 : 150 + Math.random() * 60;
    x.putImageData(im, 0, 0);
    return c.toDataURL('image/jpeg', 0.95).split(',')[1];
  }), 'base64');
  const lourde = { name: 'lourde.jpg', mimeType: 'image/jpeg', buffer: bruit };
  const v = await fichier('v', '#00a000');
  await page.setInputFiles('#photo-gallery', [lourde, ...Array(12).fill(v)]);
  await etat('12 pages au plus');
  verifier('maximum de pages', [await nombre(), await page.isDisabled('#photo-camera')], [12, true]);
  php('file_put_contents("config.php", str_replace("1000000", "700000", file_get_contents("config.php")));');
  // L'opcache du serveur peut servir l'ancien réglage pendant deux secondes.
  for (let i = 0; i < 50; i++) {
    await page.reload();
    if (await page.getAttribute('#photo-form', 'data-total-bytes') === '700000') break;
    await page.waitForTimeout(100);
  }
  await etat('retrouvées');
  verifier('nouvelle limite annoncée à la page', await page.getAttribute('#photo-form', 'data-total-bytes'), '700000');
  await page.fill('[name=title]', 'Douze Pages');
  await page.fill('[name=author]', 'Les Inventés');
  await Promise.all([page.waitForURL('**/deposits'), page.click('#photo-send')]);
  verifier('photos lourdes allégées puis acceptées', sql("SELECT COUNT(*) FROM partitions_deposits WHERE title='Douze Pages'").flat().map(Number), [1]);
});
