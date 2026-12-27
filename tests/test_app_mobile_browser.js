'use strict';
// Allure d'application sur téléphone (app_shell.php, app.js, app.css) : barre,
// onglets, feuilles, confirmations, aides, parties, panneaux, recherche, tri,
// transposition. Au-delà de 640 px, la présentation de l'ordinateur.
const { avecSite, verifier } = require('./site_navigateur');

const UUID = (i) => `${String(i).padStart(8, '0')}-1111-4111-8111-111111111111`;
const SEMIS = `$n=date('Y-m-d H:i:s');
  foreach([['À la claire fontaine',2024],['Brave marin',2025],['Colchiques',2025]] as $i=>[$t,$a]){$u=sprintf('%08d',$i+1).'-1111-4111-8111-111111111111';
    $p->prepare("INSERT INTO partitions_songs (uuid,title,author,song_key,lyrics,content_hash,published_at,visibility) VALUES (?,?,'Auteur','G',?,'h',?,'public')")
      ->execute([$u,$t,"## Couplet\\n[G]Paroles du [C]morceau",$n]);
    $p->prepare("INSERT INTO partitions_song_group (song_uuid,duration_seconds,comments,added_year,updated_at) VALUES (?,165,'',?,?)")->execute([$u,$a,$n]);}
  $p->exec("INSERT INTO partitions_sets (name,visibility,status,created_by,created_by_member_id,created_at,updated_at) VALUES ('Concert','shared','draft',1,1,'$n','$n')");
  $p->exec("INSERT INTO partitions_set_parts (set_id,label,sort_order) VALUES (1,'Set 1',0)");
  $p->exec("INSERT INTO partitions_set_items (set_id,part_id,position,song_uuid) VALUES (1,1,0,'00000001-1111-4111-8111-111111111111')");`;

avecSite('Allure d’application navigateur', Number(process.env.CHORDCOMMIT_PORT || 8806), SEMIS, async ({ page, base, sql, php, capture }) => {
  page.setDefaultTimeout(8000);
  const natifs = [];
  page.on('dialog', (d) => { natifs.push(d.message()); d.dismiss(); });
  const feuille = page.locator('dialog[open]');
  const titres = () => page.locator('ul.songs li.song-row:visible .song-title').allInnerTexts();

  // Onglets : l'onglet courant est annoncé, le menu de l'ordinateur est masqué.
  verifier('menu de l’ordinateur masqué', await page.locator('nav.hors-app').isVisible(), false);
  const onglets = page.locator('nav.app-only a');
  verifier('onglets de l’admin', (await onglets.allInnerTexts()).map((t) => t.trim()), ['Partitions', 'Sets', 'Dépôts', 'Gestion', 'Profil']);
  for (const [nom, adresse] of [['Sets', '/sets'], ['Dépôts', '/deposits'], ['Gestion', '/admin'], ['Profil', '/profile'], ['Partitions', '/songs']]) {
    await page.click(`nav.app-only a:has-text("${nom}")`);
    await page.waitForURL('**' + adresse);
    verifier(`onglet ${nom}`, (await page.locator('nav.app-only [aria-current]').innerText()).trim(), nom);
  }

  // Recherche en direct, sans accent ni rechargement
  await page.evaluate(() => { window.temoin = 1; });
  await page.fill('[data-filtre]', 'a la');
  verifier('recherche en direct', [await titres(), await page.evaluate(() => window.temoin)], [['À la claire fontaine'], 1]);
  await page.fill('[data-filtre]', 'zzz');
  verifier('recherche sans résultat', [await titres(), await page.locator('.vide').isVisible()], [[], true]);
  await page.fill('[data-filtre]', '');
  verifier('recherche vidée', (await titres()).length, 3);

  // Puce « Sans texte » : un toucher l'active, un second la retire
  php(`$p->exec("UPDATE partitions_songs SET lyrics=NULL WHERE title='Colchiques'");`);
  await page.click('.puces a:has-text("Sans texte")');
  await page.waitForURL('**texte=sans');
  verifier('puce sans texte', [await titres(), await page.locator('.puces a:has-text("Sans texte")').getAttribute('aria-current')], [['Colchiques'], 'true']);
  verifier('puce active visible sans faire défiler', await page.locator('.puces a').first().innerText(), 'Sans texte');
  await capture('sans-texte');
  await page.click('.puces a:has-text("Sans texte")');
  await page.waitForURL('**/songs');
  verifier('puce sans texte retirée', (await titres()).length, 3);
  php(`$p->exec("UPDATE partitions_songs SET lyrics='## Couplet' WHERE title='Colchiques'");`);

  // Tri par année, dans une feuille
  await page.click('[aria-label="Trier"]');
  await capture('tri');
  await feuille.locator('text="Année d’ajout : récent d’abord"').click();
  await page.waitForURL('**sort=year_desc**');
  verifier('tri par année', await page.locator('.year-group').allInnerTexts(), ['2025', '2024']);

  // Bouton + : fermer en touchant à côté, puis choisir
  await page.goto(base + '/songs');
  await page.click('[aria-label="Ajouter une partition"]');
  verifier('bouton + : feuille ouverte', await feuille.count(), 1);
  await page.mouse.click(195, 60);
  verifier('toucher à côté ferme la feuille', await feuille.count(), 0);

  // Transposition sans rechargement
  await page.goto(base + '/songs/' + UUID(1));
  await page.evaluate(() => { window.temoin = 1; });
  const accords = async () => (await page.locator('.sheet .ch').allInnerTexts()).map((t) => t.trim()).filter(Boolean).join(' ');
  const depart = await accords();
  await page.click('.pas a >> nth=-1');
  await page.waitForFunction((d) => document.querySelector('.sheet .ch').textContent.trim() !== d, depart.split(' ')[0]);
  verifier('transposition sans rechargement', [depart, await accords(), await page.evaluate(() => window.temoin)], ['G C', 'Ab Db', 1]);

  // Parties d'écran
  await page.goto(base + '/songs/' + UUID(1));
  const parties = page.locator('[data-partie]');
  const visibles = () => page.evaluate(() => [...document.querySelectorAll('[data-partie]')]
    .map((b) => document.getElementById(b.dataset.partie).getClientRects().length > 0));
  verifier('première partie seule', await visibles(), [true, false]);
  await parties.nth(1).click();
  verifier('seconde partie seule', [await visibles(), await parties.nth(1).getAttribute('aria-pressed')], [[false, true], 'true']);

  // ⋮ puis confirmation : annulée, rien ne change ; acceptée, l'action part.
  await page.goto(base + '/sets/1/edit');
  const nbSets = () => sql('SELECT COUNT(*) FROM partitions_sets WHERE deleted_at IS NULL')[0][0];
  const supprimer = async () => {
    await page.click('.danger-btn:has-text("Supprimer")');
    await feuille.locator('button.danger-btn').waitFor();
  };
  await supprimer();
  await capture('confirmation');
  await feuille.locator('text="Annuler"').click();
  verifier('confirmation annulée : set gardé', [nbSets(), new URL(page.url()).pathname], [1, '/sets/1/edit']);
  await page.goto(base + '/sets/1');
  await page.click('[aria-label="Autres actions"]');
  await feuille.locator('text="Dupliquer"').click();
  await page.waitForURL('**/sets/new?copie=1');
  verifier('dupliquer : copie présélectionnée', await page.locator('[name=copy_from] option:checked').innerText(), 'Copie de Concert');
  await page.goto(base + '/sets/1/edit');
  await supprimer();
  await Promise.all([page.waitForURL((u) => u.pathname === '/sets'), feuille.locator('button.danger-btn').click()]);
  verifier('confirmation acceptée : set supprimé', nbSets(), 0);

  // Aide « ? » en feuille
  await page.goto(base + '/songs/' + UUID(1) + '/edit');
  await page.click('.hint-btn >> visible=true');
  verifier('aide en feuille', (await feuille.locator('p').innerText()).length > 10);
  await feuille.locator('text="Compris"').click();

  // Panneaux du profil : bouton Retour, champ refusé montré, enregistrement
  await page.goto(base + '/profile');
  const panneau = page.locator('.panneau.ouvert');
  await page.click('[data-panneau="panneau-nom"]');
  verifier('panneau ouvert', await panneau.count(), 1);
  await capture('panneau');
  await page.goBack();
  verifier('bouton Retour : panneau fermé, même page', [await panneau.count(), new URL(page.url()).pathname], [0, '/profile']);
  await page.click('[data-panneau="panneau-nom"]');
  await page.fill('#panneau-nom input[type=text], #panneau-nom input:not([type])', 'Camille');
  await Promise.all([page.waitForNavigation(), page.click('#panneau-nom button.primary')]);
  verifier('nom enregistré depuis son panneau', sql('SELECT display_name FROM partitions_members WHERE id=1')[0][0], 'Camille');

  // Chaque écran tient dans la largeur, sans menu ni bouton de l'ordinateur
  await page.setViewportSize({ width: 320, height: 640 });
  const ecrans = ['/songs', '/songs/' + UUID(1), '/songs/' + UUID(1) + '/edit', '/songs/new', '/songs/trash', '/sets', '/sets/new',
    '/deposits', '/deposits/new', '/deposits/photo', '/deposits/texte', '/profile', '/admin', '/admin/members/1/edit', '/journal'];
  const larges = [];
  for (const e of ecrans) {
    await page.goto(base + e);
    if (await page.evaluate(() => document.documentElement.scrollWidth > innerWidth
      || [...document.querySelectorAll('.hors-app')].some((x) => x.getClientRects().length))) larges.push(e);
  }
  verifier('écrans à 320 px : rien ne dépasse', larges, []);

  // Tablette et ordinateur : aucun élément d'application, confirmation d'avant
  const restes = [];
  for (const largeur of [641, 1280]) {
    await page.setViewportSize({ width: largeur, height: 800 });
    for (const e of ecrans) {
      await page.goto(base + e);
      if (await page.evaluate(() => getComputedStyle(document.querySelector('nav.hors-app')).display === 'none'
        || [...document.querySelectorAll('.app-only')].some((x) => x.getClientRects().length))) restes.push(largeur + e);
    }
  }
  verifier('dès 641 px : présentation de l’ordinateur', restes, []);
  verifier('téléphone : aucune boîte de dialogue du navigateur', natifs, []);
  // Sur ordinateur, la confirmation reste celle du navigateur (ici refusée).
  sql("INSERT INTO partitions_sets (name,visibility,status,created_by,created_by_member_id,created_at,updated_at) VALUES ('Bal','shared','draft',1,1,'2026-01-01','2026-01-01')");
  const id = sql('SELECT MAX(id) FROM partitions_sets')[0][0];
  await page.goto(base + `/sets/${id}/edit`);
  await page.click('.danger-btn:has-text("Supprimer")');
  verifier('ordinateur : confirmation du navigateur', [natifs, nbSets()], [['Supprimer le set « Bal » ?'], 1]);
});
