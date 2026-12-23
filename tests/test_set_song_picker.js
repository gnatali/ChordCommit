'use strict';
const assert = require('node:assert/strict');
const { normalizeText, filterSongs } = require('../public/assets/set-song-picker.js');

const items = [
  { value: '1', label: 'Vénus — Shocking Blue' },
  { value: '2', label: 'C’est la Vie — Chuck Berry' },
  { value: '3', label: 'Œuvre commune — Gérard' },
  { value: '4', label: 'Brown Eyed Girl — Van Morrison' },
].map((item) => ({ ...item, search: normalizeText(item.label) }));

assert.equal(normalizeText('  VÉNUS  Œuvre '), 'venus oeuvre');
assert.deepEqual(filterSongs(items, 'venus').map((x) => x.value), ['1'], 'accent ignoré');
assert.deepEqual(filterSongs(items, 'CHUCK').map((x) => x.value), ['2'], 'auteur, casse ignorée');
assert.deepEqual(filterSongs(items, 'oeuvre gerard').map((x) => x.value), ['3'], 'plusieurs mots titre + auteur');
assert.deepEqual(filterSongs(items, 'brown morrison').map((x) => x.value), ['4'], 'contient titre et auteur');
assert.deepEqual(filterSongs(items, 'introuvable'), [], 'aucun résultat');
assert.equal(filterSongs(items, '').length, 4, 'saisie vide = tout proposer');

console.log('Recherche morceau set : tout est vert');
