/* ============================================================
Music Archive — app.js
SPA-lite navigation + Sticky Audio Player
============================================================ */

const BASE_URL = document.querySelector('meta[name="base-url"]')?.content ?? '';
// -------------------------------------------------------
// Dark mode: init + toggle interamente in header.php (inline script).
// Non duplicare qui: quello script gira PRIMA di questo file (è inline,
// subito dopo la nav) e gestisce sia data-bs-theme che le icone insieme,
// nello stesso punto — è proprio la duplicazione tra i due file (questo
// impostava l'attributo, header.php solo le icone al click) la causa del
// disallineamento icona/tema che si vedeva dopo un refresh.
// -------------------------------------------------------
// Modal elimina
// -------------------------------------------------------
document.addEventListener('shown.bs.modal', (e) => {
  if (e.target.id !== 'deleteModal') return;
  const trigger = e.relatedTarget;
  if (!trigger) return;
  const id = trigger.dataset.id;
  const title = trigger.dataset.title;
  const el = document.getElementById('deleteAlbumTitle');
  const form = document.getElementById('deleteForm');
  if (el) el.textContent = title || '';
  if (form && id) form.action = `index.php?route=albums/delete/${id}`;
});

// -------------------------------------------------------
// Sticky Player
// -------------------------------------------------------
const Player = (function () {
  const audio = document.getElementById('global-audio');
  const panel = document.getElementById('sticky-player');
  const btnPlay = document.getElementById('sp-play-pause');
  const btnPrev = document.getElementById('sp-prev');
  const btnNext = document.getElementById('sp-next');
  const btnStop = document.getElementById('sp-stop');
  const seek = document.getElementById('sp-seek');
  const timeCur = document.getElementById('sp-current');
  const timeDur = document.getElementById('sp-duration');
  const coverImg = document.getElementById('sp-cover-img');
  const trackEl = document.getElementById('sp-track-title');
  const artistEl = document.getElementById('sp-artist-name');
  const btnRepeat = document.getElementById('sp-repeat');
  const timeToggle = document.getElementById('sp-time-toggle');
  const seekWrap = document.getElementById('sp-seek-wrap');
  const ruler = document.getElementById('sp-ruler');
  const hoverLine = document.getElementById('sp-hover-line');
  const hoverTip = document.getElementById('sp-hover-tip');

  if (!audio || !panel) return { load: () => { }, playTrack: () => { } };

  let playlist = [];   // array di tracce con src
  let cursor = -1;   // indice corrente
  let albumMeta = {};   // { cover, artist }
  // Origine della coda, indipendente dal contesto visibile della traccia.
  let queueSource = '';
  let originalQueueIds = [];
  let loadRequest = 0;
  let replacementDialog = null;
  let pendingReplacement = null;

  // Barra di avanzamento: risoluzione 1/1000 (deve combaciare con max
  // dell'input #sp-seek in footer.php). Con la barra lunga l'1% era
  // un passo di diversi pixel e di alcuni secondi.
  const SEEK_MAX = 1000;
  const ACCENT = '#f5b400';
  const ACCENT_DEEP = '#c98f00';

  // "Precedente": oltre questa soglia (secondi) riavvia la traccia
  // corrente, entro la soglia passa alla traccia prima.
  const RESTART_THRESHOLD = 3;

  // Ripeti a tre stati e formato del tempo a destra, ricordati tra le
  // sessioni. localStorage può mancare (navigazione privata): si
  // ripiega sui valori di default senza errori.
  const REPEAT_KEY = 'grz.playerRepeat';
  const REMAINING_KEY = 'grz.playerRemaining';
  const REPEAT_MODES = ['off', 'all', 'one'];
  const REPEAT_LABELS = {
    off: 'Ripeti: disattivato',
    all: 'Ripeti la coda',
    one: 'Ripeti la traccia'
  };

  function readPref(key) {
    try { return localStorage.getItem(key); } catch (e) { return null; }
  }
  function writePref(key, value) {
    try { localStorage.setItem(key, value); } catch (e) { /* storage non disponibile */ }
  }

  const storedRepeat = readPref(REPEAT_KEY);
  let repeatMode = REPEAT_MODES.indexOf(storedRepeat) !== -1 ? storedRepeat : 'off';
  let showRemaining = readPref(REMAINING_KEY) === '1';
  let rulerTicks = [];        // [{ el, at }] tacche del righello dei minuti
  let prevRestarts = null;    // ultimo stato dell'etichetta di "precedente"

  // Ascolto concluso: la coda è finita senza ripetizione (endOfQueue).
  // La barra resta visibile ma vuota, con "Nessuna riproduzione", e i
  // comandi di trasporto sono spenti: si riparte da una pagina (disco,
  // playlist, riga della tracklist, "Ascoltati"). La coda resta in
  // memoria per il pannello. Le righe delle
  // liste tornano al numero, currentTrack() e currentTrackId()
  // restituiscono null (pulsante hero su "Riproduci album", righe
  // dell'Instant Mix spente) e il pannello coda mostra "Nessuna
  // riproduzione". Si azzera al primo avvio dell'audio (evento 'play'),
  // a ogni cambio di traccia (playAt) e allo stop. Va cambiato solo con
  // setEnded(), che spegne e riaccende anche play, precedente,
  // successiva e barra di avanzamento.
  let listenEnded = false;

  function setEnded(value) {
    listenEnded = value;
    if (seek) seek.disabled = value;
    if (btnPlay) btnPlay.disabled = value;
    if (btnPrev) btnPrev.disabled = value;
    if (btnNext) btnNext.disabled = value;
    panel.classList.toggle('is-ended', value);
  }

  // Un solo tracker: cronologia a 10s (o meta' durata), riproduzioni
  // a meta' durata o 240s, con stati di invio indipendenti.
  const HISTORY_LISTEN_SECONDS = 10;
  const PLAY_LISTEN_SECONDS = 240;
  let listenState = { id: null, heard: 0, last: null, sent: false, playHeard: 0, playSent: false };

  function resetListenState() {
    const t = playlist[cursor];
    listenState = { id: t ? t.id : null, heard: 0, last: null, sent: false, playHeard: 0, playSent: false };
  }

  function recordListen(track) {
    if (!track || !track.id) return;

    const body = new FormData();
    body.append('track_id', String(track.id));

    fetch(BASE_URL + '/index.php?route=media/history-add', {
      method: 'POST',
      headers: { 'X-Requested-With': 'XMLHttpRequest' },
      body: body
    })
      .then(function (response) { return response.ok ? response.json() : null; })
      .then(function (data) {
        if (!data || !data.ok) return;
        // Istante dell'ascolto (secondi Unix) registrato dal server, per la
        // Cronologia del pannello coda. Se manca resta null: nessuna ora
        // stimata dal browser.
        const at = Number(data.listenedAt);
        document.dispatchEvent(new CustomEvent('player:listened', {
          detail: {
            track: Object.assign({}, track),
            listenedAt: Number.isFinite(at) && at > 0 ? at : null
          }
        }));
      })
      .catch(function () {
        // La cronologia non deve mai interrompere la riproduzione.
      });
  }

  function recordPlay(track) {
    const body = new FormData();
    body.append('track_id', String(track.id));
    fetch(BASE_URL + '/index.php?route=media/play-add', {
      method: 'POST',
      headers: { 'X-Requested-With': 'XMLHttpRequest' },
      body: body
    })
      .then(function (response) { return response.ok ? response.json() : null; })
      .then(function (data) {
        if (!data || !data.ok) return;
        const count = Number(data.play_count);
        if (!Number.isSafeInteger(count) || count < 0) return;
        // Aggiorna la cella ascolti della scheda visibile, senza ricaricare
        // il player. Vale in entrambe le modalità della colonna: se ora si
        // vede la durata, il numero è già aggiornato al passaggio.
        document.querySelectorAll('#tracklistPlayer .track-item').forEach(function (row) {
          if (String(row.dataset.trackId) !== String(track.id)) return;
          const cell = row.querySelector('.grz-stat-plays[data-play-count]');
          if (!cell) return;
          const total = Math.max(Number(cell.dataset.playCount) || 0, count);
          cell.dataset.playCount = String(total);
          const on = cell.querySelector('.grz-plays-on');
          const off = cell.querySelector('.grz-plays-off');
          const num = cell.querySelector('.grz-plays-num');
          const word = on ? on.querySelector('.grz-plays-word') : null;
          if (num) num.textContent = String(total);
          if (word) word.textContent = total === 1 ? ' ascolto' : ' ascolti';
          if (on) on.hidden = total === 0;
          if (off) off.hidden = total > 0;
          cell.title = total > 0
            ? total + (total === 1 ? ' ascolto' : ' ascolti')
            : 'Mai ascoltata';
        });
        document.dispatchEvent(new CustomEvent('player:played', {
          detail: { track: Object.assign({}, track), play_count: count }
        }));
      })
      .catch(function () {
        // Nessun retry automatico: il server potrebbe aver gia' salvato l'evento.
      });
  }

  function reopenCountedPlay() {
    if (!listenEnded && listenState.playSent && audio.currentTime < 1) {
      listenState.playSent = false;
      listenState.playHeard = 0;
      listenState.last = null;
    }
  }

  function trackListenProgress() {
    const t = playlist[cursor];
    if (!t || !t.id || listenEnded) return;
    if (listenState.id !== t.id) resetListenState();

    const now = audio.currentTime;
    // Repeat nativo: il ritorno a inizio brano puo' arrivare via timeupdate.
    if (listenState.last !== null && now < listenState.last) reopenCountedPlay();
    if (listenState.last !== null && !audio.paused && !audio.seeking) {
      const step = now - listenState.last;
      if (step > 0 && step < 5) {
        if (!listenState.sent) listenState.heard += step;
        if (!listenState.playSent) listenState.playHeard += step;
      }
    }
    listenState.last = audio.seeking ? null : now;

    const duration = audio.duration;
    if (!duration || !isFinite(duration) || duration <= 0) return;

    const needed = Math.min(HISTORY_LISTEN_SECONDS, duration / 2);
    if (!listenState.sent && listenState.heard >= needed) {
      listenState.sent = true;
      recordListen(t);
    }
    if (!listenState.playSent && listenState.playHeard >= Math.min(PLAY_LISTEN_SECONDS, duration / 2)) {
      listenState.playSent = true;
      recordPlay(t);
    }
  }

  function fmt(s) {
    s = Math.floor(s || 0);
    return Math.floor(s / 60) + ':' + String(s % 60).padStart(2, '0');
  }

  function show() {
    panel.style.display = 'flex';
  }

  // Notifica ai moduli esterni (es. queue-panel.js) che lo stato del player
  // è cambiato: traccia corrente, playlist o reset. Nessun accoppiamento diretto.
  function notifyChange() {
    updateReplacementMessage();
    document.dispatchEvent(new CustomEvent('player:changed'));
  }

  // -------------------------------------------------------
  // Contesto di riproduzione
  // La stessa traccia può comparire in più playlist e nel suo album.
  // "In riproduzione" (barra, equalizzatore, pausa) vale solo nella
  // lista che corrisponde al contesto caricato; nelle altre la riga
  // riceve solo il segnale leggero .track-elsewhere.
  // Le liste dichiarano il proprio contesto con data-player-context
  // ("playlist:ID" o "album:ID"); una lista senza attributo mantiene
  // il comportamento precedente (confronto sul solo id traccia).
  // -------------------------------------------------------
  // La provenienza di una voce accodata non è quella della coda iniziale.
  function fromHistory(t) { return !!(t && t.queueOrigin === 'history'); }
  function fromAlbumQueue(t) { return !!(t && t.queueOrigin === 'album'); }
  function independentSource(t) { return fromHistory(t) || fromAlbumQueue(t); }

  function currentContext() {
    const t = playlist[cursor];
    if (fromHistory(t)) return 'history';
    // Se l'accodamento viene da un altro disco (o da una coda playlist/mix),
    // la riga del suo disco è attiva, ma non è stato caricato l'intero album.
    if (fromAlbumQueue(t) && (albumMeta.playlistId || !albumMeta.id ||
      String(t.albumId) !== String(albumMeta.id))) return 'album-queue';
    if (albumMeta.playlistId) return 'playlist:' + albumMeta.playlistId;
    if (albumMeta.id) return 'album:' + albumMeta.id;
    return '';
  }

  function rowInContext(li) {
    const host = li.closest('[data-player-context]');
    if (!host) return true;
    // Brano della cronologia: la riga e' gia' stata riconosciuta per id
    // traccia, e un id appartiene a un solo disco. Se la lista e' una
    // tracklist di disco, e' quella del suo disco. Non serve albumId,
    // che manca alle tracce arrivate da una playlist (album_id).
    if (fromHistory(playlist[cursor])) {
      return (host.dataset.playerContext || '').indexOf('album:') === 0;
    }
    const context = currentContext();
    if (context === 'album-queue') {
      const t = playlist[cursor];
      return !!t.albumId && host.dataset.playerContext === 'album:' + t.albumId;
    }
    return host.dataset.playerContext === context;
  }

  function elsewhereLabel() {
    // Un brano della cronologia suona come brano del suo disco:
    // nelle altre liste vale la stessa etichetta del disco.
    if (independentSource(playlist[cursor])) return 'in ascolto dal disco';
    if (albumMeta.playlistId) {
      const nameEl = document.getElementById('sp-context-name');
      const name = nameEl ? nameEl.textContent.trim() : '';
      return name ? 'in ascolto da ' + name : 'in ascolto da una playlist';
    }
    // Coda caricata senza disco né playlist di partenza (Instant Mix):
    // la provenienza è l'etichetta del player, se visibile, ridotta alla
    // sola sorgente ("Instant Mix · Post-Rock, …" → "Instant Mix") perché
    // l'etichetta della riga deve restare corta come "in ascolto dal disco".
    if (!albumMeta.id) {
      const ctxEl = document.getElementById('sp-context');
      const ctxName = document.getElementById('sp-context-name');
      const name = (ctxEl && ctxName && ctxEl.style.display !== 'none')
        ? ctxName.textContent.split(' · ')[0].trim() : '';
      if (name) return 'in ascolto da ' + name;
    }
    return 'in ascolto dal disco';
  }

  function clearElsewhere(li) {
    li.classList.remove('track-elsewhere');
    const titleEl = li.querySelector('.fw-semibold');
    if (titleEl) {
      delete titleEl.dataset.elsewhere;
      // Ripristina il tooltip del titolo ("Riproduci …")
      if (titleEl.dataset.origTitle !== undefined) {
        titleEl.title = titleEl.dataset.origTitle;
        delete titleEl.dataset.origTitle;
      }
    }
  }

  function resetPlayerState(reason) {
    // reason: 'stopped' | 'no-playable-track'
    setEnded(false);
    panel.style.display = 'none';

    try {
      audio.pause();
    } catch (e) { }

    audio.removeAttribute('src');
    audio.load();

    playlist = [];
    cursor = -1;
    albumMeta = {};
    queueSource = '';
    originalQueueIds = [];
    beginLoadRequest();

    if (trackEl) trackEl.textContent = '';
    if (artistEl) artistEl.textContent = '';
    if (coverImg) coverImg.removeAttribute('src');

    if (seek) {
      seek.value = 0;
      seekFill();
    }

    if (timeCur) timeCur.textContent = '0:00';
    if (timeDur) timeDur.textContent = '0:00';
    clearRuler();
    hideHover();
    updatePrevLabel();

    if (btnPlay) {
      btnPlay.innerHTML = '<i class="bi bi-play-fill"></i>';
    }

    document.querySelectorAll('.track-item').forEach(function (li) {
      li.classList.remove('track-playing');
      clearElsewhere(li);

      var playlistSlot = li.querySelector('.pl-track-playing-icon');
      if (playlistSlot) {
        playlistSlot.innerHTML = '';
        playlistSlot.className = 'pl-track-playing-icon';
        playlistSlot.style.display = 'none';
      }

      var playingIcon = li.querySelector('.track-playing-icon');
      if (playingIcon && !playingIcon.classList.contains('pl-track-playing-icon')) {
        playingIcon.remove();
      }

      var posSpan = li.querySelector('.track-index-cell .track-num') || li.querySelector('.text-muted.small');
      if (posSpan && posSpan.dataset.origText) {
        posSpan.textContent = posSpan.dataset.origText;
        delete posSpan.dataset.origText;
      }

      var btn = li.querySelector('.btn-track-play');
      if (btn) {
        btn.innerHTML = '<i class="bi bi-play-fill"></i>';
        btn.title = 'Ascolta';
      }
    });

    window.__PlaylistState = {
      id: null,
      tracks: [],
      cursor: -1,
      status: reason || 'stopped'
    };

    if (window.PlaylistPlayer &&
      typeof window.PlaylistPlayer.clearContext === 'function') {
      window.PlaylistPlayer.clearContext();
    }

    if (typeof window.__syncPlaylistListUI === 'function') {
      window.__syncPlaylistListUI();
    }

    notifyChange();
  }

  function hide() {
    resetPlayerState('stopped');
  }

  function safePlay() {
    if (!audio || !audio.src) {
      return;
    }

    audio.play().catch(function (err) {
      console.warn('[Player] Impossibile avviare audio:', err.message);
    });
  }

  function syncSourceContext(t) {
    const ctx = document.getElementById('sp-context');
    const name = document.getElementById('sp-context-name');
    if (!ctx || !name) return;
    // Una voce accodata dal disco o dalla cronologia non proviene da
    // playlist/mix. Ripristina la sorgente originale sulle altre voci.
    if (independentSource(t)) {
      if (!albumMeta.detachedContext) {
        albumMeta.detachedContext = { display: ctx.style.display, name: name.textContent };
      }
      ctx.style.display = 'none';
    } else if (albumMeta.detachedContext) {
      name.textContent = albumMeta.detachedContext.name;
      ctx.style.display = albumMeta.detachedContext.display;
      delete albumMeta.detachedContext;
    }
  }

  // Barra del player: traccia corrente (titolo, artista, copertina,
  // link al disco o alla playlist, titolo della scheda del browser)
  function showTrackInBar(t) {
    syncSourceContext(t);
    trackEl.textContent = t.position + '. ' + t.title;
    // Artista per traccia (playlist multi-artista) con fallback
    // sull'artista dell'album — stesso pattern già usato per la cover.
    const artistName = t.artist || albumMeta.artist || '';
    artistEl.textContent = artistName;
    coverImg.src = t.cover || albumMeta.cover || '';
    document.title = t.title + ' — ' + artistName + ' · Music Archive';

    const coverLink = document.getElementById('sp-cover-link');
    if (coverLink) {
      if (albumMeta.playlistId && !independentSource(t)) {
        coverLink.href = BASE_URL + '/index.php?route=playlists/detail/' + albumMeta.playlistId;
        coverLink.title = 'Vai alla playlist';
      } else if (t.albumId) {
        // Segue la traccia CORRENTE: con la coda mista, la traccia in
        // riproduzione può appartenere a un album diverso da quello che
        // ha avviato il player — il link deve portare al SUO disco.
        coverLink.href = BASE_URL + '/index.php?route=albums/detail/' + t.albumId;
        coverLink.title = 'Vai al disco';
      } else if (albumMeta.id && !fromHistory(t)) {
        coverLink.href = BASE_URL + '/index.php?route=albums/detail/' + albumMeta.id;
        coverLink.title = 'Vai al disco';
      } else {
        coverLink.removeAttribute('href');
      }
    }
  }

  // Barra a coda finita: resta visibile ma non mostra l'ultima traccia.
  // Copertina e artista li nasconde il CSS (.is-ended, messa da
  // setEnded): al loro posto il vinile di footer.php.
  function showIdleBar() {
    trackEl.textContent = 'Nessuna riproduzione';
    artistEl.textContent = '';
    document.title = 'Music Archive';
    const coverLink = document.getElementById('sp-cover-link');
    if (coverLink) coverLink.removeAttribute('href');
  }

  function updateUI() {
    const t = playlist[cursor];
    if (!t) return;
    if (listenEnded) {
      showIdleBar();
    } else {
      showTrackInBar(t);
    }

    // Evidenzia riga attiva nella tracklist e aggiorna pulsanti play/pause
    document.querySelectorAll('.track-item').forEach(li => {
      const tid = parseInt(li.dataset.trackId || 0);
      li.classList.remove('track-playing');
      clearElsewhere(li);

      const slot = li.querySelector('.pl-track-playing-icon');
      if (slot) {
        slot.innerHTML = '';
        slot.className = 'pl-track-playing-icon';
        slot.style.display = 'none';
      }

      const albumNum = !slot ? (li.querySelector('.track-index-cell .track-num') || li.querySelector('.text-muted.small')) : null;
      if (albumNum && albumNum.dataset.origText) {
        albumNum.textContent = albumNum.dataset.origText;
        delete albumNum.dataset.origText;
      }

      const btn = li.querySelector('.btn-track-play');
      // Ascolto concluso: nessuna riga è "in riproduzione" né "in ascolto
      // da …"; la riga cade nel ramo finale (play).
      const isCurrent = !listenEnded && tid === t.id;

      if (isCurrent && !rowInContext(li)) {
        // Stesso brano, contesto diverso: segnale leggero, nessuna pausa.
        // Il play della riga avvia questo contesto da questa traccia.
        li.classList.add('track-elsewhere');
        const titleEl = li.querySelector('.fw-semibold');
        if (titleEl) {
          titleEl.dataset.elsewhere = elsewhereLabel();
          // Il titolo qui non avvia nulla: il tooltip lo dice e indica
          // il pulsante che riproduce il brano dal disco.
          if (titleEl.hasAttribute('title') && titleEl.dataset.origTitle === undefined) {
            titleEl.dataset.origTitle = titleEl.title;
            titleEl.title = 'Brano ' + elsewhereLabel() + '. Per ascoltarlo da qui usa il pulsante play della riga.';
          }
        }
        if (btn) { btn.innerHTML = '<i class="bi bi-play-fill"></i>'; btn.title = 'Riproduci da qui'; }
      } else if (isCurrent) {
        li.classList.add('track-playing');
        if (slot) {
          slot.innerHTML = '<span class="bar"></span><span class="bar"></span><span class="bar"></span>';
          slot.className = 'pl-track-playing-icon track-playing-icon';
          slot.style.display = '';
        } else if (albumNum) {
          albumNum.dataset.origText = albumNum.dataset.origText || albumNum.textContent;
          albumNum.innerHTML = '<span class="track-playing-icon" style="display:inline-flex">'
            + '<span class="bar"></span><span class="bar"></span><span class="bar"></span>'
            + '</span>';
        }
        // refreshUI può essere chiamato anche in pausa (navigazione SPA).
        const playingIcon = li.querySelector('.track-playing-icon');
        if (playingIcon) playingIcon.classList.toggle('paused', audio.paused);
        if (btn) {
          btn.innerHTML = audio.paused ? '<i class="bi bi-play-fill"></i>' : '<i class="bi bi-pause-fill"></i>';
          btn.title = audio.paused ? 'Ascolta' : 'Pausa';
        }
      } else {
        if (btn) { btn.innerHTML = '<i class="bi bi-play-fill"></i>'; btn.title = 'Ascolta'; }
      }
    });

    notifyChange();
  }

  function setPlaying(playing) {
    btnPlay.innerHTML = playing
      ? '<i class="bi bi-pause-fill"></i>'
      : '<i class="bi bi-play-fill"></i>';
    // Pausa/riprendi animazione barre
    document.querySelectorAll('.track-playing-icon').forEach(el => {
      el.classList.toggle('paused', !playing);
    });
    // Aggiorna icona pulsante sulla riga attiva
    const t = playlist[cursor];
    if (t) {
      document.querySelectorAll('.track-item').forEach(li => {
        const btn = li.querySelector('.btn-track-play');
        if (!btn) return;
        const tid = parseInt(li.dataset.trackId || 0);
        if (tid === t.id && rowInContext(li)) {
          btn.innerHTML = playing ? '<i class="bi bi-pause-fill"></i>' : '<i class="bi bi-play-fill"></i>';
          btn.title = playing ? 'Pausa' : 'Ascolta';
        }
      });
    }
    // Sincronizza lista playlist se visibile
    if (typeof window.__syncPlaylistListUI === 'function') {
      window.__syncPlaylistListUI();
    }
    // Notifica il cambio di stato play/pausa (usato dal pulsante hero
    // "Riproduci album" per i suoi tre stati). Riusa l'evento esistente.
    notifyChange();
  }
  // Una richiesta nuova invalida le precedenti, anche se erano in fetch.
  // Non chiamata dall'avanzamento naturale: l'audio continua nel dialogo.
  function beginLoadRequest() {
    loadRequest += 1;
    if (pendingReplacement) closeReplacement();
    return loadRequest;
  }

  function queueIds(list) {
    return list.map(t => t && t.id != null ? String(t.id) : null);
  }

  function remainingPlayable() {
    if (listenEnded || cursor < 0 || !playlist[cursor] || !audio.src) return 0;
    return playlist.slice(cursor + 1).filter(t => t && t.src).length;
  }

  function needsReplacementConfirmation(nextData, nextSource) {
    if (!remainingPlayable()) return false;
    // La selezione di un'altra traccia della stessa playlist salvata non
    // perde la coda quando identita', ordine e disponibilita' coincidono.
    // Il confronto usa la coda reale e i dati appena ricevuti dal server,
    // non il contesto visibile della singola traccia (history/album-queue).
    const nextIds = queueIds(nextData.tracks);
    if (queueSource === 'playlist' && (!nextSource || nextSource === 'playlist') &&
      albumMeta.playlistId && nextData.playlistId &&
      String(albumMeta.playlistId) === String(nextData.playlistId) &&
      playlist.length === nextData.tracks.length &&
      queueIds(playlist).every((id, i) => id === nextIds[i]) &&
      playlist.every((t, i) => !!(t && t.src) === !!(nextData.tracks[i] && nextData.tracks[i].src))) {
      return false;
    }
    if (queueSource !== 'album') return true;
    const ids = queueIds(playlist);
    return ids.length !== originalQueueIds.length ||
      ids.some((id, i) => id !== originalQueueIds[i]);
  }

  function updateReplacementMessage() {
    if (!pendingReplacement || !replacementDialog) return;
    const n = remainingPlayable();
    replacementDialog.querySelector('#grz-replace-count').textContent = n
      ? (n === 1 ? 'Hai ancora 1 brano da riprodurre.' : 'Hai ancora ' + n + ' brani da riprodurre.')
      : '';
  }

  function closeReplacement() {
    pendingReplacement = null;
    if (replacementDialog && replacementDialog.open) replacementDialog.close();
  }

  function askReplacement(commit, request) {
    if (!replacementDialog) {
      const dialog = document.createElement('dialog');
      dialog.id = 'grz-replace-queue';
      dialog.className = 'grz-replace-queue';
      dialog.setAttribute('aria-labelledby', 'grz-replace-title');
      dialog.setAttribute('aria-describedby', 'grz-replace-message grz-replace-count');
      dialog.innerHTML = '<h2 id="grz-replace-title">Sostituire la coda?</h2>' +
        '<p id="grz-replace-count"></p>' +
        '<p id="grz-replace-message">Avviando una nuova riproduzione perderai la coda attuale.</p>' +
        '<div class="grz-replace-actions">' +
        '<button type="button" class="btn btn-outline-secondary" data-replace-cancel autofocus>Annulla</button>' +
        '<button type="button" class="btn btn-warning" data-replace-confirm>Sostituisci coda</button></div>';
      // I click del dialogo non devono chiudere il pannello coda.
      dialog.addEventListener('click', e => e.stopPropagation());
      dialog.addEventListener('keydown', e => e.stopPropagation());
      dialog.addEventListener('cancel', e => { e.preventDefault(); closeReplacement(); });
      dialog.querySelector('[data-replace-cancel]').addEventListener('click', closeReplacement);
      dialog.querySelector('[data-replace-confirm]').addEventListener('click', () => {
        const pending = pendingReplacement;
        closeReplacement();
        if (pending && pending.request === loadRequest) pending.commit();
      });
      document.body.appendChild(dialog);
      replacementDialog = dialog;
    }
    // Fail closed nei browser privi di dialog modale: mai perdere la coda.
    if (typeof replacementDialog.showModal !== 'function') {
      if (window.confirm('Sostituire la coda? Avviando una nuova riproduzione perderai la coda attuale.')) commit();
      return;
    }
    pendingReplacement = { commit, request };
    updateReplacementMessage();
    try {
      replacementDialog.showModal();
      replacementDialog.querySelector('[data-replace-cancel]').focus();
    } catch (e) {
      closeReplacement();
      console.warn('[Player] Impossibile mostrare la conferma:', e.message);
    }
  }

  // Tutti i nuovi caricamenti passano qui, prima di scrivere il contesto.
  // options.request: token riservato PRIMA del fetch, se presente.
  // options.beforeStart: applica il contesto solo dopo l'eventuale conferma.
  function load(albumData, startIndex, options) {
    options = options || {};
    const request = options.request === undefined ? beginLoadRequest() : options.request;
    if (request !== loadRequest || !albumData || !Array.isArray(albumData.tracks)) return;
    const index = startIndex === undefined ? 0 : startIndex;
    if (!Number.isInteger(index) || index < 0 || index >= albumData.tracks.length ||
      !albumData.tracks.slice(index).some(t => t && t.src)) return;
    // Congela i dati richiesti: la navigazione SPA non cambia la scelta.
    const data = Object.assign({}, albumData, { tracks: albumData.tracks.map(t => t && Object.assign({}, t)) });
    const commit = () => {
      if (request !== loadRequest) return;
      if (typeof options.beforeStart === 'function') options.beforeStart();
      applyLoad(data, index, options.source);
    };
    if (needsReplacementConfirmation(data, options.source)) askReplacement(commit, request);
    else commit();
  }

  // Caricamento effettivo, raggiungibile solo dopo il controllo.
  function applyLoad(albumData, startIndex, source) {
    // Ogni traccia entra in coda già "vestita" dei propri metadati
    // (artist, cover, albumId), ereditandoli dall'album se non li ha.
    // Così il queue-panel mostra SEMPRE l'artista sotto il titolo — sia
    // per le tracce dell'album di partenza che per quelle accodate da
    // altri album — e il link della cover può seguire la traccia corrente.
    // Copie shallow: non si mutano gli oggetti di window.__album.
    playlist = albumData.tracks.map(function (t) {
      if (!t) return t;
      return Object.assign({}, t, {
        artist:  t.artist  || albumData.artist || '',
        cover:   t.cover   || albumData.cover  || '',
        albumId: t.albumId || albumData.id     || null
      });
    });
    albumMeta = {
      id: albumData.id || null,
      playlistId: albumData.playlistId || null,
      cover: albumData.cover || '',
      artist: albumData.artist || ''
    };
    queueSource = source || (albumData.playlistId ? 'playlist' : (albumData.id ? 'album' : 'manual'));
    originalQueueIds = queueIds(playlist);
    cursor = (startIndex !== undefined) ? startIndex : 0;
    // Aggiorna stato globale — fonte unica di verità
    if (!window.__PlaylistState) window.__PlaylistState = {};
    window.__PlaylistState.id = albumData.playlistId || null;
    window.__PlaylistState.tracks = playlist.slice();
    window.__PlaylistState.cursor = cursor;
    // Se è un album (non playlist) nascondi il contesto playlist nel player
    if ((albumData.id && !albumData.playlistId) || fromHistory(playlist[cursor])) {
      if (window.PlaylistPlayer && typeof window.PlaylistPlayer.clearContext === 'function') {
        window.PlaylistPlayer.clearContext();
      }
    }
    // Un eventuale Annulla di "Rimuovi tutto" appartiene alla vecchia coda.
    document.dispatchEvent(new CustomEvent('player:queue-replaced'));
    playAt(cursor);
  }

  function playAt(index) {
    if (index < 0 || index >= playlist.length) return;

    // Cerca la prima traccia con src valido nella direzione richiesta
    // (necessario per lo skip automatico delle tracce senza file audio)
    const step = (index >= cursor || cursor === -1) ? 1 : -1;
    let target = -1;
    let i = index;
    while (i >= 0 && i < playlist.length) {
      if (playlist[i] && playlist[i].src) { target = i; break; }
      i += step;
    }

    // Nessuna traccia riproducibile trovata in quella direzione:
    if (target === -1) {
      resetPlayerState('no-playable-track');
      return;
    }
    cursor = target;
    const t = playlist[cursor];

    if (!t || !t.src) {
      return;
    }

    // Nuova traccia in avvio: l'eventuale ascolto concluso è superato,
    // updateUI() deve evidenziare subito la riga.
    setEnded(false);
    resetListenState();
    syncSourceContext(t);
    audio.src = t.src;
    audio.load();
    // Il righello si ricostruisce su loadedmetadata con la nuova durata
    clearRuler();
    safePlay();

    // Nota: lo stop del player YouTube non è più chiamato qui.
    // È gestito dalla regola unica nel listener 'play' dell'elemento audio,
    // che scatta quando safePlay() va effettivamente in riproduzione.

    updateUI();
    show();
  }

  // Esposto per la tracklist in detail.php
  function playTrack(trackId) {
    const idx = playlist.findIndex(t => t.id === trackId);
    if (idx !== -1) { beginLoadRequest(); playAt(idx); return; }
    // fallback: carica dall'album corrente se disponibile
    if (window.__album) { load(window.__album); }
  }

  // Accoda una traccia in fondo alla coda di riproduzione, anche se
  // appartiene a un album diverso da quello in riproduzione.
  // La traccia DEVE portarsi dietro i propri metadati (artist, cover):
  // updateUI e queue-panel usano t.artist/t.cover con fallback su
  // albumMeta, quindi una traccia "estranea" senza metadati propri
  // erediterebbe artista e cover sbagliati.
  //
  // Una traccia già ascoltata (prima della corrente) non viene copiata:
  // si sposta dai "Già ascoltati" in fondo alla coda. Così ogni id resta
  // in coda una sola volta, come richiedono playTrack e l'evidenziazione.
  //
  // placement: 'next' = subito dopo il corrente (LIFO); default = fondo.
  // track: { id, position, title, src, artist, cover, albumId? }
  // Ritorna: 'playing'   → player fermo o coda finita, la traccia è
  //                        partita subito
  //          'queued'    → aggiunta (o rimessa) in fondo senza
  //                        interrompere l'ascolto
  //          'duplicate' → è la traccia in ascolto o è già tra le
  //                        successive
  //          'invalid'   → traccia senza src o senza id
  function enqueue(track, placement) {
    const asNext = placement === 'next';
    if (!track || !track.src || !track.id) return 'invalid';

    // Player fermo, coda vuota o coda finita (play spento) → comportati
    // come un load a traccia singola: il brano parte subito
    if (!playlist.length || cursor === -1 || listenEnded) {
      load({
        id: fromHistory(track) ? null : (track.albumId || null),
        cover: track.cover || '',
        artist: track.artist || '',
        tracks: [track]
      }, 0, { source: 'manual' });
      return 'playing';
    }

    const existing = playlist.findIndex(t => t && t.id === track.id);
    if (existing !== -1) {
      if (existing === cursor || (!asNext && existing > cursor)) return 'duplicate';
      if (asNext && existing > cursor) {
        // Una traccia già tra i successivi viene spostata, non duplicata.
        // Conserva la provenienza originale quando è già riproducibile.
        if (existing === cursor + 1 && playlist[existing].src) return 'duplicate';
        const moved = playlist.splice(existing, 1)[0];
        playlist.splice(cursor + 1, 0, moved.src ? moved : Object.assign({}, moved, { src: track.src }));
      } else {
        // Precedente: esce dalla posizione originale. Il cursore scala
        // di uno, senza cambiare la traccia in ascolto.
        const moved = playlist.splice(existing, 1)[0];
        cursor -= 1;
        const item = fromHistory(track)
          ? Object.assign({}, moved, { queueOrigin: 'history' })
          : (fromAlbumQueue(track) ? Object.assign({}, moved, track) : moved);
        if (asNext) playlist.splice(cursor + 1, 0, item.src ? item : Object.assign({}, item, { src: track.src }));
        else playlist.push(item);
      }
    } else {
      if (asNext) playlist.splice(cursor + 1, 0, Object.assign({}, track));
      else playlist.push(Object.assign({}, track));
    }

    beginLoadRequest();
    // Sincronizza stato globale (stessa disciplina di setPlaylist)
    if (window.__PlaylistState) {
      window.__PlaylistState.tracks = playlist.slice();
      window.__PlaylistState.cursor = cursor;
    }

    notifyChange();
    return 'queued';
  }

  // Riproduce subito una traccia scelta dalla cronologia degli ascolti,
  // senza far tornare indietro la coda. La traccia va subito dopo quella
  // corrente e parte; gli altri brani restano nel loro ordine.
  //  - player fermo, coda vuota o coda finita: come enqueue(), il brano
  //    parte da solo;
  //  - già in coda (tra i già ascoltati o tra i successivi): esce dalla
  //    sua posizione, così ogni id resta in coda una sola volta, e
  //    conserva la sua provenienza. Un brano del disco o della playlist
  //    in ascolto resta di quel disco o di quella playlist: contesto,
  //    pulsante "Riproduci album" ed evidenziazione non cambiano. Solo un
  //    brano che entra da fuori è marcato come cronologia;
  //  - traccia corrente: nessuna operazione (niente riavvio, il
  //    conteggio dell'ascolto in corso resta valido).
  // L'avvio passa da playAt(), come ogni altro cambio di traccia.
  //
  // Ritorna: 'playing' | 'current' | 'invalid'
  function playNow(track) {
    if (!track || !track.src || !track.id) return 'invalid';

    if (!playlist.length || cursor === -1 || listenEnded) {
      enqueue(track);
      return 'playing';
    }

    const existing = playlist.findIndex(t => t && t.id === track.id);
    if (existing === cursor) return 'current';

    beginLoadRequest();
    let item;
    if (existing !== -1) {
      const moved = playlist.splice(existing, 1)[0];
      // La traccia tolta stava prima della corrente: il cursore scala di
      // uno e continua a indicare la stessa traccia.
      if (existing < cursor) cursor -= 1;
      item = moved.src ? moved : Object.assign({}, moved, { src: track.src });
    } else {
      item = Object.assign({}, track);
    }

    playlist.splice(cursor + 1, 0, item);

    // Sincronizza stato globale (stessa disciplina di setPlaylist)
    if (window.__PlaylistState) {
      window.__PlaylistState.tracks = playlist.slice();
    }

    playAt(cursor + 1);

    if (window.__PlaylistState) {
      window.__PlaylistState.cursor = cursor;
    }
    return 'playing';
  }

  // Riempimento barre seek e volume con gradiente inline
  function updateFill(input, activeColor) {
    const pct = (parseFloat(input.value) / parseFloat(input.max || 100)) * 100;
    input.style.background =
      `linear-gradient(to right, ${activeColor} ${pct}%, rgba(255,255,255,0.15) ${pct}%)`;
  }

  // -------------------------------------------------------
  // Barra di avanzamento, tempi, righello, ripeti
  // -------------------------------------------------------

  // Riempimento della barra: ascoltato in ambra, porzione già caricata
  // appena più chiara, resto della traccia sul fondo.
  function seekFill() {
    if (!seek) return;
    const d = audio.duration;
    // A coda finita la barra è vuota: niente posizione né buffer
    const hasDur = !listenEnded && !!d && isFinite(d);
    const pct = hasDur
      ? Math.min(100, (audio.currentTime / d) * 100)
      : (parseFloat(seek.value) / SEEK_MAX) * 100;
    let buf = pct;
    if (hasDur && audio.buffered) {
      for (let i = 0; i < audio.buffered.length; i++) {
        if (audio.buffered.start(i) <= audio.currentTime + 0.5 &&
          audio.buffered.end(i) >= audio.currentTime) {
          buf = Math.max(buf, Math.min(100, (audio.buffered.end(i) / d) * 100));
        }
      }
    }
    seek.style.background =
      'linear-gradient(to right, ' +
      ACCENT_DEEP + ' 0%, ' + ACCENT + ' ' + pct + '%, ' +
      'rgba(255,255,255,0.16) ' + pct + '%, rgba(255,255,255,0.16) ' + buf + '%, ' +
      'rgba(255,255,255,0.09) ' + buf + '%)';
  }

  // Tempo corrente a sinistra; a destra durata oppure tempo residuo
  function renderTimes() {
    if (listenEnded) {
      if (timeCur) timeCur.textContent = '0:00';
      if (timeDur) timeDur.textContent = '0:00';
      return;
    }
    const d = audio.duration;
    if (!d || !isFinite(d)) return;
    const cur = Math.min(audio.currentTime, d);
    if (timeCur) timeCur.textContent = fmt(cur);
    if (timeDur) timeDur.textContent = showRemaining ? '−' + fmt(d - cur) : fmt(d);
  }

  function updateTimeToggleLabel() {
    if (!timeToggle) return;
    const label = showRemaining
      ? 'Tempo residuo. Mostra la durata'
      : 'Durata. Mostra il tempo residuo';
    timeToggle.title = label;
    timeToggle.setAttribute('aria-label', label);
  }

  // Righello: una tacca per minuto sotto la barra. Per brani lunghi
  // il passo sale a 5 o 10 minuti, così le tacche restano leggibili.
  function clearRuler() {
    rulerTicks = [];
    if (ruler) ruler.innerHTML = '';
  }

  function buildRuler() {
    clearRuler();
    const d = audio.duration;
    if (!ruler || !d || !isFinite(d)) return;
    const step = d <= 1200 ? 60 : (d <= 3600 ? 300 : 600);
    const frag = document.createDocumentFragment();
    for (let at = step; at < d - 1; at += step) {
      const left = ((at / d) * 100) + '%';
      const tick = document.createElement('span');
      tick.className = 'sp-tick';
      tick.style.left = left;
      const label = document.createElement('span');
      label.className = 'sp-tick-label';
      label.style.left = left;
      label.textContent = String(at / 60);
      frag.appendChild(tick);
      frag.appendChild(label);
      rulerTicks.push({ el: tick, at: at });
    }
    ruler.appendChild(frag);
    updateTicks();
  }

  function updateTicks() {
    const t = audio.currentTime;
    for (let i = 0; i < rulerTicks.length; i++) {
      rulerTicks[i].el.classList.toggle('is-past', t >= rulerTicks[i].at);
    }
  }

  // Etichetta di "precedente" coerente con quello che farà il clic
  function updatePrevLabel() {
    if (!btnPrev) return;
    const restarts = !!audio.src && audio.currentTime > RESTART_THRESHOLD;
    if (restarts === prevRestarts) return;
    prevRestarts = restarts;
    const label = restarts ? 'Ricomincia la traccia' : 'Traccia precedente';
    btnPrev.title = label;
    btnPrev.setAttribute('aria-label', label);
  }

  // Aggiorna barra, tempi e righello dopo uno spostamento della posizione
  function syncPosition() {
    if (seek && audio.duration && isFinite(audio.duration)) {
      seek.value = Math.round((audio.currentTime / audio.duration) * SEEK_MAX);
    }
    seekFill();
    renderTimes();
    updateTicks();
    updatePrevLabel();
  }

  // Riporta la traccia corrente a 0:00 mantenendo play o pausa
  function restartCurrent() {
    try { audio.currentTime = 0; } catch (e) { }
    syncPosition();
    if (timeCur) {
      timeCur.classList.remove('sp-restart');
      void timeCur.offsetWidth;
      timeCur.classList.add('sp-restart');
      setTimeout(function () { timeCur.classList.remove('sp-restart'); }, 650);
    }
  }

  // Prima traccia riproducibile della coda (per "ripeti la coda")
  function firstPlayable() {
    for (let i = 0; i < playlist.length; i++) {
      if (playlist[i] && playlist[i].src) return i;
    }
    return -1;
  }

  // Fine coda senza ripetizione (album, playlist, Instant Mix o coda
  // composta a mano): la barra resta visibile con "Nessuna riproduzione"
  // e i comandi di trasporto spenti. Lo stop resta il modo per chiuderla.
  // updateUI() riporta le righe al numero, svuota la barra ed emette
  // player:changed, su cui si aggiornano pulsante hero, righe
  // dell'Instant Mix e pannello coda.
  function endOfQueue() {
    setEnded(true);
    try { audio.pause(); } catch (e) { }
    try { audio.currentTime = 0; } catch (e) { }
    if (seek) seek.value = 0;
    clearRuler();
    hideHover();
    syncPosition();
    if (playlist[cursor]) {
      updateUI();
    } else {
      notifyChange();
    }
    // Le viste delle playlist (Panoramica, elenco, dettaglio) leggono
    // context() e PlaylistPlayer.activeId(), che a coda finita non
    // indicano più nessuna playlist. L'evento 'pause' le ha già
    // aggiornate un istante prima, quando l'ascolto non era ancora
    // concluso: vanno riallineate qui.
    if (typeof window.__syncPlaylistListUI === 'function') {
      window.__syncPlaylistListUI();
    }
    if (typeof window.__syncPlayAllBtn === 'function') {
      window.__syncPlayAllBtn();
    }
  }

  // Ripeti la traccia usa audio.loop: a fine brano il browser riparte
  // da 0:00 senza emettere 'ended', quindi coda, liste e pannello non
  // vedono alcun cambio di traccia. Precedente/successiva funzionano
  // normalmente perché passano da playAt().
  function applyRepeat() {
    audio.loop = (repeatMode === 'one');
    if (!btnRepeat) return;
    const label = REPEAT_LABELS[repeatMode];
    btnRepeat.dataset.mode = repeatMode;
    btnRepeat.classList.toggle('is-on', repeatMode !== 'off');
    btnRepeat.setAttribute('aria-pressed', repeatMode !== 'off' ? 'true' : 'false');
    btnRepeat.title = label;
    btnRepeat.setAttribute('aria-label', label);
  }

  function hideHover() {
    if (hoverLine) hoverLine.hidden = true;
    if (hoverTip) hoverTip.hidden = true;
  }

  function ratioAt(e) {
    const rect = seek.getBoundingClientRect();
    if (!rect.width) return null;
    return Math.min(1, Math.max(0, (e.clientX - rect.left) / rect.width));
  }

  // Audio events
  audio.addEventListener('play', () => {
    // Avvio diretto dell'audio a coda finita, senza passare dai comandi
    // del player: tasti multimediali, controlli del browser o del
    // sistema (Chrome, Centro di Controllo). Riprenderebbe l'ultimo
    // brano: si rimette subito in pausa, come il pulsante play spento.
    // Viene prima della regola su YouTube: un avvio ignorato non deve
    // fermare un video aperto.
    if (listenEnded) {
      audio.pause();
      return;
    }
    // Regola unica di mutua esclusione: qualsiasi avvio dell'audio nativo
    // (btnPlay, spacebar, toggle traccia, playAt) chiude il player YouTube.
    // L'evento 'play' scatta per ogni play() da qualsiasi punto del codice,
    // quindi nessun entry-point presente o futuro può bypassare la regola.
    if (window.YTPlayer && typeof window.YTPlayer.stopVideo === 'function') {
      window.YTPlayer.stopVideo();
    }
    setPlaying(true);
  });
  audio.addEventListener('pause', () => setPlaying(false));
  audio.addEventListener('ended', () => {
    // Cerca la prossima traccia con src valido, saltando quelle senza file audio.
    // Se non esiste, la playlist è davvero conclusa.
    let next = cursor + 1;

    while (next < playlist.length && !(playlist[next] && playlist[next].src)) {
      next++;
    }

    if (next < playlist.length) {
      playAt(next);
      return;
    }

    // Ripeti la coda: riparte dalla prima traccia con file audio
    if (repeatMode === 'all') {
      const first = firstPlayable();
      if (first !== -1) {
        playAt(first);
        return;
      }
    }

    endOfQueue();
  });
  audio.addEventListener('timeupdate', () => {
    if (!audio.duration) return;
    syncPosition();
    trackListenProgress();
  });
  audio.addEventListener('seeking', () => {
    // Solo un ritorno sotto 1s, dopo un ascolto valido, riapre il conteggio.
    reopenCountedPlay();
    listenState.last = null;
  });
  audio.addEventListener('loadedmetadata', () => {
    renderTimes();
    buildRuler();
    seekFill();
  });
  // Avanzamento del buffer: aggiorna la porzione già caricata
  audio.addEventListener('progress', seekFill);

  // Controls
  btnPlay.addEventListener('click', () => {
    if (!audio.src) return;
    // Coda finita: play è spento (setEnded); il controllo copre anche
    // un clic arrivato prima che il pulsante fosse disattivato
    if (listenEnded) return;
    audio.paused ? safePlay() : audio.pause();
  });
  btnPrev.addEventListener('click', () => {
    beginLoadRequest();
    // Oltre i primi secondi "precedente" riavvia la traccia corrente:
    // un clic la riascolta, due clic ravvicinati tornano indietro.
    if (audio.src && audio.currentTime > RESTART_THRESHOLD) {
      restartCurrent();
      return;
    }
    // Cerca indietro la precedente traccia con src valido
    let prev = cursor - 1;
    while (prev >= 0 && !(playlist[prev] && playlist[prev].src)) { prev--; }
    if (prev >= 0) {
      playAt(prev);
    } else if (audio.src) {
      // Prima traccia della coda: riparte da 0:00
      restartCurrent();
    }
  });
  btnNext.addEventListener('click', () => {
    beginLoadRequest();
    // Cerca avanti la prossima traccia con src valido
    let next = cursor + 1;
    while (next < playlist.length && !(playlist[next] && playlist[next].src)) { next++; }
    if (next < playlist.length) playAt(next);
  });
  btnStop.addEventListener('click', () => resetPlayerState('stopped'));

  seek.addEventListener('input', () => {
    if (audio.duration) audio.currentTime = (seek.value / SEEK_MAX) * audio.duration;
    seekFill();
    renderTimes();
    updateTicks();
    updatePrevLabel();
  });

  // Tap-to-seek per touch: iOS Safari non sposta il valore di un
  // range al tap sulla track (richiede il drag del thumb), ma sulla
  // progress line mobile il thumb è invisibile. Il tap posiziona
  // direttamente; il drag successivo prosegue nativo perché il thumb
  // finisce sotto il dito. Limitato a pointerType touch: col mouse
  // il click sulla track funziona già nativamente.
  seek.addEventListener('pointerdown', (e) => {
    if (e.pointerType !== 'touch') return;
    if (listenEnded || !audio.duration) return;
    const rect = seek.getBoundingClientRect();
    if (!rect.width) return;
    let ratio = (e.clientX - rect.left) / rect.width;
    ratio = Math.min(1, Math.max(0, ratio));
    seek.value = Math.round(ratio * SEEK_MAX);
    audio.currentTime = ratio * audio.duration;
    seekFill();
    renderTimes();
    updateTicks();
    updatePrevLabel();
  });

  // Area attorno alla barra (alta 44px): con il mouse il clic sposta la
  // posizione anche fuori dai 6px della traccia, e il passaggio mostra
  // linea guida e tempo del punto indicato. Sull'input il clic nativo
  // funziona già e non viene toccato. Solo mouse: su touch vale il
  // tap-to-seek qui sopra.
  if (seekWrap) {
    seekWrap.addEventListener('pointermove', (e) => {
      if (e.pointerType !== 'mouse' || !hoverLine || !hoverTip) return;
      if (listenEnded) { hideHover(); return; }
      const d = audio.duration;
      const ratio = ratioAt(e);
      if (!d || !isFinite(d) || ratio === null) { hideHover(); return; }
      const left = (ratio * 100) + '%';
      hoverLine.style.left = left;
      hoverTip.style.left = left;
      hoverTip.textContent = fmt(ratio * d);
      hoverLine.hidden = false;
      hoverTip.hidden = false;
    });
    seekWrap.addEventListener('pointerleave', hideHover);
    seekWrap.addEventListener('pointerdown', (e) => {
      if (e.pointerType !== 'mouse' || e.button !== 0) return;
      if (listenEnded || e.target === seek) return;
      const d = audio.duration;
      if (!d || !isFinite(d)) return;
      const ratio = ratioAt(e);
      if (ratio === null) return;
      audio.currentTime = ratio * d;
      syncPosition();
    });
  }

  // Ripeti: disattivato → coda → traccia → disattivato
  if (btnRepeat) {
    btnRepeat.addEventListener('click', () => {
      const i = REPEAT_MODES.indexOf(repeatMode);
      repeatMode = REPEAT_MODES[(i + 1) % REPEAT_MODES.length];
      writePref(REPEAT_KEY, repeatMode);
      applyRepeat();
    });
  }

  // Clic sul tempo a destra: alterna durata e tempo residuo
  if (timeToggle) {
    timeToggle.addEventListener('click', () => {
      showRemaining = !showRemaining;
      writePref(REMAINING_KEY, showRemaining ? '1' : '0');
      updateTimeToggleLabel();
      renderTimes();
    });
  }

  // Stato iniziale da preferenze salvate
  applyRepeat();
  updateTimeToggleLabel();
  updatePrevLabel();

  // Volume
  const volSlider = document.getElementById('sp-volume');
  const btnMute = document.getElementById('sp-mute');
  let lastVol = 1;

  if (volSlider) {
    volSlider.value = 100; // inizializza al massimo
    updateFill(volSlider, 'rgba(255,255,255,0.55)');
    volSlider.addEventListener('input', () => {
      audio.volume = volSlider.value / 100;
      updateVolIcon(audio.volume);
      updateFill(volSlider, 'rgba(255,255,255,0.55)');
    });
  }

  if (btnMute) {
    btnMute.addEventListener('click', () => {
      if (audio.volume > 0) {
        lastVol = audio.volume;
        audio.volume = 0;
        if (volSlider) volSlider.value = 0;
      } else {
        audio.volume = lastVol;
        if (volSlider) volSlider.value = Math.round(lastVol * 100);
      }
      updateVolIcon(audio.volume);
      if (volSlider) updateFill(volSlider, 'rgba(255,255,255,0.55)');
    });
  }

  function updateVolIcon(v) {
    if (!btnMute) return;
    if (v === 0) btnMute.innerHTML = '<i class="bi bi-volume-mute-fill"></i>';
    else if (v < 0.4) btnMute.innerHTML = '<i class="bi bi-volume-down-fill"></i>';
    else btnMute.innerHTML = '<i class="bi bi-volume-up-fill"></i>';
  }

  return {
    load,
    beginLoadRequest,
    isLoadRequestCurrent: request => request === loadRequest,
    playTrack,
    enqueue,
    playNow,
    refreshUI: updateUI,
    currentSrc: () => audio.src,
    currentIndex: () => cursor,
    // A ascolto concluso nessuna traccia è "corrente" per le pagine
    // (pulsante hero, Instant Mix, playlist): restituisce null.
    currentTrackId: () => (!listenEnded && playlist[cursor] ? playlist[cursor].id : null),
    // Contesto caricato: "playlist:ID", "album:ID" oppure '' se fermo o
    // Instant Mix. "history" e "album-queue" sono contesti interni per
    // voci accodate indipendentemente: non sono etichette dell'interfaccia.
    // A coda finita nessun contesto è attivo: la coda resta in memoria,
    // ma le pagine devono offrire "Riproduci" e non "Riprendi". Il
    // contesto interno (albumMeta) non viene toccato e torna valido
    // appena la coda riparte (es. da una riga del pannello).
    context: () => ((cursor === -1 || listenEnded) ? '' : currentContext()),
    // Stato play/pausa e traccia corrente: usati dal pulsante hero
    // "Riproduci album" per calcolare i suoi tre stati.
    isPlaying: () => !!(audio.src && !audio.paused),
    hasTrackLoaded: () => !!audio.src,
    currentTrack: () => (listenEnded ? null : (playlist[cursor] || null)),
    // Coda finita, player ancora caricato sull'ultima traccia
    isEnded: () => listenEnded,
    // Toggle play/pausa dall'esterno (pulsante hero). Non avvia nulla se
    // non c'è una sorgente caricata: in quel caso il chiamante fa load().
    togglePlay: () => {
      if (!audio.src) return;
      if (listenEnded) return;
      if (audio.paused) { safePlay(); } else { audio.pause(); }
    },
    // Restituisce copia dell'array playlist corrente (per reorderQueue)
    getPlaylist: () => playlist.slice(),
    // Sostituisce la playlist in memoria mantenendo cursor sulla traccia corrente.
    // Aggiorna anche window.__PlaylistState.tracks come fonte unica di verità.
    setPlaylist: (newList) => {
      beginLoadRequest();
      if (!newList || !newList.length) {
        playlist = [];
        cursor = -1;

        if (window.__PlaylistState) {
          window.__PlaylistState.tracks = [];
          window.__PlaylistState.cursor = -1;
        }

        notifyChange();
        return;
      }

      const currentId = playlist[cursor] ? playlist[cursor].id : null;

      // Un riordino o un refresh conserva la provenienza delle voci
      // ancora presenti, anche quando il server restituisce nuovi oggetti.
      const origins = new Map(playlist.filter(independentSource).map(t => [t.id, t]));
      playlist = newList.map(t => {
        const previous = t && origins.get(t.id);
        if (!previous) return t;
        if (fromAlbumQueue(previous)) {
          return Object.assign({}, t, { queueOrigin: 'album', albumId: previous.albumId });
        }
        return Object.assign({}, t, { queueOrigin: 'history' });
      });

      if (currentId !== null) {
        const newIdx = playlist.findIndex(t => t && t.id === currentId);

        if (newIdx !== -1) {
          cursor = newIdx;
        } else {
          // La traccia corrente è stata rimossa dalla playlist.
          // Mantiene il cursore dentro i limiti per evitare riferimenti invalidi.
          cursor = Math.min(cursor, playlist.length - 1);
        }
      } else {
        cursor = Math.min(Math.max(cursor, 0), playlist.length - 1);
      }

      if (cursor < 0 || cursor >= playlist.length) {
        cursor = playlist.length ? 0 : -1;
      }

      // Sincronizza stato globale
      if (window.__PlaylistState) {
        window.__PlaylistState.tracks = playlist.slice();
        window.__PlaylistState.cursor = cursor;
      }

      notifyChange();
    }
  };
})();

// -------------------------------------------------------
// Menu condiviso per l'accodamento di una singola traccia (album / cronologia).
// Portale in body: non viene tagliato dagli overflow della tracklist o della coda.
// -------------------------------------------------------
window.GrzQueueMenu = (function () {
  let active = null;
  const feedbackTimers = new WeakMap();

  function close(restoreFocus = false) {
    if (!active) return;
    const { anchor, menu, observer } = active;
    active = null;
    observer.disconnect();
    anchor.setAttribute('aria-expanded', 'false');
    menu.remove();
    if (restoreFocus && anchor.isConnected) anchor.focus({ preventScroll: true });
  }

  // La scelta ha senso solo se esiste almeno una posizione successiva.
  // I Precedenti non contano; la pausa non equivale a coda terminata.
  // Conserviamo la scelta anche per voci successive senza audio: next e
  // fondo possono comunque cambiare l'ordine o recuperare una sorgente.
  function placementState() {
    if (typeof Player === 'undefined' || typeof Player.getPlaylist !== 'function' ||
      Player.isEnded()) return { hasSuccessors: false, currentId: null };
    const list = Player.getPlaylist();
    const cur = Player.currentIndex();
    if (cur < 0 || !list[cur]) return { hasSuccessors: false, currentId: null };
    return { hasSuccessors: list.slice(cur + 1).some(Boolean), currentId: list[cur].id };
  }

  function hasPlacementChoice(trackId, state = placementState()) {
    return state.hasSuccessors && trackId !== state.currentId;
  }

  function syncAnchor(anchor, trackId, state = placementState()) {
    if (active && active.anchor === anchor) return;
    if (hasPlacementChoice(trackId, state)) {
      anchor.setAttribute('aria-haspopup', 'menu');
      anchor.setAttribute('aria-expanded', 'false');
    } else {
      anchor.removeAttribute('aria-haspopup');
      anchor.removeAttribute('aria-expanded');
    }
  }

  // Mobile: le due voci esistenti diventano una sola quando equivalenti.
  // Non si ricrea il menu Bootstrap e non si alterano le altre azioni.
  function syncAlbumControls() {
    const host = document.getElementById('tracklistPlayer');
    if (!host) return;
    const state = placementState();
    host.querySelectorAll('.btn-enqueue-track:not([data-queue-placement])').forEach(btn => {
      syncAnchor(btn, Number(btn.dataset.trackId), state);
    });
    host.querySelectorAll('.btn-enqueue-track[data-queue-placement="end"]').forEach(btn => {
      const menu = btn.closest('.track-menu-list');
      const next = menu && menu.querySelector('.btn-enqueue-track[data-queue-placement="next"]');
      const label = btn.querySelector('[data-queue-label]');
      if (!next || !label) return;
      const choice = hasPlacementChoice(Number(btn.dataset.trackId), state);
      next.closest('li').classList.toggle('d-none', !choice);
      const text = choice ? 'Aggiungi in fondo alla coda' : 'Aggiungi alla coda';
      if (label.textContent !== text) label.textContent = text;
    });
  }

  function request(anchor, trackId, choose) {
    if (!anchor || !anchor.isConnected) return;
    if (hasPlacementChoice(trackId)) { syncAnchor(anchor, trackId); open(anchor, choose); return; }
    const hadFocus = document.activeElement === anchor;
    close(false);
    syncAnchor(anchor, trackId);
    const live = choose('end');
    if (hadFocus && live && live.isConnected) live.focus({ preventScroll: true });
  }

  function open(anchor, choose) {
    if (!anchor || !anchor.isConnected) return;
    if (active && active.anchor === anchor) { close(true); return; }
    close(false);
    const menu = document.createElement('div');
    menu.id = 'grz-queue-placement';
    menu.className = 'grz-queue-placement' + (anchor.closest('#queue-panel') ? ' is-queue' : '');
    menu.setAttribute('role', 'menu');
    menu.setAttribute('aria-label', 'Aggiungi alla coda');
    menu.innerHTML = '<button type="button" role="menuitem" data-placement="next"><i class="bi bi-list-ol" aria-hidden="true"></i>Riproduci come successivo</button>' +
      '<button type="button" role="menuitem" data-placement="end"><i class="bi bi-plus-lg" aria-hidden="true"></i>Aggiungi in fondo alla coda</button>';
    document.body.appendChild(menu);
    const observer = new MutationObserver(() => { if (!anchor.isConnected) close(false); });
    active = { anchor, menu, observer };
    observer.observe(document.body, { childList: true, subtree: true });
    anchor.setAttribute('aria-expanded', 'true');
    const r = anchor.getBoundingClientRect();
    const player = document.getElementById('sticky-player');
    const pr = player && player.getBoundingClientRect();
    const bottom = pr && pr.height > 0 && pr.top > 0 ? Math.min(window.innerHeight, pr.top) : window.innerHeight;
    const w = menu.offsetWidth, h = menu.offsetHeight;
    menu.style.left = Math.max(8, Math.min(r.right - w, window.innerWidth - w - 8)) + 'px';
    const y = r.bottom + 5 + h <= bottom - 8 ? r.bottom + 5 : r.top - h - 5;
    menu.style.top = Math.max(8, Math.min(y, bottom - h - 8)) + 'px';
    const buttons = Array.from(menu.querySelectorAll('button'));
    buttons[0].focus({ preventScroll: true });
    menu.addEventListener('click', e => {
      e.stopPropagation();
      const button = e.target.closest('[data-placement]');
      if (!button || !active) return;
      const keyboard = e.detail === 0;
      const valid = anchor.isConnected;
      close(false);
      if (!valid) return;
      const live = choose(button.dataset.placement);
      if (keyboard && live && live.isConnected) live.focus({ preventScroll: true });
    });
    menu.addEventListener('keydown', e => {
      const i = buttons.indexOf(document.activeElement);
      if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); close(true); return; }
      if (e.key === 'Tab') { close(true); return; }
      if (['ArrowDown', 'ArrowUp', 'Home', 'End'].includes(e.key)) {
        e.preventDefault(); e.stopPropagation();
        const n = e.key === 'Home' ? 0 : e.key === 'End' ? buttons.length - 1 : (i + (e.key === 'ArrowDown' ? 1 : -1) + buttons.length) % buttons.length;
        buttons[n].focus({ preventScroll: true });
      }
      if (e.key === ' ' || e.key === 'Enter') e.stopPropagation();
    });
  }

  document.addEventListener('click', e => {
    if (!active || active.menu.contains(e.target) || active.anchor.contains(e.target)) return;
    // Il clic chiude il menu, non il pannello flottante che lo ospitava.
    e.grzQueueMenuDismissed = !!active.anchor.closest('#queue-panel');
    close(false);
  }, true);
  document.addEventListener('scroll', () => close(false), true);
  window.addEventListener('resize', () => close(false));
  document.addEventListener('player:queue-replaced', () => close(false));

  function feedback(btn, result) {
    if (!btn || !['queued', 'playing', 'duplicate'].includes(result)) return;
    let prev = feedbackTimers.get(btn);
    if (prev) clearTimeout(prev.timer);
    const icon = btn.querySelector('i');
    const original = prev ? prev.original : (icon ? icon.className : '');
    btn.classList.remove('enqueue-ok', 'enqueue-dup');
    if (icon) icon.className = original;
    void btn.offsetWidth;
    const ok = result !== 'duplicate';
    btn.classList.add(ok ? 'enqueue-ok' : 'enqueue-dup');
    if (ok && icon) icon.className = 'bi bi-check-lg';
    const timer = setTimeout(() => {
      btn.classList.remove('enqueue-ok', 'enqueue-dup');
      if (icon) icon.className = original;
      feedbackTimers.delete(btn);
    }, ok ? 1200 : 800);
    feedbackTimers.set(btn, { timer, original });
  }
  document.addEventListener('player:changed', syncAlbumControls);
  document.addEventListener('show.bs.dropdown', e => {
    if (e.target.closest && e.target.closest('#tracklistPlayer .track-menu')) syncAlbumControls();
  });
  return { open, request, syncAnchor, syncAlbumControls, close, feedback, closeWithin: host => { if (active && host && host.contains(active.anchor)) close(false); } };
})();

// -------------------------------------------------------
// Spacebar → toggle play/pause del player sticky
// Lo spazio resta al campo attivo solo dove serve scrivere o
// spuntare (campi di testo, textarea, select, checkbox, elementi
// editabili). Su barra di avanzamento, volume, pulsanti e link fa
// solo play/pausa:
// - se un componente ha già gestito il tasto (es. riga della coda,
//   che chiama preventDefault) non si interviene, evitando il doppio
//   comando;
// - l'elemento attivo perde il focus: Chrome attiva i pulsanti con lo
//   spazio al rilascio del tasto (keyup), quindi senza blur il pulsante
//   cliccato per ultimo ripremerebbe play/pausa annullando la pausa, e
//   il contorno di focus resterebbe acceso;
// - tenendo premuto lo spazio non si alterna play/pausa a raffica.
// -------------------------------------------------------
document.addEventListener('keydown', function (e) {
  if (!(e.code === 'Space' || e.key === ' ')) return;
  if (e.defaultPrevented) return;
  if (e.ctrlKey || e.metaKey || e.altKey) return;

  var el = document.activeElement;
  if (el && el.isContentEditable) return;
  // Menu "successivo / in fondo" aperto: lo spazio sceglie la voce con il
  // focus. I pulsanti + (tracklist e Cronologia) seguono invece la regola
  // di tutti i pulsanti: dopo un clic, lo spazio fa play/pausa e non
  // ripreme il +.
  if (el && el.closest('#grz-queue-placement')) return;
  var tag = el ? el.tagName : '';
  if (tag === 'TEXTAREA' || tag === 'SELECT') return;
  // Tra gli input solo lo slider (seek, volume) passa al player
  if (tag === 'INPUT' && String(el.type).toLowerCase() !== 'range') return;

  var playerPanel = document.getElementById('sticky-player');
  // Agisce solo se il player è visibile (audio caricato)
  if (!playerPanel || playerPanel.style.display === 'none') return;

  e.preventDefault(); // evita lo scroll della pagina e lo step dello slider
  if (e.repeat) return;

  if (el && el !== document.body && typeof el.blur === 'function') el.blur();

  var btnPlayPause = document.getElementById('sp-play-pause');
  if (btnPlayPause) btnPlayPause.click();
});

// -------------------------------------------------------
// Righe "in ascolto da …" (stesso brano, altra coda in riproduzione).
// L'etichetta è solo informativa: un clic sulla riga o sull'etichetta
// non deve sostituire la coda in ascolto (mix o playlist) con il disco.
// Restano attivi i pulsanti e i link della riga: il play "Riproduci da
// qui" avvia il disco da questa traccia in modo esplicito. La regola è
// in fase di cattura, quindi vale per qualsiasi gestore di clic sulla
// riga, presente o futuro.
// -------------------------------------------------------
// Nella scheda disco il titolo è un pulsante (.track-title-play) che
// inoltra il clic al play della riga, e l'etichetta è disegnata dentro
// il titolo: per questo il titolo è bloccato come il resto della riga.
// In modalità selezione il titolo spunta la casella e resta attivo.
document.addEventListener('click', function (e) {
  var row = e.target.closest ? e.target.closest('.track-item.track-elsewhere') : null;
  if (!row) return;
  if (row.closest('.selection-mode')) return;
  if (e.target.closest('button:not(.track-title-play), a, input, select, textarea, label, .dropdown-menu')) return;
  e.preventDefault();
  e.stopPropagation();
}, true);

// -------------------------------------------------------
// Colonna della tracklist: durata o ascolti
// Le voci "Mostra durata" / "Mostra ascolti" del menu della tracklist
// (detail.php) cambiano data-column sulla lista e salvano la scelta nel
// cookie grz_tracklist_column, che AlbumController rilegge: la scheda
// successiva arriva già nella modalità scelta, anche via SPA. Gestore
// delegato registrato una sola volta: vale anche dopo la navigazione.
// -------------------------------------------------------
document.addEventListener('click', function (e) {
  var opt = e.target.closest ? e.target.closest('[data-tracklist-column]') : null;
  if (!opt) return;
  var mode = opt.dataset.tracklistColumn === 'plays' ? 'plays' : 'duration';

  var list = document.getElementById('tracklistPlayer');
  if (list) list.dataset.column = mode;

  document.querySelectorAll('[data-tracklist-column]').forEach(function (b) {
    b.setAttribute('aria-pressed', b.dataset.tracklistColumn === mode ? 'true' : 'false');
  });

  // Stesso percorso dei cookie dell'Archivio (BASE_URL con "/" finale)
  var path = '/';
  try {
    path = new URL(BASE_URL || '/', location.href).pathname.replace(/\/?$/, '/');
  } catch (err) { /* path di ripiego */ }
  document.cookie = 'grz_tracklist_column=' + mode +
    '; path=' + path + '; max-age=31536000; SameSite=Lax';
});

// -------------------------------------------------------
// Audio players sulla tracklist (mini pulsanti play)
// Chiamato sia all'avvio che dopo ogni navigazione SPA
// -------------------------------------------------------
function initTracklistPlayers() {
  // Sostituisce i <audio controls> nativi con pulsanti play
  // che delegano al Player globale
  document.querySelectorAll('audio.track-player').forEach(audioEl => {
    const src = audioEl.querySelector('source')?.src;
    const item = audioEl.closest('.track-item');
    if (!item || !src) return;

    // Ricava track_id dal form di delete o da data-attribute
    const trackId = parseInt(item.dataset.trackId || 0);

    // Crea bottone play/pause delegato
    const btn = document.createElement('button');
    btn.className = 'btn btn-xs btn-outline-warning btn-track-play';
    btn.title = 'Ascolta';
    btn.innerHTML = '<i class="bi bi-play-fill"></i>';
    btn.addEventListener('click', () => {
      if (!window.__album) return;
      const idx = window.__album.tracks.findIndex(t => t.src === src);
      const audio = document.getElementById('global-audio');
      // Toggle play/pausa solo se la traccia è già in ascolto E il
      // contesto caricato è questo album. Se lo stesso brano suona da
      // una playlist, il clic avvia l'album da questa traccia.
      const current = typeof Player.currentTrack === 'function' ? Player.currentTrack() : null;
      const context = typeof Player.context === 'function' ? Player.context() : '';
      const sameContext = (typeof Player.context !== 'function') ||
        context === 'album:' + window.__album.id ||
        ((context === 'history' || context === 'album-queue') && current && current.id === trackId);
      // A coda finita il clic sulla riga avvia proprio quel brano (load):
      // riprendere l'audio fermo farebbe ripartire la coda dall'inizio.
      const ended = typeof Player.isEnded === 'function' && Player.isEnded();
      if (audio && audio.src === src && sameContext && !ended) {
        if (audio.paused) {
          audio.play().catch(function (err) {
            console.warn('[Player] Impossibile riprendere audio:', err.message);
          });
        } else {
          audio.pause();
        }
      } else {
        Player.load(window.__album, idx);
      }
    });

    audioEl.parentElement.insertBefore(btn, audioEl);
    audioEl.style.display = 'none'; // nasconde il player nativo
  });

  // Pulsanti Play sulle <li> traccia se c'è audio disponibile
  document.querySelectorAll('[data-play-src]').forEach(el => {
    el.addEventListener('click', () => {
      if (window.__album) {
        const src = el.dataset.playSrc;
        const idx = window.__album.tracks.findIndex(t => t.src === src);
        Player.load(window.__album, idx >= 0 ? idx : 0);
      }
    });
  });
  window.GrzQueueMenu.syncAlbumControls();
}

// -------------------------------------------------------
// Dashboard live refresh
// -------------------------------------------------------
// Il worker media modifica il DB in background. Finché la dashboard è aperta,
// questo modulo interroga un endpoint leggero e, solo se cambia il numero/ultimo
// album, rigenera tre blocchi: statistiche, album recenti e top artisti.
// Sticky player, playlist e resto della pagina non vengono sostituiti.
const DashboardLiveRefresh = (function () {
  const POLL_MS = 10000;

  let timer = null;
  let revision = null;
  let checking = false;
  let generation = 0;
  let userScrolling = false;
  let scrollIdleTimer = null;

  function isDashboard() {
    return !!(
      document.getElementById('dashboard-statband') &&
      document.getElementById('dashboard-recent-panel') &&
      document.getElementById('dashboard-top-artists')
    );
  }

  function stop() {
    generation += 1;
    if (timer !== null) {
      clearInterval(timer);
      timer = null;
    }
    if (scrollIdleTimer !== null) {
      clearTimeout(scrollIdleTimer);
      scrollIdleTimer = null;
    }
    userScrolling = false;
    revision = null;
    checking = false;
    document.body.classList.remove('grz-dashboard-page');
  }

  async function fetchState() {
    const res = await fetch(BASE_URL + '/index.php?route=dashboard/state', {
      cache: 'no-store',
      headers: {
        'Accept': 'application/json',
        'X-Requested-With': 'XMLHttpRequest'
      }
    });

    if (!res.ok) {
      throw new Error('dashboard/state HTTP ' + res.status);
    }

    const data = await res.json();
    if (!data || !data.ok || !data.revision) {
      throw new Error((data && data.error) || 'Stato dashboard non valido');
    }

    return data;
  }

  async function refreshFragments(expectedGeneration) {
    const res = await fetch(BASE_URL + '/index.php?route=dashboard', {
      cache: 'no-store',
      headers: { 'X-SPA': '1' }
    });

    if (!res.ok) {
      throw new Error('dashboard HTTP ' + res.status);
    }

    const html = await res.text();

    // Nel frattempo l'utente potrebbe essere uscito dalla dashboard.
    if (expectedGeneration !== generation || !isDashboard()) return false;

    // Non sostituire blocchi DOM mentre l'utente sta scorrendo: il refresh
    // può cambiare l'altezza del contenuto sopra il viewport e produrre uno
    // scatto visibile. La firma resta invariata e verrà riprovata a scroll fermo.
    if (userScrolling) return false;

    const doc = new DOMParser().parseFromString(html, 'text/html');
    const ids = [
      'dashboard-statband',
      'dashboard-recent-panel',
      'dashboard-top-artists'
    ];

    ids.forEach(function (id) {
      const current = document.getElementById(id);
      const fresh = doc.getElementById(id);
      if (current && fresh) {
        current.replaceWith(fresh);
      }
    });

    // La griglia recente ha comportamento JS ("Mostra altri" + resize).
    // Va riagganciato dopo la sostituzione del suo DOM.
    if (typeof window.__initDashboardGrid === 'function') {
      window.__initDashboardGrid();
    }

    // Il blocco playlist non viene sostituito, ma manteniamo comunque
    // coerente l'eventuale stato visuale del player.
    if (typeof window.__syncPlaylistListUI === 'function') {
      window.__syncPlaylistListUI();
    }

    document.dispatchEvent(new CustomEvent('dashboard:refreshed'));
    return true;
  }

  async function check() {
    if (!isDashboard() || document.visibilityState === 'hidden' || checking || userScrolling) {
      return;
    }

    checking = true;
    const thisGeneration = generation;

    try {
      const state = await fetchState();

      if (thisGeneration !== generation || !isDashboard()) return;

      // Prima lettura: stabilisce il baseline senza ricaricare niente.
      if (revision === null) {
        revision = state.revision;
        return;
      }

      if (state.revision !== revision) {
        // Aggiorna la firma solo DOPO una sostituzione DOM completata.
        // Se nel frattempo parte lo scroll, refreshFragments() restituisce
        // false e al primo momento di inattività il cambio viene riprovato.
        const nextRevision = state.revision;
        const refreshed = await refreshFragments(thisGeneration);
        if (refreshed) {
          revision = nextRevision;
        }
      }
    } catch (err) {
      // Un errore di rete non deve mai rompere la dashboard o il player.
      console.warn('[Dashboard live refresh]', err.message);
    } finally {
      if (thisGeneration === generation) {
        checking = false;
      }
    }
  }

  function sync() {
    if (!isDashboard()) {
      stop();
      return;
    }

    document.body.classList.add('grz-dashboard-page');

    if (timer !== null) return;

    generation += 1;
    revision = null;
    checking = false;

    // Baseline immediato e poi polling leggero.
    check();
    timer = setInterval(check, POLL_MS);
  }

  document.addEventListener('visibilitychange', function () {
    if (document.visibilityState === 'visible' && isDashboard()) {
      check();
    }
  });

  // Su mobile la barra indirizzi può generare resize durante lo scroll; inoltre
  // il live refresh non deve mai rimpiazzare la griglia mentre il dito/trackpad
  // sta muovendo la pagina. Il listener è passive e fa solo da debounce.
  window.addEventListener('scroll', function () {
    if (!isDashboard()) return;

    userScrolling = true;

    if (scrollIdleTimer !== null) {
      clearTimeout(scrollIdleTimer);
    }

    scrollIdleTimer = setTimeout(function () {
      scrollIdleTimer = null;
      userScrolling = false;
      check();
    }, 220);
  }, { passive: true });

  return {
    sync: sync,
    stop: stop,
    check: check
  };
})();

window.__syncDashboardLiveRefresh = DashboardLiveRefresh.sync;

// -------------------------------------------------------
// SPA-lite Navigation
// Intercetta tutti i link interni, sostituisce solo <main>
// -------------------------------------------------------
(function initSPANav() {
  const MAIN_ID = 'page-content';

  function isInternal(url) {
    try {
      const u = new URL(url, location.href);
      // Escludi link a file audio/immagini e azioni POST
      if (/\.(mp3|jpg|jpeg|png|webp|gif|pdf|csv)$/i.test(u.pathname)) return false;
      return u.origin === location.origin;
    } catch { return false; }
  }

  async function navigate(url, push = true) {
    window.GrzQueueMenu.close(false);
    try {
      const res = await fetch(url, { headers: { 'X-SPA': '1' } });
      const html = await res.text();

      const parser = new DOMParser();
      const newDoc = parser.parseFromString(html, 'text/html');
      const newMain = newDoc.getElementById(MAIN_ID);

      if (!newMain) { location.href = url; return; }

      // Aggiorna <main>
      const main = document.getElementById(MAIN_ID);
      main.innerHTML = newMain.innerHTML;

      // Aggiorna <title>
      const newTitle = newDoc.querySelector('title');
      if (newTitle) document.title = newTitle.textContent;

      // Voce di menu corrente: la navbar è fuori da <main> e non viene
      // sostituita, quindi si copia aria-current dalla pagina ricevuta
      // (calcolato in header.php dalla route).
      const newNavLinks = newDoc.querySelectorAll('#mainNav .nav-link');
      document.querySelectorAll('#mainNav .nav-link').forEach(function (link, i) {
        const src = newNavLinks[i];
        if (src && src.hasAttribute('aria-current')) {
          link.setAttribute('aria-current', src.getAttribute('aria-current'));
        } else {
          link.removeAttribute('aria-current');
        }
      });

      // Esegui script iniettati (window.__album incluso)
      main.querySelectorAll('script').forEach(oldScript => {
        const s = document.createElement('script');
        if (oldScript.src) { s.src = oldScript.src; s.async = false; }
        else s.textContent = oldScript.textContent;
        document.head.appendChild(s).parentNode.removeChild(s);
      });

      // Re-inizializza componenti Bootstrap e player
      initTracklistPlayers();
      reinitBootstrap();

      // Avvia/ferma il polling della dashboard in base alla pagina corrente.
      // Se siamo usciti dalla dashboard il timer viene eliminato.
      DashboardLiveRefresh.sync();

      // Sincronizza i tre stati del pulsante hero "Riproduci album"
      // (play / pausa / riprendi) col Player, dopo la rigenerazione SPA.
      if (typeof window.__syncAlbumHeroPlayBtn === 'function') {
        window.__syncAlbumHeroPlayBtn();
      }

      // Re-aggancia bottoni YouTube dopo ogni navigazione SPA
      if (window.YTPlayer && typeof window.YTPlayer.rebind === 'function') {
        window.YTPlayer.rebind();
      }

      // Ripristina visibilità player se c'è una traccia caricata (in play o in pausa)
      const audioEl = document.getElementById('global-audio');
      const panelEl = document.getElementById('sticky-player');
      if (audioEl && panelEl && audioEl.src) {
        panelEl.style.display = 'flex';
      }

      // Ripristina evidenziazione traccia in riproduzione dopo navigazione SPA.
      // Chiamata sempre se il Player esiste e c'è una traccia caricata —
      // funziona sia per pagine album (window.__album) che per pagine playlist.
      if (typeof Player !== 'undefined') {
        const audioEl2 = document.getElementById('global-audio');
        if (audioEl2 && audioEl2.src) {
          Player.refreshUI();
        }
      }

      if (push) history.pushState({ url }, '', url);

      window.scrollTo({ top: 0, behavior: 'smooth' });

    } catch (err) {
      console.warn('SPA nav fallback:', err);
      location.href = url;
    }
  }

  // Espone navigate globalmente per uso esterno (es. delete form)
  window._spaNavigate = navigate;

  // Intercetta click su link
  document.addEventListener('click', (e) => {
    const a = e.target.closest('a[href]');
    if (!a) return;
    const href = a.getAttribute('href');
    if (!href || href.startsWith('#') || href.startsWith('javascript')) return;
    // Non intercettare link con target o download
    if (a.target && a.target !== '_self') return;
    if (a.hasAttribute('download')) return;
    if (!isInternal(href)) return;

    e.preventDefault();
    navigate(href);
  });

  // Pulsante back/forward del browser
  window.addEventListener('popstate', (e) => {
    navigate(location.href, false);
  });

  // Intercetta submit dei form GET (filtri, per_page) via SPA
  document.addEventListener('submit', (e) => {
    const form = e.target.closest('form');
    if (!form) return;
    // Solo form GET, non POST (upload, salvataggio album ecc.)
    if (form.method && form.method.toLowerCase() === 'post') return;
    // Non intercettare form con enctype multipart
    if (form.enctype && form.enctype.includes('multipart')) return;

    e.preventDefault();
    const url = form.action + (form.action.includes('?') ? '&' : '?') +
      new URLSearchParams(new FormData(form)).toString();
    navigate(url);
  });

  // Intercetta submit del form album (POST multipart) via fetch AJAX
  // così il player non viene interrotto durante salvataggio/modifica disco
  document.addEventListener('submit', (e) => {
    const form = e.target.closest('form#albumForm');
    if (!form) return;

    e.preventDefault();

    const formData = new FormData(form);
    const action = form.action;

    // Mostra spinner sul bottone submit
    const submitBtn = form.querySelector('[type="submit"]');
    const originalHtml = submitBtn ? submitBtn.innerHTML : '';
    if (submitBtn) {
      submitBtn.disabled = true;
      submitBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Salvataggio…';
    }

    fetch(action, {
      method: 'POST',
      headers: { 'X-Requested-With': 'XMLHttpRequest' },
      body: formData
    })
      .then(r => r.json())
      .then(data => {
        if (data.redirect) {
          // Naviga via SPA alla pagina dettaglio — player non viene interrotto
          navigate(data.redirect);
        } else if (data.errors) {
          // Errori di validazione — ripristina bottone e mostra errori
          if (submitBtn) { submitBtn.disabled = false; submitBtn.innerHTML = originalHtml; }
          showFormErrors(data.errors);
        }
      })
      .catch(() => {
        // Fallback: submit tradizionale
        if (submitBtn) { submitBtn.disabled = false; submitBtn.innerHTML = originalHtml; }
        form.submit();
      });
  });

  // Init al caricamento iniziale
  initTracklistPlayers();
  DashboardLiveRefresh.sync();
})();

// Intercetta submit del form di eliminazione disco via AJAX — player non si interrompe
document.addEventListener('submit', (e) => {
  const form = e.target.closest('form');
  if (!form || form.id === 'albumForm') return;
  if (!form.action || !form.action.includes('albums/delete')) return;
  e.preventDefault();

  fetch(form.action, {
    method: 'POST',
    headers: { 'X-Requested-With': 'XMLHttpRequest' },
    body: new FormData(form)
  })
    .then(() => {
      const modalEl = document.getElementById('deleteModal');

      function doNavigate() {
        document.querySelectorAll('.modal-backdrop').forEach(el => el.remove());
        document.body.classList.remove('modal-open');
        document.body.style.removeProperty('overflow');
        document.body.style.removeProperty('padding-right');
        if (window._spaNavigate) window._spaNavigate(BASE_URL + '/index.php?route=albums/list');
        else location.href = BASE_URL + '/index.php?route=albums/list';
      }

      if (modalEl) {
        modalEl.addEventListener('hidden.bs.modal', doNavigate, { once: true });
        const modal = bootstrap.Modal.getInstance(modalEl);
        if (modal) modal.hide();
        else doNavigate();
      } else {
        doNavigate();
      }
    })
    .catch(() => form.submit());
});

// Mostra errori validazione form album senza ricaricare la pagina
function showFormErrors(errors) {
  document.querySelectorAll('.ajax-form-error').forEach(el => el.remove());
  document.querySelectorAll('.is-invalid').forEach(el => el.classList.remove('is-invalid'));
  document.querySelectorAll('.invalid-feedback').forEach(el => el.remove());

  const form = document.getElementById('albumForm');
  if (!form) return;

  // Alert generale in cima
  const alert = document.createElement('div');
  alert.className = 'alert alert-danger alert-dismissible ajax-form-error';
  alert.innerHTML = '<strong><i class="bi bi-exclamation-triangle me-2"></i>Correggi gli errori:</strong>'
    + '<ul class="mb-0 mt-1">'
    + Object.values(errors).map(e => `<li>${e}</li>`).join('')
    + '</ul>'
    + '<button type="button" class="btn-close" data-bs-dismiss="alert"></button>';
  form.insertBefore(alert, form.firstChild);

  // Marca i singoli campi in rosso
  const fieldMap = {
    'title': '[name="title"]',
    'format_id': '[name="format_id"]',
    'artist': '#artistAutocomplete',
    'year': '[name="year"]',
  };

  Object.keys(errors).forEach(key => {
    const selector = fieldMap[key];
    if (!selector) return;
    selector.split(',').forEach(sel => {
      const el = form.querySelector(sel.trim());
      if (!el) return;
      el.classList.add('is-invalid');
      // Aggiunge messaggio sotto il campo se non esiste già
      const msg = document.createElement('div');
      msg.className = 'invalid-feedback d-block ajax-form-error';
      msg.textContent = errors[key];
      el.parentNode.appendChild(msg);
    });
  });

  window.scrollTo({ top: 0, behavior: 'smooth' });
}

function reinitBootstrap() {
  // Pre-inizializza SOLO i modal aperti da data-bs-toggle (attributo dichiarativo).
  // I modal gestiti via JS puro sono in SKIP_MODALS e vengono ignorati qui.
  const SKIP_MODALS = ['addToPlaylistModal', 'deleteAudioModal', 'removeTrackModal'];
  document.querySelectorAll('[data-bs-toggle="modal"]').forEach(el => {
    const targetId = el.dataset.bsTarget?.replace('#', '');
    if (!targetId || SKIP_MODALS.includes(targetId)) return;
    const targetEl = document.getElementById(targetId);
    if (targetEl) bootstrap.Modal.getOrCreateInstance(targetEl);
  });

  // deleteModal: gestito dal listener globale shown.bs.modal a inizio file.
}