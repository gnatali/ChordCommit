'use strict';
// Texte des variantes lisible sur toute couleur de fond (variant_text_class,
// aperçu de la gestion) : contraste réel d'au moins 4,5, mesuré partout où
// la couleur d'une variante sert de fond, sur téléphone et sur ordinateur.
const { avecSite, verifier } = require('./site_navigateur');

const UUID = '00000001-1111-4111-8111-111111111111';
const COULEURS = ['#ffff00', '#ffffff', '#000000', '#767676', '#808080', '#ff0000', '#ff8800', '#00ff00', '#0000ff', '#a0e8b0', '#6c3a8a', '#3a5f2a'];
const SEMIS = `$n=date('Y-m-d H:i:s');
  $p->exec('DELETE FROM partitions_config_options');
  $p->prepare("INSERT INTO partitions_songs (uuid,title,author,song_key,lyrics,content_hash,published_at,visibility) VALUES (?,'Morceau','Auteur','G',?,'h',?,'public')")
    ->execute(['${UUID}',"## Couplet\\n[G]Paroles",$n]);
  $p->exec("INSERT INTO partitions_sets (name,visibility,status,created_by,created_by_member_id,created_at,updated_at) VALUES ('Concert','shared','draft',1,1,'$n','$n')");
  $p->exec("INSERT INTO partitions_set_parts (set_id,label,sort_order) VALUES (1,'Set 1',0)");
  $p->exec("INSERT INTO partitions_set_items (set_id,part_id,position,song_uuid) VALUES (1,1,0,'${UUID}')");
  foreach (${JSON.stringify(COULEURS).replace(/"/g, "'")} as $i=>$c) {
    $p->prepare('INSERT INTO partitions_config_options (id,label,color) VALUES (?,?,?)')->execute([$i+1,"Variante $c",$c]);
    $p->prepare('INSERT INTO partitions_members (id,display_name,instruments,active,created_at) VALUES (?,?,?,1,?)')->execute([$i+50,"Membre $i",'',$n]);
    $p->prepare('INSERT INTO partitions_song_member_configs (song_uuid,member_id,config_option_id) VALUES (?,?,?)')->execute(['${UUID}',$i+50,$i+1]);
  }`;

// Contraste entre le texte de chaque élément et les fonds empilés derrière lui.
const mesurer = (els) => els.filter((el) => el.getClientRects().length && !el.disabled).map((el) => {
  const lire = (c) => { const v = c.match(/[\d.]+/g).map(Number); return v.length < 4 ? [...v, 1] : v; };
  const poser = (dessus, fond) => fond.map((f, i) => dessus[i] * dessus[3] + f * (1 - dessus[3]));
  const lum = (rgb) => rgb.map((v) => v / 255).map((c) => (c <= 0.04045 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4))
    .reduce((s, c, i) => s + c * [0.2126, 0.7152, 0.0722][i], 0);
  const pile = [];
  let opacite = 1;
  for (let x = el; x; x = x.parentElement) { const s = getComputedStyle(x); pile.unshift(lire(s.backgroundColor)); opacite *= Number(s.opacity); }
  const fond = pile.reduce((f, c) => poser(c, f), [255, 255, 255]);
  const texte = lire(getComputedStyle(el).color);
  texte[3] *= opacite;
  const [a, b] = [lum(poser(texte, fond)), lum(fond)].sort((x, y) => y - x);
  return { nom: el.textContent.trim(), contraste: (a + 0.05) / (b + 0.05) };
});

avecSite('Contraste des variantes navigateur', Number(process.env.CHORDCOMMIT_PORT || 8807), SEMIS, async ({ page, base, capture }) => {
  const lisibles = async (nom, selecteur, attendus) => {
    // Les écrans du téléphone arrivent en fondu : mesurer une fois en place.
    await page.waitForFunction(() => document.getAnimations().every((a) => a.playState === 'finished'));
    const m = await page.$$eval(selecteur, mesurer);
    verifier(`${nom} : éléments mesurés`, m.length, attendus);
    verifier(`${nom} : contraste d’au moins 4,5`, m.filter((x) => x.contraste < 4.5), []);
  };
  const n = COULEURS.length;
  for (const [ecran, width] of [['téléphone', 390], ['ordinateur', 1280]]) {
    await page.setViewportSize({ width, height: 844 });
    await page.goto(base + '/admin');
    if (width < 640) await page.click('[data-partie="partie-variantes"]');
    await lisibles(`${ecran}, gestion`, '.variant-bubbles :is(.variant-bubble-name, .variant-bubble-usages)', 2 * n);
    await capture('gestion-' + width);

    // Aperçu : la couleur du texte suit le sélecteur en direct.
    await page.click('[data-variant-edit]');
    for (const c of COULEURS) {
      await page.fill('#variant-edit-color', c);
      await lisibles(`${ecran}, aperçu ${c}`, '#variant-edit-preview > *', 3);
    }

    await page.goto(base + '/songs/' + UUID);
    if (width < 640) await page.click('[data-partie] >> nth=1');
    await lisibles(`${ecran}, fiche`, '.badge-member', n);
    await page.goto(base + '/sets/1');
    await lisibles(`${ecran}, set`, '.badge-member', n);
    await capture('set-' + width);
    await page.goto(base + `/songs/${UUID}/play?set=1&item=1`);
    await lisibles(`${ecran}, mode Jouer`, '.play-annotations .badge-member', n);
    await page.goto(base + '/profile');
    if (width < 640) await page.click('[data-panneau="panneau-variantes"]');
    await lisibles(`${ecran}, profil`, 'label.check:has([name="variants[]"]) .badge', n);
    await capture('profil-' + width);
  }
});
