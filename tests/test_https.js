'use strict';
// Page ouverte en http:// alors que les cookies sont « Secure » : elle doit se
// rouvrir en https:// à la même adresse, une seule fois, sans jamais boucler.
// Sert les vraies pages avec cookie_secure=true, dans une copie temporaire.
const { spawn, execFileSync } = require('child_process');
const fs = require('fs');
const os = require('os');
const path = require('path');
const vm = require('vm');

const racine = path.dirname(__dirname);
const copie = fs.mkdtempSync(path.join(os.tmpdir(), 'chordcommit-https-'));
const PORT = 8794;
const BASE = `http://127.0.0.1:${PORT}`;
let echecs = 0;
function verifier(nom, ok) {
  console.log((ok ? 'OK   ' : 'ÉCHEC ') + nom);
  if (!ok) echecs++;
}

/** Exécute le premier script de la page à cette adresse ; renvoie la cible. */
function ouvrir(html, adresse) {
  const script = (html.match(/<script>([\s\S]*?)<\/script>/) || [])[1] || '';
  const u = new URL(adresse);
  let cible = null;
  vm.runInNewContext(script, { location: {
    protocol: u.protocol, host: u.host, pathname: u.pathname,
    search: u.search, hash: u.hash, replace(a) { cible = a; },
  } });
  return cible;
}

(async () => {
  for (const d of ['src', 'public', 'bin', 'migrations']) {
    fs.cpSync(path.join(racine, d), path.join(copie, d), { recursive: true });
  }
  fs.mkdirSync(path.join(copie, 'storage'));
  fs.writeFileSync(path.join(copie, 'config.php'), `<?php return [
    'db_dsn'=>'sqlite:'.__DIR__.'/storage/t.sqlite','sync_token'=>'x',
    'base_url'=>'https://partitions.example.fr','mail_driver'=>'log',
    'storage_dir'=>__DIR__.'/storage','cookie_secure'=>true];`);
  execFileSync('php', ['bin/migrate.php'], { cwd: copie });
  const serveur = spawn('php', ['-S', `127.0.0.1:${PORT}`, '-t', 'public', 'public/index.php'],
    { cwd: copie, stdio: 'ignore' });
  try {
    let rep;
    for (let i = 0; i < 50 && !rep; i++) {
      rep = await fetch(BASE + '/login').catch(() => null);
      if (!rep) await new Promise((r) => setTimeout(r, 100));
    }
    const page = await rep.text();
    verifier('cookie de session Secure', /;\s*secure/i.test(rep.headers.get('set-cookie') || ''));
    verifier('http : même adresse rouverte en https',
      ouvrir(page, 'http://site.fr/reset?token=a%2Bb#bas') === 'https://site.fr/reset?token=a%2Bb#bas');
    verifier('https : aucune redirection', ouvrir(page, 'https://site.fr/login') === null);
    verifier('renvoi placé avant tout contenu', page.indexOf('location.protocol') < page.indexOf('<body>')
      && page.indexOf('location.protocol') !== -1);

    // Le navigateur en HTTP n'a pas gardé le cookie : envoi sans session.
    const envoi = await fetch(BASE + '/login', { method: 'POST',
      body: new URLSearchParams({ csrf: 'x', email: 'a@example.fr', password: 'x' }) });
    const erreur = await envoi.text();
    verifier('envoi sans cookie : toujours refusé', envoi.status === 419
      && erreur.includes('Jeton CSRF invalide'));
    verifier('erreur en http : retour à la page en https',
      ouvrir(erreur, 'http://site.fr/login') === 'https://site.fr/login');
    verifier('erreur en https : message laissé affiché',
      ouvrir(erreur, 'https://site.fr/login') === null);
  } finally {
    serveur.kill();
    fs.rmSync(copie, { recursive: true, force: true });
  }
  console.log(echecs === 0 ? 'HTTPS : tout est vert' : `HTTPS : ${echecs} échec(s)`);
  process.exit(echecs === 0 ? 0 : 1);
})().catch((e) => { console.error(e); process.exit(1); });
