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
    _handlers: {}, _classes: new Set(), _attrs: {}, _styleProps: {},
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

const ids = ['sheet', 'play-controls', 'scroll-btn', 'float-pause', 'scroll-speed',
  'speed-label', 'fs-btn', 'reduce-btn', 'speed-down', 'speed-up',
  'metro-btn', 'metro-tempo', 'metro-dots', 'tempo-down', 'tempo-up'];
const els = {};
ids.forEach(id => { els[id] = makeEl(id); });
els['metro-dots'].children = [makeEl('d1'), makeEl('d2'), makeEl('d3'), makeEl('d4')];
const sheet = els['sheet'];

const docHandlers = {}, winHandlers = {};
const sandbox = {
  console,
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

console.log('défilement manuel resynchronisé : glisser, inertie, molette, saut, reprise sans retour arrière');
