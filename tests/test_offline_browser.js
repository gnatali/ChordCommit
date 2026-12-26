'use strict';
// Hors-ligne dans un vrai Chromium (Playwright requis, voir README) : site
// complet dans une copie temporaire, derrière un petit relais qui coupe ou
// ralentit le réseau. CHORDCOMMIT_RACINE teste une autre copie du code.
const { chromium } = require('playwright');
const { execFileSync, spawn } = require('node:child_process');
const fs = require('node:fs');
const http = require('node:http');
const os = require('node:os');
const path = require('node:path');

const RACINE = process.env.CHORDCOMMIT_RACINE || path.join(__dirname, '..');
const PORT_PHP = Number(process.env.CHORDCOMMIT_PORT || 8793), PORT = PORT_PHP + 1, BASE = `http://127.0.0.1:${PORT}`;
const pause = (ms) => new Promise((ok) => setTimeout(ok, ms));
let echecs = 0;
function verifier(nom, ok, detail = '') {
  if (!ok) echecs++;
  console.log((ok ? 'OK   ' : 'ÉCHEC ') + nom + (ok || detail === '' ? '' : ' (' + detail + ')'));
}

// Relais : normal | coupe (connexion fermée) | lent (délai) | bloque (en-têtes puis rien)
const reseau = { mode: 'normal', delai: 0, version: null, vues: [] };
const bloquees = [];
const relais = http.createServer(async (req, res) => {
  reseau.vues.push(req.method + ' ' + req.url);
  if (reseau.mode === 'coupe') return req.socket.destroy();
  if (reseau.mode === 'lent') await pause(reseau.delai);
  const amont = http.request({ port: PORT_PHP, host: '127.0.0.1', path: req.url, method: req.method,
    headers: { ...req.headers, 'accept-encoding': 'identity' } }, (r) => {
    const morceaux = [];
    r.on('data', (d) => morceaux.push(d));
    r.on('end', () => {
      let corps = Buffer.concat(morceaux);
      const entetes = { ...r.headers };
      delete entetes['transfer-encoding'];
      delete entetes.connection;
      if (reseau.version && /html|javascript/.test(r.headers['content-type'] || '')) {
        // Simule la mise en ligne d'une nouvelle version du site.
        corps = Buffer.from(corps.toString().replace(/\?v=\d+/g, '?v=' + reseau.version)
          .replace(/var VERSION = '\d+'/, `var VERSION = '${reseau.version}'`)
          .replace(/partitions-v\d+'/, `partitions-v${reseau.version}'`));
      }
      entetes['content-length'] = corps.length;
      res.writeHead(r.statusCode, entetes);
      if (reseau.mode === 'bloque') { bloquees.push(res); return res.write(corps.subarray(0, 100)); }
      res.end(corps);
    });
  });
  amont.on('error', () => res.destroy());
  req.pipe(amont);
});

(async () => {
  const site = fs.mkdtempSync(path.join(os.tmpdir(), 'chordcommit-hl-'));
  let php, navigateur;
  try {
    for (const d of ['public', 'src', 'bin', 'migrations']) fs.cpSync(path.join(RACINE, d), path.join(site, d), { recursive: true });
    fs.mkdirSync(path.join(site, 'storage'));
    fs.writeFileSync(path.join(site, 'config.php'), `<?php return ['db_dsn'=>'sqlite:'.__DIR__.'/storage/t.sqlite',
      'db_user'=>null,'db_password'=>null,'sync_token'=>'x','base_url'=>'${BASE}','mail_from'=>'a@example.fr',
      'admin_email'=>'admin@example.fr','mail_driver'=>'log','storage_dir'=>__DIR__.'/storage',
      'max_upload_bytes'=>1000000,'cookie_secure'=>false];`);
    execFileSync('php', ['bin/migrate.php'], { cwd: site });
    execFileSync('php', ['bin/create-admin.php', 'Admin', 'admin@example.fr', 'motdepasse-admin'], { cwd: site });
    const uuid = (i) => `${String(i).repeat(8)}-1111-4111-8111-111111111111`;
    execFileSync('php', ['-r', `$p=new PDO('sqlite:storage/t.sqlite');$p->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
      $n=date('Y-m-d H:i:s');
      $p->exec("INSERT INTO partitions_sets (name,visibility,status,created_by,created_by_member_id,created_at,updated_at) VALUES ('Concert','shared','draft',1,1,'$n','$n')");
      $p->exec("INSERT INTO partitions_set_parts (set_id,label,sort_order) VALUES (1,'Set 1',0)");
      foreach([1,2,3] as $i){$u=str_repeat((string)$i,8).'-1111-4111-8111-111111111111';
        $p->prepare("INSERT INTO partitions_songs (uuid,title,author,song_key,lyrics,content_hash,published_at,visibility) VALUES (?,?,?,?,?,?,?,'public')")
          ->execute([$u,"Morceau $i",'Auteur','G',"[G]Paroles du morceau $i",'h',$n]);
      }`], { cwd: site });
    php = spawn('php', ['-S', `127.0.0.1:${PORT_PHP}`, '-t', 'public', 'public/index.php'], { cwd: site, stdio: 'ignore' });
    await new Promise((ok) => relais.listen(PORT, '127.0.0.1', ok));
    for (let i = 0; i < 50; i++) { try { await fetch(`http://127.0.0.1:${PORT_PHP}/login`); break; } catch { await pause(100); } }

    navigateur = await chromium.launch();
    const contexte = await navigateur.newContext({ viewport: { width: 390, height: 844 }, locale: 'fr-FR' });
    const page = await contexte.newPage();
    const erreurs = [];
    page.on('pageerror', (e) => erreurs.push(e.message));
    const connexion = async () => {
      await page.goto(BASE + '/login');
      await page.fill('[name=email]', 'admin@example.fr');
      await page.fill('[name=password]', 'motdepasse-admin');
      await Promise.all([page.waitForURL('**/songs'), page.click('text="Se connecter"')]);
      // Une page chargée pendant l'activation du service worker peut lui
      // échapper jusqu'à la page suivante : attente bornée, puis rechargement.
      const pilotee = () => page.evaluate(() => navigator.serviceWorker.ready.then(() => new Promise((ok) => {
        if (navigator.serviceWorker.controller) return ok(true);
        navigator.serviceWorker.addEventListener('controllerchange', () => ok(true), { once: true });
        setTimeout(() => ok(!!navigator.serviceWorker.controller), 3000);
      })));
      if (!await pilotee()) {
        await page.reload();
        if (!await pilotee()) throw new Error('page non pilotée par le service worker');
      }
    };
    const texte = async (url) => {
      const debut = Date.now();
      try { await page.goto(BASE + url, { timeout: 15000 }); } catch (e) { return { t: 'ERREUR ' + e.message.split('\n')[0], ms: Date.now() - debut }; }
      return { t: await page.locator('body').innerText(), ms: Date.now() - debut };
    };
    const ajouter = async (i) => {
      await page.goto(BASE + '/sets/1');
      const jeton = await page.locator('[name=csrf]').first().inputValue();
      await page.request.post(BASE + '/sets/1/items', { form: { csrf: jeton, song_uuid: uuid(i), part_id: 1 } });
    };
    const jouer = (i) => `/songs/${uuid(i)}/play?set=1&item=${i}`;

    await connexion();
    for (const i of [1, 2, 3]) await ajouter(i);

    // 1. Préparation : seul le set est ouvert, aucun morceau visité
    await page.goto(BASE + '/sets/1');
    await page.click('[aria-label="Autres actions"]');
    const bouton = page.locator('dialog[open] >> text="Préparer hors-ligne"');
    verifier('bouton de préparation visible', await bouton.isVisible());
    if (await bouton.isVisible()) {
      await bouton.click();
      await page.waitForFunction(() => /prêt hors-ligne|incomplet|impossible/i.test(document.getElementById('set-offline-msg').textContent), null, { timeout: 30000 });
      const m = await page.locator('#set-offline-msg').innerText();
      verifier('préparation annoncée complète', m.includes('Set prêt hors-ligne : 3 morceaux'), m);
      if (process.env.CAPTURE) await page.screenshot({ path: process.env.CAPTURE });
    } else for (const i of [1, 2, 3]) await page.goto(BASE + jouer(i));

    // 2. Réseau coupé : ouvrir l'appli, le set, enchaîner les morceaux
    reseau.mode = 'coupe';
    let r = await texte('/sets');
    verifier('hors-ligne : ouverture de l’application sur les sets', r.t.includes('Concert'), r.t.slice(0, 80));
    r = await texte('/sets/1');
    verifier('hors-ligne : page du set', r.t.includes('Morceau 3'), r.t.slice(0, 80));
    r = await texte('/sets/1/print');
    verifier('hors-ligne : impression du set, mise en page comprise', r.t.includes('Livret PDF') && await page.evaluate(() =>
      getComputedStyle(document.querySelector('.sheet-a4')).backgroundColor === 'rgb(255, 255, 255)'
      && document.querySelector('.affiche .fit').style.fontSize !== ''), r.t.slice(0, 80));
    await texte(jouer(1));
    for (const i of [2, 3]) {
      await page.locator('.play-next').click({ timeout: 3000 }).catch(() => {});
      await page.waitForURL('**' + jouer(i), { timeout: 3000 }).catch(() => {});
      const t = await page.locator('body').innerText();
      verifier(`hors-ligne : morceau suivant (${i})`, t.replace(/\s+/g, ' ').includes(`Morceau ${i}`) && page.url().endsWith(jouer(i)), t.slice(0, 80));
    }
    // Plein écran : le morceau vient de la copie hors-ligne, sans en sortir
    await texte(jouer(1));
    await page.click('#fs-btn');
    await page.waitForFunction(() => document.fullscreenElement);
    await page.click('#float-next');
    await page.waitForURL('**' + jouer(2), { timeout: 5000 }).catch(() => {});
    verifier('hors-ligne : morceau suivant sans quitter le plein écran', await page.evaluate(() =>
      !!document.fullscreenElement && document.querySelector('.play-title strong').textContent === 'Morceau 2'), page.url());
    await page.click('#reduce-btn');
    await page.waitForFunction(() => !document.fullscreenElement);
    verifier('hors-ligne : style et script du mode Jouer', await page.evaluate(() =>
      document.styleSheets.length > 0 && document.getElementById('speed-label')?.textContent === '3/10'
      && getComputedStyle(document.body).backgroundColor !== 'rgba(0, 0, 0, 0)'));
    // Taille du texte réglée sans réseau : gardée d'un morceau à l'autre
    const taille = () => page.evaluate(() => getComputedStyle(document.getElementById('sheet')).fontSize);
    await page.click('#text-size-btn');
    await page.click('#text-size [data-step="10"]');
    await page.click('#text-size [data-step="10"]');
    await page.waitForTimeout(600); // l'envoi part, et échoue
    await texte(jouer(2));
    verifier('hors-ligne : taille du texte gardée au morceau suivant', await taille() === '26.4px', await taille());
    const tailleProfil = () => execFileSync('php', ['-r', `$p=new PDO('sqlite:storage/t.sqlite');
      echo $p->query('SELECT play_text_size FROM partitions_members WHERE id=1')->fetchColumn();`], { cwd: site }).toString();
    verifier('hors-ligne : profil pas encore changé', tailleProfil() === '100', tailleProfil());
    reseau.mode = 'normal';
    await texte(jouer(3));
    for (let i = 0; i < 30 && tailleProfil() !== '120'; i++) await pause(100);
    verifier('retour du réseau : taille envoyée au profil', tailleProfil() === '120', tailleProfil());
    reseau.mode = 'coupe';
    await page.locator('[aria-label="Fermer le mode Jouer"]').click({ timeout: 3000 }).catch(() => {});
    await page.waitForLoadState();
    const arrivee = new URL(page.url()).pathname + ' '
      + await page.locator('h1').first().innerText().catch(() => '');
    verifier('hors-ligne : retour au set après la croix', arrivee === '/sets/1 Concert', arrivee);
    r = await texte('/songs/' + uuid(3));
    verifier('hors-ligne : fiche d’un morceau', r.t.includes('Morceau 3'), r.t.slice(0, 80));

    // 3. Réseau faible
    Object.assign(reseau, { mode: 'lent', delai: 8000 });
    r = await texte(jouer(1));
    verifier('réseau lent (8 s) : copie après environ 3 s', r.t.includes('Morceau 1') && r.ms >= 2800 && r.ms < 4500, r.ms + ' ms');
    reseau.mode = 'bloque';
    r = await texte(jouer(2));
    verifier('réponse bloquée en route : copie après environ 3 s', r.t.includes('Morceau 2') && r.ms >= 2800 && r.ms < 4500, r.ms + ' ms ' + r.t.slice(0, 60));
    Object.assign(reseau, { mode: 'lent', delai: 1000 });
    r = await texte(jouer(3)); // pas le 1 : Chromium attendrait sa requête lente encore en route
    verifier('réseau moyen (1 s) : page fraîche', r.t.includes('Morceau 3') && r.ms >= 900 && r.ms < 2800, r.ms + ' ms');
    // Envoi par formulaire sur réseau lent : le résultat, pas l'ancienne copie
    reseau.mode = 'normal';
    await page.goto(BASE + '/sets/1/edit');
    await page.fill('form[action$="/parts"]:not(:has([name=kind])) [name=label]', 'Rappel');
    Object.assign(reseau, { mode: 'lent', delai: 4000 });
    await page.click('text="Ajouter la partie"', { noWaitAfter: true });
    await page.waitForFunction(() => [...document.querySelectorAll('select[name=part_id] option')].some((o) => o.textContent === 'Rappel'), null, { timeout: 15000 }).then(
      () => verifier('réseau lent : ajout visible après l’envoi', true), () => verifier('réseau lent : ajout visible après l’envoi', false));
    // Retour à la lecture : la page du set est en cache, sans ce changement
    reseau.mode = 'normal';
    await page.click('.set-infos summary');
    await page.fill('.set-infos [name=name]', 'Concert renommé');
    await page.click('text="Enregistrer les informations"');
    await page.waitForLoadState();
    reseau.mode = 'lent';
    await page.click('text="Terminer" >> visible=true', { noWaitAfter: true });
    await page.waitForURL((u) => u.pathname === '/sets/1', { timeout: 15000 }).catch(() => {});
    verifier('réseau lent : lecture à jour après l’édition', (await page.locator('h1').innerText()) === 'Concert renommé');

    // 4. Nouvelle version du site : les partitions restent
    reseau.mode = 'normal';
    bloquees.forEach((x) => x.destroy());
    reseau.version = '999';
    await page.goto(BASE + '/songs');
    let active = '';
    for (let i = 0; i < 60 && !active.endsWith('v=999 activated'); i++) {
      await pause(250);
      active = await page.evaluate(async () => {
        const g = await navigator.serviceWorker.getRegistration();
        return g && g.active ? g.active.scriptURL + ' ' + g.active.state : '';
      });
    }
    verifier('mise à jour : nouveau service worker actif', active.endsWith('v=999 activated'), active);
    reseau.mode = 'coupe';
    r = await texte(jouer(2));
    verifier('mise à jour : partitions conservées', r.t.includes('Morceau 2'), r.t.slice(0, 80));
    verifier('mise à jour : script de l’ancienne page', await page.evaluate(() => document.getElementById('speed-label')?.textContent === '3/10'));

    // 5. Déconnexion
    const sortir = async () => {
      await page.locator('nav button >> visible=true').last().click({ timeout: 3000 }).catch(() => {});
      await page.waitForLoadState().catch(() => {});
      await pause(500);
    };
    await page.setViewportSize({ width: 1280, height: 800 }); // « Sortir » dans la barre de l'ordinateur
    await texte('/sets/1');
    await sortir(); // sans réseau : pas déconnecté, rien n'est perdu
    r = await texte(jouer(1));
    verifier('« Sortir » sans réseau : partitions conservées', r.t.includes('Morceau 1'), r.t.slice(0, 80));
    reseau.mode = 'normal';
    await page.setViewportSize({ width: 390, height: 844 }); // sur téléphone : par le profil
    await page.goto(BASE + '/profile');
    await page.click('text="Se déconnecter"');
    await page.click('dialog[open] button.danger-btn');
    await page.waitForLoadState().catch(() => {});
    await pause(500);
    verifier('déconnexion : page de connexion', page.url().includes('/login'), page.url());
    const restes = await page.evaluate(async () => {
      const urls = [];
      for (const n of await caches.keys()) for (const q of await (await caches.open(n)).keys()) urls.push(new URL(q.url).pathname);
      return urls.filter((u) => /^\/(sets|songs|members)/.test(u));
    });
    verifier('déconnexion : aucune page privée dans les caches', restes.length === 0, restes.join(' '));
    reseau.mode = 'coupe';
    r = await texte(jouer(1));
    verifier('déconnexion : morceau illisible hors-ligne', !r.t.includes('Morceau 1'), r.t.slice(0, 80));
    verifier('aucune erreur JavaScript', erreurs.length === 0, erreurs.join(' | '));
  } finally {
    if (navigateur) await navigateur.close();
    relais.closeAllConnections();
    relais.close();
    if (php) php.kill();
    fs.rmSync(site, { recursive: true, force: true });
  }
  console.log(echecs ? `Hors-ligne navigateur : ${echecs} échec(s)` : 'Hors-ligne navigateur : tout est vert');
  process.exit(echecs ? 1 : 0);
})().catch((e) => { console.error(e); process.exit(1); });
