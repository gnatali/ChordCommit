// Simulation DOM du vrai public/assets/play.js : défilement automatique
// interrompu par un défilement manuel (glisser tactile, inertie, molette,
// saut extérieur type barre de défilement). La reprise doit partir de la
// nouvelle position, sans saut arrière vers l'ancienne.
'use strict';
const fs = require('fs');
const path = require('path');
const vm = require('vm');
const assert = require('assert');

let nowMs = 0;
let rafQueue = [];

function makeEl(id) {
  const el = {
    id, value: id === 'scroll-speed' ? '3' : '120',
    textContent: '', title: '', children: [], scrollTop: 0,
    scrollHeight: 5000, clientHeight: 500,
    dataset: {}, _handlers: {}, _classes: new Set(), _attrs: {}, _styleProps: {},
    style: null,
    addEventListener(type, fn) { (this._handlers[type] = this._handlers[type] || []).push(fn); },
    dispatch(type, ev) { (this._handlers[type] || []).forEach(fn => fn(ev || {})); },
    setAttribute(k, v) { this._attrs[k] = v; },
    getBoundingClientRect() { return { top: 0 }; },
  };
  el.style = { setProperty: (k, v) => { el._styleProps[k] = v; } };
  el.classList = {
    add: c => el._classes.add(c),
    remove: c => el._classes.delete(c),
    contains: c => el._classes.has(c),
    toggle: (c, force) => { force ? el._classes.add(c) : el._classes.delete(c); },
  };
  return el;
}

const ids = ['sheet', 'sheet-text', 'play-controls', 'scroll-btn', 'float-pause', 'scroll-speed',
  'speed-label', 'fs-btn', 'reduce-btn', 'speed-down', 'speed-up',
  'scroll-mode', 'scroll-mode-name', 'duration-label', 'scroll-elapsed', 'scroll-position',
  'metro-btn', 'metro-tempo', 'metro-dots', 'tempo-down', 'tempo-up',
  'metro', 'metro-range', 'metro-open', 'metro-open-tempo', 'metro-word', 'text-size-btn'];
const els = {};
ids.forEach(id => { els[id] = makeEl(id); });
els['metro-dots'].children = [makeEl('d1'), makeEl('d2'), makeEl('d3'), makeEl('d4')];
const sheet = els['sheet'];

els['scroll-mode'].dataset.mode = 'speed';
const enregistres = [];

const docHandlers = {}, winHandlers = {};
const sandbox = {
  console,
  T: (texte) => texte, // assets/lang.js : le français reste tel quel
  performance: { now: () => nowMs },
  navigator: {},
  requestAnimationFrame: fn => { rafQueue.push(fn); return rafQueue.length; },
  cancelAnimationFrame: () => { rafQueue = []; },
  document: {
    getElementById: id => els[id],
    body: makeEl('body'),
    documentElement: makeEl('html'),
    visibilityState: 'visible',
    addEventListener: (t, fn) => { (docHandlers[t] = docHandlers[t] || []).push(fn); },
  },
  window: {
    addEventListener: (t, fn) => { (winHandlers[t] = winHandlers[t] || []).push(fn); },
    matchMedia: () => ({ matches: true }),
    getSelection: () => '',
    playSetting: (nom, champ, valeur) => ({ get: () => valeur, set: v => enregistres.push([nom, champ, v]) }),
  },
};
sandbox.window.document = sandbox.document;
vm.createContext(sandbox);
vm.runInContext(fs.readFileSync(path.join(__dirname, '..', 'public', 'assets', 'play.js'), 'utf8'), sandbox);

function frame(ts) {
  nowMs = ts;
  const q = rafQueue; rafQueue = [];
  q.forEach(fn => fn(ts));
}
function touch(type, x, y) {
  sheet.dispatch(type, { changedTouches: [{ clientX: x, clientY: y }] });
}

// Remplissage du curseur normalisé sur 1..10 : vide à 1, plein à 10.
assert.strictEqual(els['scroll-speed']._styleProps['--speed-fill'], '22.222%');
els['scroll-speed'].value = '1'; els['scroll-speed'].dispatch('input');
assert.strictEqual(els['scroll-speed']._styleProps['--speed-fill'], '0.000%');
els['scroll-speed'].value = '10'; els['scroll-speed'].dispatch('input');
assert.strictEqual(els['scroll-speed']._styleProps['--speed-fill'], '100.000%');
els['scroll-speed'].value = '5'; els['scroll-speed'].dispatch('input');
assert.strictEqual(els['scroll-speed']._styleProps['--speed-fill'], '44.444%');
els['scroll-speed'].value = '3'; els['scroll-speed'].dispatch('input');

// Démarrage du défilement auto : vitesse 3/10 = 27 px/s.
els['scroll-btn'].dispatch('click');
frame(0); frame(1000);
assert.strictEqual(sheet.scrollTop, 27, 'avance auto 27 px en 1 s');

// Navigateur qui arrondit scrollTop au pixel (Chrome) : le reste est rendu par
// le décalage du texte, retiré dès que l'utilisateur reprend la main.
let arrondi = 27;
Object.defineProperty(sheet, 'scrollTop', { configurable: true, get: () => arrondi, set: v => { arrondi = Math.round(v); } });
const decalage = () => els['sheet-text'].style.transform;
frame(1010);
assert.strictEqual(arrondi, 27); assert.strictEqual(decalage(), 'translateY(-0.270px)', 'avance de 0,27 px rendue');
frame(1030);
assert.strictEqual(arrondi, 28); assert.strictEqual(decalage(), 'translateY(0.190px)', 'avance de 0,81 px rendue');
sheet.dispatch('touchstart', { changedTouches: [{ clientX: 0, clientY: 0 }] });
assert.strictEqual(decalage(), '', 'geste : décalage retiré');
Object.defineProperty(sheet, 'scrollTop', { configurable: true, writable: true, value: 27 });

// Glisser tactile vers l'avant pendant l'auto : aucune frame ne doit
// réimposer l'ancienne position.
nowMs = 1000; touch('touchstart', 100, 400);
sheet.scrollTop = 800; touch('touchmove', 100, 100);
frame(1100);
assert.strictEqual(sheet.scrollTop, 800, 'pendant le geste, position manuelle conservée');
sheet.scrollTop = 900; touch('touchmove', 100, 50);
frame(1150);
assert.strictEqual(sheet.scrollTop, 900, 'le geste continue sans lutte');
nowMs = 1150; touch('touchend', 100, 50);

// Inertie après relâchement : adoptée, pas écrasée.
sheet.scrollTop = 950; sheet.dispatch('scroll');
frame(1200);
assert.strictEqual(sheet.scrollTop, 950, 'inertie adoptée');
// Reprise après l'inertie, depuis la nouvelle position.
frame(1500); frame(2500);
assert.strictEqual(sheet.scrollTop, 977, 'reprise depuis 950, +27 px, aucun retour arrière');

// Retour arrière à la molette pendant l'auto.
nowMs = 2500; sheet.dispatch('wheel');
sheet.scrollTop = 300; sheet.dispatch('scroll');
frame(2600);
assert.strictEqual(sheet.scrollTop, 300, 'molette arrière conservée');
frame(2900); frame(3900);
assert.strictEqual(sheet.scrollTop, 327, 'reprise depuis 300 après molette');

// Saut extérieur sans geste signalé (barre de défilement, clavier).
sheet.scrollTop = 1200;
frame(4000);
assert.strictEqual(sheet.scrollTop, 1200, 'saut extérieur adopté, pas écrasé');
frame(4200); frame(5200);
assert.strictEqual(sheet.scrollTop, 1227, 'reprise depuis 1200 après saut');

// Pause : plus aucune frame imposée, position libre.
els['float-pause'].dispatch('click');
sheet.scrollTop = 42;
frame(6000);
assert.strictEqual(sheet.scrollTop, 42, 'pause : position libre');

// Selon la durée : 4500 px à parcourir en 90 s, soit 50 px/s, quelle que soit
// la vitesse réglée ou la taille du texte.
sheet.dataset.duration = '90'; sheet.scrollTop = 0;
sandbox.window.playScrollFactor = 2;
els['scroll-mode'].dispatch('click');
assert.deepStrictEqual(enregistres, [['play-scroll-mode', 'mode', 'duration']], 'choix enregistré');
assert.strictEqual(els['duration-label'].textContent, '1:30');
els['scroll-btn'].dispatch('click');
frame(7000); frame(8000);
assert.strictEqual(sheet.scrollTop, 50, 'durée : 50 px en 1 s');
// Curseur : position choisie, reprise au même rythme.
els['scroll-position'].value = '45'; els['scroll-position'].dispatch('input');
assert.strictEqual(sheet.scrollTop, 2250, 'curseur à la moitié');
frame(9000); frame(10000);
assert.strictEqual(sheet.scrollTop, 2300, 'reprise au même rythme');
// Morceau sans durée : vitesse réglable, choix du membre inchangé.
sheet.dataset.duration = '';
winHandlers['play-song-change'].forEach(fn => fn());
assert.strictEqual(els['scroll-mode-name'].textContent, 'Sans durée');
frame(11000);
assert.strictEqual(sheet.scrollTop, 2354, 'repli : 27 px/s, doublés par la taille du texte');
assert.strictEqual(enregistres.length, 1, 'le repli ne change pas le choix enregistré');
// Durée de nouveau connue, puis arrêt à la fin.
sheet.dataset.duration = '90';
winHandlers['play-song-change'].forEach(fn => fn());
assert.strictEqual(els['scroll-mode-name'].textContent, 'Durée');
sheet.scrollTop = 4480; frame(11100); frame(11300); frame(12300);
assert.strictEqual(els['scroll-btn']._attrs['aria-pressed'], 'false', 'arrêt à la dernière ligne');

console.log('défilement manuel resynchronisé : glisser, inertie, molette, saut, reprise sans retour arrière');
