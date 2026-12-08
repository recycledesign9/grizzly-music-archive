/* ============================================================
   queue-panel.js
   Pannello coda di riproduzione del player nativo (sticky player).

   Costruito interamente sopra l'API pubblica di Player (app.js):
   getPlaylist(), setPlaylist(), currentIndex(), playTrack(),
   enqueue(), playNow().
   Non tocca gli internals del Player.

   Funzioni:
   - due schede: "Coda" (sessione in corso) e "Cronologia" (ascolti
     salvati sul server, anche delle sessioni passate). Ogni scheda ha
     il proprio scorrimento; all'apertura il pannello parte da "Coda"
   - "Coda": traccia in ascolto in testa, poi "Successivi" (riordinabili)
     e "Precedenti" (richiudibile, chiuso di default), dal più recente
   - "Cronologia": ascolti divisi per giorno (Oggi, Ieri, data) con l'ora
   - rimuove tracce successive (la traccia corrente non è rimovibile)
   - rimette in fondo alla coda una traccia già ascoltata
   - "Rimuovi tutto" toglie tutti i successivi, annullabile per pochi secondi
   - riordina via drag-and-drop (SortableJS, già inclusa nel progetto)
   - click su una riga riproducibile → salta a quella traccia

   Dipende da: Player (app.js), Sortable (CDN in footer.php),
   evento CustomEvent 'player:changed' emesso da app.js.
   Il pannello è appeso a document.body, quindi sopravvive
   alla navigazione SPA (come #yt-lightbox).
   ============================================================ */

(function () {
  'use strict';

  let panel = null;
  let listEl = null;
  let nowEl = null;
  let nextHead = null;
  let nextLabel = null;
  let clearBtn = null;
  let nextEmpty = null;
  let undoEl = null;
  let previousBox = null;
  let previousHead = null;
  let previousList = null;
  let historyList = null;
  let historyTools = null;
  let historyClearBtn = null;
  let historyEmpty = null;
  let history = [];
  let historyLoading = false;
  // Una lettura iniziata prima di una modifica locale confermata non
  // deve sovrascrivere la Cronologia aggiornata.
  let historyRevision = 0;
  // Cronologia ricevuta almeno una volta (o fallita): prima di allora la
  // scheda non mostra né numero né messaggio di cronologia vuota.
  let historyLoaded = false;
  let historyFailed = false;

  // ── Schede "Coda" e "Cronologia" ────────────────────────────
  // La scheda scelta resta finché il pannello è aperto, anche durante i
  // ridisegni del player; a ogni apertura si riparte da "Coda". Ogni
  // scheda ricorda il proprio scorrimento. La Cronologia si ridisegna
  // solo quando è visibile: nella scheda "Coda" si aggiorna il numero.
  let activeTab = 'queue';
  let tabQueue = null;
  let tabHistory = null;
  let tabQueueCount = null;
  let tabHistoryCount = null;
  let queuePane = null;
  let historyPane = null;
  let historyDirty = true;
  let historyCurrentId = null;
  const paneScroll = { queue: 0, history: 0 };
  const HISTORY_LIMIT = 300;
  let sortable = null;
  let isPanelOpen = false;
  let isDragging = false;
  let snapshot = [];  // copia della playlist al momento dell'ultimo render

  // "Rimuovi tutto" sui successivi: le tracce tolte restano qui per
  // UNDO_MS, così l'avviso "Annulla" può rimetterle al loro posto.
  // null = nessuna rimozione da annullare.
  const UNDO_MS = 8000;
  let undo = null;    // { tracks: [...], timer }

  // ── Coda fissata ────────────────────────────────────────────
  // Preferenza dell'utente, salvata in localStorage. Ha effetto solo
  // su schermi larghi (DOCK_QUERY): lì il pannello diventa una colonna
  // agganciata a destra, il contenuto si restringe (body.qp-docked) e
  // il pannello non si chiude con i clic fuori né con la navigazione.
  // Su schermi stretti la preferenza resta salvata ma il pannello si
  // comporta come sovrapposto.
  const PIN_KEY = 'grz.queuePinned';
  const DOCK_QUERY = window.matchMedia ? window.matchMedia('(min-width: 1200px)') : null;
  let isPinned = false;
  let lastQueueLength = 0;

  function readPinned() {
    try { return localStorage.getItem(PIN_KEY) === '1'; } catch (e) { return false; }
  }
  function writePinned(v) {
    try { localStorage.setItem(PIN_KEY, v ? '1' : '0'); } catch (e) { /* storage non disponibile */ }
  }
  function canDock() {
    return !!(DOCK_QUERY && DOCK_QUERY.matches);
  }
  function isDocked() {
    return isPinned && isPanelOpen && canDock();
  }

  // Altezza della navbar: il pannello agganciato parte sotto di essa
  function syncNavHeight() {
    const nav = document.querySelector('nav.navbar');
    if (nav) document.documentElement.style.setProperty('--grz-nav-h', nav.offsetHeight + 'px');
  }

  // Applica lo stato visivo: classi su pannello e body, pulsante fissa
  let wasDocked = false;

  function applyDock() {
    const docked = isDocked();
    // Lo spazio della pagina cambia senza che cambi la finestra: un
    // evento resize fa ricalcolare i layout che dipendono dal JS
    // (es. righe visibili della griglia in Home).
    if (docked !== wasDocked) {
      wasDocked = docked;
      window.requestAnimationFrame(function () {
        window.dispatchEvent(new Event('resize'));
      });
    }
    if (panel) panel.classList.toggle('is-docked', docked);
    document.body.classList.toggle('qp-docked', docked);
    const pin = document.getElementById('qp-pin');
    if (pin) {
      pin.setAttribute('aria-pressed', isPinned ? 'true' : 'false');
      pin.classList.toggle('is-active', isPinned);
      const label = isPinned ? 'Sblocca la coda' : 'Fissa la coda a lato della pagina';
      pin.title = label;
      pin.setAttribute('aria-label', label);
      // Si cambia solo la classe dell'icona esistente: riscrivere
      // innerHTML toglierebbe dal documento l'elemento appena cliccato,
      // e il gestore "clic fuori dal pannello" lo leggerebbe come un
      // clic esterno, chiudendo il pannello allo sblocco.
      const pinIcon = pin.querySelector('i');
      if (pinIcon) {
        pinIcon.classList.toggle('bi-pin-angle-fill', isPinned);
        pinIcon.classList.toggle('bi-pin-angle', !isPinned);
      }
    }
    if (docked) syncNavHeight();
  }

  function togglePin() {
    isPinned = !isPinned;
    writePinned(isPinned);
    applyDock();
  }

  // ── Costruzione pannello ────────────────────────────────────
  // Intestazione, schede e due aree di scorrimento: "Coda" (traccia in
  // ascolto, Successivi riordinabili, Precedenti) e "Cronologia".
  function createPanel() {
    const el = document.createElement('div');
    el.id = 'queue-panel';
    el.className = 'qp-panel';
    el.setAttribute('role', 'dialog');
    el.setAttribute('aria-label', 'Coda di riproduzione');
    el.innerHTML = [
      '<div class="qp-header">',
        '<span class="qp-title">Coda di riproduzione</span>',
        '<button type="button" class="qp-pin" id="qp-pin" aria-pressed="false" title="Fissa la coda a lato della pagina" aria-label="Fissa la coda a lato della pagina">',
          '<i class="bi bi-pin-angle" aria-hidden="true"></i>',
        '</button>',
        '<button type="button" class="qp-close" id="qp-close" title="Chiudi" aria-label="Chiudi la coda">',
          '<i class="bi bi-x-lg" aria-hidden="true"></i>',
        '</button>',
      '</div>',
      '<div class="qp-tabs" role="tablist" aria-label="Coda e cronologia">',
        '<button type="button" class="qp-tab" id="qp-tab-queue" role="tab" aria-selected="true" aria-controls="qp-pane-queue" tabindex="0">',
          'Coda <span class="qp-tab-count" id="qp-tab-queue-count"></span>',
        '</button>',
        '<button type="button" class="qp-tab" id="qp-tab-history" role="tab" aria-selected="false" aria-controls="qp-pane-history" tabindex="-1">',
          'Cronologia <span class="qp-tab-count" id="qp-tab-history-count"></span>',
        '</button>',
      '</div>',
      '<div class="qp-scroll" id="qp-pane-queue" role="tabpanel" aria-labelledby="qp-tab-queue">',
        '<div class="qp-now" id="qp-now"></div>',
        '<div class="qp-section-head qp-section-head--next" id="qp-next-head">',
          '<span id="qp-next-label"></span>',
          '<button type="button" class="qp-clear" id="qp-clear" hidden title="Togli dalla coda tutte le tracce successive. La traccia in ascolto continua.">Rimuovi tutto</button>',
        '</div>',
        '<ul class="qp-list" id="qp-list"></ul>',
        '<div class="qp-empty" id="qp-next-empty" hidden>Nessuna traccia dopo questa.</div>',
        '<div class="qp-undo" id="qp-undo" role="status" hidden></div>',
        '<details class="qp-history" id="qp-previous" hidden>',
          '<summary class="qp-section-head" id="qp-previous-head"></summary>',
          '<ul class="qp-list qp-list--history" id="qp-previous-list"></ul>',
        '</details>',
      '</div>',
      '<div class="qp-scroll qp-scroll--history" id="qp-pane-history" role="tabpanel" aria-labelledby="qp-tab-history" hidden>',
        '<div class="qp-hist-tools" id="qp-hist-tools" hidden>',
          '<button type="button" class="qp-clear" id="qp-history-clear">Cancella cronologia</button>',
        '</div>',
        '<div class="qp-hist-days" id="qp-history-list"></div>',
        '<p class="qp-empty qp-hist-empty" id="qp-history-empty" hidden></p>',
      '</div>'
    ].join('');
    document.body.appendChild(el);
    return el;
  }

  // Nome del contesto (playlist) mostrato nella barra del player
  function contextName() {
    const ctx = document.getElementById('sp-context');
    const name = document.getElementById('sp-context-name');
    if (!ctx || !name || ctx.style.display === 'none') return '';
    return name.textContent.trim();
  }

  function coverImg(src, cls) {
    const img = document.createElement('img');
    img.className = cls;
    img.alt = '';
    img.loading = 'lazy';
    if (src) img.src = src;
    img.onerror = function () { this.onerror = null; this.removeAttribute('src'); };
    return img;
  }

  // Riga della coda attiva (Successivi o Precedenti). Le righe dei
  // Precedenti riproducibili hanno anche "Rimetti in coda".
  function buildRow(t, i, sortableRow) {
    const li = document.createElement('li');
    li.className = 'qp-item' + (!t.src ? ' qp-unavailable' : '');
    li.dataset.qIdx = i;
    if (t.id) li.dataset.trackId = t.id;
    if (!t.src) li.title = 'File audio non disponibile';

    if (sortableRow) {
      const handle = document.createElement('span');
      handle.className = 'qp-handle';
      handle.title = 'Trascina per riordinare';
      handle.innerHTML = '<i class="bi bi-grip-vertical" aria-hidden="true"></i>';
      li.appendChild(handle);
    }

    li.appendChild(coverImg(t.cover, 'qp-cover'));

    const meta = document.createElement('span');
    meta.className = 'qp-meta';
    const title = document.createElement('span');
    title.className = 'qp-item-title';
    title.textContent = t.title || '—';
    meta.appendChild(title);
    if (t.artist) {
      const artist = document.createElement('span');
      artist.className = 'qp-item-artist';
      artist.textContent = t.artist;
      meta.appendChild(artist);
    }
    li.appendChild(meta);

    // Precedente: Player.enqueue() la sposta in fondo ai successivi
    // senza interrompere l'ascolto, poi player:changed ridisegna il pannello.
    if (!sortableRow && t.src && t.id) {
      const rq = document.createElement('button');
      rq.type = 'button';
      rq.className = 'qp-requeue';
      rq.title = 'Rimetti in coda';
      rq.setAttribute('aria-label', 'Rimetti ' + (t.title || 'traccia') + ' in coda');
      rq.innerHTML = '<i class="bi bi-plus-lg" aria-hidden="true"></i>';
      rq.addEventListener('click', function (e) {
        e.stopPropagation();
        Player.enqueue(t);
      });
      li.appendChild(rq);
    }

    const rm = document.createElement('button');
    rm.type = 'button';
    rm.className = 'qp-remove';
    rm.title = 'Rimuovi dalla coda';
    rm.setAttribute('aria-label', 'Rimuovi ' + (t.title || 'traccia') + ' dalla coda');
    rm.innerHTML = '<i class="bi bi-x-lg" aria-hidden="true"></i>';
    rm.addEventListener('click', function (e) {
      e.stopPropagation();
      removeAt(i);
    });
    li.appendChild(rm);

    // Click sulla riga → salta alla traccia (solo se riproducibile)
    if (t.src && t.id) {
      li.tabIndex = 0;
      li.setAttribute('role', 'button');
      li.setAttribute('aria-label', 'Riproduci ' + (t.title || 'traccia'));
      const go = function () { Player.playTrack(t.id); };
      li.addEventListener('click', function (e) {
        if (e.target.closest('.qp-handle') || e.target.closest('.qp-remove') || e.target.closest('.qp-requeue')) return;
        // Il render ricrea la riga: non propagare un clic su un nodo rimosso.
        e.stopPropagation();
        go();
      });
      li.addEventListener('keydown', function (e) {
        if (e.target !== li) return;
        if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); go(); }
      });
    }
    return li;
  }

  // Riga della Cronologia: ora dell'ascolto (se nota), copertina,
  // titolo e artista, + con il menu di accodamento.
  function buildHistoryRow(t, ts) {
    const li = document.createElement('li');
    li.className = 'qp-item' + (!t.src ? ' qp-unavailable' : '');
    if (t.id) li.dataset.trackId = t.id;
    if (!t.src) li.title = 'File audio non disponibile';

    if (ts) {
      const time = document.createElement('time');
      time.className = 'qp-time';
      const d = new Date(ts * 1000);
      time.dateTime = d.toISOString();
      time.textContent = clockLabel(d);
      li.appendChild(time);
    }

    li.appendChild(coverImg(t.cover, 'qp-cover'));

    const meta = document.createElement('span');
    meta.className = 'qp-meta';
    const title = document.createElement('span');
    title.className = 'qp-item-title';
    title.textContent = t.title || '—';
    meta.appendChild(title);
    if (t.artist) {
      const artist = document.createElement('span');
      artist.className = 'qp-item-artist';
      artist.textContent = t.artist;
      meta.appendChild(artist);
    }
    li.appendChild(meta);

    if (t.src && t.id) {
      const add = document.createElement('button');
      add.type = 'button';
      add.className = 'qp-requeue qp-history-add';
      add.title = 'Aggiungi alla coda';
      add.setAttribute('aria-label', 'Aggiungi ' + (t.title || 'traccia') + ' alla coda');
      window.GrzQueueMenu.syncAnchor(add, t.id);
      add.innerHTML = '<i class="bi bi-plus-lg" aria-hidden="true"></i>';
      add.addEventListener('click', function (e) {
        e.preventDefault();
        e.stopPropagation();
        window.GrzQueueMenu.request(add, t.id, function (placement) {
          const result = Player.enqueue(Object.assign({}, t, { queueOrigin: 'history' }), placement);
          // Il render sincrono del pannello può aver sostituito il bottone.
          // Le righe stanno nei gruppi per giorno, non direttamente nella lista.
          const row = Array.from(historyList.querySelectorAll('.qp-item'))
            .find(li => String(li.dataset.trackId) === String(t.id));
          const live = row && row.querySelector('.qp-history-add');
          if (live) window.GrzQueueMenu.feedback(live, result);
          return live;
        });
      });
      li.appendChild(add);

      // Clic sulla riga: il brano parte subito, inserito dopo quello in
      // ascolto. La coda non torna indietro e gli altri brani restano
      // nel loro ordine (Player.playNow in app.js).
      const playNow = function () {
        Player.playNow(Object.assign({}, t, { queueOrigin: 'history' }));
      };

      li.tabIndex = 0;
      li.setAttribute('role', 'button');
      li.setAttribute('aria-label', 'Riproduci ' + (t.title || 'traccia'));
      li.addEventListener('click', function (e) {
        if (e.target.closest('.qp-requeue')) return;
        e.stopPropagation();
        playNow();
      });
      li.addEventListener('keydown', function (e) {
        if (e.target !== li) return;
        if (e.key === 'Enter' || e.key === ' ') {
          e.preventDefault();
          playNow();
        }
      });
    }

    return li;
  }

  // I Precedenti sono posizioni della coda, non eventi di ascolto: non
  // interrogano né alterano la cronologia. Si mostrano dal più vicino al
  // brano in ascolto al più lontano, così scendendo si va indietro nel
  // tempo come nella Cronologia. L'inversione è solo visiva: ogni riga
  // porta il suo indice reale nella coda (data-q-idx), che usano
  // rimozione e salto al brano. L'array del Player non cambia.
  function renderPrevious(cur, isEnded) {
    previousList.innerHTML = '';
    const end = Math.min(snapshot.length, Math.max(0, cur + (isEnded ? 1 : 0)));
    let count = 0;
    for (let i = end - 1; i >= 0; i--) {
      if (!snapshot[i]) continue;
      previousList.appendChild(buildRow(snapshot[i], i, false));
      count++;
    }
    previousHead.textContent = 'Precedenti · ' + count;
    previousBox.hidden = count === 0;
  }

  // ── Date della Cronologia ───────────────────────────────────
  // listenedAt arriva in secondi Unix (MediaController); data e ora si
  // calcolano nel fuso del browser. Niente parsing di stringhe MySQL,
  // che Safari 15 non legge.
  function listenedTs(item) {
    const v = Number(item && item.listenedAt);
    return Number.isFinite(v) && v > 0 ? v : 0;
  }

  function pad2(n) { return (n < 10 ? '0' : '') + n; }

  function clockLabel(d) {
    return pad2(d.getHours()) + ':' + pad2(d.getMinutes());
  }

  function dayKey(d) {
    return d.getFullYear() + '-' + d.getMonth() + '-' + d.getDate();
  }

  function dayLabel(d, now) {
    if (dayKey(d) === dayKey(now)) return 'Oggi';
    const yesterday = new Date(now.getFullYear(), now.getMonth(), now.getDate() - 1);
    if (dayKey(d) === dayKey(yesterday)) return 'Ieri';
    let label = d.getDate() + ' ' + d.toLocaleDateString('it-IT', { month: 'long' });
    if (d.getFullYear() !== now.getFullYear()) label += ' ' + d.getFullYear();
    return label;
  }

  // Cronologia: brani in ordine di ascolto, dal più recente, divisi per
  // giorno. Il brano in ascolto resta fuori, come prima. Il numero della
  // scheda conta le righe mostrate.
  function renderHistory(currentId) {
    historyCurrentId = currentId;
    const items = history.filter(function (item) {
      return item && !(currentId && item.id === currentId);
    });

    // Tre casi senza righe: cronologia non disponibile (errore o tabella
    // assente), cronologia davvero vuota, unico ascolto = brano in ascolto
    // (escluso dalla vista). Con la cronologia non disponibile la scheda
    // non mostra "0", che direbbe il falso.
    const unavailable = historyFailed && !items.length;
    const onlyCurrent = !items.length && history.some(function (item) {
      return item && currentId && item.id === currentId;
    });
    tabHistoryCount.textContent = historyLoaded && !unavailable ? String(items.length) : '';
    historyTools.hidden = items.length === 0;
    historyEmpty.hidden = !historyLoaded || items.length > 0;
    historyEmpty.textContent = unavailable
      ? 'Cronologia non disponibile in questo momento.'
      : (onlyCurrent
        ? 'L\'unico ascolto salvato è il brano in riproduzione. Comparirà qui quando ne ascolti un altro.'
        : 'Nessun ascolto salvato. Un brano compare qui dopo una decina di secondi di ascolto.');

    // Scheda nascosta: basta il numero, le righe si ricostruiscono
    // quando la scheda viene aperta.
    if (activeTab !== 'history') {
      historyDirty = true;
      return;
    }
    historyDirty = false;

    historyList.innerHTML = '';
    const now = new Date();
    let groupKey = null;
    let ul = null;
    items.forEach(function (item) {
      const ts = listenedTs(item);
      const d = ts ? new Date(ts * 1000) : null;
      const key = d ? dayKey(d) : '';
      if (!ul || key !== groupKey) {
        groupKey = key;
        const group = document.createElement('section');
        group.className = 'qp-day';
        if (d) {
          const label = document.createElement('h3');
          label.className = 'qp-day-label';
          label.textContent = dayLabel(d, now);
          group.appendChild(label);
        }
        ul = document.createElement('ul');
        ul.className = 'qp-list qp-list--log';
        group.appendChild(ul);
        historyList.appendChild(group);
      }
      ul.appendChild(buildHistoryRow(item, ts));
    });
  }

  function loadHistory() {
    if (historyLoading || typeof BASE_URL === 'undefined') return;
    historyLoading = true;
    const revision = historyRevision;

    fetch(BASE_URL + '/index.php?route=media/history', {
      headers: { 'X-Requested-With': 'XMLHttpRequest' },
      cache: 'no-store'
    })
      .then(function (response) { return response.ok ? response.json() : null; })
      .then(function (data) {
        if (revision !== historyRevision) return;
        // ok:false o available:false (tabella non ancora migrata): la
        // cronologia non è disponibile, non è vuota.
        if (!data || data.ok === false || data.available === false || !Array.isArray(data.tracks)) {
          throw new Error('cronologia non disponibile');
        }
        history = data.tracks.slice(0, HISTORY_LIMIT);
        historyLoaded = true;
        historyFailed = false;
        if (isPanelOpen) render();
      })
      .catch(function () {
        if (revision !== historyRevision) return;
        // La coda continua a funzionare anche se la cronologia non è
        // disponibile; la scheda lo dice invece di restare vuota.
        historyLoaded = true;
        historyFailed = true;
        if (isPanelOpen) render();
      })
      .then(function () {
        historyLoading = false;
        // Al massimo una GET in volo. Se nel frattempo è arrivato un
        // ascolto o una cancellazione, rileggi lo stato dal server.
        if (revision !== historyRevision && isPanelOpen) loadHistory();
      });
  }

  function clearHistory() {
    fetch(BASE_URL + '/index.php?route=media/history-clear', {
      method: 'POST',
      headers: { 'X-Requested-With': 'XMLHttpRequest' }
    })
      .then(function (response) { return response.ok ? response.json() : null; })
      .then(function (data) {
        if (!data || !data.ok) return;
        historyRevision++;
        history = [];
        historyFailed = false;
        if (isPanelOpen) render();
      })
      .catch(function () {
        // Se fallisce non alteriamo la lista locale: nessuna falsa cancellazione.
      });
  }

  function onListened(e) {
    const detail = e.detail || {};
    const track = detail.track;
    if (!track || !track.id) return;
    // Solo l'ora registrata dal server: senza, la riga non mostra un orario.
    const at = Number(detail.listenedAt);
    const listenedAt = Number.isFinite(at) && at > 0 ? at : null;

    historyRevision++;
    history = [Object.assign({}, track, { listenedAt: listenedAt })].concat(
      history.filter(function (item) { return item && item.id !== track.id; })
    ).slice(0, HISTORY_LIMIT);

    if (isPanelOpen && !isDragging) render();
  }

  // ── Render ──────────────────────────────────────────────────
  function render() {
    if (!panel || isDragging) return;
    if (typeof Player === 'undefined' || typeof Player.getPlaylist !== 'function') return;

    snapshot = Player.getPlaylist();
    const cur = Player.currentIndex();

    // Player resettato / coda vuota → chiudi il pannello
    // (una rimozione ancora annullabile non ha più una coda in cui tornare)
    if (!snapshot.length) {
      dropUndo();
      listEl.innerHTML = '';
      previousList.innerHTML = '';
      previousBox.hidden = true;
      historyList.innerHTML = '';
      historyDirty = true;
      nowEl.innerHTML = '';
      if (isPanelOpen) close();
      return;
    }

    const playable = snapshot.filter(function (t) { return t && t.src; }).length;
    tabQueueCount.textContent = String(playable);
    tabQueue.setAttribute('aria-label', 'Coda, ' + playable + (playable === 1 ? ' traccia' : ' tracce'));

    const audio = document.getElementById('global-audio');
    const isPaused = !audio || audio.paused;
    // Coda finita: il player resta sull'ultima traccia in pausa a 0:00
    const isEnded = typeof Player.isEnded === 'function' && Player.isEnded();
    const stateLabel = isPaused ? 'In pausa' : 'In riproduzione';

    // ── In riproduzione
    // Se la traccia è la stessa del render precedente (es. play/pausa)
    // la sezione non viene ricostruita: si aggiornano solo etichetta e
    // contesto. L'icona resta lo stesso elemento e app.js (setPlaying)
    // ne congela o riprende l'animazione con la classe "paused", come
    // nel player. Ricostruirla creerebbe un'icona nata in pausa, con le
    // barre ferme nella fase di ritardo dell'animazione (forma storpia).
    const t = snapshot[cur];
    if (isEnded) {
      // Coda finita: niente traccia in testa, né icona né copertina.
      // L'ultima traccia torna nei Precedenti e, se registrata, in Cronologia. trackId vuoto:
      // alla ripresa la sezione si ricostruisce da capo.
      nowEl.innerHTML = '';
      nowEl.dataset.trackId = '';
      const empty = document.createElement('div');
      empty.className = 'qp-now-empty';
      empty.textContent = 'Nessuna riproduzione';
      nowEl.appendChild(empty);
    } else if (t && nowEl.dataset.trackId === String(t.id) && nowEl.querySelector('.qp-now-label')) {
      const nowLabel = nowEl.querySelector('.qp-now-label');
      const stateText = nowLabel.querySelector('.qp-now-state');
      if (stateText) stateText.textContent = stateLabel;
      const icon = nowLabel.querySelector('.track-playing-icon');
      if (icon) icon.classList.toggle('paused', isPaused);
      const ctxNow = contextName();
      let fromEl = nowLabel.querySelector('.qp-now-from');
      if (ctxNow) {
        if (!fromEl) {
          fromEl = document.createElement('span');
          fromEl.className = 'qp-now-from';
          nowLabel.appendChild(fromEl);
        }
        fromEl.textContent = 'da ' + ctxNow;
      } else if (fromEl) {
        fromEl.remove();
      }
    } else {
    nowEl.innerHTML = '';
    nowEl.dataset.trackId = t ? String(t.id) : '';
    if (t) {
      const label = document.createElement('div');
      label.className = 'qp-now-label';
      label.innerHTML = '<span class="track-playing-icon' + (isPaused ? ' paused' : '') + '" style="display:inline-flex">'
        + '<span class="bar"></span><span class="bar"></span><span class="bar"></span></span>';
      const labelText = document.createElement('span');
      labelText.className = 'qp-now-state';
      labelText.textContent = stateLabel;
      label.appendChild(labelText);
      const ctx = contextName();
      if (ctx) {
        const from = document.createElement('span');
        from.className = 'qp-now-from';
        from.textContent = 'da ' + ctx;
        label.appendChild(from);
      }
      nowEl.appendChild(label);

      const row = document.createElement('div');
      row.className = 'qp-now-row';
      row.appendChild(coverImg(t.cover, 'qp-now-cover'));
      const meta = document.createElement('div');
      meta.className = 'qp-meta';
      const title = document.createElement('span');
      title.className = 'qp-now-title';
      title.textContent = t.title || '—';
      meta.appendChild(title);
      if (t.artist) {
        const artist = document.createElement('span');
        artist.className = 'qp-item-artist';
        artist.textContent = t.artist;
        meta.appendChild(artist);
      }
      row.appendChild(meta);
      nowEl.appendChild(row);
    }
    }

    // ── Successivi (riordinabili), Precedenti e Cronologia
    const start = cur >= 0 ? cur + 1 : 0;
    listEl.innerHTML = '';

    let nextCount = 0;
    for (let i = start; i < snapshot.length; i++) {
      if (!snapshot[i]) continue;
      listEl.appendChild(buildRow(snapshot[i], i, true));
      nextCount++;
    }
    nextLabel.textContent = 'Successivi' + (nextCount ? ' · ' + nextCount : '');
    clearBtn.hidden = nextCount === 0;
    // Dopo "Rimuovi tutto" l'avviso con "Annulla" prende il posto del
    // messaggio di coda vuota finché la rimozione è annullabile.
    // A coda finita, senza tracce accodate, la sezione non compare:
    // "Nessuna riproduzione" basta.
    nextHead.hidden = isEnded && nextCount === 0 && !undo;
    nextEmpty.hidden = nextCount > 0 || !!undo || isEnded;
    undoEl.hidden = !undo;

    renderPrevious(cur, isEnded);
    renderHistory(t && !isEnded ? t.id : null);

    initSortable();
  }

  // ── Rimozione traccia ───────────────────────────────────────
  function removeAt(index) {
    if (index < 0 || index >= snapshot.length) return;

    const newList = snapshot.filter(function (_, i) { return i !== index; });
    // setPlaylist preserva il cursore sulla traccia corrente (per id)
    // ed emette 'player:changed' → il pannello si ri-renderizza da solo.
    Player.setPlaylist(newList);
  }

  // ── Rimuovi tutti i successivi ──────────────────────────────
  // Restano traccia in ascolto e già ascoltati: l'ascolto non si
  // interrompe. A fine traccia, senza successivi, il player resta
  // visibile su "Nessuna riproduzione" (con "Ripeti la coda" riparte
  // dalla prima traccia).
  function clearNext() {
    const list = Player.getPlaylist();
    const cur = Player.currentIndex();
    if (cur < 0) return;
    const removed = list.slice(cur + 1).filter(Boolean);
    if (!removed.length) return;

    dropUndo();
    undo = { tracks: removed, timer: setTimeout(expireUndo, UNDO_MS) };

    undoEl.innerHTML = '';
    const text = document.createElement('span');
    text.textContent = removed.length === 1
      ? '1 traccia tolta dalla coda. '
      : removed.length + ' tracce tolte dalla coda. ';
    undoEl.appendChild(text);
    const btn = document.createElement('button');
    btn.type = 'button';
    btn.className = 'qp-undo-btn';
    btn.textContent = 'Annulla';
    btn.addEventListener('click', function (e) {
      // Il ridisegno toglie il pulsante dal documento: senza stop, il
      // gestore "clic fuori dal pannello" lo leggerebbe come esterno.
      e.stopPropagation();
      undoClear();
    });
    undoEl.appendChild(btn);

    // setPlaylist mantiene il cursore sulla traccia corrente ed emette
    // player:changed → il pannello si ridisegna da solo.
    Player.setPlaylist(list.slice(0, cur + 1));
  }

  // Rimette le tracce tolte subito dopo quella in ascolto, nell'ordine
  // in cui erano. Quelle tornate in coda nel frattempo (es. con il "+")
  // non vengono duplicate; le tracce accodate dopo la rimozione restano
  // in fondo.
  function undoClear() {
    if (!undo) return;
    const tracks = undo.tracks;
    dropUndo();

    const list = Player.getPlaylist();
    const cur = Player.currentIndex();
    if (!list.length || cur < 0) { render(); return; }

    const present = {};
    list.forEach(function (t) { if (t && t.id) present[t.id] = true; });
    const back = tracks.filter(function (t) { return !(t.id && present[t.id]); });
    if (!back.length) { render(); return; }

    Player.setPlaylist(list.slice(0, cur + 1).concat(back, list.slice(cur + 1)));
  }

  function dropUndo() {
    if (!undo) return;
    clearTimeout(undo.timer);
    undo = null;
    if (undoEl) {
      undoEl.innerHTML = '';
      undoEl.hidden = true;
    }
  }

  function expireUndo() {
    dropUndo();
    if (isPanelOpen) render();
  }

  // ── Riordino drag-and-drop ──────────────────────────────────
  function initSortable() {
    if (typeof Sortable === 'undefined') return;
    if (sortable) { sortable.destroy(); sortable = null; }

    sortable = Sortable.create(listEl, {
      handle: '.qp-handle',
      animation: 150,
      ghostClass: 'qp-ghost',
      onStart: function () { isDragging = true; },
      onEnd: function () {
        isDragging = false;
        // Ricostruisce l'array dall'ordine del DOM usando gli indici
        // dello snapshot (robusto anche per tracce senza id).
        // Solo "Successivi" è riordinabile: già ascoltati e traccia
        // corrente restano nella loro posizione in testa alla coda.
        const cur = Player.currentIndex();
        const reordered = snapshot.slice(0, cur >= 0 ? cur + 1 : 0);
        listEl.querySelectorAll('.qp-item').forEach(function (li) {
          const idx = parseInt(li.dataset.qIdx, 10);
          if (!isNaN(idx) && snapshot[idx]) reordered.push(snapshot[idx]);
        });
        if (reordered.length === snapshot.length) {
          Player.setPlaylist(reordered);
        } else {
          // Incoerenza inattesa: ri-renderizza dallo stato reale del Player
          render();
        }
      }
    });
  }

  // ── Schede ──────────────────────────────────────────────────
  function applyTabs() {
    const onQueue = activeTab === 'queue';
    tabQueue.setAttribute('aria-selected', onQueue ? 'true' : 'false');
    tabHistory.setAttribute('aria-selected', onQueue ? 'false' : 'true');
    tabQueue.tabIndex = onQueue ? 0 : -1;
    tabHistory.tabIndex = onQueue ? -1 : 0;
    queuePane.hidden = !onQueue;
    historyPane.hidden = onQueue;
  }

  function selectTab(name, focus) {
    if (name !== 'queue' && name !== 'history') return;
    const btn = name === 'queue' ? tabQueue : tabHistory;
    if (name !== activeTab) {
      // Un menu aperto nella scheda che si nasconde non ha più senso
      if (window.GrzQueueMenu) window.GrzQueueMenu.closeWithin(panel);
      paneScroll[activeTab] = (activeTab === 'queue' ? queuePane : historyPane).scrollTop;
      activeTab = name;
      applyTabs();
      if (name === 'history' && historyDirty) renderHistory(historyCurrentId);
      (name === 'queue' ? queuePane : historyPane).scrollTop = paneScroll[name];
    }
    if (focus) btn.focus();
  }

  // Frecce, Inizio e Fine spostano la scheda (WAI-ARIA tabs). Lo spazio
  // resta al gestore globale di app.js, come su tutti i pulsanti: play o
  // pausa, e la scheda perde il focus (niente contorno acceso).
  function onTabsKeydown(e) {
    let target = null;
    if (e.key === 'ArrowRight' || e.key === 'ArrowLeft') {
      target = activeTab === 'queue' ? 'history' : 'queue';
    } else if (e.key === 'Home') {
      target = 'queue';
    } else if (e.key === 'End') {
      target = 'history';
    }
    if (!target) return;
    e.preventDefault();
    selectTab(target, true);
  }

  // ── Apertura / chiusura ─────────────────────────────────────
  function open() {
    isPanelOpen = true;
    // Ogni apertura parte da "Coda", in cima a entrambe le schede
    activeTab = 'queue';
    paneScroll.queue = 0;
    paneScroll.history = 0;
    historyDirty = true;
    applyTabs();
    queuePane.scrollTop = 0;
    historyPane.scrollTop = 0;
    panel.classList.add('is-open');
    render();
    loadHistory();
    const btn = document.getElementById('sp-queue');
    if (btn) btn.setAttribute('aria-expanded', 'true');
    applyDock();
  }

  function close() {
    if (window.GrzQueueMenu) window.GrzQueueMenu.closeWithin(panel);
    isPanelOpen = false;
    panel.classList.remove('is-open');
    const btn = document.getElementById('sp-queue');
    if (btn) btn.setAttribute('aria-expanded', 'false');
    applyDock();
  }

  function toggle() {
    if (isPanelOpen) { close(); } else { open(); }
  }

  // ── Init ────────────────────────────────────────────────────
  function init() {
    panel = createPanel();
    listEl = document.getElementById('qp-list');
    nowEl = document.getElementById('qp-now');
    nextHead = document.getElementById('qp-next-head');
    nextLabel = document.getElementById('qp-next-label');
    clearBtn = document.getElementById('qp-clear');
    nextEmpty = document.getElementById('qp-next-empty');
    undoEl = document.getElementById('qp-undo');
    previousBox = document.getElementById('qp-previous');
    previousHead = document.getElementById('qp-previous-head');
    previousList = document.getElementById('qp-previous-list');
    historyList = document.getElementById('qp-history-list');
    historyTools = document.getElementById('qp-hist-tools');
    historyClearBtn = document.getElementById('qp-history-clear');
    historyEmpty = document.getElementById('qp-history-empty');
    tabQueue = document.getElementById('qp-tab-queue');
    tabHistory = document.getElementById('qp-tab-history');
    tabQueueCount = document.getElementById('qp-tab-queue-count');
    tabHistoryCount = document.getElementById('qp-tab-history-count');
    queuePane = document.getElementById('qp-pane-queue');
    historyPane = document.getElementById('qp-pane-history');

    tabQueue.addEventListener('click', function () { selectTab('queue', false); });
    tabHistory.addEventListener('click', function () { selectTab('history', false); });
    panel.querySelector('.qp-tabs').addEventListener('keydown', onTabsKeydown);

    document.getElementById('qp-close').addEventListener('click', close);
    document.getElementById('qp-pin').addEventListener('click', togglePin);
    clearBtn.addEventListener('click', function (e) {
      e.stopPropagation();
      clearNext();
    });
    historyClearBtn.addEventListener('click', function (e) {
      e.preventDefault();
      e.stopPropagation();
      clearHistory();
    });
    document.addEventListener('player:listened', onListened);
    document.addEventListener('player:queue-replaced', dropUndo);

    isPinned = readPinned();
    applyDock();

    // Passaggio a schermo stretto/largo: il dock si attiva o si spegne
    if (DOCK_QUERY) {
      const onChange = function () { applyDock(); };
      if (DOCK_QUERY.addEventListener) DOCK_QUERY.addEventListener('change', onChange);
      else if (DOCK_QUERY.addListener) DOCK_QUERY.addListener(onChange);
    }
    window.addEventListener('resize', function () { if (isDocked()) syncNavHeight(); });

    // Bottone nello sticky player (footer.php, fuori da <main>:
    // persiste alla navigazione SPA, quindi basta un bind unico)
    const btn = document.getElementById('sp-queue');
    if (btn) btn.addEventListener('click', toggle);

    // Ri-renderizza a ogni cambio di stato del Player
    document.addEventListener('player:changed', function () {
      // Coda fissata: all'avvio di una nuova coda il pannello si apre da
      // solo (solo su schermi larghi, dove è agganciato a lato).
      const len = (typeof Player !== 'undefined' && typeof Player.getPlaylist === 'function')
        ? Player.getPlaylist().length : 0;
      if (isPinned && canDock() && !isPanelOpen && lastQueueLength === 0 && len > 0) {
        lastQueueLength = len;
        open();
        return;
      }
      lastQueueLength = len;
      if (isPanelOpen) render();
    });

    // Aggiorna lo stato pausa delle barre nel pannello.
    // (setPlaying in app.js lo fa già globalmente su .track-playing-icon,
    // questo listener serve solo come sicurezza al primo render dopo un play)
    const audio = document.getElementById('global-audio');
    if (audio) {
      audio.addEventListener('play', function () {
        if (isPanelOpen && !isDragging) render();
      });
      audio.addEventListener('pause', function () {
        if (isPanelOpen && !isDragging) render();
      });
    }

    // ESC chiude il pannello (solo se aperto)
    // (con la coda agganciata Esc è lasciato a modali e menu)
    document.addEventListener('keydown', function (e) {
      if (e.key === 'Escape' && !e.defaultPrevented && isPanelOpen && !isDocked()) close();
    });

    // Click fuori dal pannello → chiudi (ma non sul bottone che lo apre)
    // Con la coda agganciata il pannello resta aperto: clic sulla pagina
    // e navigazione SPA non lo chiudono.
    document.addEventListener('click', function (e) {
      if (!isPanelOpen) return;
      if (isDocked()) return;
      if (panel.contains(e.target) || e.grzQueueMenuDismissed) return;
      if (document.querySelector('#grz-replace-queue[open]')) return;
      if (e.target.closest('#sp-queue')) return;
      // Clic generato da tastiera sui comandi del player (detail 0): è la
      // barra spaziatrice di app.js, che preme play/pausa anche quando il
      // focus è su un pulsante del pannello. Non è un clic fuori.
      if (e.detail === 0 && e.target.closest('#sticky-player')) return;
      close();
    });
  }

  // API pubblica minima (per debug o usi futuri)
  window.QueuePanel = {
    open: open,
    close: close,
    toggle: toggle,
    refresh: render,
    togglePin: togglePin,
    isDocked: isDocked
  };

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }

})();