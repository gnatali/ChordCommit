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

  // Filtres et tri : une feuille, la liste change derrière sans rechargement
  php(`$p->exec("UPDATE partitions_songs SET lyrics=NULL WHERE title='Colchiques'");
    $p->exec("UPDATE partitions_songs SET instrument='ukulele' WHERE title='Brave marin'");`);
  const ouvrirFiltres = () => page.click('[data-feuille="filtres"]');
  const choix = (nom) => feuille.locator(`.segments a:text-is("${nom}")`);
  const compte = () => page.locator('[data-compte]').innerText();
  const actifs = async () => (await page.locator('.filtres-actifs a').allInnerTexts()).map((t) => t.trim());
  // Attend la fin du remplacement : l'adresse change après la liste.
  const choisir = async (lien, adresse) => { await lien.click(); await page.waitForURL(adresse); };
  verifier('filtres : boutons alignés avec la recherche', await page.evaluate(() => {
    const milieu = (s) => { const r = document.querySelector(s).getBoundingClientRect(); return Math.round(r.top + r.height / 2); };
    return Math.abs(milieu('.cherche input') - milieu('[data-feuille="filtres"]')) <= 1;
  }));
  await ouvrirFiltres();
  verifier('filtres : compte de départ, rien à effacer', [await compte(), await feuille.locator('text="Effacer"').count()], ['Voir les 3 partitions', 0]);
  await choisir(choix('Avec texte'), '**texte=avec');
  verifier('avec texte', [await titres(), await compte(), await feuille.count()], [['À la claire fontaine', 'Brave marin'], 'Voir les 2 partitions', 1]);
  verifier('avec texte : focus gardé', await page.evaluate(() => document.activeElement.textContent), 'Avec texte');
  await choisir(choix('Ukulélé'), '**instrument=ukulele**');
  await capture('filtres');
  verifier('deux filtres réunis', [await titres(), await compte()], [['Brave marin'], 'Voir la partition']);
  await feuille.locator('[data-ferme-feuille]').click();
  verifier('feuille fermée : filtres actifs affichés', [await feuille.count(), await actifs(), await page.locator('.bouton-filtres b').innerText()], [0, ['Ukulélé', 'Avec texte'], '2']);
  verifier('feuille fermée : focus sur le bouton', await page.evaluate(() => document.activeElement.dataset.feuille), 'filtres');
  await capture('filtres-actifs');
  await choisir(page.locator('.filtres-actifs a:has-text("Ukulélé")'), (u) => !u.search.includes('instrument'));
  verifier('croix : un seul filtre retiré', [await titres(), await actifs()], [['À la claire fontaine', 'Brave marin'], ['Avec texte']]);
  await ouvrirFiltres();
  await choisir(choix('Sans texte'), '**texte=sans');
  verifier('sans texte', await titres(), ['Colchiques']);
  await choisir(choix('Ukulélé'), '**instrument=ukulele**');
  verifier('aucun résultat', [await titres(), await compte()], [[], 'Aucune partition']);
  await choisir(feuille.locator('text="Effacer"'), (u) => u.search === '');
  verifier('effacer : liste entière', [(await titres()).length, await actifs()], [3, []]);

  // Texte tapé dans la recherche : gardé quand un filtre change
  await feuille.locator('[data-ferme-feuille]').click();
  await page.fill('[data-filtre]', 'marin');
  await ouvrirFiltres();
  verifier('recherche en cours : compte juste', await compte(), 'Voir la partition');
  await choisir(choix('Guitare'), '**instrument=guitar');
  verifier('recherche et filtre réunis', [await titres(), await compte(), await page.inputValue('[data-filtre]')], [[], 'Aucune partition', 'marin']);
  await choisir(choix('Ukulélé'), '**instrument=ukulele');
  verifier('recherche gardée', await titres(), ['Brave marin']);

  // Tri : critère puis sens ; page jamais rechargée depuis le début
  await choisir(feuille.locator('text="Effacer"'), (u) => u.search === '');
  await page.fill('[data-filtre]', '');
  await choisir(choix('Année'), '**sort=year_desc');
  verifier('tri par année', await page.locator('.year-group').allTextContents(), ['2025', '2024']);
  await choisir(choix('Ancien d’abord'), '**sort=year_asc');
  verifier('tri inversé, sans rechargement', [await page.locator('.year-group').allTextContents(), await page.evaluate(() => window.temoin)], [['2024', '2025'], 1]);
  await choisir(choix('Auteur'), '**sort=author_asc');
  verifier('tri par auteur : un seul sens', await choix('Z → A').count(), 0);

  // Aucun glissement horizontal, feuille comprise, même sur un petit téléphone
  const debords = [];
  for (const largeur of [320, 360, 390]) {
    await page.setViewportSize({ width: largeur, height: 640 });
    await page.goto(base + '/songs?view=mine&instrument=ukulele&texte=avec&year=2025&sort=duration_desc');
    await ouvrirFiltres();
    debords.push(...await page.evaluate(() => [...document.querySelectorAll('main, main *, #filtres, #filtres *')]
      .filter((x) => x.getClientRects().length && !x.closest('svg, .ligne-cherche label') && getComputedStyle(x).display !== 'inline'
        && (x.scrollWidth > x.clientWidth + 1 || x.getBoundingClientRect().right > innerWidth + 1))
      .map((x) => innerWidth + ' ' + (x.className || x.tagName))));
    if (largeur === 320) await capture('filtres-320');
  }
  verifier('filtres : aucun glissement horizontal', debords, []);
  await page.setViewportSize({ width: 390, height: 844 });
  php(`$p->exec("UPDATE partitions_songs SET lyrics='## Couplet', instrument='guitar'");
    $p->exec("UPDATE partitions_songs SET lyrics='## Couplet' || char(10) || '[G]Paroles du [C]morceau' WHERE title='À la claire fontaine'");`);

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
