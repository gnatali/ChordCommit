'use strict';
// Impression d'un set dans un vrai Chromium (Playwright requis, voir README) :
// nombre de pages du PDF produit, options, titres longs, 40 morceaux.
const { avecSite, verifier } = require('./site_navigateur.js');
const fs = require('node:fs');
const path = require('node:path');

// Set 1 : 20 morceaux, une pause, Set 2 : 20 morceaux dont des titres longs.
const SEMIS = String.raw`
  $n=date('Y-m-d H:i:s');
  $p->exec("INSERT INTO partitions_sets (name,event_date,place,visibility,status,created_by,created_by_member_id,created_at,updated_at) VALUES ('Concert de test','2027-08-15','Calvignac','shared','draft',1,1,'$n','$n')");
  $p->exec("INSERT INTO partitions_set_parts (set_id,label,sort_order,kind,duration_seconds) VALUES (1,'Set 1',0,'set',NULL),(1,'Pause fraîcheur',1,'pause',900),(1,'Set 2',2,'set',NULL),(1,'Vide',3,'set',NULL)");
  $o=$p->query("SELECT id FROM partitions_config_options LIMIT 1")->fetchColumn();
  for($i=1;$i<=40;$i++){$u=sprintf('%08d-1111-4111-8111-111111111111',$i);
    $t=$i>35?"Un titre vraiment très long pour vérifier le retour à la ligne numéro $i":"Morceau $i";
    $p->prepare("INSERT INTO partitions_songs (uuid,title,author,song_key,lyrics,content_hash,published_at,visibility) VALUES (?,?,?,?,?,?,?,'public')")
      ->execute([$u,$t,'Auteur','G',"[G]Paroles",'h',$n]);
    if($i!==3) $p->exec("INSERT INTO partitions_song_group (song_uuid,duration_seconds) VALUES ('$u',180)");
    $p->exec("INSERT INTO partitions_set_items (set_id,part_id,position,song_uuid,highlight,note) VALUES (1,".($i<=20?1:3).",$i,'$u',".($i===9?1:0).",".($i===5?"'Intro slide'":"NULL").")");
    if($i===2) $p->exec("INSERT INTO partitions_set_item_configs VALUES (2,1,$o)");
  }`;

avecSite('Impression du set navigateur', Number(process.env.CHORDCOMMIT_PORT || 8799), SEMIS, async ({ page, base, capture }) => {
  const nbPages = async (nom) => {
    const pdf = await page.pdf({ preferCSSPageSize: true, printBackground: true });
    if (process.env.CAPTURES) fs.writeFileSync(path.join(process.env.CAPTURES, nom + '.pdf'), pdf);
    return (pdf.toString('latin1').match(/\/Type\s*\/Page\b/g) || []).length;
  };
  const format = (f) => page.check(`[name=format][value=${f}]`);
  const option = (nom, on) => page.setChecked(`fieldset:not([hidden]) input[value="${nom}"]`, on);
  const texte = () => page.locator('.print-pages').innerText();

  await page.goto(base + '/sets/1');
  verifier('lecture : pause affichée', await page.locator('.set-pause').innerText().then((t) => t.replace(/\s+/g, ' ')), 'Pause fraîcheur 15:00');
  verifier('lecture : morceau surligné', await page.locator('.set-song mark').allInnerTexts(), ['Morceau 9']);
  await page.click('[aria-label="Autres actions"]');
  await page.click('dialog[open] >> text="Imprimer"');
  verifier('sans débordement à 390 px', await page.evaluate(() => document.documentElement.scrollWidth <= 390));
  await capture('impression-telephone');

  verifier('affiche : 40 morceaux sur une page', await nbPages('affiche'), 1);
  let t = await texte();
  verifier('affiche : pause, sans durée ni tonalité', [t.includes('Pause fraîcheur'), t.includes('3:00')], [true, false]);
  await option('duree', true);
  verifier('affiche : morceau sans durée signalé', (await texte()).includes('SET 1 · 57:00 + 1 sans durée'));
  await option('note', true);
  verifier('affiche : note du morceau', (await texte()).includes('Intro slide'));
  verifier('affiche complète : toujours une page', await nbPages('affiche-complete'), 1);
  await option('colonnes', true);
  verifier('affiche sur deux colonnes : une page', await nbPages('affiche-colonnes'), 1);
  verifier('affiche : partie vide absente', (await texte()).includes('VIDE'), false);

  await format('conducteur');
  verifier('conducteur : 40 morceaux sur deux pages', await nbPages('conducteur'), 2);
  verifier('conducteur : une colonne par musicien concerné', await page.locator('.conducteur th:visible').allInnerTexts(),
    ['Set', 'Ordre', 'Titre', 'Admin', 'Durée']);
  await option('membre-1', false);
  verifier('conducteur : colonne retirée', await page.locator('.conducteur th:visible').allInnerTexts(), ['Set', 'Ordre', 'Titre', 'Durée']);
  await option('pause', true);
  verifier('conducteur : pause ajoutée', (await texte()).includes('Pause fraîcheur · 15:00'));

  await format('scene');
  verifier('scène : une page par set', await nbPages('scene'), 2);
  await option('gris', true);
  await option('titre', false);
  verifier('noir et blanc : pas de jaune', await page.locator('.scene .hi').evaluate((e) => getComputedStyle(e).backgroundColor), 'rgba(0, 0, 0, 0)');
  await capture('scene-gris');

  await page.reload();
  verifier('choix gardés au retour', await page.evaluate(() => [document.querySelector('[name=format]:checked').value,
    document.querySelector('fieldset:not([hidden]) [value=titre]').checked]), ['scene', false]);
  await format('affiche');
  await page.setViewportSize({ width: 1200, height: 900 });
  await capture('impression-large');
  await page.evaluate(() => { window.imprime = 0; window.print = () => { window.imprime++; }; });
  await page.click('text="Imprimer ou enregistrer en PDF"');
  verifier('bouton : impression du navigateur', await page.evaluate(() => window.imprime), 1);
});
