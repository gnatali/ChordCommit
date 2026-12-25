'use strict';
// Commun aux tests des sets dans un vrai Chromium : site complet dans une
// copie temporaire, base SQLite neuve, administrateur connecté.
const { chromium } = require('playwright');
const { execFileSync, spawn } = require('node:child_process');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');

const RACINE = path.join(__dirname, '..');
let echecs = 0;
function verifier(nom, obtenu, attendu = true) {
  const ok = JSON.stringify(obtenu) === JSON.stringify(attendu);
  if (!ok) echecs++;
  console.log((ok ? 'OK   ' : 'ÉCHEC ') + nom + (ok ? '' : ` (obtenu ${JSON.stringify(obtenu)}, attendu ${JSON.stringify(attendu)})`));
}

// Joue essai({ page, contexte, base, sql, php, erreurs, capture }) puis nettoie.
// semis : code PHP exécuté avec $p, connexion PDO à la base vide.
async function avecSite(nom, port, semis, essai) {
  const base = `http://127.0.0.1:${port}`;
  const site = fs.mkdtempSync(path.join(os.tmpdir(), 'chordcommit-nav-'));
  let serveur, navigateur;
  try {
    for (const d of ['public', 'src', 'bin', 'migrations']) fs.cpSync(path.join(RACINE, d), path.join(site, d), { recursive: true });
    fs.mkdirSync(path.join(site, 'storage'));
    fs.writeFileSync(path.join(site, 'config.php'), `<?php return ['db_dsn'=>'sqlite:'.__DIR__.'/storage/t.sqlite',
      'db_user'=>null,'db_password'=>null,'sync_token'=>'x','base_url'=>'${base}','mail_from'=>'a@example.fr',
      'admin_email'=>'admin@example.fr','mail_driver'=>'log','storage_dir'=>__DIR__.'/storage',
      'max_upload_bytes'=>1000000,'cookie_secure'=>false];`);
    const lancer = (...args) => execFileSync('php', args, { cwd: site }).toString();
    const pdo = "$p=new PDO('sqlite:storage/t.sqlite');$p->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);";
    const php = (code, ...args) => lancer('-r', pdo + code, ...args);
    const sql = (q) => JSON.parse(php('echo json_encode($p->query($argv[1])->fetchAll(PDO::FETCH_NUM));', q));
    lancer('bin/migrate.php');
    lancer('bin/create-admin.php', 'Admin', 'admin@example.fr', 'motdepasse-admin');
    php(semis);
    serveur = spawn('php', ['-S', `127.0.0.1:${port}`, '-t', 'public', 'public/index.php'], { cwd: site, stdio: 'ignore' });
    for (let i = 0; i < 50; i++) { try { await fetch(base + '/login'); break; } catch { await new Promise((ok) => setTimeout(ok, 100)); } }
    navigateur = await chromium.launch();
    const contexte = await navigateur.newContext({ viewport: { width: 390, height: 844 }, deviceScaleFactor: Number(process.env.ECHELLE || 1), locale: 'fr-FR',
      hasTouch: true, serviceWorkers: 'block' });
    const page = await contexte.newPage();
    const erreurs = [];
    page.on('pageerror', (e) => erreurs.push(e.message));
    await page.goto(base + '/login');
    await page.fill('[name=email]', 'admin@example.fr');
    await page.fill('[name=password]', 'motdepasse-admin');
    await Promise.all([page.waitForURL('**/songs'), page.click('text="Se connecter"')]);
    const capture = async (image, options = {}) => {
      if (process.env.CAPTURES) await page.screenshot({ path: path.join(process.env.CAPTURES, image + '.png'), ...options });
    };
    await essai({ page, contexte, base, sql, php, erreurs, capture });
    verifier('aucune erreur JavaScript', erreurs, []);
  } catch (e) {
    echecs++;
    console.error(e);
  } finally {
    if (navigateur) await navigateur.close();
    if (serveur) serveur.kill();
    fs.rmSync(site, { recursive: true, force: true });
  }
  console.log(nom + (echecs ? ` : ${echecs} échec(s)` : ' : tout est vert'));
  process.exit(echecs ? 1 : 0);
}

module.exports = { avecSite, verifier };
