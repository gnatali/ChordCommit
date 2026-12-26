'use strict';
// Mode texte de l'éditeur dans un vrai Chromium (Playwright requis, voir
// README) : mot à mot par défaut, saisie gardée d'un mode à l'autre, touche Entrée.
const { avecSite, verifier } = require('./site_navigateur.js');

const UUID = '00000001-1111-4111-8111-111111111111';
const SEMIS = String.raw`
  $n=date('Y-m-d H:i:s');
  $p->prepare("INSERT INTO partitions_songs (uuid,title,author,song_key,lyrics,tablature,content_hash,published_at,visibility) VALUES (?,?,?,?,?,?,?,?,'public')")
    ->execute(['${UUID}','La rivière','Auteur','G',"## Couplet 1\n[G]Le vent du matin [C]souffle\n[C G]Sur la plaine","e|--3--|\nB|--0--|",'h',$n]);`;

avecSite('Mode texte navigateur', Number(process.env.CHORDCOMMIT_PORT || 8804), SEMIS, async ({ page, base, sql, capture }) => {
  const fiche = () => sql('SELECT title, lyrics, tablature FROM partitions_songs')[0];
  const versions = () => sql('SELECT COUNT(*) FROM partitions_song_versions')[0][0];
  const depart = fiche();
  const mode = (nom) => Promise.all([page.waitForNavigation(), page.click(`.edit-mode >> text="${nom}"`)]);
  const enregistrer = () => Promise.all([page.waitForURL('**/songs/' + UUID), page.click('#barre >> text="Enregistrer"')]);
  page.setDefaultTimeout(8000);
  const dialogues = [];
  page.on('dialog', (d) => { dialogues.push(d.message()); d.accept(); });
  const editeur = base + '/songs/' + UUID + '/edit';

  await page.goto(editeur);
  verifier('mot à mot par défaut', [await page.locator('#edit-sheet').isVisible(), await page.locator('#edit-text').count()], [true, 0]);
  await mode('Texte');
  verifier('texte affiché tel qu’enregistré', await page.inputValue('#edit-text'), depart[1]);
  verifier('tient dans l’écran', await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth));
  await capture('mode-texte', { fullPage: true });
  await enregistrer();
  verifier('enregistrer sans rien changer : fiche identique, aucune version', [fiche(), versions()], [depart, 0]);

  // Un accord posé au mot à mot se retrouve dans le texte, et inversement.
  await page.goto(editeur);
  await page.click('.edit-word:has-text("vent")');
  await page.click('#edit-palette >> text="C"');
  await page.fill('[name=title]', '');
  await mode('Texte');
  verifier('accord posé retrouvé dans le texte, même sans titre', (await page.inputValue('#edit-text')).split('\n')[1],
    '[G]Le [C]vent du matin [C]souffle');
  await page.fill('[name=title]', 'La rivière corrigée');
  await page.fill('#edit-text', '## Refrain\n[D]Un autre vers\n[C G]Sur la plaine');
  await mode('Mot à mot');
  verifier('rendu de la saisie', [await page.locator('#edit-sheet .section').innerText(), await page.locator('#edit-sheet .wd').first().innerText()],
    ['Refrain', 'Un']);
  verifier('retour au bon endroit de la page', await page.evaluate(() => {
    const r = document.getElementById('edit-mode').getBoundingClientRect();
    return r.top >= document.getElementById('barre').getBoundingClientRect().bottom - 1 && r.bottom <= innerHeight;
  }));
  await capture('mode-mots');
  await page.click('.chords-box-editor > summary');
  await page.click('.chord-split');
  await page.waitForFunction(() => document.getElementById('chord-save-status').textContent !== '');
  verifier('séparer un accord attend l’enregistrement', (await page.locator('#chord-save-status').innerText()).includes('pas encore enregistrées'));
  verifier('rien d’enregistré avant la demande', fiche(), depart);

  // Quitter sans enregistrer : prévenu, même sans nouvelle saisie dans ce mode.
  dialogues.length = 0;
  await page.click('.edit-word:has-text("vers")');
  await page.click('#edit-palette >> text="D"');
  await enregistrer();
  verifier('enregistrement sans alerte de sortie', dialogues, []);
  verifier('titre, paroles et accord enregistrés', [fiche(), versions()],
    [['La rivière corrigée', '## Refrain\n[D]Un autre [D]vers\n[C G]Sur la plaine', depart[2]], 1]);

  // La touche Entrée d'un champ enregistre, elle ne change pas de mode.
  await page.goto(editeur);
  await page.fill('[name=title]', 'La rivière');
  await Promise.all([page.waitForNavigation(), page.press('[name=title]', 'Enter')]);
  verifier('Entrée enregistre', [new URL(page.url()).pathname, fiche()[0]], ['/songs/' + UUID, 'La rivière']);

  // Accord mal écrit : refusé, le texte reste à l'écran et la sortie est protégée.
  await page.goto(editeur);
  await mode('Texte');
  await page.fill('#edit-text', '[Refrain]\n[G]Vers');
  await Promise.all([page.waitForNavigation(), page.click('#barre >> text="Enregistrer"')]);
  verifier('accord inconnu signalé', (await page.locator('.flash-error').innerText()).startsWith('Ligne 1 : accord non reconnu « Refrain »'));
  verifier('saisie conservée après refus', await page.inputValue('#edit-text'), '[Refrain]\n[G]Vers');
  dialogues.length = 0;
  await page.click('#barre a >> nth=0');
  await page.waitForURL('**/songs/' + UUID);
  verifier('annuler prévient', dialogues[0] ?? '', 'Des modifications ne sont pas enregistrées. Quitter sans enregistrer ?');
});
