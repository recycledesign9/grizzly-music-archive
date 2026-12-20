<?php

require_once BASE_PATH . '/app/models/AudioFile.php';

class AlbumController
{
  private Album  $albumModel;
  private Artist $artistModel;
  private Track  $trackModel;
  private AudioFile $audioModel;

  // Contatore dei fallimenti HTTP (connessione/5xx) durante il recupero
  // della descrizione Wikipedia: se > 0 l'esito negativo NON viene messo
  // in cache, perché è un problema transitorio di rete, non un "non trovato".
  private int $wikiHttpFailures = 0;

  // Contatore delle richieste HTTP andate a buon fine: un esito negativo
  // viene cachato (TTL breve) SOLO se almeno una richiesta è riuscita,
  // cioè se la rete funzionava e il "non trovato" è credibile.
  private int $wikiHttpSuccesses = 0;

  // Scadenza assoluta (microtime) per l'intero recupero descrizione:
  // superata questa, nessuna nuova richiesta HTTP viene avviata e la
  // risposta torna subito al client. Evita attese infinite lato UI.
  private float $wikiDeadline = 0.0;

  // Esito della catena MBID → Wikidata → sitelink nella richiesta corrente.
  // Resolved: i titoli it/en sono noti (da cache sitelink o catena completata).
  // Transient: la catena o l'estratto sono falliti per rete/rate limit, quindi
  // l'assenza della pagina nella lingua richiesta NON è un esito definitivo.
  private bool $wikiMbidResolved  = false;
  private bool $wikiMbidTransient = false;

  private function wikiTimeLeft(): float
  {
    if ($this->wikiDeadline <= 0.0) return 999.0; // budget non attivo
    return $this->wikiDeadline - microtime(true);
  }

  public function __construct()
  {
    $this->albumModel  = new Album();
    $this->artistModel = new Artist();
    $this->trackModel  = new Track();
    $this->audioModel = new AudioFile();
  }

  public function dispatch(string $action, ?int $id): void
  {
    switch ($action) {

      case 'list':
        $this->list();
        break;

      case 'detail':
        $this->detail($id);
        break;

      case 'create':
        $this->create();
        break;

      case 'edit':
        $this->edit($id);
        break;

      case 'delete':
        $this->delete($id);
        break;

      case 'save':
        $this->save($id);
        break;

      case 'fetch-meta':
        $this->fetchMeta();
        break;

      case 'fetch-edition':
        $this->fetchEdition();
        break;
      case 'api_cover':
        $this->apiCover();
        break;

      case 'api-description':
        $this->apiDescription();
        break;

      case 'api-recommendations':
        $this->apiRecommendations($id);
        break;

      case 'confirm-studio':
        $this->confirmStudio();
        break;

      case 'player-data':
        $this->playerData($id);
        break;

      default:
        $this->list();
        break;
    }
  }

  // ----------------------------------------------------------
  // GET /albums/list
  // ----------------------------------------------------------
  private function list(): void
  {
    $filters = [
      'q'         => trim($_GET['q'] ?? ''),
      'format_id' => (int)($_GET['format_id'] ?? 0),
      'genre_id'  => (int)($_GET['genre_id'] ?? 0),
      'year'      => (int)($_GET['year'] ?? 0),
      'label_id'  => (int)($_GET['label_id'] ?? 0),
    ];

    $view = $this->resolveArchiveView();

    // Ordinamento: parametri GET se presenti, altrimenti l'ultima
    // scelta ricordata nel cookie (stesso schema della vista).
    [$order, $dir] = $this->resolveArchiveSort($view);

    // Elementi per pagina. La lista usa i valori storici; la griglia
    // usa multipli di 24, divisibile per 2, 3, 4, 6, 8 e 12: il CSS
    // sceglie il numero di colonne fra questi valori in base allo
    // spazio disponibile, quindi ogni pagina forma righe complete.
    if ($view === 'grid') {
      $allowedPerPage = [24, 48, 96];
      $defaultPerPage = 24;
    } else {
      $allowedPerPage = [10, 20, 50, 100];
      $defaultPerPage = 20;
    }

    $perPage = filter_input(INPUT_GET, 'per_page', FILTER_VALIDATE_INT);
    if (!$perPage || !in_array($perPage, $allowedPerPage, true)) {
      $perPage = $defaultPerPage;
    }

    $page = filter_input(INPUT_GET, 'page', FILTER_VALIDATE_INT);
    if (!$page || $page < 1) {
      $page = 1;
    }

    // Scheda unica per album: i formati sono un attributo della
    // scheda (array 'formats' fornito da getAll), niente più
    // raggruppamenti. Conteggio e paginazione sono per titoli.
    $totalRecords = $this->albumModel->countAll($filters);
    $totalPages   = max(1, (int)ceil($totalRecords / $perPage));

    if ($page > $totalPages) {
      $page = $totalPages;
    }

    $offset = max(0, ($page - 1) * $perPage);

    $albums  = $this->albumModel->getAll($filters, $order, $dir, $perPage, $offset);
    $formats = $this->albumModel->getFormats();
    $genres  = $this->albumModel->getGenres();
    $labels  = $this->albumModel->getLabels();

    $pagination = [
      'page'        => $page,
      'per_page'    => $perPage,
      'total'       => $totalRecords,
      'total_pages' => $totalPages,
      'from'        => $totalRecords > 0 ? $offset + 1 : 0,
      'to'          => min($offset + $perPage, $totalRecords),
      'allowed_per_page' => $allowedPerPage,
    ];

    require BASE_PATH . '/views/albums/list.php';
  }

  // ----------------------------------------------------------
  // Vista dell'Archivio: 'list' (predefinita) o 'grid'.
  // Il parametro GET ha la precedenza e viene ricordato in un
  // cookie, così riaprendo l'Archivio il server disegna subito la
  // vista scelta, senza passare da JavaScript. Paginazione, filtri
  // e ordinamento sono gli stessi nelle due viste.
  // ----------------------------------------------------------
  private function resolveArchiveView(): string
  {
    $allowed = ['list', 'grid'];
    $cookie  = 'grz_archive_view';

    $requested = $_GET['view'] ?? '';
    if (in_array($requested, $allowed, true)) {
      if (($_COOKIE[$cookie] ?? '') !== $requested && !headers_sent()) {
        $path = parse_url(BASE_URL, PHP_URL_PATH);
        setcookie($cookie, $requested, [
          'expires'  => time() + 365 * 24 * 3600,
          'path'     => ($path !== null && $path !== '') ? rtrim($path, '/') . '/' : '/',
          'samesite' => 'Lax',
          'httponly' => true,
        ]);
      }
      return $requested;
    }

    $stored = $_COOKIE[$cookie] ?? '';
    return in_array($stored, $allowed, true) ? $stored : 'list';
  }

  // ----------------------------------------------------------
  // Ordinamento dell'Archivio: colonna + direzione.
  // Stesso schema di resolveArchiveView(): se la richiesta contiene
  // un ordinamento valido lo si usa e lo si ricorda in un cookie;
  // senza parametri (menu, Home, "Indietro", dopo un salvataggio)
  // si usa l'ultimo ricordato. Il valore del cookie è confrontato con
  // la stessa whitelist dei parametri GET.
  //
  // a.created_at ("Data di aggiunta") vale in entrambe le viste: la
  // barra "Ordina per" di list.php è la stessa per lista e griglia.
  // ----------------------------------------------------------
  private function resolveArchiveSort(string $view): array
  {
    // a.created_at: "Data di aggiunta".
    $allowedOrder = ['a.title', 'ar.name', 'a.year', 'a.created_at'];
    $default      = ['a.title', 'ASC'];
    $cookie       = 'grz_archive_sort';

    $requestedOrder = $_GET['order'] ?? '';
    if (in_array($requestedOrder, $allowedOrder, true)) {
      $order = $requestedOrder;
      $dir   = strtoupper($_GET['dir'] ?? 'ASC') === 'DESC' ? 'DESC' : 'ASC';

      $value = $order . '|' . $dir;
      if (($_COOKIE[$cookie] ?? '') !== $value && !headers_sent()) {
        $path = parse_url(BASE_URL, PHP_URL_PATH);
        setcookie($cookie, $value, [
          'expires'  => time() + 365 * 24 * 3600,
          'path'     => ($path !== null && $path !== '') ? rtrim($path, '/') . '/' : '/',
          'samesite' => 'Lax',
          'httponly' => true,
        ]);
      }
    } else {
      $stored = explode('|', (string)($_COOKIE[$cookie] ?? ''), 2);
      if (in_array($stored[0], $allowedOrder, true)) {
        $order = $stored[0];
        $dir   = ($stored[1] ?? '') === 'DESC' ? 'DESC' : 'ASC';
      } else {
        [$order, $dir] = $default;
      }
    }

    return [$order, $dir];
  }

  // ----------------------------------------------------------
  // GET /albums/detail/{id}
  // ----------------------------------------------------------
  private function detail(?int $id): void
  {
    if (!$id) {
      $this->redirect('albums/list');
      return;
    }
    $album  = $this->albumModel->getById($id);
    if (!$album) {
      $this->notFound();
      return;
    }
    $tracks     = $this->trackModel->getByAlbum($id);
    $playCounts = $this->trackModel->getPlayCountsByAlbum($id);

    // Colonna a destra dei titoli: durata (predefinita) o ascolti. La
    // scelta arriva dal cookie scritto da app.js, così la pagina esce già
    // nella modalità giusta, anche con la navigazione SPA. Qualunque
    // valore diverso da "plays" vale "duration".
    $tracklistColumn = (($_COOKIE['grz_tracklist_column'] ?? '') === 'plays') ? 'plays' : 'duration';
    $audioFiles = $this->audioModel->getByAlbum($id);

    // Playlist esistenti — usate dal modal "Aggiungi a playlist" nella view
    $db = Database::getInstance();
    $stmtPl = $db->query("SELECT id, name FROM playlists ORDER BY name ASC");
    $userPlaylists = $stmtPl->fetchAll(PDO::FETCH_ASSOC);

    // Cache-first: dati già raccolti inclusi nel primo HTML. Nessuna API.
    $albumDescriptionInitial = [];
    $albumRecommendationsInitial = null;
    try {
      foreach (['it', 'en'] as $lang) {
        $key = $this->wikiDescriptionKey((string)$album['artist_name'], (string)$album['title'], (string)($album['mbid'] ?? ''), $lang);
        $albumDescriptionInitial[$lang] = $this->getWikiCacheEntry($key);
      }
      // Evita la query di firma dell'archivio se non esiste alcun payload.
      $recKey = 'recs:v3:' . (int)$id;
      if (is_file($this->recCacheFile($recKey))) {
        $albumRecommendationsInitial = $this->getRecCacheEntry($recKey, $this->recommendationContextSignature((int)$id));
      }
    } catch (Throwable $e) {
      // Una cache accessoria non deve impedire di aprire il disco.
      error_log('Grizzly album initial cache: ' . $e->getMessage());
    }

    require BASE_PATH . '/views/albums/detail.php';
  }

  // ----------------------------------------------------------
  // GET /albums/create
  // ----------------------------------------------------------
  private function create(): void
  {
    $artists = $this->artistModel->getAll();
    $formats = $this->albumModel->getFormats();
    $genres  = $this->albumModel->getGenres();
    $labels  = $this->albumModel->getLabels();
    $album   = [];
    $tracks  = [];

    $errors = $_SESSION['form_errors'] ?? [];
    $old = $_SESSION['form_old'] ?? [];

    if (empty($errors)) {
      $old = [];

      // Precompilazione dal link "Aggiungi" della pagina artista
      // (?artist_id=…&title=…): solo un artista esistente e il titolo.
      // Vale solo senza errori di validazione, quindi non scavalca mai
      // i valori reinviati dal form. Un artist_id che non corrisponde
      // a nessun artista viene ignorato. Il controllo duplicati resta
      // quello di save().
      $prefillArtistId = filter_var($_GET['artist_id'] ?? null, FILTER_VALIDATE_INT);
      if ($prefillArtistId) {
        foreach ($artists as $ar) {
          if ((int)$ar['id'] === $prefillArtistId) {
            $old['artist_id']   = $prefillArtistId;
            $old['artist_name'] = (string)$ar['name'];
            break;
          }
        }
      }

      $prefillTitle = trim((string)($_GET['title'] ?? ''));
      if ($prefillTitle !== '') {
        $old['title'] = function_exists('mb_substr')
          ? mb_substr($prefillTitle, 0, 250, 'UTF-8')
          : substr($prefillTitle, 0, 250);
      }
    }

    unset($_SESSION['form_errors'], $_SESSION['form_old']);

    require BASE_PATH . '/views/albums/form.php';
  }

  // ----------------------------------------------------------
  // GET /albums/player-data/{id}
  // Dati di riproduzione di un album per il player sticky, con lo
  // stesso formato di window.__album nella scheda disco (id, title,
  // artist, cover, tracks con src). Usato dal pulsante play delle
  // righe nella pagina artista, che carica l'album solo al clic.
  // ----------------------------------------------------------
  private function playerData(?int $id): void
  {
    if (session_status() === PHP_SESSION_ACTIVE) {
      session_write_close();
    }

    while (ob_get_level()) {
      ob_end_clean();
    }
    ini_set('display_errors', '0');
    header('Content-Type: application/json; charset=utf-8');

    try {
      if (!$id) {
        echo json_encode(['ok' => false, 'error' => 'ID album mancante']);
        exit;
      }

      $album = $this->albumModel->getById($id);
      if (!$album) {
        echo json_encode(['ok' => false, 'error' => 'Album non trovato']);
        exit;
      }

      // Stessa costruzione del payload di views/albums/detail.php
      $playerTracks = [];
      foreach ($this->trackModel->getByAlbum($id) as $t) {
        if (!empty($t['audio_filename'])) {
          $playerTracks[] = [
            'id'       => (int)$t['id'],
            'position' => (int)$t['position'],
            'title'    => $t['title'],
            'duration' => (int)($t['duration_sec'] ?? 0),
            'src'      => MediaPathResolver::getStreamUrl($t['audio_filename']),
          ];
        }
      }

      $coverUrl = !empty($album['cover_local'])
        ? BASE_URL . '/public/uploads/' . $album['cover_local']
        : (!empty($album['cover_url']) ? $album['cover_url'] : BASE_URL . '/public/img/placeholder.png');

      echo json_encode([
        'ok'    => true,
        'album' => [
          'id'     => (int)$album['id'],
          'title'  => $album['title'],
          'artist' => $album['artist_name'] ?? '',
          'cover'  => $coverUrl,
          'tracks' => $playerTracks,
        ],
      ]);
    } catch (Throwable $e) {
      echo json_encode(['ok' => false, 'error' => DEBUG ? $e->getMessage() : 'Errore nel recupero delle tracce']);
    }
    exit;
  }

  // ----------------------------------------------------------
  // GET /albums/edit/{id}
  // ----------------------------------------------------------
  private function edit(?int $id): void
  {
    if (!$id) {
      $this->redirect('albums/list');
      return;
    }

    $album = $this->albumModel->getById($id);

    if (!$album) {
      $this->notFound();
      return;
    }

    $tracks  = $this->trackModel->getByAlbum($id);
    $artists = $this->artistModel->getAll();
    $formats = $this->albumModel->getFormats();
    $genres  = $this->albumModel->getGenres();
    $labels  = $this->albumModel->getLabels();

    $errors = $_SESSION['form_errors'] ?? [];
    $old    = !empty($errors) ? ($_SESSION['form_old'] ?? []) : [];

    unset($_SESSION['form_errors'], $_SESSION['form_old']);

    require BASE_PATH . '/views/albums/form.php';
  }
  // ----------------------------------------------------------
  // POST /albums/save — gestisce sia create che update
  // ----------------------------------------------------------
  private function save(?int $id): void
  {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
      $this->redirect('albums/list');
      return;
    }

    // CSRF check
    if (
      empty($_POST['csrf_token']) ||
      empty($_SESSION['csrf_token']) ||
      !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])
    ) {
      die('Token CSRF non valido.');
    }

    // Validazione
    $errors = $this->validate($_POST);
    if (!empty($errors)) {
      // Se chiamata AJAX, risponde con JSON
      if (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && $_SERVER['HTTP_X_REQUESTED_WITH'] === 'XMLHttpRequest') {
        header('Content-Type: application/json');
        echo json_encode(['errors' => $errors]);
        exit;
      }
      $_SESSION['form_errors'] = $errors;
      $_SESSION['form_old']    = $_POST;
      $route = $id ? "albums/edit/$id" : 'albums/create';
      $this->redirect($route);
      return;
    }

    // -------------------------------------------------------
    // Formati selezionati: interi validati contro la tabella
    // formats (whitelist), deduplicati.
    // -------------------------------------------------------
    $validFormatIds = array_map('intval', array_column($this->albumModel->getFormats(), 'id'));
    $formatIds = array_values(array_intersect(
      array_unique(array_map('intval', (array)($_POST['format_ids'] ?? []))),
      $validFormatIds
    ));

    if (empty($formatIds)) {
      $errors = ['format_ids' => 'Seleziona almeno un formato valido.'];
      if (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && $_SERVER['HTTP_X_REQUESTED_WITH'] === 'XMLHttpRequest') {
        header('Content-Type: application/json');
        echo json_encode(['errors' => $errors]);
        exit;
      }
      $_SESSION['form_errors'] = $errors;
      $_SESSION['form_old']    = $_POST;
      $route = $id ? "albums/edit/$id" : 'albums/create';
      $this->redirect($route);
      return;
    }

    // Identita' MusicBrainz ricevuta dal form. L'MBID identifica la
    // release specifica; il release-group collega release della stessa
    // famiglia/opera ma NON basta da solo a dichiarare un duplicato.
    // In modifica preserviamo il release-group esistente solo se l'MBID non
    // e' cambiato. Per vecchi form/record senza release-group proviamo a
    // ricavarlo dall'MBID come fallback, senza renderlo obbligatorio.
    $existingBeforeSave = $id ? $this->albumModel->getById($id) : null;
    $postedMbid = strtolower(trim((string)($_POST['mbid'] ?? '')));

    // Identità MusicBrainz dell'artista. È un UUID come release/release-group,
    // ma appartiene alla tabella artists e serve a riconoscere alias diversi
    // della stessa entità (es. "Beatles" / "The Beatles").
    $postedArtistMbid = strtolower(trim((string)($_POST['artist_mbid'] ?? '')));
    if (!$this->isReleaseMbid($postedArtistMbid)) {
      $postedArtistMbid = '';
    }

    $postedReleaseGroup = strtolower(trim((string)($_POST['mb_release_group'] ?? '')));
    if (!$this->isReleaseMbid($postedReleaseGroup)) {
      $postedReleaseGroup = '';
    }

    if ($postedReleaseGroup === '' && $existingBeforeSave) {
      $oldMbid = strtolower(trim((string)($existingBeforeSave['mbid'] ?? '')));
      $oldGroup = strtolower(trim((string)($existingBeforeSave['mb_release_group'] ?? '')));
      if ($oldMbid !== '' && $oldMbid === $postedMbid && $this->isReleaseMbid($oldGroup)) {
        $postedReleaseGroup = $oldGroup;
      }
    }

    if ($postedReleaseGroup === '' && $this->isReleaseMbid($postedMbid)) {
      $resolvedGroup = $this->releaseGroupOf($postedMbid);
      if (is_string($resolvedGroup) && $this->isReleaseMbid($resolvedGroup)) {
        $postedReleaseGroup = strtolower($resolvedGroup);
      }
    }

    // -------------------------------------------------------
    // Controllo duplicati. Il formato non conta: per aggiungere un
    // formato si MODIFICA la scheda esistente. L'artista viene risolto
    // in sola lettura, così un salvataggio bloccato non crea orfani.
    //
    // Identita' primaria per la deduplica: release MBID esatto.
    // Un MBID diverso arrivato automaticamente dal lookup non basta pero'
    // a dichiarare una release distinta: MusicBrainz puo' scegliere stampe
    // diverse dello stesso release-group. La distinzione e' intenzionale solo
    // quando l'utente seleziona esplicitamente un'edizione nel form.
    // -------------------------------------------------------
    $typedArtistName = trim((string)($_POST['artist_name'] ?? ''));
    $postedArtistId  = !empty($_POST['artist_id']) ? (int)$_POST['artist_id'] : 0;

    // Manteniamo anche il match per nome separato: serve più sotto per la
    // sola correzione di grafia. Un alias risolto tramite MBID non deve
    // rinominare globalmente l'artista.
    $nameResolvedArtistId = $typedArtistName !== ''
      ? $this->artistModel->findByName($typedArtistName)
      : null;

    if ($postedArtistId > 0 && $this->artistModel->getById($postedArtistId)) {
      // Scelta esplicita dall'autocomplete locale: l'id dell'utente prevale.
      $checkArtistId = $postedArtistId;
    } else {
      // Nessun id locale selezionato: prima MBID artista, poi nome compatibile.
      // È ancora sola lettura: nessun artista viene creato/aggiornato prima
      // che il controllo duplicati dell'album sia terminato.
      $checkArtistId = $this->artistModel->findByIdentity(
        $typedArtistName,
        $postedArtistMbid
      );
    }

    if ($id === null && $checkArtistId) {
      // Una release diversa e' intenzionale soltanto se l'utente l'ha scelta
      // esplicitamente dal pannello Edizioni. Gli MBID applicati dal lookup
      // automatico non sono affidabili come prova negativa: MusicBrainz puo'
      // scegliere due release diverse dello stesso release-group in due ricerche.
      $releaseExplicit = !empty($_POST['mb_release_explicit'])
        && (string)$_POST['mb_release_explicit'] === '1';

      // La tracklist partecipa alla deduplica conservativa. Non usiamo le
      // durate come criterio rigido: release/API diverse possono riportare
      // durate differenti pur avendo la stessa sequenza di brani.
      $incomingTrackTitles = $this->postedTrackTitles($_POST['track_title'] ?? []);

      $duplicate = $this->findSameAlbum(
        $checkArtistId,
        trim($_POST['title'] ?? ''),
        $postedMbid,
        $postedReleaseGroup,
        (int)($_POST['year'] ?? 0),
        $id,
        $releaseExplicit,
        $incomingTrackTitles
      );

      if ($duplicate) {
        $duplicateMessage = 'Questo album è già in archivio. '
          . 'Per aggiungere un formato (es. il CD oltre al vinile) apri la scheda esistente, '
          . 'premi Modifica e spunta il nuovo formato.';
        if (!empty($duplicate['_year_mismatch'])) {
          $duplicateMessage .= " MusicBrainz identifica lo stesso album, ma l'anno non coincide "
            . '(archivio: ' . (int)$duplicate['year'] . ', nuovo dato: ' . (int)$duplicate['_incoming_year'] . ').';
        }
        $errors = ['duplicate' => $duplicateMessage];

        // Stesso flusso errori della validazione
        if (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && $_SERVER['HTTP_X_REQUESTED_WITH'] === 'XMLHttpRequest') {
          header('Content-Type: application/json');
          echo json_encode(['errors' => $errors]);
          exit;
        }
        $_SESSION['form_errors'] = $errors;
        $_SESSION['form_old']    = $_POST;
        $route = $id ? "albums/edit/$id" : 'albums/create';
        $this->redirect($route);
        return;
      }
    }

    // Gestione artista — stringa libera o id esistente.
    // Riusa l'id già risolto in lettura; crea l'artista solo ora,
    // a controllo duplicati superato.
    $artistId = $checkArtistId
      ?: $this->artistModel->findOrCreate($typedArtistName, $postedArtistMbid);

    // Se il record esisteva già per nome ma non aveva ancora l'MBID, lo
    // completiamo soltanto ora, dopo che il salvataggio ha superato la
    // deduplica. Un MBID esistente non viene mai sovrascritto.
    if ($postedArtistMbid !== '') {
      $this->artistModel->attachMbidIfEmpty((int)$artistId, $postedArtistMbid);
    }

    // CORREZIONE GRAFIA ARTISTA in modifica.
    // La colonna artists.name usa utf8mb4_unicode_ci, che nei confronti
    // ignora maiuscole e accenti: scrivendo "Nothing but Thieves" sulla
    // scheda di un disco di "Nothing but thieves", findByName() trova la
    // stessa riga e il disco resta collegato allo stesso artista, ma il
    // nome non veniva mai aggiornato. Ora, se:
    //  - si sta MODIFICANDO un disco esistente ($id),
    //  - il nome è stato scritto a mano (artist_id vuoto: l'autocomplete
    //    azzera l'id appena si digita nel campo),
    //  - il nome digitato risolve allo STESSO artista già collegato al
    //    disco, e differisce dal nome salvato,
    // il nome dell'artista viene aggiornato alla grafia digitata. Vale per
    // tutto l'archivio, perché l'artista è unico. In inserimento non si
    // rinomina mai: scrivere "coldplay" in minuscolo su un disco nuovo non
    // deve cambiare la grafia dell'artista esistente.
    if (
      $id
      && $artistId
      && empty($_POST['artist_id'])
      && $typedArtistName !== ''
      && $nameResolvedArtistId !== null
      && (int)$nameResolvedArtistId === (int)$artistId
    ) {
      $currentAlbum = $this->albumModel->getById($id);
      if ($currentAlbum && (int)$currentAlbum['artist_id'] === (int)$artistId) {
        $this->artistModel->updateNameSpelling((int)$artistId, $typedArtistName);
      }
    }

    // Gestione label (crea se nuova)
    $labelId = $this->resolveLabel($_POST);

    // Gestione genre (crea se nuovo)
    $genreId = $this->resolveGenre($_POST);

    // Upload cover
    $coverLocal = null;
    if (!empty($_FILES['cover_file']['tmp_name'])) {
      $coverLocal = $this->uploadCover($_FILES['cover_file']);
    }
    $existing = $existingBeforeSave;

    $coverLocalNew      = trim($_POST['cover_local_new'] ?? '');
    $coverLocalExisting = trim($_POST['cover_local_existing'] ?? '');

    $coverLocalFinal =
      $coverLocal
      ?: ($coverLocalNew !== '' ? $coverLocalNew : null)
      ?: ($coverLocalExisting !== '' ? $coverLocalExisting : null)
      ?: ($existing['cover_local'] ?? null);

    $yearInput = $_POST['year'] ?? '';

    if ($yearInput === '' && $id) {
      $existing = $existing ?? $this->albumModel->getById($id);
      $yearFinal = $existing['year'] ?? null;
    } else {
      $yearFinal = (int)$yearInput ?: null;
    }

    $data = [
      'artist_id'   => $artistId,
      'genre_id'    => $genreId,
      'label_id'    => $labelId,
      // Colonna legacy sincronizzata: formato principale
      // (la fonte di verità è album_formats, vedi syncFormats)
      'format_id'   => min($formatIds),
      'title'       => trim($_POST['title']),
      'year' => $yearFinal,
      'condition'   => $_POST['condition']   ?? 'Very Good',
      'copies'      => max(1, (int)($_POST['copies'] ?? 1)),
      'notes'       => trim($_POST['notes']  ?? ''),
      'cover_url' => trim($_POST['cover_url'] ?? '') ?: null,
      // Priorità: 1) file caricato manualmente, 2) scaricata da API, 3) esistente
      'cover_local' => $coverLocalFinal,
      'mbid'        => $postedMbid,
      'mb_release_group' => $postedReleaseGroup,
    ];

    if ($id) {
      $this->albumModel->update($id, $data);
      $albumId = $id;
    } else {
      $albumId = $this->albumModel->create($data);
    }

    // Sincronizza la tabella ponte dei formati (fonte di verità)
    $this->albumModel->syncFormats($albumId, $formatIds);

    // Invalida la cache delle descrizioni Wikipedia: se artista/titolo
    // sono cambiati (o se prima il disco non aveva ancora una scheda),
    // forza una nuova ricerca alla prossima apertura della pagina invece
    // di mostrare una descrizione vecchia/sbagliata o "non trovata".
    $newArtist = $this->artistModel->getById($artistId)['name'] ?? '';
    $newTitle  = $data['title'];
    $this->invalidateWikiCache($newArtist, $newTitle, (string)($data['mbid'] ?? ''));

    if ($existing) {
      $oldArtist = $this->artistModel->getById($existing['artist_id'])['name'] ?? '';
      $oldTitle  = $existing['title'] ?? '';
      $oldMbid   = (string)($existing['mbid'] ?? '');
      if ($oldArtist !== $newArtist || $oldTitle !== $newTitle || $oldMbid !== ($data['mbid'] ?? '')) {
        $this->invalidateWikiCache($oldArtist, $oldTitle, $oldMbid);
      }
    }

    // Salva tracklist
    $trackIds       = $_POST['track_id']       ?? [];
    $trackTitles    = $_POST['track_title']    ?? [];
    $trackDurations = $_POST['track_duration'] ?? [];

    $tracks = [];

    foreach ($trackTitles as $k => $title) {
      $tracks[] = [
        'id'       => !empty($trackIds[$k]) ? (int)$trackIds[$k] : null,
        'title'    => trim($title),
        'duration' => !empty($trackDurations[$k]) ? (int)$trackDurations[$k] : null,
      ];
    }

    // SALVA SEMPRE (anche in edit)
    $this->trackModel->saveTracklist($albumId, $tracks);

    // Se chiamata AJAX (form intercettato da SPA), risponde con JSON
    if (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && $_SERVER['HTTP_X_REQUESTED_WITH'] === 'XMLHttpRequest') {
      header('Content-Type: application/json');
      echo json_encode(['redirect' => BASE_URL . '/index.php?route=albums/detail/' . $albumId]);
      exit;
    }

    $this->redirect("albums/detail/$albumId");
  }

  // ----------------------------------------------------------
  // POST /albums/delete/{id}
  // ----------------------------------------------------------
  private function delete(?int $id): void
  {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !$id) {
      $this->redirect('albums/list');
      return;
    }

    if (
      empty($_POST['csrf_token']) ||
      empty($_SESSION['csrf_token']) ||
      !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])
    ) {
      die('Token CSRF non valido.');
    }

    $album = $this->albumModel->getById($id);
    if ($album) {
      $db = Database::getInstance();

      // Se l'album usa audio external, memorizza la cartella sorgente tra
      // quelle ignorate PRIMA della DELETE. In questo modo i file possono
      // restare nella watched folder senza che lo scanner ricrei l'album.
      $this->rememberIgnoredExternalSource($db, $id);

      // Rimuove fisicamente SOLO gli audio managed.
      // Gli external sono file della libreria sorgente: la DELETE dell'album
      // deve eliminare la riga DB via CASCADE, mai il file originale.
      $audioStmt = $db->prepare("SELECT filename, storage_type FROM audio_files WHERE album_id = ?");
      $audioStmt->execute([$id]);
      foreach ($audioStmt->fetchAll(PDO::FETCH_ASSOC) as $audioFile) {
        if (($audioFile['storage_type'] ?? 'managed') === 'external') {
          continue;
        }
        $audioPath = MediaPathResolver::getAudioAbsPath((string)$audioFile['filename']);
        if (file_exists($audioPath)) {
          unlink($audioPath);
        }
      }

      // Rimuove cover locale
      if ($album['cover_local']) {
        $coverPath = COVERS_PATH . '/' . basename($album['cover_local']);
        if (file_exists($coverPath)) {
          unlink($coverPath);
        }
      }

      // Elimina album dal DB (audio_files, tracks, playlist_tracks
      // vengono rimossi automaticamente dalle FK ON DELETE CASCADE)
      $this->albumModel->delete($id);
    }

    // Se chiamata AJAX risponde con JSON invece di fare redirect
    if (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && $_SERVER['HTTP_X_REQUESTED_WITH'] === 'XMLHttpRequest') {
      header('Content-Type: application/json');
      echo json_encode(['ok' => true]);
      exit;
    }

    $this->redirect('albums/list');
  }

  // ----------------------------------------------------------
  // Scanner: cartelle ignorate dopo eliminazione volontaria
  // ----------------------------------------------------------

  /**
   * Registra la directory-album degli audio external in media_scan_ignored.
   * Non tocca mai i file sorgente.
   */
  private function rememberIgnoredExternalSource(PDO $db, int $albumId): void
  {
    $stmt = $db->prepare("
        SELECT source_path
        FROM audio_files
        WHERE album_id = :album_id
          AND storage_type = 'external'
          AND source_path IS NOT NULL
          AND source_path <> ''
        ORDER BY id ASC
    ");
    $stmt->execute([':album_id' => $albumId]);

    $albumDirs = [];
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $sourcePath) {
      $sourcePath = $this->normalizeFsPath((string)$sourcePath);
      if ($sourcePath === '') {
        continue;
      }

      $dir = $this->normalizeFsPath(dirname($sourcePath));

      // Le cartelle CD1 / Disc 2 / Disco 3 sono parti dell'album: l'albumKey
      // usato dallo scanner è il loro genitore.
      if (preg_match('/^(cd|disc|disco|disk)\s*[-_. ]?\s*\d{1,2}$/i', basename($dir))) {
        $dir = $this->normalizeFsPath(dirname($dir));
      }

      if ($dir !== '') {
        $albumDirs[$dir] = true;
      }
    }

    if (empty($albumDirs)) {
      return;
    }

    $setting = $db->prepare("SELECT `value` FROM settings WHERE `key` = 'media_scan_path' LIMIT 1");
    $setting->execute();
    $scanRoot = $this->normalizeFsPath((string)($setting->fetchColumn() ?: ''));

    $ins = $db->prepare("
        INSERT INTO media_scan_ignored (path_hash, source_path)
        VALUES (:path_hash, :source_path)
        ON DUPLICATE KEY UPDATE
          source_path = VALUES(source_path),
          created_at = CURRENT_TIMESTAMP
    ");

    foreach (array_keys($albumDirs) as $albumPath) {
      $albumPath = $this->normalizeFsPath((string)$albumPath);
      if ($albumPath === '') {
        continue;
      }

      // Non blacklistare mai l'intera watched root e, quando la root e'
      // configurata, accetta solo directory realmente discendenti da essa.
      if ($scanRoot !== '') {
        $root = $scanRoot === '/' ? '/' : rtrim($scanRoot, '/');
        $path = $albumPath === '/' ? '/' : rtrim($albumPath, '/');

        if ($path === $root) {
          continue;
        }

        $cmpRoot = $root;
        $cmpPath = $path;
        if (strtoupper(substr(PHP_OS, 0, 3)) === 'WIN') {
          $cmpRoot = strtolower($cmpRoot);
          $cmpPath = strtolower($cmpPath);
        }

        if ($cmpRoot !== '/' && strpos($cmpPath, $cmpRoot . '/') !== 0) {
          continue;
        }
      }

      $ins->execute([
        ':path_hash'   => sha1($albumPath),
        ':source_path' => $albumPath,
      ]);
    }
  }

  private function normalizeFsPath(string $path): string
  {
    $path = str_replace('\\', '/', trim($path));
    if ($path === '') {
      return '';
    }

    // Mantieni '/' intatto, altrimenti togli slash finali.
    return $path === '/' ? '/' : rtrim($path, '/');
  }


  // ----------------------------------------------------------
  // Helpers
  // ----------------------------------------------------------
  private function validate(array $post): array
  {
    $errors = [];
    if (empty(trim($post['title'] ?? ''))) {
      $errors['title'] = 'Il titolo è obbligatorio.';
    }
    if (empty($post['format_ids']) || !is_array($post['format_ids'])) {
      $errors['format_ids'] = 'Seleziona almeno un formato.';
    }
    if (empty($post['artist_id']) && empty(trim($post['artist_name'] ?? ''))) {
      $errors['artist'] = 'Inserisci il nome artista.';
    }
    if (!empty($post['year']) && ($post['year'] < 1900 || $post['year'] > (int)date('Y') + 1)) {
      $errors['year'] = 'Anno non valido.';
    }
    return $errors;
  }

  private function resolveLabel(array $post): ?int
  {
    if (!empty($post['label_id'])) return (int)$post['label_id'];
    if (!empty(trim($post['label_new'] ?? ''))) {
      $name = trim($post['label_new']);
      $db   = Database::getInstance();
      $stmt = $db->prepare("INSERT IGNORE INTO labels (name) VALUES (:name)");
      $stmt->execute([':name' => $name]);
      $id   = $db->lastInsertId();
      if (!$id) {
        $s = $db->prepare("SELECT id FROM labels WHERE name = :name");
        $s->execute([':name' => $name]);
        $id = $s->fetchColumn();
      }
      return (int)$id ?: null;
    }
    return null;
  }

  private function resolveGenre(array $post): ?int
  {
    if (!empty($post['genre_id'])) return (int)$post['genre_id'];
    if (!empty(trim($post['genre_new'] ?? ''))) {
      $name = trim($post['genre_new']);
      $db   = Database::getInstance();
      $stmt = $db->prepare("INSERT IGNORE INTO genres (name) VALUES (:name)");
      $stmt->execute([':name' => $name]);
      $id   = $db->lastInsertId();
      if (!$id) {
        $s = $db->prepare("SELECT id FROM genres WHERE name = :name");
        $s->execute([':name' => $name]);
        $id = $s->fetchColumn();
      }
      return (int)$id ?: null;
    }
    return null;
  }

  private function uploadCover(array $file): ?string
  {
    $allowed = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];
    if (!in_array($file['type'], $allowed)) return null;
    if ($file['size'] > MAX_COVER_SIZE)     return null;
    $ext  = pathinfo($file['name'], PATHINFO_EXTENSION);
    $name = bin2hex(random_bytes(8)) . '.' . strtolower($ext);
    $dest = COVERS_PATH . '/' . $name;
    if (!is_dir(COVERS_PATH)) mkdir(COVERS_PATH, 0755, true);
    if (move_uploaded_file($file['tmp_name'], $dest)) {
      // Normalizza alla fonte (max 1200px, q85) — best-effort;
      // le GIF vengono ignorate dall'optimizer (animazioni intatte)
      ImageOptimizer::optimize($dest);
      return 'covers/' . $name;
    }
    return null;
  }

  private function redirect(string $route): void
  {
    header('Location: ' . BASE_URL . '/index.php?route=' . $route);
    exit;
  }

  private function notFound(): void
  {
    http_response_code(404);
    $errorContext = 'disco';
    require BASE_PATH . '/views/errors/404.php';
    exit;
  }

  private function fetchMeta(): void
  {
    ini_set('display_errors', 0);
    error_reporting(0);

    // Pulisce eventuale output sporco
    while (ob_get_level()) ob_end_clean();
    ob_start();

    header('Content-Type: application/json');

    try {
      if (
        empty($_POST['csrf_token']) ||
        empty($_SESSION['csrf_token']) ||
        !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])
      ) {
        echo json_encode(['error' => 'Token non valido']);
        exit;
      }

      // Rilascia il lock di sessione DOPO la verifica CSRF (che legge
      // $_SESSION) e PRIMA delle chiamate esterne lente (MusicBrainz,
      // Discogs): senza questa riga l'endpoint bloccherebbe ogni altra
      // richiesta dell'app finché il fetch non è concluso.
      // Convenzione di progetto per tutti gli endpoint con I/O esterno.
      if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
      }

      $artist = trim($_POST['artist'] ?? '');
      $title  = trim($_POST['title']  ?? '');
      $year   = (int)($_POST['year']  ?? 0);

      // MBID già presente nel form (scheda in modifica o ricerca
      // precedente): se appartiene a una delle edizioni trovate, quella
      // edizione resta selezionata. Valori non validi vengono ignorati.
      $currentMbid = strtolower(trim($_POST['mbid'] ?? ''));
      if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $currentMbid)) {
        $currentMbid = '';
      }

      if (!$artist || !$title) {
        echo json_encode(['error' => 'Parametri mancanti']);
        exit;
      }

      // Il browse delle edizioni può richiedere alcune pagine
      // MusicBrainz (1 richiesta al secondo): margine oltre i 30 s
      // predefiniti, per non interrompere la risposta a metà.
      @set_time_limit(90);

      require_once BASE_PATH . '/app/services/AlbumMetadataService.php';
      $service = new AlbumMetadataService();
      $data    = $service->search($artist, $title, $year, $currentMbid);

      // Cover
      if (empty($data['cover_local']) && !empty($data['cover'])) {
        $local = $service->downloadCover($data['cover']);
        if ($local) {
          $data['cover_local'] = $local;
        }
      }

      // Preview
      if (!empty($data['cover_local'])) {
        $data['cover_preview'] = BASE_URL . '/public/uploads/' . $data['cover_local'];
      } else {
        $data['cover_preview'] = $data['cover'] ?? '';
      }

      echo json_encode($data);
      exit;
    } catch (Throwable $e) {
      echo json_encode([
        'error' => $e->getMessage()
      ]);
      exit;
    }
  }

  // ----------------------------------------------------------
  // POST /albums/fetch-edition
  //
  // Dati dell'edizione scelta nell'elenco delle varianti del form:
  // MBID, tracklist, etichetta e cover di quella stampa. release_group
  // e mbid arrivano dalla risposta di fetch-meta; il service verifica
  // che l'MBID appartenga davvero al release-group indicato.
  // ----------------------------------------------------------
  private function fetchEdition(): void
  {
    ini_set('display_errors', 0);
    error_reporting(0);

    while (ob_get_level()) ob_end_clean();
    ob_start();

    header('Content-Type: application/json');

    try {
      if (
        empty($_POST['csrf_token']) ||
        empty($_SESSION['csrf_token']) ||
        !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])
      ) {
        echo json_encode(['error' => 'Token non valido']);
        exit;
      }

      // Stessa convenzione di fetchMeta(): lock di sessione rilasciato
      // dopo la verifica CSRF e prima delle chiamate esterne.
      if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
      }

      $uuid = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/';
      $releaseGroup = strtolower(trim($_POST['release_group'] ?? ''));
      $mbid         = strtolower(trim($_POST['mbid'] ?? ''));

      if (!preg_match($uuid, $releaseGroup) || !preg_match($uuid, $mbid)) {
        echo json_encode(['error' => 'Parametri mancanti']);
        exit;
      }

      @set_time_limit(90);

      require_once BASE_PATH . '/app/services/AlbumMetadataService.php';
      $service = new AlbumMetadataService();
      $data    = $service->fetchEdition($releaseGroup, $mbid);

      if (empty($data)) {
        echo json_encode(['error' => 'Edizione non trovata']);
        exit;
      }

      // Cover: stesso trattamento di fetchMeta()
      if (empty($data['cover_local']) && !empty($data['cover'])) {
        $local = $service->downloadCover($data['cover']);
        if ($local) {
          $data['cover_local'] = $local;
        }
      }

      if (!empty($data['cover_local'])) {
        $data['cover_preview'] = BASE_URL . '/public/uploads/' . $data['cover_local'];
      } else {
        $data['cover_preview'] = $data['cover'] ?? '';
      }

      echo json_encode($data);
      exit;
    } catch (Throwable $e) {
      echo json_encode([
        'error' => $e->getMessage()
      ]);
      exit;
    }
  }

  // ----------------------------------------------------------
  // GET /albums/api-description?artist=...&album=...&lang=it|en[&mbid=...]
  //
  // STRATEGIA A DUE LIVELLI:
  //  1. Se l'album ha un MBID → percorso DETERMINISTICO:
  //     MusicBrainz release → release-group → link Wikidata →
  //     sitelink Wikipedia nella lingua richiesta → estratto per
  //     titolo esatto. Nessuna ricerca fulltext, nessuna euristica,
  //     nessuna omonimia possibile: la pagina è quella collegata
  //     ufficialmente al disco nel database MusicBrainz.
  //  2. Senza MBID (o se la catena non produce nulla) → fallback
  //     alla vecchia ricerca euristica su Wikipedia.
  // ----------------------------------------------------------
  private function apiDescription(): void
  {
    header('Content-Type: application/json; charset=utf-8');

    // FONDAMENTALE: rilascia SUBITO il lock di sessione. Questo endpoint
    // fa I/O esterno lento (Wikipedia, MusicBrainz): senza questa riga
    // terrebbe bloccata OGNI altra richiesta dell'app (navigazione, AJAX,
    // player) finché non ha finito. Convenzione di progetto per tutti gli
    // endpoint con I/O esterno.
    if (session_status() === PHP_SESSION_ACTIVE) {
      session_write_close();
    }

    try {
      $artist = trim($_GET['artist'] ?? '');
      $album  = trim($_GET['album']  ?? '');
      $mbid   = trim($_GET['mbid']   ?? '');
      $lang   = in_array($_GET['lang'] ?? 'it', ['it', 'en'], true)
                  ? ($_GET['lang'] ?? 'it')
                  : 'it';

      // MBID valido = UUID; qualunque altra cosa viene ignorata
      if ($mbid !== '' && !preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $mbid)) {
        $mbid = '';
      }

      if (!$artist || !$album) {
        echo json_encode(['error' => 'Parametri mancanti']);
        exit;
      }

      // La chiave cache privilegia l'MBID: è stabile anche se l'utente
      // corregge maiuscole/accenti nel titolo o nel nome artista.
      $cacheKey = $this->wikiDescriptionKey($artist, $album, $mbid, $lang);

      $debug    = isset($_GET['debug']) && $_GET['debug'] === '1';
      // force=1: bypassa SOLO la lettura della cache (forza la ricerca)
      // ma scrive comunque il risultato nuovo in cache — usato dal pulsante
      // "Rinnova" sulla scheda disco, per aggiornare un singolo album senza
      // svuotare tutta la cache.
      $force    = isset($_GET['force']) && $_GET['force'] === '1';

      $previous = !$debug ? $this->getWikiCacheEntry($cacheKey) : null;
      if (!$debug && !$force && $previous !== null && $previous['fresh']) {
        echo json_encode($previous['payload']);
        exit;
      }

      $result = null;
      $this->wikiHttpFailures  = 0;
      $this->wikiHttpSuccesses = 0;
      $this->wikiMbidResolved  = false;
      $this->wikiMbidTransient = false;

      // BUDGET TOTALE: 6 secondi per l'intero recupero, qualunque cosa
      // accada. Superato il budget, nessuna nuova richiesta parte e la
      // risposta torna al client: il box mostra l'esito invece di girare
      // all'infinito.
      $this->wikiDeadline = microtime(true) + 6.0;

      // ---- LIVELLO 1: titoli esatti in UNA richiesta batch (il più
      //      veloce e affidabile: le pagine album seguono la convenzione
      //      "Titolo (Artista album)"). Prima la lingua richiesta, poi
      //      cross-lingua sull'altra: tutto lato server, un solo giro.
      $result = $this->fetchWikipediaBatchedTitles($artist, $album, $lang, $debug);

      // ---- LIVELLO 2: percorso MBID → Wikidata → sitelink esatto.
      //      Va tentato PRIMA del fallback cross-lingua di livello 1:
      //      è deterministico (nessuna euristica sui titoli), quindi
      //      va preferito a un semplice tentativo nell'ALTRA lingua.
      //      Senza questa priorità, un titolo abbreviato in archivio
      //      rispetto al titolo Wikipedia reale (es. "The Rise and Fall
      //      of Ziggy Stardust" invece di "...and the Spiders from
      //      Mars") falliva il livello 1 nella lingua richiesta ma
      //      trovava per caso un redirect nell'altra lingua sul titolo
      //      corto, restituendo sempre quella lingua anche quando la
      //      pagina corretta esisteva ed era raggiungibile via MBID.
      //      Tocca MusicBrainz (lento e rate-limitato): solo se il
      //      livello 1 non ha risolto. I sitelink risolti vengono cachati
      //      per MBID, quindi questa salita avviene UNA volta per disco.
      if (empty($result['description']) && $mbid !== '' && $this->wikiTimeLeft() > 1.0) {
        $lvl2 = $this->fetchWikipediaViaMbid($mbid, $lang, $debug);
        if ($debug) {
          $lvl2['debug'] = array_merge($result['debug'] ?? [], $lvl2['debug'] ?? []);
        }
        if (!empty($lvl2['description'])) {
          $result = $lvl2;
        } elseif ($debug) {
          $result['debug'] = $lvl2['debug'];
        }
      }

      if (empty($result['description']) && $this->wikiTimeLeft() > 0.8) {
        $otherLang = ($lang === 'it') ? 'en' : 'it';
        $cross = $this->fetchWikipediaBatchedTitles($artist, $album, $otherLang, $debug);
        if ($debug) {
          $cross['debug'] = array_merge($result['debug'] ?? [], $cross['debug'] ?? []);
        }
        if (!empty($cross['description'])) {
          $result = $cross;
        } elseif ($debug) {
          $result['debug'] = $cross['debug'];
        }
      }

      // ---- LIVELLO 3: euristica fulltext (ultima spiaggia), con
      //      controlli di budget interni ad ogni passo.
      if (empty($result['description']) && $this->wikiTimeLeft() > 1.0) {
        $lvl3 = $this->fetchWikipediaDescription($artist, $album, $lang, $debug);
        if ($debug) {
          $lvl3['debug'] = array_merge($result['debug'] ?? [], $lvl3['debug'] ?? []);
        }
        $result = $lvl3;
      }

      if (empty($result)) {
        $result = ['description' => null, 'lang' => $lang];
      }

      if (!$debug) {
        // RICERCA INCOMPLETA: la lingua richiesta non è stata verificata
        // fino in fondo. Succede quando la catena MBID non si è completata
        // (MusicBrainz/Wikidata in errore o rate limit, oppure livello 2
        // saltato per budget), quando una qualunque richiesta è fallita
        // per rete/429/5xx, o quando il budget è quasi esaurito e qualche
        // livello può essere stato saltato. In questi casi l'esito NON è
        // definitivo e non va congelato in cache: senza questa distinzione
        // un ripiego inglese restava 30 giorni sotto la chiave italiana e
        // un "non trovato" 3 giorni, anche se la pagina italiana esisteva.
        $mbidIncomplete = ($mbid !== '')
          && (!$this->wikiMbidResolved || $this->wikiMbidTransient);
        $incomplete = $mbidIncomplete
          || $this->wikiHttpFailures > 0
          || $this->wikiTimeLeft() < 1.0;

        $hasDesc = !empty($result['description']);
        $effLang = (string)($result['lang'] ?? $lang);

        if ($hasDesc && ($effLang === $lang || !$incomplete)) {
          // Descrizione nella lingua richiesta, oppure ripiego sull'altra
          // lingua dopo una ricerca completa (la pagina nella lingua
          // richiesta non esiste): cache lunga.
          $this->setWikiCache($cacheKey, $result, 60 * 60 * 24 * 30);
        } elseif ($hasDesc) {
          // Ripiego sull'altra lingua con ricerca incompleta: la descrizione
          // viene mostrata subito, ma la cache dura poche ore, così la
          // lingua richiesta viene ritentata appena il servizio risponde.
          $this->setWikiCache($cacheKey, $result, 60 * 60 * 6);
        } elseif (!$incomplete && $this->wikiHttpSuccesses > 0) {
          // "Non trovato" credibile: ricerca completa e rete funzionante.
          // Cache breve: se la pagina viene creata in seguito, la ricerca
          // riparte dopo pochi giorni.
          $this->setWikiCache($cacheKey, $result, 60 * 60 * 24 * 3);
        } else {
          // Errore transitorio: conserva l'ultima descrizione utile e
          // ritenta dopo un cooldown breve, invece di rifare I/O ad ogni visita.
          if ($previous !== null && !empty($previous['payload']['description'])) {
            $result = $previous['payload'];
          }
          $result['transient'] = true;
          $result['http_failures'] = $this->wikiHttpFailures;
          $this->setWikiCache($cacheKey, $result, 900);
        }
      }

      echo json_encode($result);
    } catch (Throwable $e) {
      echo json_encode(['error' => $e->getMessage()]);
    }

    exit;
  }

  // ----------------------------------------------------------
  // Cache su file per le descrizioni Wikipedia.
  // Evita di rifare ogni volta la ricerca lenta (più round-trip
  // HTTP sequenziali) quando l'utente apre/ricarica la stessa
  // scheda album.
  // ----------------------------------------------------------
  private function wikiCacheDir(): string
  {
    $dir = BASE_PATH . '/cache/wiki';
    if (!is_dir($dir)) {
      @mkdir($dir, 0775, true);
    }
    return $dir;
  }

  private function wikiCacheFile(string $key): string
  {
    return $this->wikiCacheDir() . '/' . sha1($key) . '.json';
  }

  private function wikiDescriptionKey(string $artist, string $album, string $mbid, string $lang): string
  {
    $mbid = trim($mbid);
    if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $mbid)) {
      return 'mbid:' . strtolower($mbid) . '|' . $lang;
    }
    return strtolower(trim($artist)) . '|' . strtolower(trim($album)) . '|' . $lang;
  }

  // La lettura non elimina i dati scaduti. La view può presentarli
  // immediatamente mentre l'endpoint li rivalida in background.
  private function getWikiCacheEntry(string $key): ?array
  {
    $file = $this->wikiCacheFile($key);
    if (!is_file($file)) {
      return null;
    }

    $raw  = @file_get_contents($file);
    $data = $raw ? json_decode($raw, true) : null;

    if (!is_array($data) || !isset($data['_expires'], $data['_payload'])) {
      return null;
    }

    if (!is_array($data['_payload'])) {
      return null;
    }
    return [
      'fresh' => time() <= (int)$data['_expires'],
      'payload' => $data['_payload'],
    ];
  }

  private function getWikiCache(string $key): ?array
  {
    // Mantiene la policy originale per le cache interne (es. sitelink).
    $entry = $this->getWikiCacheEntry($key);
    return $entry !== null && $entry['fresh'] ? $entry['payload'] : null;
  }

  private function setWikiCache(string $key, array $payload, int $ttlSeconds): void
  {
    $file = $this->wikiCacheFile($key);
    $data = [
      '_expires' => time() + $ttlSeconds,
      '_payload' => $payload,
    ];
    @file_put_contents($file, json_encode($data), LOCK_EX);
  }

  // Cancella le cache IT ed EN per una coppia artista/album (e, se
  // fornito, per l'MBID), es. dopo il salvataggio del disco.
  private function invalidateWikiCache(string $artist, string $album, string $mbid = ''): void
  {
    $keys = [];
    foreach (['it', 'en'] as $lang) {
      if ($artist !== '' && $album !== '') {
        $keys[] = strtolower($artist) . '|' . strtolower($album) . '|' . $lang;
      }
      if ($mbid !== '') {
        $keys[] = 'mbid:' . strtolower($mbid) . '|' . $lang;
      }
    }
    foreach ($keys as $key) {
      $file = $this->wikiCacheFile($key);
      if (is_file($file)) {
        @unlink($file);
      }
    }
  }

  // ----------------------------------------------------------
  // Esegue una GET verso Wikipedia usando cURL invece di
  // file_get_contents(): su stack PHP/OpenSSL datati (come MAMP
  // con PHP 7.4 + OpenSSL 1.0.2o) file_get_contents fallisce in
  // modo intermittente l'handshake TLS verso siti moderni, mentre
  // cURL gestisce meglio le versioni TLS e i certificati. Ritorna
  // [body, httpCode, error] — error è popolato solo se la
  // richiesta fallisce a livello di connessione (non per HTTP 4xx/5xx,
  // che vengono comunque restituiti come body+code).
  // ----------------------------------------------------------
  private function httpGetWiki(string $url, string $userAgent, int $timeoutSeconds = 5): array
  {
    // BUDGET: se il tempo totale è esaurito, non partire nemmeno.
    // Non conta come fallimento di rete: è un limite nostro.
    $left = $this->wikiTimeLeft();
    if ($left < 0.5) {
      return [null, 0, 'budget esaurito'];
    }
    // Il timeout della singola richiesta non può superare il budget residuo
    $timeoutSeconds = max(1, min($timeoutSeconds, (int)ceil($left)));

    if (!function_exists('curl_init')) {
      // Fallback estremo se cURL non è disponibile (raro)
      $ctx = stream_context_create([
        'http' => [
          'header'        => "User-Agent: {$userAgent}\r\nAccept: application/json",
          'timeout'       => $timeoutSeconds,
          'ignore_errors' => true,
        ],
      ]);
      $body = @file_get_contents($url, false, $ctx);
      if ($body === false) {
        $this->wikiHttpFailures++;
        return [null, 0, 'file_get_contents failed (no curl available)'];
      }
      $this->wikiHttpSuccesses++;
      return [$body, 200, ''];
    }

    // Primo tentativo: verifica SSL completa (comportamento corretto).
    [$body, $code, $error, $errno] = $this->curlGet($url, $userAgent, $timeoutSeconds, true);

    // MAMP (PHP 7.4 + OpenSSL/cURL datati) spesso NON ha un CA bundle
    // configurato (curl.cainfo vuoto in php.ini): in quel caso OGNI
    // richiesta HTTPS fallisce con errno 60 (peer certificate) o 77
    // (CA bundle non leggibile), e la sezione descrizioni resta muta
    // per TUTTI gli album pur con la rete perfettamente funzionante.
    // In tal caso — e SOLO in tal caso — ritenta senza verifica peer:
    // accettabile per letture pubbliche da Wikipedia/MusicBrainz in
    // ambiente di sviluppo locale.
    $sslErrnos = [35, 51, 58, 60, 77, 83]; // famiglie di errori SSL/CA di cURL
    if ($body === null && in_array($errno, $sslErrnos, true)) {
      [$body, $code, $error2, ] = $this->curlGet($url, $userAgent, $timeoutSeconds, false);
      if ($body !== null) {
        // Riuscito senza verifica: segnala nel log errori (una volta per
        // richiesta) così il problema del CA bundle resta visibile.
        error_log('[wiki-desc] SSL verify fallita (' . $error . ') — retry senza verifica riuscito per ' . $url);
        $error = '';
      } else {
        $error = $error . ' | retry no-verify: ' . $error2;
      }
    }

    // RATE LIMIT / servizio momentaneamente saturo (tipico di MusicBrainz,
    // che ammette ~1 richiesta/secondo per IP e risponde 503 alle raffiche):
    // attende un secondo abbondante e ritenta UNA volta — ma solo se il
    // budget residuo lo consente.
    if ($body !== null && in_array($code, [429, 503], true) && $this->wikiTimeLeft() > 2.0) {
      usleep(1200000); // 1,2 s
      [$body2, $code2, , ] = $this->curlGet($url, $userAgent, $timeoutSeconds, true);
      if ($body2 !== null && $code2 < 500 && $code2 !== 429) {
        $body = $body2;
        $code = $code2;
      } else {
        error_log('[wiki-desc] HTTP ' . $code . ' persistente (rate limit?) per ' . $url);
      }
    }

    if ($body === null) {
      $this->wikiHttpFailures++;
      error_log('[wiki-desc] richiesta fallita (' . ($error ?: 'errore sconosciuto') . ') per ' . $url);
      return [null, $code, $error ?: 'curl_exec returned false'];
    }

    if ($code >= 500 || $code === 429) {
      $this->wikiHttpFailures++;
    } else {
      // Risposta arrivata (2xx-4xx): la rete funziona.
      $this->wikiHttpSuccesses++;
    }

    return [$body, $code, ''];
  }

  // Esegue la singola GET cURL. Ritorna [body|null, httpCode, error, errno].
  // ----------------------------------------------------------
  // Duplicati / identita' album
  //
  // Ordine di decisione verificato sui dati reali dell'archivio:
  //  1) stesso release MBID = stessa release, duplicato forte;
  //  2) MBID diversi NON bastano a distinguere due album se arrivano dal
  //     lookup automatico: Them Crooked Vultures ha prodotto due release MBID
  //     diversi ma stesso RG, titolo, anno e tracklist;
  //  3) una release scelta esplicitamente NON e' automaticamente distinta:
  //     MBID diversi restano compatibili finche' anno e tracklist coincidono;
  //  4) release-group uguale = informazione di famiglia, non duplicato da solo;
  //  5) nel fallback titolo-base/hint, anno e tracklist sono tutti obbligatori.
  // ----------------------------------------------------------
  private function findSameAlbum(
    int $artistId,
    string $title,
    string $mbid,
    string $releaseGroup,
    int $year,
    ?int $excludeId,
    bool $releaseExplicit = false,
    array $incomingTrackTitles = []
  ): ?array {
    $db = Database::getInstance();

    $mbid = strtolower(trim($mbid));
    if (!$this->isReleaseMbid($mbid)) {
      $mbid = '';
    }

    $releaseGroup = strtolower(trim($releaseGroup));
    if (!$this->isReleaseMbid($releaseGroup)) {
      $releaseGroup = '';
    }

    // 1) Identita' piu' forte: stessa release MusicBrainz.
    // Il titolo locale puo' essere stato corretto o reso piu' descrittivo,
    // quindi il confronto avviene prima delle euristiche sul titolo.
    if ($mbid !== '') {
      $sql = "
          SELECT id, title, slug, year, mbid, mb_release_group
          FROM albums
          WHERE artist_id = :artist_id
            AND mbid = :mbid
      ";
      $params = [
        ':artist_id' => $artistId,
        ':mbid'      => $mbid,
      ];
      if ($excludeId !== null) {
        $sql .= " AND id <> :exclude_id";
        $params[':exclude_id'] = $excludeId;
      }
      $sql .= " ORDER BY id ASC LIMIT 1";

      $stmt = $db->prepare($sql);
      $stmt->execute($params);
      $sameRelease = $stmt->fetch(PDO::FETCH_ASSOC);
      if ($sameRelease) {
        return $this->withYearConsistency($sameRelease, $year);
      }
    }

    // 2) Fallback: candidate dello stesso artista con lo stesso titolo-base.
    // Il release-group e' solo informazione di supporto: i dati reali
    // dell'archivio dimostrano che release diverse dello stesso gruppo
    // (es. edizioni deluxe/doppio disco) possono essere schede legittime.
    $titleKey = $this->albumBaseTitleKey($title);
    if ($titleKey === '') {
      return null;
    }

    $sql = "
        SELECT id, title, slug, year, mbid, mb_release_group
        FROM albums
        WHERE artist_id = :artist_id
    ";
    $params = [':artist_id' => $artistId];
    if ($excludeId !== null) {
      $sql .= " AND id <> :exclude_id";
      $params[':exclude_id'] = $excludeId;
    }
    $sql .= " ORDER BY id ASC";

    $stmt = $db->prepare($sql);
    $stmt->execute($params);

    $newHint = $this->albumTitleHintKey($title);

    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $cand) {
      if ($this->albumBaseTitleKey((string)($cand['title'] ?? '')) !== $titleKey) {
        continue;
      }

      $candMbid = strtolower(trim((string)($cand['mbid'] ?? '')));
      if (!$this->isReleaseMbid($candMbid)) {
        $candMbid = '';
      }

      $candGroup = strtolower(trim((string)($cand['mb_release_group'] ?? '')));
      if (!$this->isReleaseMbid($candGroup)) {
        $candGroup = '';
      }

      // Se entrambi i release-group sono noti e diversi, l'identita'
      // MusicBrainz contraddice il match locale.
      if ($releaseGroup !== '' && $candGroup !== ''
          && !hash_equals($releaseGroup, $candGroup)) {
        continue;
      }

      $candHint = $this->albumTitleHintKey((string)($cand['title'] ?? ''));
      $candYear = (int)($cand['year'] ?? 0);

      $hintsDiffer = $newHint !== '' && $candHint !== ''
        && !$this->albumHintsEquivalent($newHint, $candHint);
      if ($hintsDiffer) {
        continue;
      }

      // Nel fallback locale l'anno e' obbligatorio: se manca da uno dei
      // due lati, oppure non coincide, non dichiariamo un duplicato.
      if ($year <= 0 || $candYear <= 0 || $year !== $candYear) {
        continue;
      }

      // Anche la tracklist e' obbligatoria nel fallback: stesso numero di
      // tracce e stessi titoli normalizzati nello stesso ordine. Le durate
      // non sono usate come veto perche' release/API diverse possono
      // riportare durate differenti pur riferendosi allo stesso album.
      $candidateTracks = $this->trackModel->getByAlbum((int)$cand['id']);
      if (!$this->sameTracklistTitles($incomingTrackTitles, $candidateTracks)) {
        continue;
      }

      return $cand;
    }

    return null;
  }

  /**
   * Estrae dal POST soltanto i titoli reali della tracklist, mantenendo
   * l'ordine visualizzato nel form.
   */
  private function postedTrackTitles($rawTitles): array
  {
    $out = [];
    foreach ((array)$rawTitles as $title) {
      $title = trim((string)$title);
      if ($title !== '') {
        $out[] = $title;
      }
    }
    return $out;
  }

  /**
   * Confronto conservativo della tracklist: stesso numero di tracce,
   * stessi titoli normalizzati, stesso ordine.
   */
  private function sameTracklistTitles(array $incomingTitles, array $candidateTracks): bool
  {
    $incoming = [];
    foreach ($incomingTitles as $title) {
      $key = $this->trackTitleIdentityKey((string)$title);
      if ($key !== '') {
        $incoming[] = $key;
      }
    }

    if (empty($incoming)) {
      return false;
    }

    usort($candidateTracks, static function (array $a, array $b): int {
      $pa = (int)($a['position'] ?? 0);
      $pb = (int)($b['position'] ?? 0);
      if ($pa === $pb) {
        return (int)($a['id'] ?? 0) <=> (int)($b['id'] ?? 0);
      }
      return $pa <=> $pb;
    });

    $stored = [];
    foreach ($candidateTracks as $track) {
      $key = $this->trackTitleIdentityKey((string)($track['title'] ?? ''));
      if ($key !== '') {
        $stored[] = $key;
      }
    }

    if (count($incoming) !== count($stored) || empty($stored)) {
      return false;
    }

    foreach ($incoming as $idx => $key) {
      if (!isset($stored[$idx]) || !$this->trackTitleKeysMatch($key, $stored[$idx])) {
        return false;
      }
    }

    return true;
  }

  /**
   * Due titoli normalizzati sono considerati lo stesso brano se coincidono
   * oppure differiscono soltanto per una piccola variante di trascrizione.
   * La soglia e' volutamente conservativa: questo confronto viene usato solo
   * quando artista, titolo album, anno, release-group, numero tracce e ordine
   * hanno gia' coinciso. Esempio reale: "Wishing For A Blue Sky" e
   * "Wishing for Blue Sky" devono essere la stessa traccia.
   */
  private function trackTitleKeysMatch(string $a, string $b): bool
  {
    if ($a === $b) {
      return true;
    }
    if ($a === '' || $b === '') {
      return false;
    }

    $la = strlen($a);
    $lb = strlen($b);
    $short = $la <= $lb ? $a : $b;
    $long  = $la <= $lb ? $b : $a;

    if (strlen($short) >= 5 && strpos($long, $short) !== false) {
      return true;
    }

    if ($la <= 255 && $lb <= 255) {
      $maxDistance = (int)floor(max($la, $lb) * 0.15);
      return $maxDistance > 0 && levenshtein($a, $b) <= $maxDistance;
    }

    return false;
  }

  /**
   * Normalizzazione limitata all'identita' della traccia. Non elimina parole
   * significative e non usa fuzzy matching: neutralizza soltanto maiuscole,
   * apostrofi tipografici, ampersand, punteggiatura e spazi.
   */
  private function trackTitleIdentityKey(string $title): string
  {
    $title = html_entity_decode(trim($title), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $title = str_replace(["’", "‘", "`"], "'", $title);
    $title = str_replace('&', ' and ', $title);

    if (function_exists('mb_strtolower')) {
      $title = mb_strtolower($title, 'UTF-8');
    } else {
      $title = strtolower($title);
    }

    $title = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $title);
    $title = preg_replace('/\s+/u', ' ', trim((string)$title));

    return trim((string)$title);
  }

  /**
   * Stessa release MBID ma anno differente non crea un secondo album:
   * marca solo la discordanza per il messaggio di validazione.
   */
  private function withYearConsistency(array $album, int $incomingYear): array
  {
    $storedYear = (int)($album['year'] ?? 0);
    if ($incomingYear > 0 && $storedYear > 0 && $incomingYear !== $storedYear) {
      $album['_year_mismatch'] = true;
      $album['_incoming_year'] = $incomingYear;
    }
    return $album;
  }

  // Titolo album senza la parte finale tra parentesi o quadre,
  // ridotto a lettere e cifre minuscole: "Weezer (The Green Album)"
  // e "Weezer" danno entrambi "weezer".
  private function albumBaseTitleKey(string $title): string
  {
    $t = trim($title);
    $t = preg_replace('/\s*[\(\[][^\)\]]*[\)\]]\s*$/u', '', $t) ?? $t;
    $t = function_exists('mb_strtolower') ? mb_strtolower($t, 'UTF-8') : strtolower($t);
    return (string)preg_replace('/[^\pL\pN]+/u', '', $t);
  }

  // Soprannome tra parentesi alla fine del titolo, normalizzato:
  // "Weezer (The Green Album)" e "Weezer (Green)" danno "green";
  // "Weezer" da' stringa vuota.
  private function albumTitleHintKey(string $title): string
  {
    if (!preg_match('/[\(\[]([^\)\]]*)[\)\]]\s*$/u', trim($title), $m)) {
      return '';
    }
    $h = function_exists('mb_strtolower') ? mb_strtolower($m[1], 'UTF-8') : strtolower($m[1]);
    $h = (string)preg_replace('/[^\pL\pN]+/u', ' ', $h);
    $h = (string)preg_replace('/^\s*the\s+/u', '', $h);
    $h = (string)preg_replace('/\s+album\s*$/u', '', $h);
    return (string)preg_replace('/\s+/u', '', $h);
  }

  private function albumHintsEquivalent(string $a, string $b): bool
  {
    return $a !== '' && $b !== '' && hash_equals($a, $b);
  }

  private function isReleaseMbid(string $mbid): bool
  {
    return (bool)preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', strtolower(trim($mbid)));
  }

  // Release-group MusicBrainz di una release. Cache per la durata della
  // richiesta e pausa di 1,1 s tra due chiamate, come richiesto dal
  // limite di MusicBrainz (1 richiesta al secondo).
  //
  // Valori di ritorno distinti:
  //   ''    MBID assente o non valido;
  //   null  MBID valido ma release-group NON risolto (rete, SSL, 503):
  //         il chiamante non deve trattarlo come MBID assente;
  //   'id'  release-group trovato.
  // Gli esiti non risolti non vengono messi in cache, cosi' una seconda
  // chiamata nella stessa richiesta puo' riuscire.
  private function releaseGroupOf(string $releaseMbid): ?string
  {
    static $cache = [];
    static $lastCall = 0.0;

    $releaseMbid = strtolower(trim($releaseMbid));
    if (!$this->isReleaseMbid($releaseMbid)) {
      return '';
    }
    if (array_key_exists($releaseMbid, $cache)) {
      return $cache[$releaseMbid];
    }

    $url = 'https://musicbrainz.org/ws/2/release/' . $releaseMbid . '?inc=release-groups&fmt=json';
    $sslErrnos = [35, 51, 58, 60, 77, 83]; // stessi errori SSL/CA gestiti per le descrizioni

    for ($attempt = 1; $attempt <= 2; $attempt++) {
      $wait = 1.1 - (microtime(true) - $lastCall);
      if ($lastCall > 0 && $wait > 0) {
        usleep((int)($wait * 1000000));
      }
      $lastCall = microtime(true);

      [$body, $code, , $errno] = $this->curlGet($url, APP_USER_AGENT, 8, true);

      // MAMP senza CA bundle: ritenta senza verifica, come fetchUrl().
      if ($body === null && in_array($errno, $sslErrnos, true)) {
        [$body, $code, , ] = $this->curlGet($url, APP_USER_AGENT, 8, false);
      }

      if ($body !== null && $code === 200) {
        $data  = json_decode($body, true);
        $group = strtolower((string)($data['release-group']['id'] ?? ''));
        if ($group !== '') {
          $cache[$releaseMbid] = $group;
          return $group;
        }
        return null;
      }

      // Rate limit o servizio occupato: un secondo tentativo.
      if (!in_array($code, [429, 503], true) && $body !== null) {
        break;
      }
    }

    return null;
  }

  private function curlGet(string $url, string $userAgent, int $timeoutSeconds, bool $verifySsl): array
  {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
      CURLOPT_RETURNTRANSFER => true,
      CURLOPT_HTTPHEADER     => ["User-Agent: {$userAgent}", 'Accept: application/json'],
      CURLOPT_TIMEOUT        => $timeoutSeconds,
      CURLOPT_CONNECTTIMEOUT => min(5, $timeoutSeconds),
      CURLOPT_SSL_VERIFYPEER => $verifySsl,
      CURLOPT_SSL_VERIFYHOST => $verifySsl ? 2 : 0,
      CURLOPT_FOLLOWLOCATION => true,
      CURLOPT_MAXREDIRS      => 3,
      CURLOPT_ENCODING       => '', // accetta gzip: risposte Wikipedia molto più rapide
    ]);

    $body  = curl_exec($ch);
    $error = curl_error($ch);
    $errno = (int) curl_errno($ch);
    $code  = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    return [$body === false ? null : $body, $code, $error, $errno];
  }

  // ----------------------------------------------------------
  // PERCORSO DETERMINISTICO — dall'MBID alla pagina Wikipedia
  //
  // Catena: release MBID → release-group → relazione "wikidata"
  // → entità Wikidata → sitelink itwiki/enwiki → estratto per
  // TITOLO ESATTO. Nessuna ricerca fulltext, nessuna blacklist:
  // il collegamento è curato a mano dalla community MusicBrainz/
  // Wikidata, quindi la pagina è per definizione quella giusta.
  //
  // Esempio reale: Slip (Quicksand) → release-group
  // 24f9fe37-… → Wikidata Q7540796 → enwiki "Slip (album)".
  // ----------------------------------------------------------
  private function fetchWikipediaViaMbid(string $mbid, string $lang, bool $debug = false): array
  {
    $ua       = defined('APP_USER_AGENT') ? APP_USER_AGENT : 'GrizzlyMusicArchive/1.0';
    $debugLog = [];
    $fail     = function (string $step, array $extra = []) use (&$debugLog, $lang, $debug) {
      if ($debug) $debugLog[] = array_merge(['step' => 'mbid-path', 'fail_at' => $step], $extra);
      $out = ['description' => null, 'lang' => $lang];
      if ($debug) $out['debug'] = $debugLog;
      return $out;
    };

    $otherLang = ($lang === 'it') ? 'en' : 'it';

    // CACHE SITELINK: la catena MusicBrainz→Wikidata è costosa (2-3
    // richieste, con MB rate-limitato a ~1/s). I titoli pagina risolti
    // per questo MBID vengono cachati: le richieste successive (inclusa
    // l'altra lingua) saltano MusicBrainz del tutto.
    $slKey  = 'sitelinks:' . strtolower($mbid);
    $titles = $this->getWikiCache($slKey); // ['it' => titolo|'', 'en' => titolo|'']

    if (!is_array($titles)) {
      $titles = $this->resolveMbidSitelinks($mbid, $ua, $debugLog, $debug);
      if ($titles === null) {
        // Errore HTTP nella catena: non cachare, e segnala ad apiDescription
        // che l'assenza della pagina nella lingua richiesta non è definitiva.
        $this->wikiMbidTransient = true;
        return $fail('mb-chain');
      }
      // Catena completata (anche se senza sitelink): cache 30 giorni
      $this->setWikiCache($slKey, $titles, 60 * 60 * 24 * 30);
    } elseif ($debug) {
      $debugLog[] = ['step' => 'sitelinks-cache-hit', 'titles' => $titles];
    }

    // Titoli it/en noti: l'esistenza della pagina nella lingua richiesta è
    // un dato certificato MusicBrainz/Wikidata, non un'ipotesi.
    $this->wikiMbidResolved = true;

    $pageTitle = $titles[$lang] ?? '';
    $pageLang  = $lang;
    if ($pageTitle === '' && !empty($titles[$otherLang])) {
      // Cross-lingua: meglio una descrizione in inglese subito che nessuna
      $pageTitle = $titles[$otherLang];
      $pageLang  = $otherLang;
    }

    if ($pageTitle === '') return $fail('no-sitelink');

    // --- Estratto per titolo esatto (con redirect) ---
    $code = 0;
    $err  = '';
    $extract = $this->wikiExtractByTitle($pageTitle, $pageLang, $ua, $code, $err);
    if ($debug) {
      $debugLog[] = ['step' => 'wiki-extract', 'http_code' => $code, 'curl_error' => $err,
                     'extract_length' => strlen($extract)];
    }
    if ($extract === '') {
      // Estratto vuoto per errore di rete/rate limit: la pagina esiste
      // (sitelink certificato) ma non è stata letta, esito non definitivo.
      if ($err !== '' || $code === 0 || $code === 429 || $code >= 500) {
        $this->wikiMbidTransient = true;
      }
      return $fail('empty-extract');
    }

    // Nessun filtro euristico qui: la pagina è certificata dalla catena
    // MusicBrainz→Wikidata, quindi l'estratto è per definizione corretto.
    $text = preg_replace("/\n{3,}/", "\n\n", $extract);
    $text = trim($text);

    $out = [
      'description' => $text,
      'lang'        => $pageLang,
      'page_title'  => $pageTitle,
      'wiki_url'    => 'https://' . $pageLang . '.wikipedia.org/wiki/' . rawurlencode(str_replace(' ', '_', $pageTitle)),
      'source'      => 'mbid',
    ];
    if ($debug) $out['debug'] = $debugLog;
    return $out;
  }

  // Recupera l'estratto introduttivo di una pagina Wikipedia dato il
  // TITOLO ESATTO (segue i redirect). Ritorna '' se la pagina non esiste
  // o l'estratto è vuoto. $httpCode/$httpErr riportano l'esito HTTP.
  private function wikiExtractByTitle(string $pageTitle, string $lang, string $ua, ?int &$httpCode = null, ?string &$httpErr = null): string
  {
    $url = 'https://' . $lang . '.wikipedia.org/w/api.php'
         . '?action=query&prop=extracts&exintro=1&explaintext=1&redirects=1'
         . '&titles=' . urlencode($pageTitle)
         . '&format=json&utf8=1';
    [$raw, $httpCode, $httpErr] = $this->httpGetWiki($url, $ua);
    $data  = $raw ? json_decode($raw, true) : null;
    $pages = $data['query']['pages'] ?? [];
    $page  = reset($pages);
    return trim($page['extract'] ?? '');
  }

  // Risolve la catena release MBID → release-group → Wikidata → sitelink
  // e ritorna ['it' => titolo|'', 'en' => titolo|''].
  // Ritorna NULL se un errore HTTP ha impedito di completare la catena
  // (in tal caso il risultato NON va cachato).
  private function resolveMbidSitelinks(string $mbid, string $ua, array &$debugLog, bool $debug): ?array
  {
    // --- 1. release → release-group ---
    $url = 'https://musicbrainz.org/ws/2/release/' . rawurlencode($mbid)
         . '?inc=release-groups&fmt=json';
    [$raw, $code, $err] = $this->httpGetWiki($url, $ua);
    $data = $raw ? json_decode($raw, true) : null;
    if ($debug) {
      $debugLog[] = ['step' => 'mb-release', 'http_code' => $code, 'curl_error' => $err,
                     'rg_found' => !empty($data['release-group']['id'])];
    }
    if ($raw === null || $code >= 500 || $code === 429) return null; // errore rete
    $rgId = $data['release-group']['id'] ?? '';
    if ($rgId === '') {
      // Risposta valida ma release inesistente (es. MBID obsoleto): esito
      // definitivo, cachabile come "nessun sitelink".
      return ['it' => '', 'en' => ''];
    }

    // --- 2. release-group → relazioni URL (wikidata / wikipedia) ---
    $url = 'https://musicbrainz.org/ws/2/release-group/' . rawurlencode($rgId)
         . '?inc=url-rels&fmt=json';
    [$raw, $code, $err] = $this->httpGetWiki($url, $ua);
    $data = $raw ? json_decode($raw, true) : null;
    if ($raw === null || $code >= 500 || $code === 429) return null;

    $qid        = '';  // entità Wikidata (es. Q7540796)
    $titles     = ['it' => '', 'en' => ''];
    foreach (($data['relations'] ?? []) as $rel) {
      $type   = $rel['type'] ?? '';
      $relUrl = $rel['url']['resource'] ?? '';
      if ($type === 'wikidata' && preg_match('~wikidata\.org/wiki/(Q\d+)~', $relUrl, $m)) {
        $qid = $m[1];
      }
      // Link wikipedia diretti (relazione legacy)
      if ($type === 'wikipedia' && preg_match('~https?://(it|en)\.wikipedia\.org/wiki/(.+)$~', $relUrl, $m)) {
        $titles[$m[1]] = urldecode(str_replace('_', ' ', $m[2]));
      }
    }
    if ($debug) {
      $debugLog[] = ['step' => 'mb-rg-rels', 'http_code' => $code, 'curl_error' => $err,
                     'wikidata' => $qid];
    }

    // --- 3. Wikidata → sitelink it+en in una chiamata ---
    if ($qid !== '' && ($titles['it'] === '' || $titles['en'] === '')) {
      $url = 'https://www.wikidata.org/w/api.php?action=wbgetentities'
           . '&ids=' . rawurlencode($qid)
           . '&props=sitelinks&sitefilter=' . rawurlencode('itwiki|enwiki')
           . '&format=json';
      [$raw, $code, $err] = $this->httpGetWiki($url, $ua);
      $data = $raw ? json_decode($raw, true) : null;
      if ($raw === null || $code >= 500 || $code === 429) return null;

      $sitelinks = $data['entities'][$qid]['sitelinks'] ?? [];
      if ($titles['it'] === '' && !empty($sitelinks['itwiki']['title'])) {
        $titles['it'] = $sitelinks['itwiki']['title'];
      }
      if ($titles['en'] === '' && !empty($sitelinks['enwiki']['title'])) {
        $titles['en'] = $sitelinks['enwiki']['title'];
      }
      if ($debug) {
        $debugLog[] = ['step' => 'wikidata-sitelink', 'http_code' => $code,
                       'curl_error' => $err, 'titles' => $titles];
      }
    }

    return $titles;
  }

  // ----------------------------------------------------------
  // LIVELLO 1 — Titoli esatti in UNA richiesta batch
  //
  // Le pagine Wikipedia degli album seguono una convenzione di naming
  // stabile ma DIVERSA per lingua quando serve disambiguare:
  //   EN: "Titolo (Artista album)"  — es. "Songs of Praise (Shame album)"
  //   IT: "Titolo (album Artista)"  — es. "Back in Black (album AC/DC)"
  // altrimenti "Titolo (album)" o semplicemente "Titolo".
  // Tutti i candidati vengono richiesti in UNA SOLA chiamata API
  // (titles=A|B|C con redirect): una richiesta, ~300 ms, e la stragrande
  // maggioranza dei dischi è risolta. Ogni estratto viene validato
  // (artista citato, termine da disco, non bio/singolo/disambigua) e
  // vince il candidato con priorità più alta.
  // ----------------------------------------------------------
  private function fetchWikipediaBatchedTitles(string $artist, string $album, string $lang, bool $debug = false): array
  {
    $ua       = defined('APP_USER_AGENT') ? APP_USER_AGENT : 'GrizzlyMusicArchive/1.0';
    $debugLog = [];

    // Varianti di capitalizzazione dell'artista: i titoli MediaWiki sono
    // case-sensitive (tranne la prima lettera), e band come "shame"
    // stilizzate in minuscolo possono essere archiviate in entrambi i modi.
    $artistVariants = array_values(array_unique([
      $artist,
      ucwords(strtolower($artist)),
    ]));

    $candidates = [];
    // Convenzione Wikipedia IT: "Titolo (album Artista)" — ordine
    // invertito rispetto a quella inglese "Titolo (Artista album)".
    // Va provata PRIMA per lang=it, altrimenti la ricerca italiana
    // fallisce sempre sui titoli che richiedono disambiguazione e il
    // fallback cross-lingua finisce per restituire sempre la pagina EN.
    if ($lang === 'it') {
      foreach ($artistVariants as $a) {
        $candidates[] = $album . ' (album ' . $a . ')';
      }
    }
    foreach ($artistVariants as $a) {
      $candidates[] = $album . ' (' . $a . ' album)';
    }
    // Le varianti CON l'artista vanno provate PRIMA del generico
    // "(album)": quando esistono più opere omonime (es. "Garbage"
    // dei Garbage, EP degli Autechre, "GarbAge" di Nitro), il titolo
    // generico può appartenere — o redirigere — all'opera di un ALTRO
    // artista, mentre "Titolo (Artista)" è univoco per costruzione.
    foreach ($artistVariants as $a) {
      $candidates[] = $album . ' (' . $a . ')';
    }
    $candidates[] = $album . ' (album)';
    $candidates[] = $album;
    // Il separatore | non può comparire nei titoli MediaWiki: per sicurezza
    // scarta candidati che lo contengano (titolo album anomalo).
    $candidates = array_values(array_unique(array_filter($candidates, function ($t) {
      return strpos($t, '|') === false;
    })));

    $url = 'https://' . $lang . '.wikipedia.org/w/api.php'
         . '?action=query&prop=extracts&exintro=1&explaintext=1&exlimit=20&redirects=1'
         . '&titles=' . urlencode(implode('|', $candidates))
         . '&format=json&utf8=1';

    [$raw, $code, $err] = $this->httpGetWiki($url, $ua);
    $data = $raw ? json_decode($raw, true) : null;

    if ($debug) {
      $debugLog[] = ['step' => 'batched-titles', 'lang' => $lang,
                     'candidates' => $candidates,
                     'http_code' => $code, 'curl_error' => $err,
                     'pages_returned' => count($data['query']['pages'] ?? [])];
    }

    $out = ['description' => null, 'lang' => $lang];
    if (empty($data['query']['pages'])) {
      if ($debug) $out['debug'] = $debugLog;
      return $out;
    }

    // Mappa ogni candidato al titolo FINALE della pagina, seguendo le
    // catene di normalizzazione e redirect riportate dall'API.
    $normalized = [];
    foreach (($data['query']['normalized'] ?? []) as $n) {
      $normalized[$n['from']] = $n['to'];
    }
    $redirects = [];
    foreach (($data['query']['redirects'] ?? []) as $r) {
      $redirects[$r['from']] = $r['to'];
    }

    $finalTitleOf = function (string $t) use ($normalized, $redirects): string {
      if (isset($normalized[$t])) $t = $normalized[$t];
      $hops = 0;
      while (isset($redirects[$t]) && $hops < 5) {
        $t = $redirects[$t];
        $hops++;
      }
      return $t;
    };

    // Estratti per titolo finale (le pagine mancanti non hanno extract)
    $extractByTitle = [];
    foreach ($data['query']['pages'] as $page) {
      $t = $page['title'] ?? '';
      $e = trim($page['extract'] ?? '');
      if ($t !== '' && $e !== '') {
        $extractByTitle[$t] = $e;
      }
    }

    // Valuta i candidati IN ORDINE DI PRIORITÀ: il primo valido vince.
    foreach ($candidates as $cand) {
      $pageTitle = $finalTitleOf($cand);
      $extract   = $extractByTitle[$pageTitle] ?? '';
      if ($extract === '') continue;

      // Le disambigue NON sempre contengono "può riferirsi" nell'estratto
      // (spesso l'API restituisce la sola lista nuda "Titolo – descrizione",
      // che supera tutti i controlli sul testo): il TITOLO FINALE però le
      // tradisce sempre. Scoperto col caso "Garbage": il candidato
      // "Garbage (album)" redirigeva a "Garbage (disambigua)" e la lista
      // finiva dritta nel box note.
      if (stripos($pageTitle, '(disambigua') !== false
          || stripos($pageTitle, '(disambiguation') !== false) {
        if ($debug) $debugLog[] = ['step' => 'batched-validate', 'title' => $pageTitle, 'valid' => false, 'reason' => 'disambigua'];
        continue;
      }

      if (!$this->isValidAlbumExtract($extract, $artist, $album)) {
        if ($debug) $debugLog[] = ['step' => 'batched-validate', 'title' => $pageTitle, 'valid' => false];
        continue;
      }

      $text = preg_replace("/\n{3,}/", "\n\n", $extract);
      $text = trim($text);

      $out = [
        'description' => $text,
        'lang'        => $lang,
        'page_title'  => $pageTitle,
        'wiki_url'    => 'https://' . $lang . '.wikipedia.org/wiki/' . rawurlencode(str_replace(' ', '_', $pageTitle)),
        'source'      => 'exact-title',
      ];
      if ($debug) $out['debug'] = $debugLog;
      return $out;
    }

    if ($debug) $out['debug'] = $debugLog;
    return $out;
  }

  // Valida un estratto come "pagina di un album di questo artista":
  // niente disambigue, niente bio/singoli (blacklist condivisa), deve
  // contenere un termine da disco e citare l'artista.
  private function isValidAlbumExtract(string $extract, string $artist, string $album = ''): bool
  {
    $extractLower = strtolower($extract);

    if (stripos($extract, 'may refer to') !== false
        || stripos($extract, 'può riferirsi') !== false) {
      return false;
    }

    // RILEVATORE STRUTTURALE DI DISAMBIGUAZIONE.
    // Le disambigue italiane moderne NON contengono "può riferirsi": sono
    // un semplice elenco in cui ogni riga inizia col titolo cercato seguito
    // da un trattino e una tipologia diversa, es.:
    //   "Repetition – brano musicale di David Bowie..."
    //   "Repetition – singolo dei DD Smash del 1981"
    //   "Repetition – album ..."
    // Una vera pagina-album ha UNA definizione in prosa, non un elenco di
    // omonimi. Se troviamo più righe che iniziano con "<titolo> –/-/("
    // riferite a opere DIVERSE, è una disambigua: scartiamo.
    if ($this->looksLikeDisambiguation($extract, $album)) {
      return false;
    }

    $intro = substr($extractLower, 0, 250);
    foreach ($this->wikiRejectMarkers() as $marker) {
      if (strpos($intro, $marker) !== false) {
        return false;
      }
    }

    if (strpos($extractLower, 'album') === false
        && strpos($extractLower, 'disco') === false
        && strpos($extractLower, 'ep ') === false
        && !preg_match('/\blp\b/', $extractLower)) {
      return false;
    }

    // Il nome artista deve comparire nell'estratto, MA con tolleranza
    // sull'articolo "The" iniziale: le due Wikipedia lo trattano
    // diversamente (EN tiene "The Smashing Pumpkins", IT scrive "degli
    // Smashing Pumpkins" senza articolo). Un confronto esatto scarterebbe
    // la pagina italiana VERA quando in archivio l'artista è salvato con
    // "The" (forma ufficiale MusicBrainz). Proviamo il nome così com'è e,
    // se non c'è, anche senza "The" iniziale.
    $artistNoThe = preg_replace('/^the\s+/i', '', trim($artist));
    $artistFound = stripos($extract, $artist) !== false
        || ($artistNoThe !== '' && $artistNoThe !== $artist
            && stripos($extract, $artistNoThe) !== false);
    if (!$artistFound) {
      return false;
    }

    // ANTI-OMONIMIA EPONIMA: se il titolo dell'album COINCIDE col nome
    // dell'artista (album eponimo, es. "Garbage" dei Garbage), il
    // controllo qui sopra è vuoto — QUALSIASI pagina intitolata così
    // cita il nome almeno una volta, perché è il titolo dell'opera:
    // l'EP "Garbage" degli Autechre o il "GarbAge" di Nitro passavano.
    // Una vera pagina-album eponimo cita il nome ALMENO DUE volte
    // (titolo + attribuzione: "Garbage è il primo album ... dei
    // Garbage"); le opere omonime di ALTRI artisti una sola. Il raro
    // falso negativo (pagina che usa "omonimo" senza ripetere il nome)
    // viene recuperato dal livello 2 (MBID → Wikidata, deterministico)
    // o dal cross-lingua: meglio nessuna descrizione che quella di un
    // altro artista.
    if ($album !== '' && strcasecmp(trim($album), trim($artist)) === 0) {
      // Album eponimo (titolo = nome band). Serve distinguere l'album VERO
      // dall'opera omonima di un ALTRO artista. Due segnali sufficienti:
      //  (a) il nome band compare ALMENO DUE volte (titolo + attribuzione:
      //      "Garbage is the debut album by ... Garbage") — pattern inglese;
      //  (b) OPPURE compare una volta + la parola "omonimo/omonima": è il
      //      modo in cui l'ITALIANO evita di ripetere il nome ("Garbage è
      //      il primo album del gruppo musicale statunitense OMONIMO").
      //      Senza (b) tutte le pagine-album eponime italiane fallivano e
      //      ripiegavano sull'inglese.
      $needle = (stripos($extract, $artist) !== false)
          ? strtolower($artist)
          : strtolower($artistNoThe);
      $nameCount = ($needle !== '') ? substr_count($extractLower, $needle) : 0;
      $hasOmonimo = (stripos($extract, 'omonim') !== false); // omonimo/omonima/omonime

      if ($nameCount < 2 && !($nameCount >= 1 && $hasOmonimo)) {
        return false;
      }
    }

    return true;
  }

  // Rileva se un estratto è una PAGINA DI DISAMBIGUAZIONE travestita da
  // definizione. Vero quando l'estratto contiene 2+ voci che iniziano con
  // il titolo cercato seguito da un separatore di glossa (– - :) e da una
  // tipologia diversa. È il pattern delle disambigue IT ("Repetition –
  // brano di X / Repetition – singolo di Y / ...") che non usano la
  // formula "può riferirsi" e passerebbero altrimenti i controlli.
  private function looksLikeDisambiguation(string $extract, string $album): bool
  {
    $album = trim($album);
    if ($album === '') return false;

    // Conta quante volte "<album> <sep>" compare come inizio di una voce.
    // I separatori includono trattino semplice, en-dash, em-dash, due punti.
    // \b non funziona bene con caratteri unicode nel titolo, quindi ancoriamo
    // sul titolo esatto seguito da spazio e separatore.
    $quoted = preg_quote($album, '~');
    $pattern = '~' . $quoted . '\s*[\x{2013}\x{2014}\-:]\s+~u';

    $matches = preg_match_all($pattern, $extract, $m);
    if ($matches >= 2) {
      return true;
    }

    // Segnale aggiuntivo: la parola "disambigua"/"disambiguation" nel testo
    // (a volte l'estratto della pagina la contiene esplicitamente).
    if (stripos($extract, 'disambigua') !== false
        || stripos($extract, 'disambiguation') !== false) {
      return true;
    }

    return false;
  }

  // Frasi che identificano pagine DA SCARTARE (bio artista, singolo,
  // brano, canzone): condivise tra livello 2 e livello 3.
  private function wikiRejectMarkers(): array
  {
    return [
      // Biografia artista
      'è un gruppo musicale', 'è una band', 'è un cantante', 'è una cantante',
      'è un complesso', 'sono un gruppo', 'è un musicista', 'è un duo',
      'is a band', 'is an american', 'is a british', 'is an english',
      'are an american', 'are a british', 'is a singer', 'is a musician',
      'is a rock band', 'is a musical group', 'formatasi', 'formatosi',
      'formed in', 'is a singer-songwriter',
      // Singolo / brano / canzone
      'è un singolo', 'è una canzone', 'è un brano', 'è il singolo',
      'is a single', 'is a song', 'is the lead single', 'is the debut single',
      'is the second single', 'is the third single',
    ];
  }

  // ----------------------------------------------------------
  // Cerca su Wikipedia la pagina dell'album e ne estrae l'intro
  // Strategia: prova "Artista Album (album)" → "Artista Album"
  // ----------------------------------------------------------
  private function fetchWikipediaDescription(string $artist, string $album, string $lang, bool $debug = false): array
  {
    $ua  = defined('APP_USER_AGENT') ? APP_USER_AGENT : 'GrizzlyMusicArchive/1.0';

    $debugLog = [];

    // Candidati da provare in ordine — i primi forzano la pagina "album"
    $candidates = [
      $album . ' (' . strtolower($artist) . ' album)',
      $album . ' (album)',
      $album . ' (' . $artist . ')',
      $artist . ' ' . $album,
      $album,
    ];

    $base = 'https://' . $lang . '.wikipedia.org/w/api.php';

    // Frasi che indicano una pagina DA SCARTARE:
    // biografia artista, oppure singolo / brano / canzone
    $rejectMarkers = $this->wikiRejectMarkers();

    // Una pagina è considerata un ALBUM se NON è stata scartata dalla
    // blacklist sopra E contiene la parola "album"/"disco" nel testo.
    // (la verifica avviene più sotto, dopo aver letto l'estratto)

    foreach ($candidates as $query) {
      // Budget esaurito: fermati subito, la risposta deve tornare al client
      if ($this->wikiTimeLeft() < 0.8) break;
      // 1. Cerca il titolo esatto della pagina
      $searchUrl = $base
        . '?action=query&list=search&srsearch=' . urlencode($query)
        . '&srlimit=5&format=json&utf8=1';

      $raw  = null;
      $data = null;
      $httpCode = 0;
      $curlError = '';
      [$raw, $httpCode, $curlError] = $this->httpGetWiki($searchUrl, $ua);
      $data = $raw ? json_decode($raw, true) : null;

      if ($debug) {
        $debugLog[] = [
          'step'        => 'search',
          'query'       => $query,
          'http_code'   => $httpCode,
          'curl_error'  => $curlError,
          'raw_length'  => $raw === null ? false : strlen($raw),
          'json_valid'  => $data !== null,
          'hits_found'  => count($data['query']['search'] ?? []),
        ];
      }

      $hits = $data['query']['search'] ?? [];
      if (empty($hits)) continue;

      $albumLower  = strtolower($album);
      $artistLower = strtolower($artist);

      // Normalizza un titolo Wikipedia rimuovendo i suffissi tra parentesi
      // es. "Korn (album)" -> "korn", "Issues (Korn) -> "issues"
      $normalizeTitle = function (string $t): string {
        $t = preg_replace('/\s*\([^)]*\)\s*/', ' ', $t); // togli (…)
        $t = strtolower(trim($t));
        $t = preg_replace('/\s+/', ' ', $t);
        return $t;
      };
      $albumNorm = $normalizeTitle($album);

      // Prova ogni risultato finché non ne troviamo uno che è davvero un album
      foreach ($hits as $hit) {
        if ($this->wikiTimeLeft() < 0.8) break 2;
        $pageTitle = $hit['title'] ?? '';
        if ($pageTitle === '') continue;

        $titleLower = strtolower($pageTitle);

        // Salta se il titolo è ESATTAMENTE il nome dell'artista (= pagina bio)
        if ($titleLower === $artistLower) continue;

        // CONTROLLO DECISIVO: il titolo della pagina, ripulito dai suffissi
        // tra parentesi, deve corrispondere all'album cercato.
        // Questo evita di pescare un ALTRO album dello stesso artista
        // (es. cercando "Korn" non deve restituire "Issues").
        $pageTitleNorm = $normalizeTitle($pageTitle);
        if ($pageTitleNorm !== $albumNorm) {
          continue;
        }

        // Guardia sul TITOLO: le pagine "(disambigua)" possono normalizzare
        // allo stesso titolo dell'album e il loro estratto (lista nuda)
        // non sempre contiene "può riferirsi" — vedi caso "Garbage".
        if (stripos($pageTitle, '(disambigua') !== false
            || stripos($pageTitle, '(disambiguation') !== false) {
          continue;
        }

        // 2. Recupera l'estratto introduttivo della pagina
        $extractUrl = $base
          . '?action=query&prop=extracts&exintro=1&explaintext=1&redirects=1'
          . '&titles=' . urlencode($pageTitle)
          . '&format=json&utf8=1';

        $raw2  = null;
        [$raw2, , ] = $this->httpGetWiki($extractUrl, $ua);
        $data2 = $raw2 ? json_decode($raw2, true) : null;

        $pages = $data2['query']['pages'] ?? [];
        $page  = reset($pages);

        $extract = trim($page['extract'] ?? '');
        if ($extract === '') continue;

        $extractLower = strtolower($extract);

        // Scarta disambiguazioni
        if (stripos($extract, 'may refer to') !== false
            || stripos($extract, 'può riferirsi') !== false) {
          continue;
        }

        // Disambigua strutturale (elenco di omonimi senza "può riferirsi"):
        // è il caso "Repetition" IT (brano Bowie / singolo DD Smash / album…)
        // che bucava tutti i controlli sotto perché la lista contiene sia
        // "album" sia, a volte, il nome dell'artista giusto.
        if ($this->looksLikeDisambiguation($extract, $album)) {
          if ($debug) $debugLog[] = ['step' => 'lvl3-validate', 'title' => $pageTitle, 'valid' => false, 'reason' => 'disambigua-strutturale'];
          continue;
        }

        // La definizione sta sempre nella prima frase: analizziamo
        // solo l'inizio dell'intro per decidere se scartare.
        $intro = substr($extractLower, 0, 250);

        // Scarta se è una biografia / singolo / brano / canzone.
        // (blacklist forte: queste frasi compaiono SEMPRE nella prima riga)
        $reject = false;
        foreach ($rejectMarkers as $marker) {
          if (strpos($intro, $marker) !== false) {
            $reject = true;
            break;
          }
        }
        if ($reject) continue;

        // A questo punto NON è una bio né un singolo/brano.
        // Accettiamo la pagina se nell'intero estratto compare una parola
        // che indica un disco: "album"/"disco"/"ep " oppure "LP" (usato
        // spesso da Wikipedia IT per dischi più datati, es. "è il settimo
        // LP della band"). "lp" va cercato come parola intera per evitare
        // falsi positivi (es. "help", "alps").
        // Se nessuna di queste è presente, proviamo il candidato successivo.
        if (strpos($extractLower, 'album') === false
            && strpos($extractLower, 'disco') === false
            && strpos($extractLower, 'ep ') === false
            && !preg_match('/\blp\b/', $extractLower)) {
          continue;
        }

        // CONTROLLO ANTI-OMONIMIA: quando il titolo dell'album coincide
        // con un termine generico (es. "Heavy Metal" = nome di un genere
        // musicale), la pagina sbagliata può comunque superare i controlli
        // sopra (nessuna bio/singolo, contiene "album" da qualche parte).
        // Una vera pagina-album cita SEMPRE il nome dell'artista
        // nell'introduzione ("è il primo album in studio di X" /
        // "is the debut album by X"): se l'artista non compare affatto
        // nell'estratto, scartiamo e proviamo il prossimo candidato.
        if (stripos($extract, $artist) === false) {
          continue;
        }

        // ANTI-OMONIMIA EPONIMA (stessa regola di isValidAlbumExtract):
        // titolo album == nome artista rende vuoto il controllo sopra,
        // perché ogni opera omonima cita il nome nel proprio incipit.
        // La vera pagina-album eponimo lo cita almeno due volte.
        if (strcasecmp(trim($album), trim($artist)) === 0
            && substr_count($extractLower, strtolower($artist)) < 2) {
          continue;
        }

        // OK: pagina valida
        $text = preg_replace("/\n{3,}/", "\n\n", $extract);
        $text = trim($text);

        $out = [
          'description' => $text,
          'lang'        => $lang,
          'page_title'  => $pageTitle,
          'wiki_url'    => 'https://' . $lang . '.wikipedia.org/wiki/' . urlencode(str_replace(' ', '_', $pageTitle)),
        ];
        if ($debug) $out['debug'] = $debugLog;
        return $out;
      }
    }

    $out = ['description' => null, 'lang' => $lang];
    if ($debug) $out['debug'] = $debugLog;
    return $out;
  }


  // ----------------------------------------------------------
  // GET /albums/api-recommendations/{id}
  //
  // Consigli della scheda disco (e della dashboard, che ne usa i primi):
  //   - "recommendations": album GIÀ in archivio, a livelli (vedi
  //     Album::getRecommendations): artisti simili ListenBrainz, stesso
  //     genere, generi MusicBrainz del disco, simili oltre i primi 30;
  //   - "suggestions": album fuori archivio degli artisti simili, solo se
  //     è configurato un token ListenBrainz (facoltativo).
  //
  // Nessuna credenziale è obbligatoria. Il risultato completo va in cache
  // solo quando tutte le fonti hanno risposto: con un errore o con il
  // budget di tempo esaurito si mostra quello che c'è e la visita
  // successiva riprova.
  // ----------------------------------------------------------
  private function apiRecommendations(?int $id): void
  {
    header('Content-Type: application/json; charset=utf-8');

    // Endpoint con I/O esterno: rilascia il lock di sessione.
    if (session_status() === PHP_SESSION_ACTIVE) {
      session_write_close();
    }

    try {
      if (!$id) {
        http_response_code(400);
        echo json_encode(['error' => 'Album non valido']);
        exit;
      }

      $album = $this->albumModel->getById($id);

      if (!$album) {
        http_response_code(404);
        echo json_encode(['error' => 'Album non trovato']);
        exit;
      }

      $debugMode = (isset($_GET['debug']) && $_GET['debug'] === '1');

      // La cache completa non può vivere indipendentemente dall'archivio:
      // contiene ID/URL Grizzly e la distinzione "in collezione" /
      // "scoperta". La firma cambia quando cambiano gli album rilevanti.
      $recContextSignature = $this->recommendationContextSignature((int)$album['id']);
      $recCacheKey = 'recs:v3:' . (int)$id;

      $previousRecs = !$debugMode ? $this->getRecCacheEntry($recCacheKey, $recContextSignature) : null;
      if ($previousRecs !== null && $previousRecs['fresh']) {
        echo json_encode($previousRecs['payload'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
      }

      require_once BASE_PATH . '/app/services/AlbumRecommendationService.php';

      $service = new AlbumRecommendationService();

      // La scheda interrompe la richiesta dopo 15 secondi: le chiamate
      // esterne devono chiudersi prima, lasciando margine alla risposta.
      $service->startBudget(11.0);

      $artist = $this->artistModel->getById((int)$album['artist_id']) ?: [];
      $localTitles = array_column($this->artistModel->getAlbums((int)$album['artist_id']), 'title');

      // Release-group del disco: generi MusicBrainz e artisti accreditati.
      $rgInfo = $service->getReleaseGroupInfo((string)($album['mb_release_group'] ?? ''));

      // Identità MusicBrainz dell'artista, anche quando non è ancora stata
      // risolta dalla pagina artista.
      $identity = $service->resolveArtistIdentity($artist, $localTitles, $rgInfo);
      if ($identity['save_mbid'] !== '' && !empty($artist['id'])) {
        // Non sovrascrive mai un MBID esistente e non assegna un MBID già
        // usato da un altro artista (vincolo uq_mb_artist_id).
        $this->artistModel->attachMbidIfEmpty((int)$artist['id'], $identity['save_mbid']);
      }

      $similar = $service->getSimilarArtists($identity['mbids']);

      $items = $this->albumModel->getRecommendations(
        $similar['rows'],
        (int)$album['id'],
        (int)$album['artist_id'],
        !empty($album['genre_id']) ? (int)$album['genre_id'] : null,
        !empty($album['year']) ? (int)$album['year'] : null,
        4,
        $rgInfo['genres']
      );

      $payload = [];

      foreach ($items as $item) {
        if (!empty($item['cover_local'])) {
          $cover = BASE_URL . '/public/uploads/' . ltrim((string)$item['cover_local'], '/');
        } elseif (!empty($item['cover_url'])) {
          $cover = (string)$item['cover_url'];
        } else {
          $cover = BASE_URL . '/public/img/placeholder.png';
        }

        $payload[] = [
          'id'          => (int)$item['id'],
          'title'       => (string)$item['title'],
          'artist_id'   => (int)$item['artist_id'],
          'artist_name' => (string)$item['artist_name'],
          'year'        => !empty($item['year']) ? (int)$item['year'] : null,
          'cover'       => $cover,
          'url'         => BASE_URL . '/index.php?route=albums/detail/' . (int)$item['id'],
          'basis'       => (string)($item['_basis'] ?? 'genre'),
        ];
      }

      // Consigli in collezione completi: tutte le fonti hanno risposto con
      // dati aggiornati e il budget non è stato superato. Va valutato prima
      // della sezione scoperta, che consuma lo stesso budget.
      $collectionComplete = $rgInfo['ok']
        && $identity['ok']
        && $similar['ok']
        && !$service->budgetExceeded();

      // ---- Sezione SCOPERTA: album di simili fuori archivio ----
      // Si saltano gli artisti già in archivio (mostrati sopra o comunque
      // posseduti) e l'artista del disco.
      $suggestions = [];
      $externalOk  = true;

      $skipMbids = $identity['mbids'];
      foreach (Database::getInstance()->query(
        "SELECT DISTINCT ar.mb_artist_id FROM artists ar
         JOIN albums a ON a.artist_id = ar.id
         WHERE ar.mb_artist_id IS NOT NULL AND ar.mb_artist_id <> ''"
      )->fetchAll(PDO::FETCH_COLUMN) as $m) {
        $skipMbids[] = (string)$m;
      }

      $ownNames = [];
      foreach ($payload as $p) {
        $ownNames[] = (string)$p['artist_name'];
      }

      $external = $service->getExternalSuggestions($similar['rows'], $skipMbids, 5);
      $externalOk = $external['ok'];

      if (!empty($external['rows'])) {
        $filtered = $service->filterExternalAlbumCandidates(
          $external['rows'],
          $this->albumModel->getOwnedAlbumPairs(),
          5,
          $ownNames
        );
        foreach ($filtered as $ex) {
          $suggestions[] = [
            'name'  => (string)$ex['name'],
            'album' => (string)$ex['album'],
            'cover' => (string)$ex['cover'], // puo' essere '' → placeholder lato JS
          ];
        }
      }

      // Tutte le fonti hanno risposto e il budget non è stato superato:
      // solo in questo caso il risultato è definitivo.
      $complete = $collectionComplete
        && $externalOk
        && !$service->budgetExceeded();

      $debugPayload = null;
      if ($debugMode) {
        $debugPayload = [
          'identity'        => $identity,
          'release_group'   => $rgInfo,
          'similar_ok'      => $similar['ok'],
          'similar_sources' => $similar['sources'] ?? [],
          'collection_complete' => $collectionComplete,
          'lb_paused'       => $service->listenBrainzPauses(),
          'similar_top'     => array_slice($similar['rows'], 0, 15),
          'similar_total'   => count($similar['rows']),
          'external'        => $external,
          'budget_exceeded' => $service->budgetExceeded(),
          'complete'        => $complete,
        ];
      }

      $recommendationsStatus = 'ok';
      if (empty($payload) && empty($suggestions)) {
        $recommendationsStatus = $complete ? 'no_coherent_results' : 'sources_unavailable';
      }

      $responsePayload = array_filter([
        'recommendations'        => $payload,
        'suggestions'            => $suggestions,
        'recommendations_status' => $recommendationsStatus,
        'complete'               => $complete,
        'debug'                  => $debugPayload,
      ], function ($value, $key) {
        return $key !== 'debug' || $value !== null;
      }, ARRAY_FILTER_USE_BOTH);

      if (!$debugMode) {
        // Un refresh incompleto non deve peggiorare quello già mostrato.
        // Mantiene l'ultima risposta coerente con la firma dell'archivio.
        if (!$complete && $previousRecs !== null) {
          $old = $previousRecs['payload'];
          $oldCount = count($old['recommendations']) + count($old['suggestions']);
          $newCount = count($payload) + count($suggestions);
          if ($oldCount > 0 && (!empty($old['complete']) || $oldCount > $newCount)) {
            $responsePayload = $old;
            $responsePayload['complete'] = false;
          }
        }
        // Non congelare suggerimenti ancora in attesa di conferma studio.
        $studio = $service->inspectCachedStudioSuggestions($responsePayload['suggestions']);
        $responsePayload['suggestions'] = $studio['items'];
        $hasResults = !empty($responsePayload['recommendations']) || !empty($responsePayload['suggestions']);
        if (!$hasResults) {
          $responsePayload['recommendations_status'] = !empty($responsePayload['complete'])
            ? 'no_coherent_results' : 'sources_unavailable';
        }
        $ttl = empty($responsePayload['complete']) || $studio['pending'] ? 900
          : ($hasResults ? 30 * 86400 : 3 * 3600);
        $this->setRecCache($recCacheKey, $responsePayload, $ttl, $recContextSignature);
      }

      echo json_encode($responsePayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    } catch (Throwable $e) {
      http_response_code(500);

      echo json_encode([
        'error' => (defined('DEBUG') && DEBUG)
          ? $e->getMessage()
          : 'Errore durante il recupero dei suggerimenti',
      ]);
    }

    exit;
  }

  // Cache del payload consigli, cartella dedicata cache/recommendations/
  // (separata da quella wiki così si può svuotare indipendentemente).
  private function recCacheFile(string $key): string
  {
    $dir = BASE_PATH . '/cache/recommendations';
    if (!is_dir($dir)) {
      @mkdir($dir, 0775, true);
    }
    return $dir . '/' . sha1($key) . '.json';
  }

  /**
   * Firma dello stato locale che può cambiare il risultato finale dei consigli.
   *
   * Non entra nelle cache delle API esterne: serve solo a stabilire se il
   * payload completo dell'endpoint è ancora coerente con l'archivio Grizzly.
   * La query è locale e piccola rispetto alle chiamate ListenBrainz/MusicBrainz.
   */
  private function recommendationContextSignature(int $sourceAlbumId): string
  {
    $db = Database::getInstance();

    $albums = $db->query("
      SELECT
        a.id,
        a.artist_id,
        ar.name AS artist_name,
        a.title,
        a.year,
        a.genre_id,
        COALESCE(g.name, '') AS genre_name,
        COALESCE(a.cover_local, '') AS cover_local,
        COALESCE(a.cover_url, '') AS cover_url,
        a.created_at
      FROM albums a
      JOIN artists ar ON ar.id = a.artist_id
      LEFT JOIN genres g ON g.id = a.genre_id
      ORDER BY a.id ASC
    ")->fetchAll(PDO::FETCH_ASSOC);

    $trackStmt = $db->prepare("
      SELECT id, position, title
      FROM tracks
      WHERE album_id = :album_id
      ORDER BY position ASC, id ASC
    ");
    $trackStmt->execute([':album_id' => $sourceAlbumId]);
    $sourceTracks = $trackStmt->fetchAll(PDO::FETCH_ASSOC);

    $context = [
      'albums' => $albums,
      'source_tracks' => $sourceTracks,
    ];

    // Gli album fuori archivio ("suggestions") esistono solo con un token
    // ListenBrainz. Senza questa voce un risultato calcolato senza token
    // resterebbe in cache 30 giorni anche dopo l'aggiunta del token dalle
    // Impostazioni, e viceversa. La voce compare solo quando il token manca:
    // con il token configurato la firma resta quella delle versioni
    // precedenti e le cache esistenti restano valide. Il token non entra
    // mai nella firma.
    require_once BASE_PATH . '/app/services/ExternalApiConfig.php';
    if (ExternalApiConfig::getListenBrainzToken() === '') {
      $context['externals'] = 'off';
    }

    $encoded = json_encode(
      $context,
      JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    );

    return sha1($encoded !== false ? $encoded : serialize($context));
  }

  private function getRecCacheEntry(string $key, string $contextSignature): ?array
  {
    $file = $this->recCacheFile($key);
    if (!is_file($file)) {
      return null;
    }
    $raw = @file_get_contents($file);
    $data = $raw ? json_decode($raw, true) : null;
    if (!is_array($data) || !isset($data['_expires'], $data['_payload'], $data['_context_signature'])) {
      return null;
    }
    // Non riutilizzare ID o classificazioni di un archivio non più coerente.
    // La firma originale resta invariata; il file obsoleto non viene cancellato.
    if (!hash_equals((string)$data['_context_signature'], $contextSignature)) {
      return null;
    }
    $payload = $data['_payload'];
    if (!is_array($payload) || !isset($payload['recommendations'], $payload['suggestions'])
        || !is_array($payload['recommendations']) || !is_array($payload['suggestions'])
        || !array_key_exists('complete', $payload)) {
      return null;
    }
    $fresh = time() <= (int)$data['_expires'];
    // Anche eventuali parziali legacy rispettano il cooldown breve.
    if (empty($payload['complete']) && time() > (int)@filemtime($file) + 900) {
      $fresh = false;
    }
    if (!empty($payload['suggestions'])) {
      require_once BASE_PATH . '/app/services/AlbumRecommendationService.php';
      $service = new AlbumRecommendationService();
      // Verifica esclusivamente la cache locale delle conferme già eseguite.
      $studio = $service->inspectCachedStudioSuggestions($payload['suggestions']);
      if (count($studio['items']) !== count($payload['suggestions'])) {
        $payload['suggestions'] = $studio['items'];
        $fresh = false;
      }
      if ($studio['pending'] && time() > (int)@filemtime($file) + 900) {
        $fresh = false;
      }
    }
    if (empty($payload['recommendations']) && empty($payload['suggestions'])) {
      $payload['recommendations_status'] = !empty($payload['complete'])
        ? 'no_coherent_results' : 'sources_unavailable';
    }
    return ['fresh' => $fresh, 'payload' => $payload];
  }

  private function setRecCache(
    string $key,
    array $payload,
    int $ttlSeconds,
    string $contextSignature
  ): void {
    $file = $this->recCacheFile($key);

    @file_put_contents(
      $file,
      json_encode(
        [
          '_expires' => time() + $ttlSeconds,
          '_context_signature' => $contextSignature,
          '_payload' => $payload,
        ],
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
      ),
      LOCK_EX
    );
  }

  // ----------------------------------------------------------
  // ENDPOINT AJAX: confalida in background gli studio-album esterni.
  // GET /index.php?route=albums/confirm-studio
  //
  // Elabora la coda MusicBrainz creata da keepConfirmedStudioAlbums:
  // rispetta il rate-limit (~1 req/s), quindi NON va nel percorso della
  // risposta principale. Il JS della scheda lo chiama DOPO aver mostrato
  // i consigli, così il primo caricamento resta veloce e i falsi positivi
  // vengono filtrati dalla visita successiva. Ignora l'output senza
  // problemi: è puramente un warm-up della cache.
  // ----------------------------------------------------------
  private function confirmStudio(): void
  {
    header('Content-Type: application/json; charset=utf-8');

    // Endpoint con I/O esterno lento (MusicBrainz): rilascia il lock.
    if (session_status() === PHP_SESSION_ACTIVE) {
      session_write_close();
    }

    try {
      require_once BASE_PATH . '/app/services/AlbumRecommendationService.php';
      $service = new AlbumRecommendationService();

      $processed = $service->confirmScheduledStudioAlbums(10);

      echo json_encode(['ok' => true, 'processed' => $processed]);
    } catch (Throwable $e) {
      echo json_encode(['ok' => false, 'error' => (defined('DEBUG') && DEBUG) ? $e->getMessage() : 'err']);
    }
    exit;
  }

  private function apiCover(): void
  {
    header('Content-Type: application/json');

    // Rilascio immediato del lock di sessione — endpoint con I/O esterno
    // lento (MusicBrainz / Cover Art Archive), vedi nota in apiDescription().
    if (session_status() === PHP_SESSION_ACTIVE) {
      session_write_close();
    }

    try {
      $artist = $_GET['artist'] ?? '';
      $title  = $_GET['title'] ?? '';
      $year   = (int)($_GET['year'] ?? 0);

      if (!$artist || !$title) {
        echo json_encode(['error' => 'Parametri mancanti']);
        exit;
      }

      require_once BASE_PATH . '/app/services/AlbumMetadataService.php';
      $service = new AlbumMetadataService();

      $data = $service->search($artist, $title, $year);

      echo json_encode([
        'cover_url' => $data['cover'] ?? '',
        'mbid'      => $data['mbid'] ?? ''
      ]);
    } catch (Throwable $e) {
      echo json_encode(['error' => $e->getMessage()]);
    }

    exit;
  }
}