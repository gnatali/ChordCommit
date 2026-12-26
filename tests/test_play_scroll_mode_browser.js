'use strict';
// Défilement à vitesse réglable ou selon la durée du morceau, dans un vrai
// Chromium (Playwright requis, voir README).
const { avecSite, verifier } = require('./site_navigateur.js');

// Morceaux de 4 s, sans durée, puis de 90 s dans la fiche et 60 s dans le set.
const SEMIS = String.raw`
  $n=date('Y-m-d H:i:s');
  $p->exec("INSERT INTO partitions_sets (name,visibility,status,created_by,created_by_member_id,created_at,updated_at) VALUES ('Concert','shared','draft',1,1,'$n','$n')");
  $p->exec("INSERT INTO partitions_set_parts (set_id,label,sort_order,kind,duration_seconds) VALUES (1,'Set 1',0,'set',NULL)");
  foreach([[4,'NULL'],[null,'NULL'],[90,'60']] as $i=>[$d,$adaptee]){$i++;$u=sprintf('%08d-1111-4111-8111-111111111111',$i);
    $l=str_repeat("[G]Une ligne avec des paroles assez [D]longues pour revenir à la ligne\n",20);
    $p->prepare("INSERT INTO partitions_songs (uuid,title,author,song_key,lyrics,content_hash,published_at,visibility) VALUES (?,?,?,?,?,?,?,'public')")
      ->execute([$u,"Morceau $i",'Auteur','G',$l,'h',$n]);
    if($d)$p->prepare("INSERT INTO partitions_song_group (song_uuid,duration_seconds,updated_at) VALUES (?,?,?)")->execute([$u,$d,$n]);
    $p->exec("INSERT INTO partitions_set_items (set_id,part_id,position,song_uuid,duration_override_seconds) VALUES (1,1,$i,'$u',$adaptee)");
  }`;

avecSite('Défilement selon la durée navigateur', Number(process.env.CHORDCOMMIT_PORT || 8815), SEMIS, async ({ page, contexte, base, sql, capture }) => {
  const url = (i) => `${base}/songs/0000000${i}-1111-4111-8111-111111111111/play?set=1&item=${i}`;
  const profil = () => sql('SELECT play_scroll_mode FROM partitions_members WHERE id=1')[0][0];
  const attendreProfil = async (m) => { for (let i = 0; i < 40 && profil() !== m; i++) await page.waitForTimeout(100); return profil(); };
  // Texte du bouton, réglages de vitesse visibles, curseur de position visible.
  const etat = async () => [(await page.locator('#scroll-mode').innerText()).replace(/\s+/g, ' '),
    await page.locator('#speed-up').isVisible(), await page.locator('#scroll-position').isVisible()];
  const tient = () => page.evaluate(() => {
    const c = document.getElementById('play-controls');
    return document.documentElement.scrollWidth <= innerWidth && [...c.querySelectorAll('button, input, a')].every((e) => {
      const r = e.getBoundingClientRect();
      return !r.width || (r.left >= 0 && r.right <= innerWidth && r.bottom <= innerHeight);
    });
  });
  // Secondes entre le départ et l'arrêt du défilement.
  const chrono = () => page.evaluate(() => new Promise((ok) => {
    const b = document.getElementById('scroll-btn'), t = performance.now();
    b.click();
    const i = setInterval(() => {
      if (b.getAttribute('aria-pressed') === 'true') return;
      clearInterval(i); ok((performance.now() - t) / 1000);
    }, 20);
  }));
  const vitesse = () => page.evaluate(() => new Promise((ok) => {
    const s = document.getElementById('sheet'), b = document.getElementById('scroll-btn');
    b.click();
    setTimeout(() => { const y = s.scrollTop, t = performance.now();
      setTimeout(() => { const v = (s.scrollTop - y) / (performance.now() - t) * 1000; b.click(); ok(v); }, 1500); }, 200);
  }));

  // Par défaut, rien ne change
  await page.goto(url(1));
  verifier('vitesse par défaut', await etat(), ['Vitesse 3/10', true, false]);
  const place = () => page.locator('#scroll-mode').evaluate((e) => { const r = e.getBoundingClientRect(); return [r.x, r.y]; });
  const avant = await place();
  await page.click('#scroll-mode');
  verifier('selon la durée', await etat(), ['Durée 0:04', false, true]);
  verifier('le bouton ne bouge pas', await place(), avant);
  verifier('enregistré dans le profil', await attendreProfil('duration'), 'duration');
  await capture('defilement-duree');

  // Le morceau dure le temps indiqué, à toute taille de texte
  let s = await chrono();
  verifier(`4 s à 100 % (mesuré ${s.toFixed(2)} s)`, Math.abs(s - 4) < 0.5);
  verifier('temps écoulé à la fin', await page.locator('#scroll-elapsed').innerText(), '0:04');
  await page.evaluate(() => { for (let i = 0; i < 6; i++) document.querySelector('#text-size [data-step="10"]').click(); document.getElementById('sheet').scrollTop = 0; });
  s = await chrono();
  verifier(`4 s à 160 % (mesuré ${s.toFixed(2)} s)`, Math.abs(s - 4) < 0.5);
  await page.evaluate(() => document.getElementById('text-size-reset').click());

  // Sans durée : repli, choix conservé
  await page.goto(url(2));
  verifier('sans durée : vitesse réglable', await etat(), ['Sans durée 3/10', true, false]);
  const v = await vitesse();
  verifier(`sans durée : 27 px/s (mesuré ${v.toFixed(1)})`, Math.abs(v - 27) < 3);
  verifier('sans durée : profil inchangé', profil(), 'duration');

  // Autre morceau sans quitter le plein écran : sa durée adaptée au set
  await page.click('#fs-btn');
  await page.click('#float-next');
  await page.waitForFunction(() => document.title.startsWith('Morceau 3'));
  await page.touchscreen.tap(150, 300);
  verifier('plein écran : durée du morceau suivant, adaptée au set', await etat(), ['Durée 1:00', false, true]);
  await page.locator('#scroll-position').evaluate((e) => { e.value = 30; e.dispatchEvent(new Event('input')); });
  verifier('curseur : moitié du morceau', await page.evaluate(() => {
    const f = document.getElementById('sheet'); return Math.abs(f.scrollTop / (f.scrollHeight - f.clientHeight) - 0.5) < 0.01;
  }));
  verifier('curseur : temps annoncé', await page.locator('#scroll-position').getAttribute('aria-valuetext'), '0:30 sur 1:00');
  await page.click('#float-prev');
  await page.waitForFunction(() => document.title.startsWith('Morceau 2'));
  verifier('plein écran : retour au morceau sans durée', await etat(), ['Sans durée 3/10', true, false]);

  // Réglage fait sans réseau : gardé, puis envoyé au retour du réseau
  await page.goto(url(3));
  await contexte.setOffline(true);
  await page.click('#scroll-mode');
  await page.waitForTimeout(700);
  verifier('hors réseau : appliqué, pas encore au profil', [(await etat())[0], profil()], ['Vitesse 3/10', 'duration']);
  await contexte.setOffline(false);
  verifier('réseau revenu : enregistré', await attendreProfil('speed'), 'speed');

  // Tout tient dans la barre, dans les deux modes
  for (const [width, height] of [[360, 740], [320, 640], [844, 390], [820, 1180], [1280, 800]]) {
    await page.setViewportSize({ width, height });
    await page.goto(url(3));
    const un = await tient();
    await page.click('#scroll-mode');
    verifier(`tout tient à ${width} px`, [un, await tient()], [true, true]);
    await page.waitForTimeout(500);
  }

  // Mon profil
  await page.setViewportSize({ width: 390, height: 844 });
  await page.goto(base + '/profile');
  const choisi = await page.locator('[name=play_scroll_mode]:checked').getAttribute('value');
  verifier('Mon profil : choix enregistré coché', choisi, profil());
  const autre = choisi === 'speed' ? 'duration' : 'speed';
  await page.click('[data-panneau="panneau-jouer"]');
  await page.check(`[name=play_scroll_mode][value=${autre}]`);
  await page.waitForTimeout(1100);
  await page.click('#panneau-jouer button.primary');
  await page.waitForLoadState();
  verifier('Mon profil : enregistré', profil(), autre);
  await page.goto(url(3));
  verifier('Mon profil : appliqué au mode Jouer', (await etat())[0], autre === 'speed' ? 'Vitesse 3/10' : 'Durée 1:00');
});
