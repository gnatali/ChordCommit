'use strict';
// Lecture des photos dans un vrai Chromium (Playwright requis, voir README) :
// deux pages dessinées ici (morceau inventé, accords orange, feuille de
// biais), déposées par l'écran de photo puis lues sur la page de relecture.
const { avecSite, verifier } = require('./site_navigateur.js');

const PAGES = [
  [[0, 'Le Phare du Quai', 1], [150, 'Refrain :'],
    [230, ['Am', 0], ['F', 330], ['G7', 640]], [285, 'Demain la mer sera plus calme'],
    [370, ['C', 0], ['E6sus', 420]], [425, 'Et nous irons danser au port'],
    [510, ['F#m7', 0], ['Bb', 450]], [565, 'Sous les lumières du grand phare']],
  [[0, ['Dm', 0], ['Cmaj7', 380]], [55, 'Tous les bateaux sont revenus'],
    [140, ['G', 0]], [195, 'La ville dort et toi tu chantes'], [280, 'Encore une fois la même chanson'], [365, 'Avant de partir vers le large']],
];

avecSite('Lecture des photos navigateur', Number(process.env.CHORDCOMMIT_PORT || 8806), "$p->exec(\"SELECT 1\");", async ({ page, contexte, base, sql, capture }) => {
  const photo = async (lignes, i) => ({ name: `p${i}.jpg`, mimeType: 'image/jpeg', buffer: Buffer.from(await page.evaluate((l) => {
    const c = document.createElement('canvas');
    c.width = 1500; c.height = 2000;
    const x = c.getContext('2d');
    x.fillStyle = '#4a2020'; x.fillRect(0, 0, 1500, 2000);
    x.setTransform(1, 0.035, -0.02, 1, 90, 40);
    const papier = x.createLinearGradient(0, 0, 1300, 1800); // ombre sur la feuille
    papier.addColorStop(0, '#f4eee2'); papier.addColorStop(1, '#b9ad9a');
    x.fillStyle = papier; x.fillRect(0, 0, 1320, 1860);
    for (const [y, ...morceaux] of l) {
      for (const m of morceaux) {
        if (Array.isArray(m)) { x.fillStyle = '#e07a50'; x.font = 'bold 40px Arial, sans-serif'; x.fillText(m[0], 130 + m[1], 200 + y); }
        else if (typeof m === 'string') { x.fillStyle = '#222'; x.font = '44px Arial, sans-serif'; x.fillText(m, 130, 200 + y); }
      }
    }
    return c.toDataURL('image/jpeg', 0.9).split(',')[1];
  }, lignes), 'base64') });

  const externes = [];
  page.on('request', (r) => { if (!r.url().startsWith(base) && !/^(blob|data):/.test(r.url())) externes.push(r.url()); });
  await page.goto(base + '/deposits/photo');
  await page.waitForSelector('#photo-camera:not([disabled])', { state: 'attached' });
  await page.setInputFiles('#photo-gallery', [await photo(PAGES[0], 0), await photo(PAGES[1], 1)]);
  await page.waitForFunction(() => document.getElementById('photo-status').textContent.includes('Pages ajoutées'));
  await page.fill('[name=title]', 'Le Phare du Quai');
  await page.fill('[name=author]', 'Les Inventés');
  await Promise.all([page.waitForURL('**/deposits'), page.click('#photo-send')]);

  // Outil introuvable (réseau coupé) : message, puis nouvel essai.
  for (const fichier of ['worker.min.js', 'tesseract-core-simd-lstm.wasm.js', 'fra.traineddata.gz']) {
    await contexte.route('**/' + fichier, (r) => r.abort());
    await page.goto(base + '/deposits/1/relecture');
    const signalee = await page.waitForSelector('#photo-read button:not([hidden])', { timeout: 15000 }).then(() => true, () => false);
    verifier('panne de chargement signalée : ' + fichier, signalee);
    await contexte.unroute('**/' + fichier);
  }
  verifier('panne : signalée, saisie à la main possible', [(await page.textContent('#photo-read')).includes('n’ont pas pu être lues'),
    await page.isEditable('[name=lyrics]')], [true, true]);
  await capture('lecture-panne');
  await Promise.all([page.waitForNavigation({ timeout: 60000 }), page.click('#photo-read button')]);

  const texte = await page.inputValue('[name=lyrics]');
  if (process.env.CAPTURES) console.log(texte);
  const rangs = texte.split('\n').filter(Boolean);
  verifier('titre de section lu', rangs[0], '## Refrain');
  verifier('paroles lues', texte.replace(/\[[^\]]*\]/g, '').split('\n').map((l) => l.trim()).filter((l) => l && !l.startsWith('##')), [
    'Demain la mer sera plus calme', 'Et nous irons danser au port', 'Sous les lumières du grand phare',
    'Tous les bateaux sont revenus', 'La ville dort et toi tu chantes', 'Encore une fois la même chanson', 'Avant de partir vers le large']);
  verifier('accords orange lus, dans l’ordre', (texte.match(/\[[^\]]+\]/g) || []).join(''), '[Am][F][G7][C][E6sus][F#m7][Bb][Dm][Cmaj7][G]');
  verifier('accords au début des lignes', ['[Am]Demain', '[C]Et', '[F#m7]Sous', '[Dm]Tous', '[G]La'].every((d) => texte.includes(d)));
  verifier('photos lues une seule fois', await page.locator('#photo-read').count(), 0);
  verifier('rien n’est demandé hors du site', externes, []);
  await capture('lecture-brouillon', { fullPage: true });

  // « Relancer l'analyse » relit les photos ; une saisie faite entre-temps est respectée.
  page.on('dialog', (d) => (d.message().startsWith('Les photos sont lues') ? d.dismiss() : d.accept()));
  await page.click('[aria-label="Autres actions"]');
  await page.click('dialog[open] >> text="Relancer l’analyse"');
  await Promise.all([page.waitForNavigation(), page.click('dialog[open] button >> text="Relancer l’analyse"')]);
  await page.fill('[name=lyrics]', 'Saisi à la main');
  await page.waitForFunction(() => document.querySelector('#photo-read').textContent.includes('votre saisie est gardée'), null, { timeout: 60000 });
  verifier('saisie pendant la lecture gardée', await page.inputValue('[name=lyrics]'), 'Saisi à la main');
  await Promise.all([page.waitForNavigation(), page.click('text="Enregistrer et voir l’aperçu"')]);
  verifier('brouillon corrigé : pas de relecture automatique', [await page.locator('#photo-read').count(),
    sql('SELECT lyrics FROM partitions_deposit_drafts').flat()[0]], [0, 'Saisi à la main']);
});
