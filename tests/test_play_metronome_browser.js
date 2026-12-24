'use strict';
// Métronome en mode Jouer dans un vrai Chromium (Playwright requis, voir
// README) : bouton ♩ qui ouvre une rangée sur téléphone, réglages ailleurs.
const { avecSite, verifier } = require('./site_navigateur.js');

const SEMIS = String.raw`
  $n=date('Y-m-d H:i:s');
  $p->exec("INSERT INTO partitions_sets (name,visibility,status,created_by,created_by_member_id,created_at,updated_at) VALUES ('Concert','shared','draft',1,1,'$n','$n')");
  $p->exec("INSERT INTO partitions_set_parts (set_id,label,sort_order,kind,duration_seconds) VALUES (1,'Set 1',0,'set',NULL)");
  foreach([1=>null,2=>112] as $i=>$t){$u=sprintf('%08d-1111-4111-8111-111111111111',$i);
    $p->prepare("INSERT INTO partitions_songs (uuid,title,author,song_key,tempo,lyrics,content_hash,published_at,visibility) VALUES (?,?,?,?,?,?,?,?,'public')")
      ->execute([$u,"Morceau $i",'Auteur','G',$t,str_repeat("[G]Une ligne de [D]paroles\n",40),'h',$n]);
    $p->exec("INSERT INTO partitions_set_items (set_id,part_id,position,song_uuid) VALUES (1,1,$i,'$u')");
  }`;

avecSite('Métronome navigateur', Number(process.env.CHORDCOMMIT_PORT || 8815), SEMIS, async ({ page, base, capture }) => {
  const url = (i) => `${base}/songs/0000000${i}-1111-4111-8111-111111111111/play?set=1&item=${i}`;
  const visible = (sel) => page.locator(sel).isVisible();
  const texte = (sel) => page.locator(sel).textContent();
  const hauteur = () => page.locator('#play-controls').evaluate((e) => e.offsetHeight);
  const tient = () => page.evaluate(() => document.documentElement.scrollWidth <= innerWidth
    && [...document.querySelectorAll('#play-controls *, .play-head *')].every((e) => {
      const r = e.getBoundingClientRect();
      return !r.width || (r.left >= 0 && r.right <= innerWidth && r.bottom <= innerHeight);
    }));
  const enMarche = async () => [await visible('#metro-dots'), await texte('#metro-word'), await page.locator('#metro-open.running').count()];

  // Téléphone : rangée derrière ♩, qui porte le tempo
  await page.goto(url(1));
  verifier('sans tempo : 80 bpm sur le bouton', await texte('#metro-open-tempo'), '80');
  await page.goto(url(2));
  verifier('téléphone : ♩ seul, au tempo du morceau',
    [await visible('#metro-open'), await visible('#metro'), await texte('#metro-open-tempo'), await visible('.tempo-badge')], [true, false, '112', false]);
  verifier('téléphone : vitesse avec − et +, sans curseur',
    [await visible('#speed-down'), await visible('#speed-up'), await visible('#scroll-speed')], [true, true, false]);
  await page.click('#text-size-btn');
  await page.click('#metro-open');
  verifier('♩ ferme « Aa »', [await visible('#metro'), await visible('#text-size')], [true, false]);
  await page.click('#text-size-btn');
  verifier('« Aa » ferme ♩', [await visible('#metro'), await visible('#text-size'),
    await page.getAttribute('#metro-open', 'aria-expanded')], [false, true, 'false']);
  await page.click('#metro-open');

  // Réglage et marche
  await page.click('#tempo-up');
  await page.click('#metro-btn');
  verifier('lancé', await enMarche(), [true, 'Arrêter', 1]);
  await page.locator('#metro-range').fill('150');
  verifier('curseur : tempo partout, toujours en marche',
    [await page.inputValue('#metro-tempo'), await texte('#metro-open-tempo'), ...await enMarche()], ['150', '150', true, 'Arrêter', 1]);
  await capture('metronome-telephone');
  await page.click('#metro-open');
  verifier('rangée fermée : la pastille reste', [await visible('#metro'), ...await enMarche()], [false, true, 'Arrêter', 1]);
  await page.click('#metro-open');
  await page.click('#metro-btn');
  verifier('arrêté', await enMarche(), [false, 'Lancer', 0]);
  await page.fill('#metro-tempo', '999');
  await page.press('#metro-tempo', 'Enter');
  verifier('saisie au clavier bornée à 240', [await page.inputValue('#metro-tempo'), await texte('#metro-open-tempo')], ['240', '240']);

  // Plein écran depuis l'en-tête, remplacé à chaque morceau
  const immersif = () => page.evaluate(() => document.body.classList.contains('play-immersive'));
  await page.click('#fs-btn');
  verifier('plein écran depuis l’en-tête', await immersif());
  await page.click('#float-prev');
  await page.waitForFunction(() => document.title.startsWith('Morceau 1'));
  verifier('morceau changé : son tempo sur ♩', await texte('#metro-open-tempo'), '80');
  await page.click('#reduce-btn');
  await page.click('#fs-btn');
  verifier('morceau changé : plein écran encore possible', await immersif());
  // Page gardée hors-ligne par une version qui avait ce bouton dans la barre
  await page.route('**/play?*', async (route) => {
    const rep = await route.fetch();
    await route.fulfill({ response: rep, body: (await rep.text()).replace(/<button id="fs-btn".*?<\/button>/, '') });
  });
  await page.click('#float-next');
  await page.waitForFunction(() => document.title.startsWith('Morceau 2'));
  await page.unroute('**/play?*');
  await page.click('#reduce-btn');
  verifier('ancienne page hors-ligne : bouton gardé', await visible('.play-head #fs-btn'));
  await page.waitForFunction(() => !document.fullscreenElement);

  // Une rangée de moins, tout tient, vitesse réglable ou durée
  for (const [largeur, haut, tel] of [[320, 600, true], [360, 740, true], [390, 844, true], [844, 390, true], [768, 1024, false], [820, 1180, false], [1280, 800, false]]) {
    await page.setViewportSize({ width: largeur, height: haut });
    await page.goto(url(1));
    verifier(`${largeur} px : deux rangées, tout tient`, [await hauteur() < 125, await tient(), await visible('#metro-open')], [true, true, tel]);
    if (tel) {
      await page.click('#metro-open');
      verifier(`${largeur} px : rangée ouverte, tout tient dans les marges`, [await visible('#metro-range'), await tient(),
        await page.evaluate(() => [...document.querySelectorAll('#metro *')].every((e) => {
          const r = e.getBoundingClientRect(); return !r.width || (r.left >= 10 && r.right <= innerWidth - 10); }))], [true, true, true]);
    } else {
      verifier(`${largeur} px : réglages visibles`, [await visible('#metro-btn'), await visible('#tempo-down'),
        await visible('#metro-tempo'), await visible('#tempo-up'), await visible('#metro-range')], [true, true, true, true, false]);
    }
    await capture('metronome-' + largeur);
  }
  // Selon la durée du morceau, sur le téléphone le plus étroit
  await page.setViewportSize({ width: 320, height: 600 });
  await page.locator('#sheet').evaluate((s) => { s.dataset.duration = '754'; });
  await page.click('#scroll-mode');
  verifier('320 px, selon la durée : tout tient', [await visible('#scroll-position'), await hauteur() < 125, await tient()], [true, true, true]);
});
