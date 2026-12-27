/* Recherche par complétion pour ajouter un morceau à un set (v56).
   Amélioration progressive : sans JavaScript, la liste déroulante
   d'origine reste utilisable. Avec JavaScript, un champ de saisie
   filtre en direct les partitions proposées (titre et auteur,
   insensible à la casse et aux accents) ; l'ajout n'est possible
   qu'après sélection explicite d'un résultat. */
(function (global) {
  'use strict';

  function normalizeText(value) {
    return String(value || '')
      .replace(/œ/g, 'oe').replace(/Œ/g, 'OE')
      .replace(/æ/g, 'ae').replace(/Æ/g, 'AE')
      .replace(/ß/g, 'ss')
      .normalize('NFD')
      .replace(/[\u0300-\u036f]/g, '')
      .toLowerCase()
      .replace(/\s+/g, ' ')
      .trim();
  }

  function filterSongs(items, query) {
    var words = normalizeText(query).split(' ').filter(Boolean);
    if (!words.length) return items.slice();
    return items.filter(function (item) {
      var haystack = item.search || normalizeText(item.label);
      return words.every(function (word) { return haystack.indexOf(word) !== -1; });
    });
  }

  function initPicker(form) {
    var select = form.querySelector('select[name="song_uuid"]');
    var submit = form.querySelector('button[type="submit"], button:not([type])');
    if (!select || !submit || form.dataset.songPickerReady) return;
    form.dataset.songPickerReady = '1';

    var items = Array.prototype.map.call(select.options, function (option) {
      return {
        value: option.value,
        label: option.textContent.trim(),
        search: normalizeText(option.textContent)
      };
    }).filter(function (item) { return item.value; });

    // Aucune sélection implicite en mode recherche : l'option vide
    // n'existe qu'avec JavaScript, le repli sans JS garde la liste.
    var empty = document.createElement('option');
    empty.value = '';
    empty.textContent = '';
    select.insertBefore(empty, select.firstChild);
    select.value = '';

    var wrap = document.createElement('span');
    wrap.className = 'song-picker';
    select.parentNode.insertBefore(wrap, select);
    wrap.appendChild(select);
    select.className += ' song-picker-native';
    select.setAttribute('aria-hidden', 'true');
    select.tabIndex = -1;

    var input = document.createElement('input');
    input.type = 'search';
    input.className = 'song-picker-input';
    input.placeholder = T('Rechercher un titre ou un auteur…');
    input.autocomplete = 'off';
    input.setAttribute('role', 'combobox');
    input.setAttribute('aria-autocomplete', 'list');
    input.setAttribute('aria-expanded', 'false');
    input.setAttribute('aria-controls', 'song-picker-results');
    input.setAttribute('aria-label', T('Morceau — rechercher un titre ou un auteur'));
    wrap.insertBefore(input, select);

    var results = document.createElement('div');
    results.className = 'song-picker-results';
    results.id = 'song-picker-results';
    results.setAttribute('role', 'listbox');
    results.hidden = true;
    wrap.appendChild(results);

    var status = document.createElement('span');
    status.className = 'song-picker-status';
    status.setAttribute('aria-live', 'polite');
    wrap.appendChild(status);

    var matches = items.slice();
    var active = -1;
    var selected = null;

    function setSubmit() {
      submit.disabled = !selected;
    }

    function close() {
      results.hidden = true;
      input.setAttribute('aria-expanded', 'false');
      input.removeAttribute('aria-activedescendant');
      active = -1;
    }

    function markActive() {
      Array.prototype.forEach.call(results.children, function (child, index) {
        var on = index === active;
        child.classList.toggle('active', on);
        child.setAttribute('aria-selected', on ? 'true' : 'false');
        if (on) {
          input.setAttribute('aria-activedescendant', child.id);
          child.scrollIntoView({ block: 'nearest' });
        }
      });
      if (active < 0) input.removeAttribute('aria-activedescendant');
    }

    function choose(item) {
      selected = item;
      select.value = item.value;
      input.value = item.label;
      status.textContent = T('Sélectionné : %s', item.label);
      setSubmit();
      close();
    }

    function render() {
      matches = filterSongs(items, input.value);
      results.innerHTML = '';
      if (!matches.length) {
        var none = document.createElement('div');
        none.className = 'song-picker-none';
        none.textContent = T('Aucun morceau ne contient « %s ».', input.value.trim());
        results.appendChild(none);
        status.textContent = T('Aucun résultat. Modifiez la recherche.');
        active = -1;
      } else {
        matches.forEach(function (item, index) {
          var row = document.createElement('div');
          row.className = 'song-picker-option';
          row.id = 'song-picker-option-' + index;
          row.setAttribute('role', 'option');
          row.setAttribute('aria-selected', 'false');
          row.textContent = item.label;
          row.addEventListener('mousedown', function (event) {
            event.preventDefault();
            choose(item);
          });
          row.addEventListener('mousemove', function () {
            if (active !== index) { active = index; markActive(); }
          });
          results.appendChild(row);
        });
        status.textContent = matches.length + ' ' + (matches.length > 1 ? T('morceaux proposés.') : T('morceau proposé.'));
        active = 0;
        markActive();
      }
      results.hidden = false;
      input.setAttribute('aria-expanded', 'true');
    }

    input.addEventListener('input', function () {
      selected = null;
      select.value = '';
      setSubmit();
      render();
    });
    input.addEventListener('focus', function () {
      if (selected) input.select();
      render();
    });
    input.addEventListener('keydown', function (event) {
      if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
        event.preventDefault();
        if (results.hidden) { render(); return; }
        if (!matches.length) return;
        active = event.key === 'ArrowDown'
          ? Math.min(matches.length - 1, active + 1)
          : Math.max(0, active - 1);
        markActive();
      } else if (event.key === 'Enter' && !results.hidden) {
        event.preventDefault();
        if (active >= 0 && matches[active]) choose(matches[active]);
      } else if (event.key === 'Escape') {
        event.preventDefault();
        if (selected) input.value = selected.label;
        close();
      } else if (event.key === 'Tab') {
        close();
      }
    });
    input.addEventListener('blur', function () {
      window.setTimeout(function () {
        close();
        if (!selected && input.value.trim()) {
          var exact = items.filter(function (item) {
            return normalizeText(item.label) === normalizeText(input.value);
          });
          if (exact.length === 1) choose(exact[0]);
          else status.textContent = T('Choisissez un morceau dans la liste pour pouvoir l’ajouter.');
        }
      }, 120);
    });
    document.addEventListener('click', function (event) {
      if (!wrap.contains(event.target)) close();
    });
    form.addEventListener('submit', function (event) {
      if (!selected || !select.value) {
        event.preventDefault();
        status.textContent = T('Choisissez un morceau dans la liste pour pouvoir l’ajouter.');
        input.focus();
        render();
      }
    });

    setSubmit();
    // Après un ajout, la page revient ici : prêt pour le morceau suivant.
    // Pas avant la fin du chargement : le navigateur, en allant à l'ancre,
    // retire le focus.
    if (global.location.hash === '#ajouter') {
      global.addEventListener('load', function () {
        global.setTimeout(function () { input.focus(); }, 0);
      });
    }
  }

  function initAll() {
    document.querySelectorAll('form.set-add-song-form').forEach(initPicker);
  }

  if (typeof module !== 'undefined' && module.exports) {
    module.exports = { normalizeText: normalizeText, filterSongs: filterSongs };
  }
  global.SetSongPicker = { normalizeText: normalizeText, filterSongs: filterSongs, initAll: initAll };
  if (typeof document !== 'undefined') {
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', initAll);
    else initAll();
  }
})(typeof window !== 'undefined' ? window : globalThis);
