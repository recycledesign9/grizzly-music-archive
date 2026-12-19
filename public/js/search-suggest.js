/* ============================================================
   Music Archive — search-suggest.js
   Suggerimenti mentre si scrive nei campi di ricerca dell'Archivio
   e della pagina Cerca.

   Markup atteso (views/albums/list.php, views/search/results.php):
     <div data-suggest>
       <input type="search" name="q" data-suggest-input>
     </div>

   Di base i suggerimenti sono artisti e album. Le tracce compaiono
   solo se il contenitore lo chiede con data-suggest-tracks (pagina
   Cerca): il campo dell'Archivio filtra dischi, quindi non le mostra.
   Il parametro viene inviato in entrambi i casi (tracks=1 / tracks=0),
   così il risultato non dipende dal default del server.

   Ricerche recenti (solo dove il contenitore ha data-suggest-history,
   cioè la pagina Cerca): gli ultimi termini cercati restano nel
   browser (localStorage, chiave HISTORY_KEY), quindi ogni dispositivo
   ha la sua cronologia e il database non è coinvolto.
   - Si salva il termine di una ricerca con risultati: la pagina dei
     risultati contiene <span data-search-record="termine">.
   - Pagina Cerca vuota: il contenitore [data-search-recent] mostra i
     termini come pillole; [data-search-counts] (riga dei conteggi)
     resta nascosto finché c'è almeno un termine.
   - Campo vuoto: un clic nel campo o la freccia giù aprono il pannello
     con gli stessi termini. Il pannello non si apre al solo focus,
     perché il campo ha autofocus e coprirebbe la pagina all'apertura.

   Tutti i listener sono delegati sul documento: la navigazione SPA
   di app.js sostituisce il contenuto di <main>, quindi non c'è nulla
   da riagganciare dopo un cambio pagina. Il pannello viene creato al
   primo uso dentro il contenitore del campo e sparisce con esso.

   Le voci sono link normali: il clic passa dall'intercettazione dei
   link di app.js. L'ultima voce è un pulsante submit del form che
   contiene il campo, quindi "tutti i risultati" segue il form della
   pagina (filtro dell'Archivio oppure pagina Cerca).
   ============================================================ */
(function () {
  'use strict';

  var baseMeta = document.querySelector('meta[name="base-url"]');
  var BASE = baseMeta ? baseMeta.content : '';

  var MIN_CHARS = 2;      // stessa soglia del server
  var DEBOUNCE_MS = 180;

  // Stato dell'unico pannello aperto alla volta.
  var state = {
    input: null,       // campo collegato
    panel: null,       // elemento del pannello
    options: [],       // elementi selezionabili con le frecce
    active: -1,        // indice evidenziato
    timer: null,
    controller: null,  // AbortController della richiesta in corso
    seq: 0
  };

  var panelCounter = 0;
  var layoutFrame = null;

  var HISTORY_KEY = 'grz.searchHistory';
  var HISTORY_MAX = 8;

  function hostOf(input) {
    return input.closest('[data-suggest]');
  }

  function isSuggestInput(el) {
    return !!(el && el.matches && el.matches('[data-suggest-input]') && hostOf(el));
  }

  function cancelPending() {
    if (state.timer !== null) {
      clearTimeout(state.timer);
      state.timer = null;
    }
    if (state.controller) {
      state.controller.abort();
      state.controller = null;
    }
    state.seq += 1;
  }

  function close() {
    cancelPending();
    if (state.panel) {
      state.panel.hidden = true;
      state.panel.innerHTML = '';
    }
    if (state.input) {
      state.input.setAttribute('aria-expanded', 'false');
      state.input.removeAttribute('aria-activedescendant');
    }
    state.options = [];
    state.active = -1;
  }

  // Collega lo stato al campo indicato, creando il pannello se serve.
  function attach(input) {
    if (state.input === input && state.panel && state.panel.isConnected) return;

    close();

    var host = hostOf(input);
    var panel = host.querySelector('.grz-suggest__panel');
    if (!panel) {
      panel = document.createElement('div');
      panel.className = 'grz-suggest__panel';
      panel.id = 'grz-suggest-' + (++panelCounter);
      panel.setAttribute('role', 'listbox');
      panel.setAttribute('aria-label', 'Suggerimenti');
      panel.hidden = true;
      host.appendChild(panel);
    }

    input.setAttribute('role', 'combobox');
    input.setAttribute('aria-autocomplete', 'list');
    input.setAttribute('aria-expanded', 'false');
    input.setAttribute('aria-controls', panel.id);

    state.input = input;
    state.panel = panel;
  }

  function el(tag, className, text) {
    var node = document.createElement(tag);
    if (className) node.className = className;
    if (text !== undefined && text !== null) node.textContent = text;
    return node;
  }

  function groupLabel(text) {
    var node = el('div', 'grz-suggest__group', text);
    node.setAttribute('role', 'presentation');
    return node;
  }

  function thumb(src, round) {
    var cls = 'grz-suggest__thumb' + (round ? ' grz-suggest__thumb--round' : '');
    if (!src) {
      var empty = el('span', cls + ' grz-suggest__thumb--empty');
      var icon = el('i', 'bi ' + (round ? 'bi-person-fill' : 'bi-disc'));
      icon.setAttribute('aria-hidden', 'true');
      empty.appendChild(icon);
      return empty;
    }
    var img = el('img', cls);
    img.alt = '';
    img.loading = 'lazy';
    img.decoding = 'async';
    img.addEventListener('error', function () {
      img.replaceWith(thumb('', round));
    });
    img.src = src;
    return img;
  }

  function option(href, media, title, sub, meta) {
    var a = el('a', 'grz-suggest__item');
    a.href = href;
    a.setAttribute('role', 'option');
    a.setAttribute('aria-selected', 'false');
    a.appendChild(media);

    var text = el('span', 'grz-suggest__text');
    text.appendChild(el('span', 'grz-suggest__title', title));
    if (sub) text.appendChild(el('span', 'grz-suggest__sub', sub));
    a.appendChild(text);

    if (meta) a.appendChild(el('span', 'grz-suggest__meta', meta));
    return a;
  }

  // Il pannello e' assoluto sotto il campo: misurare il suo bordo reale
  // include anche il distacco definito nel CSS. Il player e' fisso e
  // puo' essere visibile anche in pausa o a coda terminata.
  function fitPanel() {
    if (!isOpen()) return;
    var panel = state.panel;
    var viewport = window.visualViewport;
    var bottom = document.documentElement.clientHeight;
    if (viewport) bottom = Math.min(bottom, viewport.offsetTop + viewport.height);

    var player = document.getElementById('sticky-player');
    if (player && player.getClientRects().length) {
      var playerRect = player.getBoundingClientRect();
      if (playerRect.height > 0) bottom = Math.min(bottom, playerRect.top);
    }

    var available = Math.max(0, Math.floor(bottom - panel.getBoundingClientRect().top - 12));
    // Conserva entrambi i limiti originali di app.css.
    var limit = 'min(70vh, 600px, ' + available + 'px)';
    var changed = panel.style.maxHeight !== limit;
    if (changed) panel.style.maxHeight = limit;

    // In uno spazio estremamente ridotto (es. tastiera virtuale), il
    // fondo sticky non deve occupare l'intera area dei suggerimenti.
    // In quel solo caso la voce finale scorre insieme alle altre.
    var all = panel.querySelector('.grz-suggest__all');
    if (all) {
      var row = panel.querySelector('.grz-suggest__item, .grz-suggest__empty');
      var needed = all.offsetHeight + (row ? row.offsetHeight : 0) + 12;
      var position = panel.clientHeight < needed ? 'static' : '';
      if (all.style.position !== position) {
        all.style.position = position;
        changed = true;
      }
    }
    if (changed && state.active >= 0) revealActive(state.options[state.active]);
  }

  function scheduleFit() {
    if (!isOpen() || layoutFrame !== null) return;
    layoutFrame = window.requestAnimationFrame(function () {
      layoutFrame = null;
      fitPanel();
    });
  }

  // Scorri soltanto il pannello, non la pagina. La voce finale sticky
  // puo' coprire una riga che scrollIntoView considera gia' visibile.
  function revealActive(node) {
    if (!node || !isOpen()) return;
    var panel = state.panel;
    var top = panel.getBoundingClientRect().top + panel.clientTop;
    var bottom = top + panel.clientHeight;
    var all = panel.querySelector('.grz-suggest__all');
    if (all && all !== node && window.getComputedStyle(all).position === 'sticky') {
      bottom = Math.min(bottom, all.getBoundingClientRect().top);
    }
    var rect = node.getBoundingClientRect();
    if (rect.top < top || rect.height > bottom - top) {
      panel.scrollTop += rect.top - top;
    } else if (rect.bottom > bottom) {
      panel.scrollTop += rect.bottom - bottom;
    }
  }

  function render(data, term) {
    var panel = state.panel;
    if (!panel) return;

    panel.innerHTML = '';
    state.options = [];
    state.active = -1;

    var artists = (data && data.artists) || [];
    var albums = (data && data.albums) || [];
    var tracks = (data && data.tracks) || [];

    if (artists.length) {
      panel.appendChild(groupLabel('Artisti'));
      artists.forEach(function (ar) {
        var count = ar.count === 1 ? '1 album' : ar.count + ' album';
        panel.appendChild(option(ar.url, thumb(ar.image, true), ar.name, '', count));
      });
    }

    if (albums.length) {
      panel.appendChild(groupLabel('Album'));
      albums.forEach(function (al) {
        panel.appendChild(option(
          al.url, thumb(al.cover, false), al.title, al.artist, al.year ? String(al.year) : ''
        ));
      });
    }

    // Tracce: la voce apre la scheda del disco che contiene il brano.
    if (tracks.length) {
      panel.appendChild(groupLabel('Tracce'));
      tracks.forEach(function (tr) {
        panel.appendChild(option(
          tr.url, thumb(tr.cover, false), tr.title, tr.artist + ' · ' + tr.album, tr.duration || ''
        ));
      });
    }

    if (!artists.length && !albums.length && !tracks.length) {
      panel.appendChild(el('div', 'grz-suggest__empty', 'Nessun suggerimento per “' + term + '”.'));
    }

    // Ultima voce: invia il form che contiene il campo.
    var all = el('button', 'grz-suggest__all');
    all.type = 'submit';
    all.setAttribute('role', 'option');
    all.setAttribute('aria-selected', 'false');
    var icon = el('i', 'bi bi-arrow-return-left');
    icon.setAttribute('aria-hidden', 'true');
    all.appendChild(el('span', '', 'Tutti i risultati per “' + term + '”'));
    all.appendChild(icon);
    panel.appendChild(all);

    state.options = Array.prototype.slice.call(
      panel.querySelectorAll('.grz-suggest__item, .grz-suggest__all')
    );
    state.options.forEach(function (node, i) {
      node.id = panel.id + '-opt-' + i;
    });

    panel.hidden = false;
    panel.scrollTop = 0;
    fitPanel();
    state.input.setAttribute('aria-expanded', 'true');
  }

  function setActive(index) {
    if (!state.options.length) return;

    if (state.active >= 0 && state.options[state.active]) {
      state.options[state.active].classList.remove('is-active');
      state.options[state.active].setAttribute('aria-selected', 'false');
    }

    // -1 = nessuna voce: il campo torna "libero" e Invio invia il form.
    if (index < -1) index = state.options.length - 1;
    if (index >= state.options.length) index = -1;
    state.active = index;

    if (index === -1) {
      state.input.removeAttribute('aria-activedescendant');
      return;
    }

    var node = state.options[index];
    node.classList.add('is-active');
    node.setAttribute('aria-selected', 'true');
    state.input.setAttribute('aria-activedescendant', node.id);
    revealActive(node);
  }

  function request(input) {
    var term = input.value.trim();

    cancelPending();

    if (term.length < MIN_CHARS) {
      close();
      return;
    }

    var seq = state.seq;

    state.timer = setTimeout(function () {
      state.timer = null;

      var controller = ('AbortController' in window) ? new AbortController() : null;
      state.controller = controller;

      var host = hostOf(input);
      var withTracks = !!(host && host.hasAttribute('data-suggest-tracks'));
      var url = BASE + '/index.php?route=search/suggest&q=' + encodeURIComponent(term)
        + (withTracks ? '&tracks=1' : '&tracks=0');

      fetch(url, {
        headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
        signal: controller ? controller.signal : undefined
      })
        .then(function (res) {
          if (!res.ok) throw new Error('search/suggest HTTP ' + res.status);
          return res.json();
        })
        .then(function (data) {
          // Risposta superata da un'altra digitazione, o campo non più
          // in pagina (navigazione SPA nel frattempo): si scarta.
          if (seq !== state.seq) return;
          if (state.input !== input || !input.isConnected) return;
          if (document.activeElement !== input) return;
          if (!data || !data.ok) { close(); return; }
          state.controller = null;
          render(data, term);
        })
        .catch(function (err) {
          if (err && err.name === 'AbortError') return;
          // Un errore dei suggerimenti non deve bloccare la ricerca:
          // il campo resta utilizzabile, il pannello si chiude.
          if (seq === state.seq) close();
        });
    }, DEBOUNCE_MS);
  }

  function isOpen() {
    return !!(state.panel && !state.panel.hidden && state.panel.isConnected);
  }

  // ---- Ricerche recenti ----

  // Chiave di confronto: maiuscole e spazi non creano doppioni.
  function historyKey(term) {
    return String(term).replace(/\s+/g, ' ').trim().toLowerCase();
  }

  // Lettura tollerante: storage disattivato, pieno o con dati non
  // validi equivale a una cronologia vuota.
  function readHistory() {
    try {
      var raw = window.localStorage.getItem(HISTORY_KEY);
      var list = raw ? JSON.parse(raw) : [];
      if (!Array.isArray(list)) return [];
      return list.filter(function (t) {
        return typeof t === 'string' && t.trim().length >= MIN_CHARS;
      }).slice(0, HISTORY_MAX);
    } catch (e) {
      return [];
    }
  }

  function writeHistory(list) {
    try {
      window.localStorage.setItem(HISTORY_KEY, JSON.stringify(list.slice(0, HISTORY_MAX)));
    } catch (e) {
      // Storage non disponibile: la cronologia semplicemente non resta.
    }
  }

  // Un termine già presente torna in cima invece di comparire due volte.
  function addHistory(term) {
    term = String(term).replace(/\s+/g, ' ').trim();
    if (term.length < MIN_CHARS) return;
    var key = historyKey(term);
    var list = readHistory().filter(function (t) { return historyKey(t) !== key; });
    list.unshift(term);
    writeHistory(list);
  }

  function removeHistory(term) {
    var key = historyKey(term);
    writeHistory(readHistory().filter(function (t) { return historyKey(t) !== key; }));
  }

  function clearHistory() {
    try {
      window.localStorage.removeItem(HISTORY_KEY);
    } catch (e) {}
  }

  function searchUrl(term) {
    return BASE + '/index.php?route=search/index&q=' + encodeURIComponent(term);
  }

  function hasHistory(input) {
    var host = hostOf(input);
    return !!(host && host.hasAttribute('data-suggest-history'));
  }

  // Pannello con le ricerche recenti, per il campo vuoto.
  function renderHistory(input) {
    var list = readHistory();
    if (!list.length) {
      close();
      return;
    }

    cancelPending();
    attach(input);

    var panel = state.panel;
    panel.innerHTML = '';
    state.options = [];
    state.active = -1;

    panel.appendChild(groupLabel('Ricerche recenti'));
    list.forEach(function (term) {
      var icon = el('span', 'grz-suggest__thumb grz-suggest__thumb--empty grz-suggest__thumb--recent');
      var i = el('i', 'bi bi-clock-history');
      i.setAttribute('aria-hidden', 'true');
      icon.appendChild(i);
      var node = option(searchUrl(term), icon, term, '', '');
      node.classList.add('grz-suggest__item--recent');
      panel.appendChild(node);
    });

    state.options = Array.prototype.slice.call(panel.querySelectorAll('.grz-suggest__item'));
    state.options.forEach(function (node, i) {
      node.id = panel.id + '-opt-' + i;
    });

    panel.hidden = false;
    panel.scrollTop = 0;
    fitPanel();
    input.setAttribute('aria-expanded', 'true');
  }

  // Pillole della pagina Cerca vuota. Ricostruite a ogni modifica della
  // cronologia; senza termini il blocco resta nascosto e torna visibile
  // la riga dei conteggi.
  function renderRecentBlock(box) {
    var list = readHistory();
    var counts = document.querySelector('[data-search-counts]');

    box.innerHTML = '';
    box.hidden = list.length === 0;
    if (counts) counts.hidden = list.length > 0;
    if (!list.length) return;

    var head = el('div', 'grz-recent__head');
    head.appendChild(el('span', 'grz-recent__label', 'Ricerche recenti'));
    var clear = el('button', 'grz-recent__clear', 'Cancella');
    clear.type = 'button';
    clear.setAttribute('data-recent-clear', '');
    head.appendChild(clear);
    box.appendChild(head);

    var ul = el('ul', 'grz-recent__list');
    list.forEach(function (term) {
      var li = el('li', 'grz-recent__chip');
      var a = el('a', 'grz-recent__link', term);
      a.href = searchUrl(term);
      a.title = 'Cerca “' + term + '”';
      li.appendChild(a);

      var rm = el('button', 'grz-recent__remove');
      rm.type = 'button';
      rm.setAttribute('data-recent-remove', term);
      rm.setAttribute('aria-label', 'Togli “' + term + '” dalle ricerche recenti');
      rm.title = 'Togli dalle ricerche recenti';
      var x = el('i', 'bi bi-x');
      x.setAttribute('aria-hidden', 'true');
      rm.appendChild(x);
      li.appendChild(rm);

      ul.appendChild(li);
    });
    box.appendChild(ul);
  }

  // Applica alla pagina corrente: salva il termine della ricerca appena
  // mostrata e disegna le pillole. Ogni marcatore viene letto una sola
  // volta, così la stessa pagina non viene registrata due volte.
  function syncHistoryPage() {
    var records = document.querySelectorAll('[data-search-record]');
    for (var r = 0; r < records.length; r++) {
      if (records[r].getAttribute('data-recorded') === '1') continue;
      records[r].setAttribute('data-recorded', '1');
      addHistory(records[r].getAttribute('data-search-record') || '');
    }

    var boxes = document.querySelectorAll('[data-search-recent]');
    for (var b = 0; b < boxes.length; b++) {
      if (boxes[b].getAttribute('data-rendered') === '1') continue;
      boxes[b].setAttribute('data-rendered', '1');
      renderRecentBlock(boxes[b]);
    }
  }

  function refreshRecentBlocks() {
    var boxes = document.querySelectorAll('[data-search-recent]');
    for (var b = 0; b < boxes.length; b++) renderRecentBlock(boxes[b]);
  }

  // Listener unici, come quelli delegati gia' presenti: nessun bind
  // aggiuntivo alla riapertura del pannello o alla navigazione SPA.
  window.addEventListener('resize', scheduleFit);
  window.addEventListener('scroll', function (e) {
    if (state.panel && e.target instanceof Node && state.panel.contains(e.target)) return;
    scheduleFit();
  }, { capture: true, passive: true });
  if (window.visualViewport) {
    window.visualViewport.addEventListener('resize', scheduleFit);
    window.visualViewport.addEventListener('scroll', scheduleFit);
  }
  // Il passaggio display:none/flex e le variazioni di altezza del
  // player (anche safe area mobile) non richiedono modifiche ad app.js.
  var stickyPlayer = document.getElementById('sticky-player');
  if (stickyPlayer && 'ResizeObserver' in window) {
    var playerObserver = new ResizeObserver(scheduleFit);
    playerObserver.observe(stickyPlayer);
  } else {
    document.addEventListener('player:changed', scheduleFit);
  }

  // ---- Digitazione ----
  document.addEventListener('input', function (e) {
    if (!isSuggestInput(e.target)) return;
    // Campo svuotato: al posto dei suggerimenti, le ricerche recenti.
    if (e.target.value.trim() === '' && hasHistory(e.target)) {
      renderHistory(e.target);
      return;
    }
    attach(e.target);
    request(e.target);
  });

  // Clic nel campo vuoto: ricerche recenti (non al solo focus).
  document.addEventListener('click', function (e) {
    var input = e.target;
    if (!isSuggestInput(input) || !hasHistory(input)) return;
    if (input.value.trim() !== '') return;
    if (isOpen() && state.input === input) return;
    renderHistory(input);
  });

  // Pillole: togli un termine o svuota la cronologia.
  document.addEventListener('click', function (e) {
    var target = e.target && e.target.closest ? e.target : null;
    if (!target) return;

    var rm = target.closest('[data-recent-remove]');
    if (rm) {
      e.preventDefault();
      removeHistory(rm.getAttribute('data-recent-remove') || '');
      refreshRecentBlocks();
      return;
    }

    if (target.closest('[data-recent-clear]')) {
      e.preventDefault();
      clearHistory();
      refreshRecentBlocks();
    }
  });

  // ---- Tastiera: frecce, Invio, Esc ----
  document.addEventListener('keydown', function (e) {
    if (!isSuggestInput(e.target)) return;
    if (e.isComposing) return;

    if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
      if (!isOpen() || state.input !== e.target) {
        // Riapre i suggerimenti del testo già presente nel campo.
        if (e.key === 'ArrowDown' && e.target.value.trim().length >= MIN_CHARS) {
          e.preventDefault();
          attach(e.target);
          request(e.target);
        } else if (e.key === 'ArrowDown' && e.target.value.trim() === '' && hasHistory(e.target)) {
          e.preventDefault();
          renderHistory(e.target);
        }
        return;
      }
      e.preventDefault();
      setActive(state.active + (e.key === 'ArrowDown' ? 1 : -1));
      return;
    }

    if (e.key === 'Enter') {
      if (!isOpen() || state.input !== e.target) {
        // Invio senza pannello: il form parte, la richiesta in sospeso no.
        cancelPending();
        return;
      }
      var node = state.active >= 0 ? state.options[state.active] : null;
      if (node && node.tagName === 'A') {
        e.preventDefault();
        var href = node.getAttribute('href');
        close();
        if (typeof window._spaNavigate === 'function') window._spaNavigate(href);
        else window.location.href = href;
        return;
      }
      // Nessuna voce (o "Tutti i risultati"): invio normale del form.
      close();
      return;
    }

    if (e.key === 'Escape' && isOpen() && state.input === e.target) {
      // Chiude solo il pannello; un secondo Esc svuota il campo come
      // fa il browser per i campi di ricerca.
      e.preventDefault();
      close();
    }
  });

  // ---- Clic fuori dal campo e dal pannello ----
  document.addEventListener('click', function (e) {
    if (!state.input) return;
    var host = state.input.isConnected ? hostOf(state.input) : null;
    if (host && host.contains(e.target)) {
      // Clic su una voce: il link o il submit fanno il loro corso,
      // il pannello si chiude subito.
      if (e.target.closest && e.target.closest('.grz-suggest__item, .grz-suggest__all')) {
        setTimeout(close, 0);
      }
      return;
    }
    close();
  });

  // ---- Il focus esce dal campo con la tastiera ----
  document.addEventListener('focusin', function (e) {
    if (!state.input || !isOpen()) return;
    var host = hostOf(state.input);
    if (host && host.contains(e.target)) return;
    close();
  });

  // ---- Invio del form da qualsiasi punto: niente pannello residuo ----
  document.addEventListener('submit', function () {
    if (state.input) close();
  }, true);

  // ---- Ricerche recenti: pagina caricata o sostituita dalla SPA ----
  // La navigazione di app.js sostituisce il contenuto di <main> senza
  // ricaricare questo script: un MutationObserver rilegge i marcatori
  // della nuova pagina. Il lavoro è raggruppato in un solo frame.
  var historyFrame = null;
  function scheduleHistorySync() {
    if (historyFrame !== null) return;
    historyFrame = window.requestAnimationFrame(function () {
      historyFrame = null;
      syncHistoryPage();
    });
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', syncHistoryPage);
  } else {
    syncHistoryPage();
  }

  var pageRoot = document.getElementById('page-content');
  if (pageRoot && 'MutationObserver' in window) {
    new MutationObserver(scheduleHistorySync).observe(pageRoot, { childList: true, subtree: true });
  }
})();
