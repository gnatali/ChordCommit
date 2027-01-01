// Mode Jouer, aligné sur l'espace Muse : barre compacte en pictogrammes,
// défilement fractionnaire (9 à 90 px/s, vitesses 1/10 à 10/10, ou selon la
// durée du morceau), métronome
// sur une ligne (1er temps accentué, 4 points). Plein écran : API native
// du navigateur (site ouvert dans Chrome, masque la barre d'adresse) avec
// repli automatique sur la surcouche interne si elle est refusée/absente.
// Wake Lock écran pour empêcher la mise en veille dès l'ouverture. Ni
// défilement ni métronome ne démarrent sans action.
(function () {
  var sheet = document.getElementById('sheet');
  var sheetText = document.getElementById('sheet-text');
  var controls = document.getElementById('play-controls');
  var scrollBtn = document.getElementById('scroll-btn');
  var floatPause = document.getElementById('float-pause');
  var speedInput = document.getElementById('scroll-speed');
  var speedLabel = document.getElementById('speed-label');
  var reduceBtn = document.getElementById('reduce-btn');
  var scrolling = false, raf = null, last = null, pos = 0;
  // Défilement manuel pendant l'auto : pendant le geste (et l'inertie qui
  // suit), l'avance automatique est suspendue et l'accumulateur suit la
  // position réelle ; la reprise part de là où l'utilisateur a lâché,
  // sans saut arrière. lastWritten = dernière position imposée par l'auto,
  // pour repérer les déplacements venus d'ailleurs (molette, barre de
  // défilement, clavier, inertie tactile).
  var manualHold = false, manualUntil = 0, lastWritten = null;
  var immersive = false, controlsShown = true, nativeFs = false;
  var wakeLock = null, wakeLockPending = false;
  var floatSet = document.getElementById('float-set'); // absent hors d'un set

  function speed() { return Math.min(10, Math.max(1, parseInt(speedInput.value, 10) || 3)); }
  function showSpeed() {
    var v = speed();
    speedLabel.textContent = v + '/10';
    // Remplissage normalisé : 1/10 = piste vide, 10/10 = piste pleine.
    speedInput.style.setProperty('--speed-fill', ((v - 1) / 9 * 100).toFixed(3) + '%');
  }
  function setSpeed(v) { speedInput.value = Math.min(10, Math.max(1, v)); showSpeed(); }
  speedInput.addEventListener('input', showSpeed);
  document.getElementById('speed-down').addEventListener('click', function () { setSpeed(speed() - 1); });
  document.getElementById('speed-up').addEventListener('click', function () { setSpeed(speed() + 1); });
  showSpeed();

  // Mode de défilement choisi par le membre : à vitesse réglable, ou selon la
  // durée du morceau. Sans durée renseignée, la vitesse sert de repli et le
  // choix du membre ne change pas.
  var modeBtn = document.getElementById('scroll-mode');
  var positionInput = document.getElementById('scroll-position');
  var elapsedLabel = document.getElementById('scroll-elapsed');
  var durationLabel = document.getElementById('duration-label');
  var modeName = document.getElementById('scroll-mode-name');
  var modeSetting = window.playSetting('play-scroll-mode', 'mode', modeBtn.dataset.mode,
    function (v) { return v === 'speed' || v === 'duration'; });
  var mode = modeSetting.get();
  function duration() { return parseInt(sheet.dataset.duration, 10) || 0; }
  function timed() { return mode === 'duration' && duration() > 0; }
  function scrollRange() { return Math.max(1, sheet.scrollHeight - sheet.clientHeight); }
  function clock(s) { return Math.floor(s / 60) + ':' + ('0' + s % 60).slice(-2); }
  // En pixels par seconde. Selon la durée : la première ligne quitte le milieu
  // à 0:00, la dernière y arrive à la fin, quelle que soit la taille du texte.
  function rate() {
    return timed() ? scrollRange() / duration() : speed() * 9 * (window.playScrollFactor || 1);
  }
  function showPosition() {
    if (!timed()) return;
    var part = Math.min(1, sheet.scrollTop / scrollRange());
    var s = scrollRange() - sheet.scrollTop < 1 ? duration() : Math.floor(part * duration());
    if (elapsedLabel.textContent !== clock(s)) {
      elapsedLabel.textContent = clock(s);
      positionInput.setAttribute('aria-valuetext', clock(s) + ' sur ' + clock(duration()));
    }
    positionInput.value = s;
    positionInput.style.setProperty('--speed-fill', (part * 100).toFixed(2) + '%');
  }
  function showMode() {
    controls.classList.toggle('scroll-timed', timed());
    positionInput.max = duration();
    var missing = mode === 'duration' && !timed();
    modeName.textContent = timed() ? T('Durée') : missing ? T('Sans durée') : T('Vitesse');
    speedLabel.hidden = timed();
    durationLabel.hidden = !timed();
    durationLabel.textContent = clock(duration());
    modeBtn.title = missing ? T('Durée non renseignée : défilement à vitesse réglable')
      : timed() ? T('Passer à la vitesse réglable') : T('Passer au défilement selon la durée');
    modeBtn.setAttribute('aria-label', T('Mode de défilement :') + ' ' + (missing ? T('durée, non renseignée pour ce morceau')
      : timed() ? T('durée du morceau, %s', clock(duration())) : T('vitesse réglable')));
    elapsedLabel.textContent = '';
    showPosition();
  }
  modeBtn.addEventListener('click', function () {
    mode = mode === 'duration' ? 'speed' : 'duration';
    modeSetting.set(mode);
    showMode();
  });
  positionInput.addEventListener('input', function () {
    sheet.scrollTop = positionInput.value / duration() * scrollRange();
    if (scrolling) syncManual();
    showPosition();
  });
  sheet.addEventListener('scroll', showPosition, { passive: true });
  window.addEventListener('resize', showPosition);
  window.addEventListener('play-song-change', showMode);
  showMode();

  function refreshFloat() {
    // Jouer/pause et réduire : toujours présents en plein écran.
    floatPause.classList.toggle('on', immersive);
    // Au-dessus de la barre, dont la hauteur dépend de l'écran et du set.
    floatPause.style.bottom = immersive && controlsShown ? (controls.offsetHeight + 12) + 'px' : '';
    reduceBtn.classList.toggle('on', immersive);
    if (floatSet) {
      floatSet.classList.toggle('on', immersive);
      document.getElementById('play-status').style.bottom = immersive && !controlsShown ? '' : (controls.offsetHeight + 12) + 'px';
      floatSet.style.bottom = immersive && controlsShown ? (controls.offsetHeight + 78) + 'px' : '';
    }
  }
  function refreshScrollBtns() {
    [scrollBtn, floatPause].forEach(function (b) {
      b.textContent = scrolling ? '⏸' : '▶';
      b.setAttribute('aria-pressed', scrolling ? 'true' : 'false');
      b.setAttribute('aria-label', scrolling ? T('Pause du défilement') : T('Faire défiler tout seul'));
      b.title = scrolling ? T('Pause du défilement') : T('Faire défiler tout seul');
    });
  }
  // Chrome arrondit scrollTop au pixel : seul, il avance le texte par à-coups
  // d'un pixel, toutes les 2 ou 3 images, et le texte semble trembler. Le reste,
  // moins d'un pixel, est donc rendu en décalant le texte lui-même.
  function scrollToExact(p) {
    sheet.scrollTop = p;
    sheetText.style.transform = 'translateY(' + (sheet.scrollTop - p).toFixed(3) + 'px)';
  }
  function syncManual() {
    sheetText.style.transform = '';
    pos = sheet.scrollTop;
    lastWritten = pos;
    last = null;
  }
  function step(ts) {
    if (!scrolling) return;
    // Geste manuel en cours ou inertie : ne rien imposer, suivre la
    // position réelle. La reprise repartira de cette position.
    if (manualHold || ts < manualUntil) {
      syncManual();
      raf = requestAnimationFrame(step);
      return;
    }
    // Déplacement extérieur non signalé par un geste (barre de
    // défilement, clavier, saut) : l'adopter au lieu de l'écraser.
    // Tolérance 2 px : le navigateur arrondit les positions fractionnaires.
    if (lastWritten !== null && Math.abs(sheet.scrollTop - lastWritten) > 2) {
      syncManual();
      manualUntil = ts + 120;
      raf = requestAnimationFrame(step);
      return;
    }
    if (last !== null) {
      pos += rate() * (ts - last) / 1000; // fractionnaire, aucun arrondi par image
      lastWritten = pos;
      scrollToExact(pos);
      if (pos >= sheet.scrollHeight - sheet.clientHeight) { stopScroll(); return; }
    }
    last = ts;
    raf = requestAnimationFrame(step);
  }
  function startScroll() {
    scrolling = true; last = null; pos = sheet.scrollTop; lastWritten = pos;
    manualHold = false; manualUntil = 0;
    sheet.classList.add('auto-scroll');
    refreshScrollBtns(); refreshFloat();
    raf = requestAnimationFrame(step);
  }
  function stopScroll() {
    scrolling = false; manualHold = false; manualUntil = 0;
    if (raf) cancelAnimationFrame(raf);
    sheet.classList.remove('auto-scroll');
    sheetText.style.transform = ''; // à l'arrêt, texte net, calé sur les pixels
    refreshScrollBtns(); refreshFloat();
  }
  // La barre change de hauteur avec le réglage du texte ou la rotation.
  if (window.ResizeObserver) new ResizeObserver(refreshFloat).observe(controls);
  refreshScrollBtns();
  scrollBtn.addEventListener('click', function () { scrolling ? stopScroll() : startScroll(); });
  floatPause.addEventListener('click', function () { scrolling ? stopScroll() : startScroll(); });
  // Défilement manuel pendant l'auto : suspendre l'avance pendant le
  // geste, resynchroniser sur la position réelle, reprendre après
  // l'inertie depuis la nouvelle position.
  sheet.addEventListener('touchstart', function () {
    if (scrolling) { manualHold = true; syncManual(); }
  }, { passive: true });
  sheet.addEventListener('touchmove', function () {
    if (scrolling) { manualHold = true; syncManual(); }
  }, { passive: true });
  sheet.addEventListener('pointerdown', function () {
    if (scrolling) { manualHold = true; syncManual(); }
  });
  window.addEventListener('pointerup', function (e) {
    if (scrolling && manualHold && e.pointerType !== 'touch') {
      manualHold = false; syncManual();
      manualUntil = performance.now() + 250; // laisser l'inertie se poser
    }
  });
  window.addEventListener('pointercancel', function (e) {
    if (scrolling && manualHold && e.pointerType !== 'touch') {
      manualHold = false; syncManual();
      manualUntil = performance.now() + 250;
    }
  });
  sheet.addEventListener('wheel', function () {
    if (scrolling) { manualUntil = performance.now() + 250; last = null; }
  }, { passive: true });
  // Inertie tactile et déplacements extérieurs : tout écart net avec la
  // dernière position imposée par l'auto est un geste de l'utilisateur.
  sheet.addEventListener('scroll', function () {
    if (scrolling && lastWritten !== null
        && Math.abs(sheet.scrollTop - lastWritten) > 2) {
      syncManual();
      manualUntil = performance.now() + 180;
    }
  }, { passive: true });
  document.addEventListener('visibilitychange', function () {
    last = null;
    // Le navigateur relâche le Wake Lock quand l'onglet passe en
    // arrière-plan : le reprendre au retour visible.
    if (document.visibilityState === 'visible') acquireWakeLock();
  });

  // Métronome : une ligne, indépendant du défilement, arrêté à la fermeture
  // (la page se ferme, le timer meurt avec elle).
  var metroBtn = document.getElementById('metro-btn');
  var tempoInput = document.getElementById('metro-tempo');
  var tempoRange = document.getElementById('metro-range');
  var metroGroup = document.getElementById('metro');
  var metroOpen = document.getElementById('metro-open');
  var metroWord = document.getElementById('metro-word');
  var openTempo = document.getElementById('metro-open-tempo');
  var sizeOpen = document.getElementById('text-size-btn');
  var dots = document.getElementById('metro-dots');
  var audio = null, timer = null, beat = 0;
  function tempo() { return Math.min(240, Math.max(30, parseInt(tempoInput.value, 10) || 80)); }
  function showTempo() {
    var v = tempo();
    openTempo.textContent = v;
    metroOpen.setAttribute('aria-label', T('Métronome, %s bpm', v) + (timer ? T(', en marche') : ''));
    metroOpen.classList.toggle('running', !!timer);
    metroWord.textContent = timer ? T('Arrêter') : T('Lancer');
    tempoRange.value = v;
    tempoRange.style.setProperty('--speed-fill', ((v - 30) / 210 * 100).toFixed(3) + '%');
  }
  // Sur téléphone, une seule rangée ouverte à la fois : tempo ou taille du
  // texte (play-text-size.js, chargé avant, a déjà basculé la sienne).
  function sizeIsOpen() { return sizeOpen.getAttribute('aria-expanded') === 'true'; }
  metroOpen.addEventListener('click', function () {
    var open = metroGroup.classList.toggle('open');
    metroOpen.setAttribute('aria-expanded', open ? 'true' : 'false');
    if (open && sizeIsOpen()) sizeOpen.click();
  });
  sizeOpen.addEventListener('click', function () {
    if (sizeIsOpen() && metroGroup.classList.contains('open')) metroOpen.click();
  });
  function click(accent) {
    var osc = audio.createOscillator(), gain = audio.createGain();
    osc.frequency.value = accent ? 1568 : 1046;
    gain.gain.setValueAtTime(0.5, audio.currentTime);
    gain.gain.exponentialRampToValueAtTime(0.001, audio.currentTime + 0.07);
    osc.connect(gain).connect(audio.destination);
    osc.start(); osc.stop(audio.currentTime + 0.08);
  }
  function tick() {
    click(beat === 0);
    Array.prototype.forEach.call(dots.children, function (d, i) {
      d.className = i === beat ? ('lit' + (beat === 0 ? ' first' : '')) : '';
    });
    beat = (beat + 1) % 4;
  }
  function startMetro() {
    if (!audio) audio = new (window.AudioContext || window.webkitAudioContext)();
    if (audio.resume) audio.resume();
    beat = 0; dots.classList.add('on'); tick();
    timer = setInterval(tick, 60000 / tempo());
    metroBtn.classList.add('active');
    metroBtn.setAttribute('aria-pressed', 'true');
    metroBtn.setAttribute('aria-label', T('Arrêter le métronome'));
    showTempo();
  }
  function stopMetro() {
    clearInterval(timer); timer = null;
    dots.classList.remove('on');
    metroBtn.classList.remove('active');
    metroBtn.setAttribute('aria-pressed', 'false');
    metroBtn.setAttribute('aria-label', T('Lancer le métronome'));
    showTempo();
  }
  metroBtn.addEventListener('click', function () { timer ? stopMetro() : startMetro(); });
  function setTempo(v) {
    tempoInput.value = Math.min(240, Math.max(30, v));
    if (timer) { stopMetro(); startMetro(); }
    showTempo();
  }
  // Pendant le glissement, seul l'affichage suit ; le battement repart au lâcher.
  tempoRange.addEventListener('input', function () { tempoInput.value = tempoRange.value; showTempo(); });
  tempoRange.addEventListener('change', function () { setTempo(tempo()); });
  window.addEventListener('play-song-change', showTempo);
  showTempo();
  tempoInput.addEventListener('change', function () { setTempo(tempo()); });
  document.getElementById('tempo-down').addEventListener('click', function () { setTempo(tempo() - 1); });
  document.getElementById('tempo-up').addEventListener('click', function () { setTempo(tempo() + 1); });

  // Plein écran : vrai fullscreen natif si le navigateur l'accorde (barre
  // d'adresse masquée), sinon surcouche interne plein viewport. Dans les
  // deux cas partition seule pleine hauteur, contrôles masqués. Avec une
  // demi-hauteur vide avant la partition (style.css), scrollTop désigne la
  // ligne au milieu : le garder tel quel la laisse au milieu.
  function applyLayout() {
    var scrollBefore = sheet.scrollTop;
    document.body.classList.toggle('play-immersive', immersive);
    controls.classList.toggle('play-overlay', immersive);
    controls.classList.toggle('play-hidden', immersive && !controlsShown);
    sheet.scrollTop = scrollBefore;
    if (scrolling) syncManual();
    refreshFloat();
  }
  function showControls(show) { controlsShown = show; applyLayout(); }
  // Wake Lock écran : pas de mise en veille tant que le mode Jouer est
  // affiché, en plein écran ou non. API absente ou refusée (économie
  // d'énergie, par exemple) : silencieux, nouvel essai au toucher suivant.
  function acquireWakeLock() {
    if (wakeLock || wakeLockPending) return;
    if (!('wakeLock' in navigator) || document.visibilityState !== 'visible') return;
    wakeLockPending = true;
    try {
      navigator.wakeLock.request('screen').then(function (lock) {
        wakeLockPending = false;
        wakeLock = lock;
        lock.addEventListener('release', function () {
          if (wakeLock === lock) wakeLock = null;
        });
      }).catch(function (e) {
        wakeLockPending = false;
        if (window.console) console.log('Wake Lock refusé :', e && e.name);
      });
    } catch (e) {
      wakeLockPending = false;
      if (window.console) console.log('Wake Lock indisponible :', e && e.name);
    }
  }
  function releaseWakeLock() {
    var lock = wakeLock;
    wakeLock = null;
    if (lock && lock.release) lock.release().catch(function () {});
  }
  acquireWakeLock();
  document.addEventListener('pointerup', acquireWakeLock);
  // Retour sur la page gardée en mémoire par le navigateur (bouton Précédent).
  window.addEventListener('pageshow', acquireWakeLock);

  function enterImmersive() {
    immersive = true; controlsShown = false; applyLayout();
    // Vrai plein écran par-dessus la surcouche interne : si l'API est
    // absente ou refusée, la surcouche reste, rien ne casse.
    var el = document.documentElement;
    var req = el.requestFullscreen || el.webkitRequestFullscreen;
    if (!req) return;
    try {
      var r = req.call(el, { navigationUI: 'hide' });
      if (r && r.catch) r.catch(function () {
        // Certains navigateurs refusent l'option : réessayer sans.
        try { var r2 = req.call(el); if (r2 && r2.catch) r2.catch(function () {}); }
        catch (e) { /* repli interne */ }
      });
    } catch (e) {
      try { var r3 = req.call(el); if (r3 && r3.catch) r3.catch(function () {}); }
      catch (e2) { /* repli interne */ }
    }
  }
  function exitImmersive() {
    immersive = false; controlsShown = true; applyLayout();
    if (document.fullscreenElement || document.webkitFullscreenElement) {
      var exit = document.exitFullscreen || document.webkitExitFullscreen;
      if (exit) { var r = exit.call(document); if (r && r.catch) r.catch(function () {}); }
    }
  }
  // Dans l'en-tête, remplacé à chaque morceau du set : écouter la page entière.
  document.addEventListener('click', function (e) {
    if (e.target.closest('#fs-btn')) enterImmersive();
  });
  reduceBtn.addEventListener('click', exitImmersive);

  // Liste du set, absente quand le morceau est ouvert depuis sa fiche.
  // Le défilement et le métronome continuent dessous. Rebranchée à chaque
  // morceau ouvert sans recharger la page.
  function bindSetList() {
    var setListBtn = document.getElementById('set-list-btn');
    var setList = document.getElementById('set-list');
    if (!setListBtn || !setList) return;
    setListBtn.addEventListener('click', function () {
      setList.showModal();
      var current = setList.querySelector('[aria-current]');
      if (current) { current.scrollIntoView({ block: 'center' }); current.focus({ preventScroll: true }); }
    });
    document.getElementById('set-list-close').addEventListener('click', function () { setList.close(); });
    // Toucher à côté de la liste la ferme.
    setList.addEventListener('click', function (e) { if (e.target === setList) setList.close(); });
  }
  bindSetList();

  // Autre morceau du set en plein écran : le navigateur quitte le plein écran
  // dès qu'on change de page. La page du morceau est donc lue en arrière-plan
  // (le service worker sert la copie hors-ligne au besoin) et son contenu
  // remplace celui de la page en cours.
  if (floatSet) (function () {
    var prevBtn = document.getElementById('float-prev');
    var nextBtn = document.getElementById('float-next');
    var status = document.getElementById('play-status');
    var loading = false, statusTimer = null;

    // Les liens de la barre du set font foi, y compris sur une page gardée
    // hors-ligne par une version antérieure.
    function link(btn) {
      return document.querySelector(btn === prevBtn ? '.play-set a.play-icon-btn' : '.play-set a.play-next');
    }
    function refreshNav() {
      prevBtn.disabled = !link(prevBtn);
      nextBtn.disabled = !link(nextBtn);
    }
    function say(text) {
      status.textContent = text;
      clearTimeout(statusTimer);
      statusTimer = setTimeout(function () { status.textContent = ''; }, 3000);
    }
    function swap(page, url) {
      var parts = ['.play-head', '#sheet', '#metro-tempo', '.play-set', '#set-list'];
      var from = parts.map(function (p) { return page.querySelector(p); });
      if (from.indexOf(null) !== -1) throw new Error('page inattendue');
      stopScroll();
      if (timer) stopMetro();
      var to = parts.map(function (p) { return document.querySelector(p); });
      // Entre l'en-tête et la partition : annotations et accords, facultatifs.
      while (to[0].nextElementSibling !== sheet) to[0].nextElementSibling.remove();
      while (from[0].nextElementSibling !== from[1]) sheet.before(from[0].nextElementSibling);
      // Page gardée hors-ligne avant que ce bouton passe dans l'en-tête.
      if (!from[0].querySelector('#fs-btn')) {
        from[0].lastElementChild.before(document.getElementById('fs-btn'));
      }
      to[0].replaceWith(from[0]);
      // Page gardée hors-ligne avant #sheet-text : ses lignes sont directement dans #sheet.
      sheetText.replaceChildren.apply(sheetText, Array.from((page.getElementById('sheet-text') || from[1]).childNodes));
      sheet.dataset.duration = from[1].dataset.duration || '';
      sheet.scrollTop = 0;
      tempoInput.value = from[2].value;
      to[3].replaceWith(from[3]);
      if (to[4].open) to[4].close();
      to[4].replaceWith(from[4]);
      document.title = page.title;
      // Recharger ou quitter le plein écran laisse sur le bon morceau.
      history.replaceState(null, '', url);
      bindSetList();
      refreshNav();
      refreshFloat();
      window.dispatchEvent(new Event('play-song-change')); // showMode, showTempo, play-text-size.js, play-annotate.js
      say(document.getElementById('set-list-btn').textContent.replace('☰', '').trim()
        + ' · ' + document.querySelector('.play-title strong').textContent);
    }
    function open(url) {
      if (loading) return;
      loading = true;
      floatSet.setAttribute('aria-busy', 'true');
      var abort = new AbortController();
      var timeout = setTimeout(function () { abort.abort(); }, 15000);
      fetch(url, { credentials: 'same-origin', signal: abort.signal }).then(function (res) {
        if (res.redirected) throw new Error('session');
        if (!res.ok) throw new Error('réponse ' + res.status);
        return res.text();
      }).then(function (html) {
        swap(new DOMParser().parseFromString(html, 'text/html'), url);
      }).catch(function (e) {
        // Rester sur le morceau en cours, toujours en plein écran.
        if (window.console) console.log('Morceau non ouvert :', e && e.message);
        var setList = document.getElementById('set-list');
        if (setList.open) setList.close();
        say(e && e.message === 'session' ? T('Session expirée : reconnectez-vous.')
          : T('Morceau non ouvert : vérifiez le réseau.'));
      }).then(function () {
        clearTimeout(timeout);
        loading = false;
        floatSet.removeAttribute('aria-busy');
      });
    }
    [prevBtn, nextBtn].forEach(function (b) {
      b.addEventListener('click', function () { var a = link(b); if (a) open(a.href); });
    });
    // Mêmes liens dans la barre et dans la liste du set.
    document.addEventListener('click', function (e) {
      // En répétition aussi, pour y rester au morceau suivant (play-annotate.js).
      if (!(immersive || document.body.classList.contains('rehearse')) || e.ctrlKey || e.metaKey || e.shiftKey || e.altKey) return;
      var a = e.target.closest('.play-set a, #set-list li a');
      if (!a) return;
      e.preventDefault();
      open(a.href);
    });
    refreshNav();
  })();

  // Sortie par Échap / geste système : synchroniser l'état interne.
  function onFsChange() {
    var active = !!(document.fullscreenElement || document.webkitFullscreenElement);
    if (active) { nativeFs = true; applyLayout(); }
    else if (nativeFs) {
      nativeFs = false;
      if (immersive) {
        immersive = false; controlsShown = true; applyLayout();
      }
    }
  }
  document.addEventListener('fullscreenchange', onFsChange);
  document.addEventListener('webkitfullscreenchange', onFsChange);
  // Fermeture du mode Jouer (navigation, onglet fermé) : relâcher aussi.
  window.addEventListener('pagehide', releaseWakeLock);
  // Toucher la partition en plein écran : réafficher / masquer les contrôles.
  // Distinguer le toucher bref du défilement manuel au doigt.
  var touchStart = null;
  sheet.addEventListener('touchstart', function (e) {
    var t = e.changedTouches[0];
    touchStart = { x: t.clientX, y: t.clientY, time: Date.now() };
  }, { passive: true });
  sheet.addEventListener('touchend', function (e) {
    var start = touchStart;
    touchStart = null;
    var moved = 0;
    if (start) {
      var t = e.changedTouches[0];
      moved = Math.abs(t.clientX - start.x) + Math.abs(t.clientY - start.y);
    }
    if (scrolling) {
      // Fin du geste : reprendre depuis la position réelle, après
      // l'inertie si le doigt a vraiment déplacé la partition. Un
      // toucher bref ne retarde pas la reprise.
      manualHold = false; syncManual();
      if (moved >= 12) manualUntil = performance.now() + 250;
    }
    if (!immersive || !start) return;
    if (moved < 12 && Date.now() - start.time < 400) showControls(!controlsShown);
  }, { passive: true });
  sheet.addEventListener('touchcancel', function () {
    touchStart = null;
    if (scrolling) {
      manualHold = false; syncManual();
      manualUntil = performance.now() + 250;
    }
  }, { passive: true });
  sheet.addEventListener('click', function () {
    // Souris (desktop) : même bascule, sans gêner la sélection de texte.
    if (immersive && !window.matchMedia('(pointer: coarse)').matches
        && String(window.getSelection()) === '') showControls(!controlsShown);
  });
})();
