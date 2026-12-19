/* ============================================================
   Grizzly — hero-visualizer.js
   Equalizzatore di sfondo nella testata della scheda disco, in due
   versioni scelte dal menu ⋮ della testata (voce "Equalizzatore"):
   - Barre: le barre dell'icona "in riproduzione" (larghe 3 px,
     arrotondate in cima, color --eq-color nel tema scuro e oro
     scuro nel tema chiaro);
   - Righello: tacche sottili come il righello dei minuti dello
     sticky player, con la punta ambra sui picchi.
   Entrambe poggiano sul fondo della copertina dietro il blocco
   informazioni, senza cambiare l'impaginazione, e si muovono con
   lo spettro del brano (bassi a destra, sotto il pulsante) solo
   mentre suona una traccia di questo disco.

   Di default è spento; la scelta resta salvata nel browser
   (localStorage) finché l'utente non la cambia. Da spento il
   modulo non crea l'AudioContext e non tocca l'audio.

   Regole di sicurezza (il player non deve mai risentirne):
   - solo desktop (mouse o trackpad), mai su iPhone e iPad: là
     l'audio che passa per la Web Audio API si ferma o diventa
     muto con lo schermo bloccato o l'app in background;
   - collegamento all'audio solo con AudioContext attivo e con lo
     stream della stessa origine della pagina (con un'origine
     diversa la Web Audio API riprodurrebbe silenzio);
   - dopo il collegamento il contesto non viene mai sospeso, e a
     ogni play, ritorno sulla scheda o gesto dell'utente viene
     ripreso se il browser lo ha fermato;
   - qualsiasi errore disattiva il modulo e lascia l'audio com'è.

   Dipendenze da app.js: Player (traccia corrente) e l'evento
   'player:changed'.
   ============================================================ */
(function () {
  'use strict';

  var audio = document.getElementById('global-audio');
  var AC = window.AudioContext || window.webkitAudioContext;
  if (!audio || !AC || !window.requestAnimationFrame || !window.matchMedia) return;

  // Solo desktop. iPadOS si presenta come Mac: si riconosce dal touch.
  var isIPad = /iPad/.test(navigator.userAgent) ||
    (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
  if (isIPad || !window.matchMedia('(hover: hover) and (pointer: fine)').matches) return;

  // ----------------------------------------------------------
  // Parametri delle barre (px CSS), sulla geometria dell'icona
  // ----------------------------------------------------------
  var BAR_SLOT = 8;       // distanza tra le barre
  var BAR_WIDTH = 3;      // larghezza della barra, come nell'icona
  var BAR_RADIUS = 1;     // arrotondamento in cima, come nell'icona
  var BAR_BASE = 2;       // altezza di riposo
  var BAR_REACH = 0.62;   // quota massima della testata raggiunta dalle barre
  var ALPHA_BAR = 0.3;    // opacità delle barre (tema scuro)

  // ----------------------------------------------------------
  // Parametri del righello (px CSS)
  // ----------------------------------------------------------
  var TICK_SLOT = 7;      // distanza tra le tacche
  var MAJOR_EVERY = 5;    // una tacca marcata ogni cinque
  var MINOR_BASE = 6;     // altezza di riposo delle tacche
  var MAJOR_BASE = 10;    // altezza di riposo delle tacche marcate
  var REACH = 0.72;       // quota massima della testata raggiunta dalle tacche
  var TIP = 3;            // lunghezza della punta ambra
  var TIP_FROM = 0.55;    // livello oltre il quale la punta è ambra
  // Opacità: tacca, tacca marcata, punta ambra
  var ALPHA_MINOR = 0.16;
  var ALPHA_MAJOR = 0.26;
  var ALPHA_TIP = 0.55;

  // Tema chiaro. Sul fondo scuro un segno chiaro a bassa opacità
  // resta indietro come un riflesso; sul fondo chiaro un segno scuro
  // viene avanti come inchiostro e si sovrappone ai testi. Per questo
  // nel tema chiaro barre e tacche sono piene alla base e sfumate
  // verso l'alto: la parte bassa, libera da testi, si legge; dove ci
  // sono fatti e pillole restano appena accennate. Le barre sono oro
  // scuro; le tacche del righello hanno il colore della traccia in
  // riproduzione (--eq-color), perché il colore del testo, quasi
  // nero, le farebbe sembrare un grafico tecnico.
  var LIGHT_RGB = '200,128,0';
  var LIGHT = {
    bar: 0.6,
    minor: 0.75,
    major: 0.95,
    tip: 1,
    fade: true
  };
  // Opacità relativa alla cima dello slancio massimo (tema chiaro)
  var FADE_MID = 0.45;    // a un terzo dell'altezza
  var FADE_TOP = 0.04;    // in cima
  var look = { bar: ALPHA_BAR, minor: ALPHA_MINOR, major: ALPHA_MAJOR, tip: ALPHA_TIP, fade: false };

  // ----------------------------------------------------------
  // Parametri dell'analisi
  // ----------------------------------------------------------
  var FREQ_LO = 50;       // Hz
  var FREQ_HI = 14000;    // Hz
  // Scala in dB più ampia del default (-100/-30): un master forte
  // non porta tutte le bande al massimo.
  var DB_MIN = -90;
  var DB_MAX = -12;
  // Livello = forma dello spettro (sul picco recente) + transitori
  // (quanto la banda supera la sua media recente).
  var SHAPE_GAIN = 0.55;
  var SHAPE_CURVE = 2.4;
  var FLUX_GAIN = 4;

  var rmMq = window.matchMedia('(prefers-reduced-motion: reduce)');
  var reduced = rmMq.matches;

  // ----------------------------------------------------------
  // Scelta dell'utente: spento di default, ricordato nel browser
  // ----------------------------------------------------------
  // Valori: 'off' (default), 'bars', 'ruler'.
  var PREF_KEY = 'grz.heroEq';
  var MODES = ['off', 'bars', 'ruler'];
  function readPref() {
    var v = null;
    try { v = localStorage.getItem(PREF_KEY); } catch (e) { /* storage non disponibile */ }
    if (v === '1') return 'bars';  // valore della prima versione con una sola voce
    return MODES.indexOf(v) !== -1 ? v : 'off';
  }
  function writePref(m) {
    try { localStorage.setItem(PREF_KEY, m); } catch (e) { /* storage non disponibile */ }
  }
  var mode = readPref();
  function enabled() { return mode !== 'off'; }

  // ----------------------------------------------------------
  // Stato
  // ----------------------------------------------------------
  var ctx = null;
  var source = null;
  var analyser = null;
  var data = null;
  var disabled = false;

  var canvas = null;
  var g = null;
  var ro = null;
  var dpr = 1;
  var nb = 0;             // numero di tacche
  var bands = null;       // estremi delle bande in bin frazionari
  var raw = null;         // livello grezzo del frame per tacca
  var base = null;        // media recente del livello grezzo
  var lv = null;          // livello levigato mostrato (0..1)
  var agc = 0.35;         // riferimento del picco recente

  var active = false;
  var raf = 0;
  var last = 0;
  var idle = 0;

  var inkRgb = '255,255,255';
  var rulerRgb = '255,255,255';  // tacche del righello
  var tipRgb = '255,193,7';

  // ----------------------------------------------------------
  // Utility
  // ----------------------------------------------------------
  // Voce del menu ⋮: visibile solo qui (desktop, modulo attivo),
  // con la spunta che segue la scelta. La SPA ricrea il menu a ogni
  // pagina, quindi si riallinea a ogni sync().
  function syncMenu() {
    var items = document.querySelectorAll('.grz-eq-menu-item');
    for (var i = 0; i < items.length; i++) {
      items[i].classList.toggle('d-none', disabled);
    }
    var opts = document.querySelectorAll('[data-hero-eq]');
    for (var j = 0; j < opts.length; j++) {
      opts[j].setAttribute('aria-pressed', opts[j].getAttribute('data-hero-eq') === mode ? 'true' : 'false');
    }
  }

  function disable(err) {
    disabled = true;
    active = false;
    try { syncMenu(); } catch (e) { /* nulla da fare */ }
    if (raf) cancelAnimationFrame(raf);
    raf = 0;
    if (canvas) canvas.classList.remove('is-on');
    if (g && canvas) g.clearRect(0, 0, canvas.width, canvas.height);
    if (err && window.console) console.warn('[Grizzly] Equalizzatore disattivato:', err.message || err);
  }

  function sameOrigin(url) {
    try {
      return new URL(url, location.href).origin === location.origin;
    } catch (e) {
      return false;
    }
  }

  var scratch = document.createElement('canvas').getContext('2d');
  function toRgb(value, fallback) {
    if (!scratch || !value) return fallback;
    scratch.fillStyle = '#000';
    scratch.fillStyle = value;
    var v = String(scratch.fillStyle);
    var m = /^#([0-9a-f]{2})([0-9a-f]{2})([0-9a-f]{2})$/i.exec(v);
    if (m) return parseInt(m[1], 16) + ',' + parseInt(m[2], 16) + ',' + parseInt(m[3], 16);
    m = /rgba?\(\s*(\d+)\s*,\s*(\d+)\s*,\s*(\d+)/i.exec(v);
    if (m) return m[1] + ',' + m[2] + ',' + m[3];
    return fallback;
  }

  // Colori dal tema: tacche nel colore del testo, punta in --eq-color
  function readColors() {
    var dark = document.documentElement.getAttribute('data-bs-theme') !== 'light';
    var cs = null;
    try { cs = getComputedStyle(document.documentElement); } catch (e) { /* ripiego sotto */ }
    var ink = cs ? cs.getPropertyValue('--bs-body-color').trim() : '';
    inkRgb = toRgb(ink, dark ? '255,255,255' : '33,37,41');
    if (dark) {
      // Tema scuro: ambra dell'icona "in riproduzione" (--eq-color)
      tipRgb = toRgb(cs ? cs.getPropertyValue('--eq-color').trim() : '', '255,193,7');
      look = { bar: ALPHA_BAR, minor: ALPHA_MINOR, major: ALPHA_MAJOR, tip: ALPHA_TIP, fade: false };
      rulerRgb = inkRgb;
    } else {
      // Tema chiaro: oro scuro, leggibile sul fondo chiaro
      tipRgb = LIGHT_RGB;
      // Tacche: marrone ambrato della traccia in riproduzione
      rulerRgb = toRgb(cs ? cs.getPropertyValue('--eq-color').trim() : '', '146,64,14');
      look = LIGHT;
    }
  }

  // ----------------------------------------------------------
  // Canvas della pagina corrente (cambia a ogni navigazione SPA)
  // ----------------------------------------------------------
  // Il canvas sta nel blocco informazioni, che nella testata è
  // centrato rispetto alla copertina. Lo si estende in alto e in
  // basso fino ai bordi della testata: la base coincide con il fondo
  // della copertina e l'impaginazione non cambia.
  function fitToHero() {
    var body = canvas.parentElement;
    var inner = canvas.closest ? canvas.closest('.album-hero-inner') : null;
    if (!body || !inner) return;
    var b = body.getBoundingClientRect();
    var r = inner.getBoundingClientRect();
    var above = Math.max(0, Math.round(b.top - r.top));
    var below = Math.max(0, Math.round(r.bottom - b.bottom));
    var top = (-above) + 'px';
    var height = Math.round(b.height + above + below) + 'px';
    if (canvas.style.top !== top) canvas.style.top = top;
    if (canvas.style.height !== height) canvas.style.height = height;
  }

  function resize() {
    if (!canvas) return;
    fitToHero();
    var r = canvas.getBoundingClientRect();
    dpr = Math.min(2, window.devicePixelRatio || 1);
    var w = Math.max(1, Math.round(r.width * dpr));
    var h = Math.max(1, Math.round(r.height * dpr));
    if (canvas.width !== w) canvas.width = w;
    if (canvas.height !== h) canvas.height = h;
    var n = Math.max(12, Math.floor(r.width / (mode === 'bars' ? BAR_SLOT : TICK_SLOT)));
    if (n !== nb) {
      nb = n;
      raw = new Float32Array(nb);
      base = new Float32Array(nb);
      lv = new Float32Array(nb);
      bands = null;
    }
  }

  function findCanvas() {
    var c = document.querySelector('.grz-hero-ruler');
    if (c === canvas) return;
    if (ro) ro.disconnect();
    canvas = c;
    g = c ? c.getContext('2d') : null;
    nb = 0;
    idle = 0;
    last = 0;
    if (!c) return;
    readColors();
    resize();
    if (ro) {
      ro.observe(c);
      // La testata cambia altezza con la finestra e con i titoli lunghi
      var inner = c.closest ? c.closest('.album-hero-inner') : null;
      if (inner) ro.observe(inner);
    }
  }

  function computeBands() {
    if (!analyser || !nb) return;
    var binHz = ctx.sampleRate / analyser.fftSize;
    var lo = Math.max(1, FREQ_LO / binHz);
    var hi = Math.min(data.length - 2, FREQ_HI / binHz);
    bands = new Float32Array(nb * 2);
    for (var i = 0; i < nb; i++) {
      bands[i * 2] = lo * Math.pow(hi / lo, i / nb);
      bands[i * 2 + 1] = lo * Math.pow(hi / lo, (i + 1) / nb);
    }
  }

  // Livello grezzo (0..1) di una banda tra due bin frazionari. Le
  // bande più strette di un bin e mezzo (i bassi) si leggono per
  // interpolazione al centro, così tacche vicine non ripetono lo
  // stesso bin.
  function bandLevel(a, b) {
    if (b - a < 1.5) {
      var c = (a + b) / 2;
      var k = Math.floor(c);
      var f = c - k;
      return (data[k] * (1 - f) + data[k + 1] * f) / 255;
    }
    var m = 0;
    for (var j = Math.floor(a), e = Math.ceil(b); j < e; j++) {
      if (data[j] > m) m = data[j];
    }
    return m / 255;
  }

  // ----------------------------------------------------------
  // Web Audio
  // ----------------------------------------------------------
  function ensureContext() {
    if (!ctx) ctx = new AC();
  }

  function resumeContext() {
    if (!ctx || ctx.state === 'running' || typeof ctx.resume !== 'function') return;
    try {
      var p = ctx.resume();
      if (p && typeof p.then === 'function') {
        p.then(function () { sync(); }, function () { /* serve un gesto: riprova al prossimo */ });
      }
    } catch (e) { /* idem */ }
  }

  // Collega l'audio all'analizzatore. Non lo crea mai con il
  // contesto fermo o con uno stream di un'altra origine.
  function attach() {
    if (source) return true;
    if (!ctx || ctx.state !== 'running') return false;
    var src = audio.currentSrc || audio.src;
    if (!src || !sameOrigin(src)) return false;

    source = ctx.createMediaElementSource(audio);
    try {
      analyser = ctx.createAnalyser();
      analyser.fftSize = 2048;
      analyser.smoothingTimeConstant = 0.6;
      analyser.minDecibels = DB_MIN;
      analyser.maxDecibels = DB_MAX;
      source.connect(analyser);
      analyser.connect(ctx.destination);
      data = new Uint8Array(analyser.frequencyBinCount);
      bands = null;
    } catch (e) {
      // Da qui in poi l'audio passa comunque per il contesto:
      // si ricollega direttamente all'uscita perché non resti muto.
      try { source.connect(ctx.destination); } catch (e2) { /* nulla da fare */ }
      analyser = null;
      throw e;
    }
    return true;
  }

  // ----------------------------------------------------------
  // Quando mostrarlo: traccia del disco aperto, in riproduzione
  // ----------------------------------------------------------
  function trackOfThisAlbum() {
    if (!canvas || typeof Player === 'undefined' || typeof Player.currentTrack !== 'function') return false;
    if (typeof Player.isEnded === 'function' && Player.isEnded()) return false;
    var t = Player.currentTrack();
    if (!t) return false;
    var pageId = canvas.getAttribute('data-album-id');
    if (!pageId) return false;
    if (t.albumId != null && String(t.albumId) === pageId) return true;
    // Tracce senza albumId (es. arrivate da una playlist): si
    // riconoscono dalla tracklist della pagina.
    var al = window.__album;
    return !!(al && String(al.id) === pageId && Array.isArray(al.tracks) &&
      al.tracks.some(function (x) { return x && x.id === t.id; }));
  }

  function sync() {
    if (disabled) return;
    try {
      findCanvas();
      syncMenu();
      var want = !!(enabled() && canvas && canvas.isConnected && audio.src && !audio.paused && trackOfThisAlbum());
      if (want) {
        ensureContext();
        resumeContext();
        if (!attach()) want = false;
      }
      active = want;
      if (canvas) canvas.classList.toggle('is-on', want);
      if (want && !raf) {
        idle = 0;
        last = 0;
        raf = requestAnimationFrame(frame);
      }
    } catch (e) {
      disable(e);
    }
  }

  // ----------------------------------------------------------
  // Ciclo: fino a 60 fps, fermo quando non c'è nulla da disegnare
  // ----------------------------------------------------------
  function stopLoop() {
    if (raf) cancelAnimationFrame(raf);
    raf = 0;
    last = 0;
    idle = 0;
    if (lv) { lv.fill(0); base.fill(0); }
    if (g && canvas) g.clearRect(0, 0, canvas.width, canvas.height);
  }

  function frame(now) {
    raf = 0;
    if (disabled) return;
    try {
      if (!canvas || !canvas.isConnected || !g || !analyser || !nb) { stopLoop(); return; }
      raf = requestAnimationFrame(frame);
      if (last && now - last < 15) return;
      var dt = last ? Math.min(50, now - last) : 16;
      last = now;
      var f = dt / 16.7;  // passi tarati su 60 fps
      if (!bands) computeBands();

      var i;
      if (active) {
        analyser.getByteFrequencyData(data);
        var ref = 0;
        for (i = 0; i < nb; i++) {
          raw[i] = bandLevel(bands[i * 2], bands[i * 2 + 1]);
          if (raw[i] > ref) ref = raw[i];
        }
        // Riferimento del picco: sale subito, scende in qualche secondo
        agc = ref > agc ? ref : Math.max(0.35, agc - dt * 0.00012);
      }

      var up = (reduced ? 0.06 : 0.35) * f;
      var down = (reduced ? 0.04 : 0.1) * f;
      var sum = 0;
      for (i = 0; i < nb; i++) {
        var v = 0;
        if (active) {
          var shape = Math.pow(raw[i] / agc, SHAPE_CURVE);
          var flux = raw[i] > base[i] ? (raw[i] - base[i]) * FLUX_GAIN : 0;
          v = SHAPE_GAIN * shape + flux;
          if (v > 1) v = 1;
          base[i] += (raw[i] - base[i]) * (reduced ? 0.02 : 0.05) * f;
        }
        lv[i] += (v - lv[i]) * (v > lv[i] ? Math.min(1, up) : Math.min(1, down));
        sum += lv[i];
      }

      draw();

      // Spento e ricaduto: il ciclo si ferma, nessun frame in pausa
      if (!active && sum / nb < 0.01) {
        idle += dt;
        if (idle > 900) stopLoop();
      } else {
        idle = 0;
      }
    } catch (err) {
      disable(err);
    }
  }

  // Riempimento: colore pieno nel tema scuro, sfumato verso l'alto
  // nel tema chiaro (da H, la base, a top, la cima dello slancio).
  function paint(rgb, alpha, H, top) {
    if (!look.fade || typeof g.createLinearGradient !== 'function') {
      return 'rgba(' + rgb + ',' + alpha + ')';
    }
    var gr = g.createLinearGradient(0, H, 0, top);
    gr.addColorStop(0, 'rgba(' + rgb + ',' + alpha + ')');
    gr.addColorStop(0.33, 'rgba(' + rgb + ',' + (alpha * FADE_MID) + ')');
    gr.addColorStop(1, 'rgba(' + rgb + ',' + (alpha * FADE_TOP) + ')');
    return gr;
  }

  function draw() {
    if (mode === 'bars') drawBars();
    else drawRuler();
  }

  // Barre: l'icona "in riproduzione" ripetuta lungo il fondo
  function drawBars() {
    var W = canvas.width;
    var H = canvas.height;
    var slot = W / nb;
    var bw = Math.max(1, Math.round(BAR_WIDTH * dpr));
    var rad = BAR_RADIUS * dpr;
    var reach = H * BAR_REACH;
    var minH = BAR_BASE * dpr;
    g.clearRect(0, 0, W, H);
    g.fillStyle = paint(tipRgb, look.bar, H, H - reach);

    var rounded = typeof g.roundRect === 'function';
    if (rounded) g.beginPath();
    for (var i = 0; i < nb; i++) {
      // Bassi a destra: la cassa, che porta il ritmo, cade sotto il pulsante
      var x = Math.round((nb - 1 - i) * slot);
      var h = Math.max(minH, Math.round(lv[i] * reach));
      if (rounded) g.roundRect(x, H - h, bw, h, [rad, rad, 0, 0]);
      else g.fillRect(x, H - h, bw, h);
    }
    if (rounded) g.fill();
  }

  // Righello: tacche da 1 px, una marcata ogni cinque, punta ambra
  function drawRuler() {
    var W = canvas.width;
    var H = canvas.height;
    var slot = W / nb;
    var tw = Math.max(1, Math.round(dpr));          // tacca da 1 px CSS
    var reach = H * REACH;
    var tip = Math.round(TIP * dpr);
    g.clearRect(0, 0, W, H);

    var top = H - reach - MAJOR_BASE * dpr;
    var minor = paint(rulerRgb, look.minor, H, top);
    var major = paint(rulerRgb, look.major, H, top);
    var tips = paint(tipRgb, look.tip, H, top);

    for (var i = 0; i < nb; i++) {
      // Bassi a destra: la cassa, che porta il ritmo, cade sotto il pulsante
      var col = nb - 1 - i;
      var isMajor = col % MAJOR_EVERY === 0;
      var x = Math.round(col * slot);
      var h = Math.round((isMajor ? MAJOR_BASE : MINOR_BASE) * dpr + lv[i] * reach);
      g.fillStyle = isMajor ? major : minor;
      g.fillRect(x, H - h, tw, h);
      if (!reduced && lv[i] > TIP_FROM) {
        g.fillStyle = tips;
        g.fillRect(x, H - h, tw, tip);
      }
    }
  }

  // ----------------------------------------------------------
  // Agganci
  // ----------------------------------------------------------
  try {
    if (typeof ResizeObserver === 'function') {
      ro = new ResizeObserver(function () {
        try { resize(); } catch (e) { disable(e); }
      });
    } else {
      window.addEventListener('resize', function () {
        try { resize(); } catch (e) { disable(e); }
      });
    }

    ['play', 'playing', 'pause', 'ended', 'emptied'].forEach(function (ev) {
      audio.addEventListener(ev, sync);
    });
    document.addEventListener('player:changed', sync);

    // Gesto dell'utente: Safari permette di avviare o riprendere
    // l'AudioContext solo qui. Il contesto si crea soltanto nelle
    // schede disco con audio (dove esiste il righello).
    var onGesture = function () {
      if (disabled || !enabled()) return;
      try {
        if (!ctx && !document.querySelector('.grz-hero-ruler')) return;
        ensureContext();
        resumeContext();
      } catch (e) {
        disable(e);
      }
    };
    document.addEventListener('pointerdown', onGesture, true);
    document.addEventListener('keydown', onGesture, true);

    // Voci "Equalizzatore" del menu ⋮ (listener delegato: vale anche
    // per i menu ricreati dalla navigazione SPA). Il clic è un gesto
    // dell'utente: attivando si crea e si riprende il contesto audio
    // qui, come richiede Safari.
    document.addEventListener('click', function (e) {
      if (disabled) return;
      var btn = e.target.closest ? e.target.closest('[data-hero-eq]') : null;
      if (!btn) return;
      var next = btn.getAttribute('data-hero-eq');
      if (MODES.indexOf(next) === -1 || next === mode) return;
      mode = next;
      writePref(mode);
      try {
        if (enabled() && audio.src && !audio.paused) {
          ensureContext();
          resumeContext();
        }
        // Barre e righello hanno passi diversi: si ricalcola il numero
        resize();
      } catch (err) {
        disable(err);
        return;
      }
      sync();
    });

    document.addEventListener('visibilitychange', function () {
      if (document.hidden) return;
      if (source) resumeContext();
      sync();
    });

    // Navigazione SPA: app.js sostituisce il contenuto di #page-content
    var main = document.getElementById('page-content');
    if (main && typeof MutationObserver === 'function') {
      new MutationObserver(sync).observe(main, { childList: true });
    }

    // Cambio di tema senza ricaricare (header.php)
    if (typeof MutationObserver === 'function') {
      new MutationObserver(readColors).observe(document.documentElement, {
        attributes: true,
        attributeFilter: ['data-bs-theme']
      });
    }

    var onMotion = function () { reduced = rmMq.matches; };
    if (rmMq.addEventListener) rmMq.addEventListener('change', onMotion);
    else if (rmMq.addListener) rmMq.addListener(onMotion);

    readColors();
    sync();
  } catch (e) {
    disable(e);
  }
})();
