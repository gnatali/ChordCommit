'use strict';
// Mode Jouer dans un vrai Chromium (Playwright requis, voir README) : l'écran
// reste allumé dès l'ouverture, en plein écran ou non. Le verrou du navigateur
// est remplacé par un faux, observable et refusable.
const { avecSite, verifier } = require('./site_navigateur.js');

const MORCEAU = '00000001-1111-4111-8111-111111111111';
const SEMIS = String.raw`
  $n=date('Y-m-d H:i:s');
  $p->prepare("INSERT INTO partitions_songs (uuid,title,author,song_key,lyrics,content_hash,published_at,visibility) VALUES (?,?,?,?,?,?,?,'public')")
    ->execute(['${MORCEAU}','Morceau 1','Auteur','G',str_repeat("[G]Une ligne de [D]paroles\n",60),'h',$n]);`;

avecSite('Écran allumé navigateur', Number(process.env.CHORDCOMMIT_PORT || 8801), SEMIS, async ({ page, contexte, base }) => {
  await contexte.addInitScript(() => {
    const veille = window.veille = { actifs: 0, demandes: 0, refuser: sessionStorage.refuser === '1', verrous: [] };
    Object.defineProperty(navigator, 'wakeLock', { value: { request: async () => {
      veille.demandes++;
      if (veille.refuser) throw new DOMException('refusé', 'NotAllowedError');
      const verrou = new EventTarget();
      let actif = true;
      veille.actifs++;
      verrou.release = async () => {
        if (!actif) return;
        actif = false; veille.actifs--;
        verrou.dispatchEvent(new Event('release'));
      };
      veille.verrous.push(verrou);
      return verrou;
    } } });
  });
  const etat = () => page.evaluate(() => [window.veille.actifs, window.veille.demandes]);
  const perdre = () => page.evaluate(() => window.veille.verrous.at(-1).release());
  const visibilite = (v) => page.evaluate((x) => {
    Object.defineProperty(document, 'visibilityState', { value: x, configurable: true });
    document.dispatchEvent(new Event('visibilitychange'));
  }, v);
  const jouer = `${base}/songs/${MORCEAU}/play`;

  await page.goto(`${base}/songs/${MORCEAU}`);
  verifier('fiche du morceau : veille normale', await etat(), [0, 0]);
  await page.goto(jouer);
  verifier('écran allumé dès l\'ouverture, sans rien toucher', await etat(), [1, 1]);

  await page.click('#fs-btn');
  await page.waitForFunction(() => !!document.fullscreenElement);
  verifier('plein écran : toujours allumé, un seul verrou', await etat(), [1, 1]);
  await page.click('#reduce-btn');
  await page.waitForFunction(() => !document.fullscreenElement);
  verifier('sortie par le bouton : toujours allumé', await etat(), [1, 1]);
  await page.click('#fs-btn');
  await page.waitForFunction(() => !!document.fullscreenElement);
  await page.evaluate(() => document.exitFullscreen());
  await page.waitForFunction(() => !document.body.classList.contains('play-immersive'));
  verifier('sortie par le système : toujours allumé', await etat(), [1, 1]);

  // Le navigateur relâche le verrou quand l'application passe derrière
  await visibilite('hidden');
  await perdre();
  verifier('en arrière-plan : veille normale', await etat(), [0, 1]);
  await visibilite('visible');
  verifier('au retour : écran de nouveau allumé', await etat(), [1, 2]);

  await perdre();
  await page.touchscreen.tap(150, 300);
  verifier('verrou retiré par le système : repris au toucher', await etat(), [1, 3]);

  await page.evaluate(() => window.dispatchEvent(new Event('pagehide')));
  verifier('page quittée : verrou relâché', await etat(), [0, 3]);
  await page.evaluate(() => window.dispatchEvent(new Event('pageshow')));
  verifier('page retrouvée par Précédent : écran allumé', await etat(), [1, 4]);

  await page.evaluate(() => { sessionStorage.refuser = '1'; });
  await page.goto(jouer);
  verifier('verrou refusé : aucun, sans boucle', [(await etat())[0], (await etat())[1] <= 2], [0, true]);
  await page.evaluate(() => { window.veille.refuser = false; });
  await page.touchscreen.tap(150, 300);
  verifier('refus levé : écran allumé au toucher suivant', (await etat())[0], 1);
});
