'use strict';
// Mode Répétition et options du mode Jouer, dans un vrai Chromium (Playwright
// requis, voir README) : saisie, partage, déplacement, clavier, perte de réseau.
const { avecSite, verifier } = require('./site_navigateur.js');

const SEMIS = String.raw`
  $n=date('Y-m-d H:i:s');
  $p->exec("INSERT INTO partitions_sets (name,visibility,status,created_by,created_by_member_id,created_at,updated_at) VALUES ('Concert de test','shared','draft',1,1,'$n','$n')");
  $p->exec("INSERT INTO partitions_set_parts (set_id,label,sort_order,kind) VALUES (1,'Set 1',0,'set')");
  for($i=1;$i<=2;$i++){$u=sprintf('%08d-1111-4111-8111-111111111111',$i);
    $p->prepare("INSERT INTO partitions_songs (uuid,title,author,song_key,tempo,lyrics,content_hash,published_at,visibility) VALUES (?,?,?,?,?,?,?,?,'public')")
      ->execute([$u,$i===1?'La rivière endormie au bout du chemin':'Second morceau','Auteur inventé','G',96,
        "## Intro\n[G] | [D]\n\n## Couplet 1\n[G]Les barques [D/F#]dorment sur la ri[Em]ve\n[Em7]Le vent se [C]tait dans les roseaux\n\n## Refrain\n".implode("\n",array_map(fn($l)=>"[G]Ligne $l au fil de [D]l'eau",range(1,40))),'h',$n]);
    $p->exec("INSERT INTO partitions_set_items (set_id,part_id,position,song_uuid) VALUES (1,1,$i,'$u')");
  }
  $p->exec("INSERT INTO partitions_members (display_name,created_at) VALUES ('Léa','$n')");
  $p->exec("INSERT INTO partitions_annotations (member_id,song_uuid,line_key,line_text,char_pos,body,shared,updated_at)
    SELECT MAX(id),'00000001-1111-4111-8111-111111111111','general','',0,'Entrée au 3e temps',1,'$n' FROM partitions_members");`;

avecSite('Mode Répétition navigateur', Number(process.env.CHORDCOMMIT_PORT || 8824), SEMIS, async ({ page, base, sql, capture }) => {
  const morceau = base + '/songs/00000001-1111-4111-8111-111111111111';
  const url = morceau + '/play?set=1&item=1';
  const mot = (texte) => page.locator('#sheet .w', { hasText: texte }).first();
  const an = (texte) => page.locator('#sheet .an', { hasText: texte });
  // Mot sous l'annotation, tel que rendu dans la page.
  const sous = (texte) => an(texte).evaluate((e) => e.parentElement.lastChild.textContent);
  const visible = (sel) => page.locator(sel).first().isVisible();
  const ecrire = async (texte, partagee = false) => {
    await page.fill('#an-dialog textarea', texte);
    if (partagee) await page.check('#an-dialog [name=shared][value="1"]');
    await page.click('#an-save');
    await page.waitForFunction(() => !document.querySelector('#an-dialog').open);
  };

  // Tout tient à l'écran, dans les deux modes
  for (const [nom, width, height] of [['petit téléphone', 320, 640], ['téléphone', 390, 844], ['téléphone couché', 844, 390], ['tablette', 820, 1180], ['ordinateur', 1280, 800]]) {
    await page.setViewportSize({ width, height });
    for (const [mode, adresse, boutons] of [['Jouer', url, ['#menu-btn', '#rehearse-btn', '#fs-btn', '.play-summary', '#metro-open, #metro-btn']],
      ['Répétition', url + '#repeter', ['#menu-btn', '#rehearse-end', '#annotate-top']]]) {
      await page.goto('about:blank');
      await page.goto(adresse);
      const hors = await page.evaluate((sel) => sel.filter((s) => ![...document.querySelectorAll(s)].some((e) => {
        const r = e.getBoundingClientRect();
        return r.width > 0 && r.left >= 0 && r.right <= innerWidth && r.top >= 0 && r.bottom <= innerHeight;
      })).concat(document.documentElement.scrollWidth > innerWidth ? ['page trop large'] : []), boutons);
      verifier(`${nom}, ${mode} : tout tient`, hors, []);
      await page.click('#menu-btn');
      verifier(`${nom}, ${mode} : menu entier à l'écran`, await page.locator('#play-menu').evaluate((e) => {
        const r = e.getBoundingClientRect();
        return r.left >= 0 && r.right <= innerWidth && r.bottom <= innerHeight && e.scrollWidth <= e.clientWidth
          && [...e.querySelectorAll('button')].every((b) => b.scrollWidth <= b.clientWidth + 1);
      }));
      await capture(`menu-${width}-${mode === 'Jouer' ? 'jouer' : 'repeter'}`);
    }
  }
  await page.setViewportSize({ width: 390, height: 844 });
  await page.goto('about:blank');
  await page.goto(url);
  verifier('téléphone : une seule rangée, titre lisible', await page.evaluate(() =>
    document.querySelector('.play-title').getBoundingClientRect().width > 150 && document.querySelector('.play-head').getBoundingClientRect().height < 70));

  // Entrée depuis la fiche, sans effet du toucher hors du mode Répétition
  await page.goto(url);
  await mot('barques').click();
  verifier('en mode Jouer, toucher un mot ne fait rien', await visible('#an-dialog'), false);
  await page.goto(morceau);
  await page.click('.pied >> text=Répéter');
  await page.waitForURL('**/play#repeter');
  verifier('fiche : le mode Répétition s’ouvre', [await visible('#annotate-bar'), await visible('#fs-btn')], [true, false]);
  await page.goto(url);
  await page.click('#rehearse-btn');

  // Saisie, réseau coupé, position
  await page.locator('#sheet').evaluate((e) => { e.scrollTop = 160; });
  const avant = (await mot('dorment').boundingBox()).y;
  await mot('dorment').click();
  verifier('mot rappelé, privé par défaut', [await page.locator('#an-where').innerText(), await page.isChecked('#an-dialog [name=shared][value="0"]')], ['Sur dorment', true]);
  await capture('annotation-saisie');
  await page.fill('#an-dialog textarea', 'Arpège doux');
  await page.context().setOffline(true);
  await page.click('#an-save');
  await page.locator('#an-error').waitFor();
  verifier('sans réseau : texte gardé', await page.inputValue('#an-dialog textarea'), 'Arpège doux');
  await page.keyboard.press('Escape');
  verifier('Échap ne perd pas le texte', await visible('#an-dialog'));
  await page.context().setOffline(false);
  await page.click('#an-save');
  await an('Arpège').waitFor();
  verifier('annotation au-dessus de son mot', await sous('Arpège'), 'dorment');
  verifier('au-dessus de l’accord', await an('Arpège').evaluate((e) => e.getBoundingClientRect().bottom <= e.parentElement.querySelector('.ch').getBoundingClientRect().top));
  verifier('la ligne ne bouge presque pas', Math.abs((await mot('dorment').evaluate((e) => e.querySelector('.ch').getBoundingClientRect().top)) - avant) < 60);
  await mot('ri').click();
  verifier('mot coupé par un accord : cité en entier', await page.locator('#an-where').innerText(), 'Sur rive');
  await page.click('#an-cancel');
  await page.locator('#sheet .chord-only').nth(1).click();
  await ecrire('deux fois', true);
  verifier('sur un accord sans paroles, partagée', [await sous('deux fois'), await an('deux fois').getAttribute('class')], ['D', 'an shared']);

  // Annotation d'un autre : lecture seule, suppression réservée à l'administrateur
  await an('3e temps').click();
  verifier('annotation d’un autre : lecture seule', [await page.locator('#an-title').innerText(), await visible('#an-edit'), await visible('#an-move'), await visible('#an-delete')],
    ['Annotation de Léa', false, false, true]);
  await page.click('#an-mine');
  await ecrire('Moi aussi');
  verifier('la mienne au même endroit', await page.locator('.an-top .an').allInnerTexts(), ['Léa Entrée au 3e temps', 'Moi aussi'].map((t, i) => i ? t : 'LéaEntrée au 3e temps'));

  // Modifier, déplacer, supprimer, revenir
  await an('Arpège').click();
  await ecrire('Arpège très doux');
  verifier('modifiée, une seule fois', [await an('Arpège').count(), await sous('Arpège')], [1, 'dorment']);
  await an('Arpège').click();
  await page.click('#an-move');
  verifier('déplacement : annulable', await visible('#annotate-cancel'));
  await mot('vent').click();
  await page.waitForFunction(() => /vent/.test([...document.querySelectorAll('.an')].find((a) => /Arpège/.test(a.textContent))?.parentElement.lastChild.textContent));
  verifier('déplacée', sql("SELECT body, char_pos FROM partitions_annotations WHERE body LIKE 'Arp%'"), [['Arpège très doux', 2]].map((l) => l));
  await page.locator('#sheet').evaluate((e) => { e.scrollTop = 120; });
  await capture('repetition');
  await an('Arpège').click();
  await page.click('#an-delete');
  await page.locator('#an-toast button').waitFor();
  verifier('supprimée', await an('Arpège').count(), 0);
  await page.click('#an-toast button');
  await an('Arpège').waitFor();
  verifier('suppression annulée', await sous('Arpège'), 'vent');

  // Clavier
  await page.locator('#sheet [data-at][tabindex="0"]').focus();
  for (const touche of ['ArrowDown', 'ArrowDown', 'ArrowDown', 'ArrowRight', 'Enter']) await page.keyboard.press(touche);
  verifier('clavier : flèches puis Entrée', await page.locator('#an-where').innerText(), 'Sur barques');
  await ecrire('au clavier');

  // Défilement en pause pendant la saisie, mode gardé au morceau suivant
  await page.click('#scroll-btn');
  await mot('barques').click();
  verifier('le défilement s’arrête pendant la saisie', await page.getAttribute('#scroll-btn', 'aria-pressed'), 'false');
  await page.click('#an-cancel');
  await page.click('.play-next');
  await page.waitForFunction(() => document.title.startsWith('Second'));
  verifier('morceau suivant : toujours en répétition, sans annotation', [await visible('#annotate-bar'), await page.locator('.an').count(), new URL(page.url()).hash], [true, 0, '#repeter']);
  await mot('barques').click();
  await ecrire('Second');
  verifier('morceau suivant : au bon morceau', sql("SELECT song_uuid FROM partitions_annotations WHERE body='Second'")[0][0], '00000002-1111-4111-8111-111111111111');

  // Présentation : étiquettes par défaut, texte dans la ligne au choix
  const places = () => page.evaluate(() => {
    const boites = [...document.querySelectorAll('#sheet .an')].map((e) => e.getBoundingClientRect());
    const croise = (a, b) => a.left < b.right - 1 && b.left < a.right - 1 && a.top < b.bottom - 1 && b.top < a.bottom - 1;
    const textes = [...document.querySelectorAll('#sheet [data-at]')].flatMap((e) => {
      const r = document.createRange();
      return [...e.childNodes].filter((n) => n.nodeType === 3 || n.className === 'ch').filter((n) => n.textContent.trim())
        .flatMap((n) => { r.selectNodeContents(n); return [...r.getClientRects()]; });
    });
    const s = document.getElementById('sheet');
    return { croisements: boites.filter((a, i) => boites.some((b, j) => i < j && croise(a, b))
      || textes.some((t) => croise(a, { left: t.left, right: t.right, top: t.top + 4, bottom: t.bottom - 4 }))).length, deborde: s.scrollWidth > s.clientWidth };
  });
  const rang = (texte) => mot(texte).evaluate((e) => Math.round(e.getBoundingClientRect().left));
  await page.goto('about:blank');
  await page.goto(url + '#repeter');
  for (const [texte, note] of [['Les', 'début'], ['barques', 'une annotation nettement plus longue que les autres'], ['dorment', 'nuance']]) {
    await mot(texte).click();
    await ecrire(note);
  }
  for (const [width, height] of [[320, 640], [390, 844], [844, 390], [820, 1180], [1280, 800]]) {
    await page.setViewportSize({ width, height });
    for (const taille of [100, 150]) {
      await page.locator('#text-size-range').evaluate((e, t) => { e.value = t; e.dispatchEvent(new Event('input')); }, taille);
      verifier(`étiquettes, ${width} px, texte à ${taille} % : ni chevauchement ni débordement`, await places(), { croisements: 0, deborde: false });
    }
  }
  await page.locator('#text-size-range').evaluate((e) => { e.value = 100; e.dispatchEvent(new Event('input')); });
  await page.setViewportSize({ width: 390, height: 844 });
  await page.locator('#sheet').evaluate((e) => { e.scrollTop = 120; });
  await capture('etiquettes');
  const avecNotes = await rang('dorment');
  await page.goto(base + '/profile');
  await Promise.all([ // attendre la réponse : la page suivante lit le réglage
    page.waitForResponse((r) => r.request().method() === 'POST' && r.url().endsWith('/profile')),
    page.locator('[name=play_annotation_style][value=inline]').evaluate((e) => { e.checked = true; e.form.requestSubmit(); }),
  ]);
  await page.waitForLoadState('load');
  await page.goto(url);
  verifier('texte dans la ligne : les paroles s’écartent', [await rang('dorment') !== avecNotes, await page.locator('.an-stem').count()], [true, 0]);
  await page.click('#menu-btn');
  await page.click('[data-annotation-style=labels]');
  verifier('étiquettes choisies dans le menu : appliquées aussitôt', [await rang('dorment') === avecNotes, await page.locator('.an-stem').count() > 0], [true, true]);
  await page.click('[data-annotation-style=inline]');
  verifier('retour au texte dans la ligne : plus rien de réservé', [await rang('dorment') !== avecNotes, await page.locator('#sheet .an[style]').count()], [true, 0]);
  await page.click('[data-annotation-style=labels]');
  await page.waitForTimeout(700);
  verifier('présentation enregistrée au profil', sql('SELECT play_annotation_style FROM partitions_members WHERE id=1')[0][0], 'labels');

  // Options du mode Jouer
  await page.goto('about:blank');
  await page.goto(url);
  await page.locator('#sheet').evaluate((e) => { e.scrollTop = 900; });
  const milieu = () => page.locator('#sheet').evaluate((s) => {
    const y = s.getBoundingClientRect().top + s.clientHeight / 2;
    return [...s.querySelectorAll('[data-line]')].find((l) => l.getBoundingClientRect().bottom > y).textContent.replace(/\s+/g, ' ');
  });
  const ligne = await milieu();
  await page.click('#menu-btn');
  await page.click('#show-chords');
  verifier('accords masqués, annotations gardées', [await visible('#sheet .ch'), await visible('details.chords-box'), await an('Arpège').isVisible(), await an('deux fois').isVisible()], [false, false, true, true]);
  verifier('la ligne du milieu reste au milieu', await milieu(), ligne);
  await page.locator('#sheet').evaluate((e) => { e.scrollTop = 120; });
  await capture('sans-accords');
  await page.click('#show-annotations');
  verifier('étiquettes masquées : aucune place réservée', await page.locator('[data-at]').evaluateAll((l) => l.filter((e) => e.style.paddingTop).length), 0);
  verifier('paroles seules', [await an('Arpège').isVisible(), await visible('.an-top'), await visible('.chord-line')], [false, false, false]);
  const facteur = await page.evaluate(() => { document.querySelector('#text-size-btn').click(); document.querySelector('#text-size [data-step="10"]').click(); return window.playScrollFactor; });
  verifier('première ligne masquée : vitesse encore juste', facteur > 1 && facteur < 1.4);
  await page.waitForTimeout(700);
  verifier('choix enregistré au profil', sql('SELECT play_display FROM partitions_members WHERE id=1')[0][0], 'lyrics');
  await page.click('#rehearse-btn');
  verifier('le mode Répétition montre tout', [await visible('#sheet .ch'), await an('Arpège').isVisible()], [true, true]);
  await page.click('#rehearse-end');
  await page.reload();
  verifier('choix gardé', [await visible('#sheet .ch'), await an('Arpège').isVisible()], [false, false]);
  await page.click('#fs-btn');
  await page.click('#float-next');
  await page.waitForFunction(() => document.title.startsWith('Second'));
  verifier('plein écran, morceau suivant : choix gardé', [await visible('#sheet .ch'), await an('Second').isVisible()], [false, false]);
});
