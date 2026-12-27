'use strict';
// Site en anglais dans un vrai Chromium (Playwright requis, voir README) :
// langue choisie dans Mon profil, puis visite de toutes les pages liées. Les
// données semées sont en anglais, donc tout mot français vient d'un oubli.
const { avecSite, verifier } = require('./site_navigateur.js');

const S1 = '11111111-1111-4111-8111-111111111111', S2 = '22222222-2222-4222-8222-222222222222',
  S3 = '33333333-3333-4333-8333-333333333333';
const SEMIS = String.raw`
  $n=date('Y-m-d H:i:s');
  $song=$p->prepare("INSERT INTO partitions_songs (uuid,title,author,song_key,capo,tempo,difficulty,rhythm,lyrics,tablature,content_hash,published_at,visibility,owner_member_id,deleted_at,instrument) VALUES (?,?,?,'G',2,120,3,'D DU',?,'e|--0--|','h',?,'public',1,?,?)");
  $song->execute(['${S1}','First Song','Band One',"## Verse\n[G]Hello [C]world\n[Am]Good [D7]night",$n,null,'guitar']);
  $song->execute(['${S2}','Second Song','Band Two',"[C]Sunny [F]day",$n,null,'ukulele']);
  $song->execute(['${S3}','Binned Song','Band Two',"[C]Gone",$n,$n,'guitar']);
  $p->exec("INSERT INTO partitions_song_group (song_uuid,duration_seconds) VALUES ('${S1}',185)");
  $p->exec("INSERT INTO partitions_sets (name,event_date,place,visibility,status,created_by,created_by_member_id,created_at,updated_at) VALUES ('Summer gig','2099-08-15','Town hall','shared','draft',1,1,'$n','$n'),('Old gig','2020-08-15',NULL,'private','draft',1,1,'$n','$n'),('Someday',NULL,NULL,'private','draft',1,1,'$n','$n')");
  $p->exec("INSERT INTO partitions_set_parts (set_id,label,sort_order,kind,duration_seconds) VALUES (1,'Part 1',0,'set',NULL),(1,'Tea',1,'pause',900),(1,'Part 2',2,'set',NULL)");
  $p->exec("INSERT INTO partitions_set_items (set_id,part_id,position,song_uuid,highlight,note) VALUES (1,1,1,'${S1}',1,'Quiet intro'),(1,3,2,'${S2}',0,NULL)");
  $p->exec("INSERT INTO partitions_members (display_name,created_at) VALUES ('Robin','$n')");
`;

// Lettres propres au français, puis mots sans accent.
const FRANCAIS = /[àâçèéêëîïôœùûÀÂÇÈÉÊËÎÔŒÙÛ«»]|\b(?:le|les|une|des|du|aux?|et|ou|est|sont|avec|sans|pour|dans|sur|pas|vous|votre|vos|cette|aucune?|partitions?|morceaux?|membres?|modifier|enregistrer|ajouter|supprimer|annuler|retour|langue|titre|auteur|nom|accords?|paroles|photos? de|fichier|envoyer|choisir|brouillon|publique|minutes? et|aucun|ouvrir|fermer|jouer|sauf|tous|toutes)\b/i;

// Textes de la page, visibles ou non (panneaux fermés, messages), et attributs lus.
const textes = () => {
  const vus = new Set();
  const noeuds = document.createTreeWalker(document.documentElement, NodeFilter.SHOW_TEXT);
  while (noeuds.nextNode()) {
    const parent = noeuds.currentNode.parentElement;
    if (!parent.closest('script,style,[lang=fr],code')) vus.add(noeuds.currentNode.data.replace(/\s+/g, ' ').trim());
  }
  for (const el of document.querySelectorAll('*')) {
    if (el.matches('script,style,link')) continue;
    for (const a of ['title', 'aria-label', 'placeholder', 'alt', 'onsubmit', 'onclick', 'content', ...el.getAttributeNames().filter((x) => x.startsWith('data-'))]) {
      const v = el.getAttribute(a);
      if (v && (!a.startsWith('data-') || (v.includes(' ') && v[0] !== '{'))) vus.add(a + '=' + v); // pas les sélecteurs
    }
    if (el.matches('button,input[type=submit],input[type=button]') && el.value) vus.add('value=' + el.value);
  }
  // Restent en français : le nom de la langue et les variantes, données du groupe.
  return [...vus].map((texte) => texte.replace(/Œuf/g, '')).filter((texte) => texte && texte !== 'Français');
};

avecSite('Langues navigateur', Number(process.env.CHORDCOMMIT_PORT || 8831), SEMIS, async ({ page, base, sql, capture }) => {
  await page.setViewportSize({ width: 1280, height: 900 });
  verifier('profil en français par défaut', await page.locator('html').getAttribute('lang'), 'fr');
  await page.goto(base + '/profile');
  await page.locator('select[name=language]').selectOption('en');
  await Promise.all([page.waitForEvent('load'), page.locator('form:has(select[name=language]) button.primary').last().click()]);
  await page.waitForSelector('html[lang=en]');
  verifier('langue enregistrée au profil', sql('SELECT language FROM partitions_members WHERE id=1'), [['en']]);

  // Un dépôt à relire : le PDF du premier morceau.
  const pdf = await page.evaluate(async (u) => [...new Uint8Array(await (await fetch(u)).arrayBuffer())], `/songs/${S1}/pdf`);
  await page.goto(base + '/deposits/new');
  await page.setInputFiles('input[name=file]', { name: 'song.pdf', mimeType: 'application/pdf', buffer: Buffer.from(pdf) });
  await page.fill('[name=title]', 'Third Song');
  await page.fill('[name=author]', 'Band Three');
  await Promise.all([page.waitForURL(/\/deposits(?!\/new)/), page.evaluate(() => { document.querySelector('[name=title]').form.submit(); })]);
  verifier('dépôt enregistré', sql('SELECT title FROM partitions_deposits'), [['Third Song']]);

  const oublis = new Map(), vues = new Set(), attente = ['/profile', '/songs', '/sets', '/sets/new', '/songs/new', '/songs/trash',
    '/deposits', '/deposits/new', '/deposits/1/relecture', '/admin', '/journal', '/welcome-passkey', '/songs/' + S1 + '/edit', '/songs/' + S1 + '/versions', '/page-absente'];
  const modele = (u) => u.replace(/\?.*$/, '').replace(/[0-9a-f]{8}-[0-9a-f-]{27}/, (id) => (id === S1 ? '{1}' : '{x}'));
  while (attente.length) {
    const chemin = attente.shift(), cle = modele(chemin);
    if (vues.has(cle)) continue;
    vues.add(cle);
    const reponse = await page.goto(base + chemin);
    if (!(reponse.headers()['content-type'] || '').includes('html')) continue;
    if (reponse.status() !== 404 && await page.locator('html').getAttribute('lang') !== 'en') oublis.set(cle + ' <html lang>', cle);
    for (const texte of await page.evaluate(textes)) {
      if (FRANCAIS.test(texte) && !oublis.has(texte)) oublis.set(texte, cle);
    }
    for (const lien of await page.evaluate(() => [...document.querySelectorAll('a[href]')].map((a) => a.href))) {
      const u = new URL(lien);
      if (u.origin === base && !/^\/(assets|files|logout)|\/pdf$|\/original$|\/download$/.test(u.pathname)) attente.push(u.pathname + u.search);
    }
  }
  verifier('plus de 20 pages visitées', vues.size > 20);
  verifier('aucun texte resté en français', [...oublis].map(([texte, ou]) => ou + ' : ' + texte.slice(0, 160)), []);

  // Textes écrits par les scripts.
  await page.goto(base + '/songs/' + S1 + '/play');
  verifier('mode Jouer : script en anglais', await page.evaluate(() => T('Annuler')), 'Cancel');
  await capture('jouer-anglais');
  await page.goto(base + '/deposits/new');
  await capture('depot-anglais');

  // Déconnecté : la langue du compte reste sur l'appareil, et se change sans compte.
  await page.context().clearCookies();
  await page.goto(base + '/login');
  verifier('visiteur : langue du navigateur', await page.locator('html').getAttribute('lang'), 'fr');
  await page.click('.langues a');
  verifier('visiteur : choix de l’anglais', await page.locator('html').getAttribute('lang'), 'en');
  await page.goto(base + '/forgot');
  verifier('visiteur : choix gardé', await page.locator('html').getAttribute('lang'), 'en');
  const restes = (await page.evaluate(textes)).filter((x) => FRANCAIS.test(x));
  await page.goto(base + '/login');
  verifier('pages publiques sans français', restes.concat((await page.evaluate(textes)).filter((x) => FRANCAIS.test(x))), []);
});
