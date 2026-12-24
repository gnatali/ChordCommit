'use strict';
// Scénarios du service worker (public/sw.js) sans navigateur : Cache API et
// réseau simulés, délais divisés par 20. Le vrai navigateur est couvert par
// tests/test_offline_browser.js.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const SOURCE = fs.readFileSync(path.join(__dirname, '../public/sw.js'), 'utf8');
const ORIGINE = 'https://exemple.test';
const SET = '/sets/1';
const JOUER = '/songs/11111111-1111-4111-8111-111111111111/play?set=1&item=1';
const pause = (ms) => new Promise((ok) => setTimeout(ok, ms));

class FauxCache {
  constructor() { this.m = new Map(); }
  url(r) { return new URL(typeof r === 'string' ? r : r.url, ORIGINE).href; }
  async match(r) { const x = this.m.get(this.url(r)); return x && x.clone(); }
  async matchAll(r, o = {}) {
    const nu = (u) => (o.ignoreSearch ? u.split('?')[0] : u);
    return [...this.m].filter(([u]) => nu(u) === nu(this.url(r))).map(([, v]) => v.clone());
  }
  async put(r, res) {
    const corps = await res.arrayBuffer(); // rejette si la réponse est tronquée
    this.m.set(this.url(r), new Response(corps, { status: res.status, headers: res.headers }));
  }
  async delete(r) { return this.m.delete(this.url(r)); }
  async keys() { return [...this.m.keys()].map((url) => ({ url })); }
  async addAll(rs) { for (const r of rs) await this.put(r, new Response('asset ' + this.url(r))); }
}
class FauxCaches {
  constructor() { this.m = new Map(); this.basesEffacees = []; }
  async open(n) { if (!this.m.has(n)) this.m.set(n, new FauxCache()); return this.m.get(n); }
  async keys() { return [...this.m.keys()]; }
  async delete(n) { return this.m.delete(n); }
  async match(r, o) { const c = this.m.get(o.cacheName); return c && c.match(r); }
}

// Démarre (ou redémarre) un service worker sur un stockage donné.
function demarrer(caches, source = SOURCE) {
  const ecouteurs = {};
  const sw = { reseau: null, attentes: [] };
  const contexte = {
    caches, Response, URL, Promise, Date, Number, Math, clearTimeout,
    location: { origin: ORIGINE },
    Request: class { constructor(u) { this.url = new URL(u, ORIGINE).href; } },
    setTimeout: (f, ms) => setTimeout(f, ms / 20),
    fetch: (r) => sw.reseau(r),
  };
  contexte.self = {
    indexedDB: { deleteDatabase: (nom) => { caches.basesEffacees.push(nom); } },
    addEventListener: (t, f) => { ecouteurs[t] = f; },
    skipWaiting() {}, clients: { claim: async () => {} },
  };
  vm.runInNewContext(source, contexte);
  const emettre = async (type, evt) => {
    const attentes = [];
    evt.waitUntil = (p) => attentes.push(p);
    ecouteurs[type](evt);
    await Promise.all(attentes);
  };
  sw.installer = async () => { await emettre('install', {}); await emettre('activate', {}); };
  sw.message = (data) => emettre('message', { data });
  sw.demander = async (chemin, options = {}) => {
    let reponse;
    ecouteurs.fetch({
      request: { url: ORIGINE + chemin, method: 'GET', mode: 'navigate', headers: new Headers(options.headers), ...options.requete },
      respondWith: (p) => { reponse = p; },
      waitUntil: (p) => sw.attentes.push(p),
    });
    return reponse;
  };
  sw.fini = async () => { await Promise.allSettled(sw.attentes); };
  return sw;
}

const page = (texte, compte = 'u1', init = {}) => async () => new Response(texte,
  { ...init, headers: compte ? { 'X-Hors-Ligne-Compte': compte } : {} });
const coupe = async () => { throw new TypeError('réseau coupé'); };
const lent = (ms, suite) => async (r) => { await pause(ms); return suite(r); };
const redirection = async () => ({ type: 'opaqueredirect', ok: false, status: 0, headers: new Headers(), clone() { return this; } });
const POST = { requete: { method: 'POST' } };
async function visiter(sw, chemin, reseau) {
  sw.reseau = reseau;
  const r = await sw.demander(chemin);
  const t = await r.text();
  await sw.fini();
  return t;
}
async function neuf() {
  const caches = new FauxCaches();
  const sw = demarrer(caches);
  await sw.installer();
  return { caches, sw };
}

const scenarios = {
  async 'page visitée relue sans réseau, même après redémarrage'() {
    const { caches, sw } = await neuf();
    assert.equal(await visiter(sw, JOUER, page('paroles')), 'paroles');
    assert.equal(await visiter(sw, JOUER, coupe), 'paroles');
    assert.equal(await visiter(demarrer(caches), JOUER, coupe), 'paroles');
    assert.match(await visiter(sw, '/sets/2', coupe), /pas été mise en cache/);
  },
  async 'une mise à jour conserve les pages et l’ancien style'() {
    const { caches, sw } = await neuf();
    await visiter(sw, JOUER, page('paroles'));
    const suivant = demarrer(caches, SOURCE.replace(/VERSION = '\d+'/, "VERSION = '99'"));
    await suivant.installer();
    assert.equal(await visiter(suivant, JOUER, coupe), 'paroles');
    const v = SOURCE.match(/VERSION = '(\d+)'/)[1];
    for (const n of [v, '99']) {
      assert.match(await visiter(suivant, '/assets/play.js?v=' + n, coupe), new RegExp('v=' + n + '$'));
    }
  },
  async 'reprise du cache unique de la version 56'() {
    const caches = new FauxCaches();
    const vieux = await caches.open('partitions-v56');
    await vieux.put(JOUER, new Response('paroles v56'));
    await vieux.put('/songs/11111111-1111-4111-8111-111111111111/edit', new Response('éditeur'));
    await vieux.put('/assets/play.js?v=56', new Response('script v56'));
    const sw = demarrer(caches);
    await sw.installer();
    assert.ok(!(await caches.keys()).includes('partitions-v56'));
    assert.equal(await visiter(sw, JOUER, coupe), 'paroles v56');
    assert.equal(await visiter(sw, '/assets/play.js?v=56', coupe), 'script v56');
    assert.match(await visiter(sw, '/songs/11111111-1111-4111-8111-111111111111/edit', coupe), /pas été mise/);
    await visiter(sw, SET, page('set')); // le compte est maintenant connu
    assert.equal(await visiter(sw, JOUER, coupe), 'paroles v56');
  },
  async 'réseau faible : copie après le délai, puis mise à jour en arrière-plan'() {
    const { sw } = await neuf();
    await visiter(sw, SET, page('ancien'));
    const debut = Date.now();
    assert.equal(await visiter(sw, SET, lent(400, page('nouveau'))), 'ancien');
    assert.ok(Date.now() - debut >= 140);
    assert.equal(await visiter(sw, SET, coupe), 'nouveau');
  },
  async 'réseau rapide : toujours la page fraîche'() {
    const { sw } = await neuf();
    await visiter(sw, SET, page('ancien'));
    assert.equal(await visiter(sw, SET, lent(20, page('nouveau'))), 'nouveau');
  },
  async 'réseau faible sans copie : attendre le réseau'() {
    const { sw } = await neuf();
    assert.equal(await visiter(sw, SET, lent(300, page('set'))), 'set');
  },
  async 'corps bloqué ou tronqué : la copie, qui reste intacte'() {
    const { sw } = await neuf();
    await visiter(sw, SET, page('ancien'));
    const casse = async () => new Response(new ReadableStream({
      start(c) { c.enqueue(new TextEncoder().encode('nouv')); setTimeout(() => c.error(new Error('coupé')), 300); },
    }), { headers: { 'X-Hors-Ligne-Compte': 'u1' } });
    assert.equal(await visiter(sw, SET, casse), 'ancien');
    assert.equal(await visiter(sw, SET, coupe), 'ancien');
  },
  async 'après un envoi, pas d’ancienne copie malgré la lenteur'() {
    const { sw } = await neuf();
    await visiter(sw, SET, page('ancien'));
    await pause(2);
    await sw.demander('/sets/1/items', POST);
    await pause(2);
    assert.equal(await visiter(sw, SET, lent(300, page('avec le morceau'))), 'avec le morceau');
    assert.equal(await visiter(sw, SET, lent(300, page('plus tard'))), 'avec le morceau');
  },
  async 'taille du texte réglée : le morceau suivant n’attend pas un réseau faible'() {
    const { sw } = await neuf();
    await visiter(sw, JOUER, page('paroles'));
    await pause(2);
    await sw.demander('/profile/play-text-size', POST);
    await sw.demander('/profile/play-scroll-mode', POST);
    await pause(2);
    assert.equal(await visiter(sw, JOUER, lent(300, page('plus tard'))), 'paroles');
  },
  async 'déconnexion : plus aucune page, même reçue en retard'() {
    const { caches, sw } = await neuf();
    await visiter(sw, JOUER, page('paroles'));
    sw.reseau = lent(200, page('en retard'));
    const enRoute = sw.demander(SET);
    await pause(20);
    sw.reseau = redirection;
    await sw.demander('/logout', { requete: { method: 'POST', mode: 'navigate' } });
    assert.equal((await caches.keys()).filter((n) => n.startsWith('partitions-pages-')).length, 0);
    await enRoute; await sw.fini();
    assert.deepEqual(caches.basesEffacees, ['depot-photos']);
    for (const c of [JOUER, SET]) assert.match(await visiter(sw, c, coupe), /pas été mise en cache/);
    assert.match(await visiter(demarrer(caches), JOUER, coupe), /pas été mise en cache/);
  },
  async 'déconnexion sans réseau : partitions conservées'() {
    const { caches, sw } = await neuf();
    await visiter(sw, JOUER, page('paroles'));
    sw.reseau = coupe;
    const r = await sw.demander('/logout', { requete: { method: 'POST', mode: 'navigate' } });
    assert.match(await r.text(), /toujours connecté/);
    assert.deepEqual(caches.basesEffacees, []); // photos non envoyées conservées
    assert.equal(await visiter(sw, JOUER, coupe), 'paroles');
  },
  async 'message de la page de connexion : pages effacées'() {
    const { sw } = await neuf();
    await visiter(sw, JOUER, page('paroles'));
    await sw.message('effacer-pages');
    assert.match(await visiter(sw, JOUER, coupe), /pas été mise en cache/);
  },
  async 'autre compte sur le même appareil : pages du premier effacées'() {
    const { caches, sw } = await neuf();
    await visiter(sw, JOUER, page('privé de u1'));
    await visiter(sw, SET, page('set de u2', 'u2'));
    assert.match(await visiter(sw, JOUER, coupe), /pas été mise en cache/);
    assert.ok(!(await caches.keys()).includes('partitions-pages-u1'));
  },
  async '« en tant que » : rangement à part, l’administrateur garde ses pages'() {
    const { caches, sw } = await neuf();
    await visiter(sw, JOUER, page('vue admin'));
    await visiter(sw, SET, page('set du membre', 'u1-m3'));
    assert.match(await visiter(sw, JOUER, coupe), /pas été mise en cache/);
    sw.reseau = redirection;
    await sw.demander('/logout', { requete: { method: 'POST', mode: 'navigate' } });
    assert.ok(!(await caches.keys()).includes('partitions-pages-u1-m3'));
    assert.equal(await visiter(sw, JOUER, coupe), 'vue admin');
  },
  async 'avatar du cache HTTP d’un autre compte : ne change pas de compte'() {
    const { sw } = await neuf();
    await visiter(sw, JOUER, page('paroles'));
    await visiter(sw, '/members/2/avatar?v=1', page('photo', 'u2'));
    assert.equal(await visiter(sw, JOUER, coupe), 'paroles');
    assert.equal(await visiter(sw, '/members/2/avatar?v=1', coupe), 'photo');
  },
  async 'jamais gardées : page sans compte, éditeur ; 404 retire la copie'() {
    const { sw } = await neuf();
    await visiter(sw, SET, page('sans compte', null));
    assert.match(await visiter(sw, SET, coupe), /pas été mise en cache/);
    await visiter(sw, JOUER, page('paroles'));
    await visiter(sw, JOUER, page('introuvable', 'u1', { status: 404 }));
    assert.match(await visiter(sw, JOUER, coupe), /pas été mise en cache/);
  },
  async 'préparation : réseau obligatoire, échec annoncé'() {
    const { sw } = await neuf();
    const prep = { headers: { 'X-Preparation': '1' }, requete: { mode: 'cors' } };
    await visiter(sw, SET, page('ancien'));
    sw.reseau = lent(300, page('frais'));
    assert.equal(await (await sw.demander(SET, prep)).text(), 'frais');
    sw.reseau = coupe;
    assert.equal((await sw.demander(SET, prep)).status, 504);
    sw.reseau = async () => ({ redirected: true, ok: true, status: 200 });
    assert.equal((await sw.demander(SET, prep)).status, 401);
    assert.equal(await visiter(sw, SET, coupe), 'frais');
  },
};

(async () => {
  for (const [nom, f] of Object.entries(scenarios)) {
    try { await f(); } catch (e) { e.message = nom + ' : ' + e.message; throw e; }
  }
  console.log('Service worker : tout est vert (' + Object.keys(scenarios).length + ' scénarios)');
})().catch((e) => { console.error(e); process.exit(1); });
