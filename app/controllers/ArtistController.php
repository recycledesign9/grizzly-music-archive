<?php

class ArtistController
{

  private Artist $artistModel;

  public function __construct()
  {
    $this->artistModel = new Artist();
  }

  public function dispatch(string $action, ?int $id): void
  {
    switch ($action) {
      case 'profile':
        $this->profile($id);
        break;
      case 'fetch-meta':
        $this->fetchMeta($id);
        break;
      case 'fetch-discography':
        $this->fetchDiscography($id);
        break;
      case 'disco-cover':
        $this->discoCover();
        break;
      default:
        $this->index();
        break;
    }
  }

  // ----------------------------------------------------------
  // LISTA ARTISTI
  // ----------------------------------------------------------
  public function index(): void
  {
    $artists = $this->artistModel->getTopArtists(1000); // oppure getAll + count

    require BASE_PATH . '/views/artists/list.php'; // ⚠️ cambiata view
  }

  // ----------------------------------------------------------
  // DETTAGLIO ARTISTA
  // ----------------------------------------------------------
  public function profile(?int $id): void
  {
    if (!$id) {
      header('Location: ' . BASE_URL . '/index.php?route=artists');
      exit;
    }

    $artist = $this->artistModel->getById($id);

    if (!$artist) {
      http_response_code(404);
      $errorContext = 'artista';
      require BASE_PATH . '/views/errors/404.php';
      exit;
    }

    // Model: album + statistiche per la hero
    $albums = $this->artistModel->getAlbums($id);
    $stats  = $this->artistModel->getAlbumStats($id);

    // La policy di cache rimane nel model; nessun I/O esterno nel render.
    require_once BASE_PATH . '/app/services/ArtistMetadataService.php';
    $needsArtistMeta = $this->artistModel->needsBioRefetch($artist, ArtistMetadataService::BIO_LOGIC_VERSION)
      || $this->artistModel->needsImageRefetch($artist, ArtistMetadataService::IMAGE_LOGIC_VERSION);

    // Il render iniziale legge soltanto dati locali, senza interrogare provider.
    $artistDiscoInitial = [
      'items' => [], 'status' => 'none', 'render' => false,
      'refresh' => true, 'has_mbid' => !empty($artist['mb_artist_id']),
    ];
    try {
      $cachedDiscography = $this->artistModel->getDiscography($id);
      $needsArtistDisco = $this->artistModel->needsDiscographyRefetch(
        $artist, ArtistMetadataService::DISCOGRAPHY_LOGIC_VERSION
      );
      $artistDiscoInitial = [
        'items' => $this->mapDiscographyCovers($cachedDiscography),
        'status' => $artist['disco_status'] ?? 'none',
        // Una versione superata può contenere album esclusi da un fix.
        'render' => (!$needsArtistDisco || (!empty($cachedDiscography)
          && (int)($artist['disco_fetch_version'] ?? 0) >= ArtistMetadataService::DISCOGRAPHY_LOGIC_VERSION)),
        'refresh' => $needsArtistDisco,
        'has_mbid' => !empty($artist['mb_artist_id']),
      ];
    } catch (Throwable $e) {
      // La pagina e gli album posseduti restano consultabili.
      error_log('Grizzly artist initial cache: ' . $e->getMessage());
    }

    require BASE_PATH . '/views/artists/profile.php';
  }

  // ----------------------------------------------------------
  // ENDPOINT AJAX: recupera bio e/o immagine da fonti esterne.
  // Le due cache sono indipendenti: un fix immagine non rifetcha la bio
  // e un fix bio non sostituisce una foto gia' valida.
  // ----------------------------------------------------------
  private function fetchMeta(?int $id): void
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
        echo json_encode(['error' => 'ID artista mancante']);
        return;
      }

      $artist = $this->artistModel->getById($id);
      if (!$artist) {
        echo json_encode(['error' => 'Artista non trovato']);
        return;
      }

      require_once BASE_PATH . '/app/services/ArtistMetadataService.php';

      $needBio = $this->artistModel->needsBioRefetch(
        $artist,
        ArtistMetadataService::BIO_LOGIC_VERSION
      );

      $needImage = $this->artistModel->needsImageRefetch(
        $artist,
        ArtistMetadataService::IMAGE_LOGIC_VERSION
      );

      if (!$needBio && !$needImage) {
        echo json_encode($this->metaPayload($artist));
        return;
      }

      $service = new ArtistMetadataService();

      $localTitles = array_column(
        $this->artistModel->getAlbums($id),
        'title'
      );

      $meta = $service->fetchByName(
        (string)$artist['name'],
        $localTitles,
        (string)($artist['mb_artist_id'] ?? ''),
        (string)($artist['deezer_artist_id'] ?? ''),
        $needBio,
        $needImage
      );

      $fetchOk      = (bool)($meta['fetch_ok'] ?? true);
      $imageFetchOk = (bool)($meta['image_fetch_ok'] ?? true);
      unset($meta['fetch_ok'], $meta['image_fetch_ok']);

      // Identita' MusicBrainz gia' persistita: mai cancellarla per un
      // errore transitorio del lookup.
      if (empty($meta['mb_artist_id']) && !empty($artist['mb_artist_id'])) {
        $meta['mb_artist_id'] = $artist['mb_artist_id'];
      }

      if ($needBio) {
        $bioStatus = $fetchOk ? 'ok' : 'error';

        if (empty($meta['mb_artist_id'])) {
          $bioStatus = 'error';
        }

        $this->artistModel->updateBioMeta(
          $id,
          $meta,
          $bioStatus,
          ArtistMetadataService::BIO_LOGIC_VERSION
        );
      }

      if ($needImage) {
        // Download locale solo quando la cache immagine richiede davvero
        // un fetch. Non si scarica nulla durante un semplice refresh bio.
        if (!empty($meta['image_url'])) {
          $local = $service->downloadImage($meta['image_url']);
          if ($local) {
            $meta['image_local'] = $local;
          }
        }

        $imageStatus = $imageFetchOk ? 'ok' : 'error';

        $this->artistModel->updateImageMeta(
          $id,
          $meta,
          $imageStatus,
          ArtistMetadataService::IMAGE_LOGIC_VERSION,
          false
        );
      }

      $fresh = $this->artistModel->getById($id);
      echo json_encode($this->metaPayload($fresh));
    } catch (Throwable $e) {
      echo json_encode(['error' => DEBUG ? $e->getMessage() : 'Errore nel recupero dati']);
    }
    exit;
  }

  /**
   * Normalizza la risposta JSON per il frontend, scegliendo
   * l'immagine locale se presente, altrimenti quella remota.
   */
  private function metaPayload(array $artist): array
  {
    $image = '';
    if (!empty($artist['image_local'])) {
      $image = BASE_URL . '/public/uploads/' . $artist['image_local'];
    } elseif (!empty($artist['image_url'])) {
      $image = $artist['image_url'];
    }

    return [
      'ok'          => true,
      'bio'         => $artist['bio']         ?? '',
      'bio_status'  => $artist['bio_status'] ?? 'none',
      'image_status' => $artist['image_status'] ?? 'none',
      'bio_source'  => $artist['bio_source']  ?? '',
      'bio_lang'    => $artist['bio_lang']    ?? '',
      'bio_url'     => $artist['bio_url']     ?? '',
      'image'       => $image,
      'country'     => $artist['country']     ?? '',
      'active_from' => $artist['active_from'] ?? null,
      'active_to'   => $artist['active_to']   ?? null,
    ];
  }

  // ----------------------------------------------------------
  // ENDPOINT AJAX: discografia ufficiale (studio album) da MusicBrainz.
  // GET /index.php?route=artists/fetch-discography/{id}
  // Risposta JSON: { ok, items:[ {title, year}, ... ] }
  // ----------------------------------------------------------
  private function fetchDiscography(?int $id): void
  {
    // Rilascio immediato del lock di sessione — vedi nota in fetchMeta().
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
        echo json_encode(['error' => 'ID artista mancante']);
        return;
      }

      $artist = $this->artistModel->getById($id);
      if (!$artist) {
        echo json_encode(['error' => 'Artista non trovato']);
        return;
      }

      require_once BASE_PATH . '/app/services/ArtistMetadataService.php';

      // Anche una cache vuota rispetta il cooldown e il TTL del model.
      // Un errore temporaneo non deve generare richieste a ogni visita.
      $cachedDisco = $this->artistModel->getDiscography($id);

      if (!$this->artistModel->needsDiscographyRefetch($artist, ArtistMetadataService::DISCOGRAPHY_LOGIC_VERSION)) {
        echo json_encode([
          'ok'    => true,
          'status' => $artist['disco_status'] ?? 'none',
          'items' => $this->mapDiscographyCovers($cachedDisco),
        ]);
        return;
      }

      // Serve l'MBID artista (ottenuto col fetch della bio). Non è un
      // errore: semplicemente la bio non è ancora stata recuperata, non
      // marchiamo nulla così si potrà ritentare subito dopo il fetch-meta.
      $mbid = $artist['mb_artist_id'] ?? '';
      if ($mbid === '') {
        echo json_encode(['ok' => true, 'status' => 'pending', 'items' => $this->mapDiscographyCovers($cachedDisco)]);
        return;
      }

      // MBID release-group delle schede dell'artista: a parità di album
      // (release-group duplicati su MusicBrainz) la discografia sceglie
      // quello già collegato alla scheda, così l'aggancio non fallisce.
      $localRgIds = array_values(array_filter(array_map(
        'strval',
        array_column($this->artistModel->getAlbums($id), 'mb_release_group')
      )));

      $service = new ArtistMetadataService();
      $result  = $service->fetchDiscography($mbid, $localRgIds);

      // Tre stati possibili (vedi fetchDiscography + Artist::saveDiscography):
      //  - ok=false            → 'error': fetch fallito senza risultati,
      //                          ritenta dopo il cooldown lungo.
      //  - ok=true, partial    → 'partial': una pagina della scansione è
      //                          caduta (es. HTTP 0 su cataloghi grossi come
      //                          i Pumpkins) ma abbiamo già raccolto album:
      //                          si salvano e si mostrano SUBITO, e si
      //                          ricompletano da soli dopo un cooldown breve.
      //  - ok=true, non partial → 'ok': discografia completa, TTL lungo.
      $status = !($result['ok'] ?? true)
        ? 'error'
        : (!empty($result['partial']) ? 'partial' : 'ok');

      $this->artistModel->saveDiscography(
        $id,
        $result['items'] ?? [],
        $status,
        ArtistMetadataService::DISCOGRAPHY_LOGIC_VERSION
      );

      echo json_encode([
        'ok'    => true,
        'status' => $status,
        'items' => $this->mapDiscographyCovers($this->artistModel->getDiscography($id)),
      ]);
    } catch (Throwable $e) {
      echo json_encode(['error' => DEBUG ? $e->getMessage() : 'Errore nel recupero discografia']);
    }
    exit;
  }

  // ----------------------------------------------------------
  // ENDPOINT: cover della discografia (proxy lazy con cache su disco).
  // GET /index.php?route=artists/disco-cover&rg={release-group MBID}
  // File già su disco → redirect al file statico. Assente → lo scarica
  // (Cover Art Archive, poi fallback Deezer — vedi
  // ArtistMetadataService::downloadDiscographyCover), lo salva, poi
  // redirect. Nessuna cover → 404 secco: l'onerror dell'<img> nella
  // view mostra il placeholder e NIENTE di non-immagine viene salvato.
  // I miss vengono registrati in negative-cache dal service (7 giorni
  // se confermati, ~45 min se transitori): entro quella finestra il
  // service risponde subito senza chiamate esterne. ?force=1 cancella
  // il marker e forza un nuovo tentativo immediato.
  // L'MBID viaggia come query param perché il router castà a int il
  // terzo segmento della route.
  // ----------------------------------------------------------
  private function discoCover(): void
  {
    // Rilascio immediato del lock di sessione — convenzione di progetto
    // per ogni endpoint con I/O esterno lento (vedi nota in fetchMeta).
    if (session_status() === PHP_SESSION_ACTIVE) {
      session_write_close();
    }

    $rg = strtolower(trim($_GET['rg'] ?? ''));
    if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $rg)) {
      http_response_code(404);
      exit;
    }

    $file = UPLOAD_PATH . '/disco/' . $rg . '.jpg';

    if (!is_file($file)) {
      require_once BASE_PATH . '/app/services/ArtistMetadataService.php';
      $service = new ArtistMetadataService();

      // Parametro amministrativo: ?force=1 cancella l'eventuale marker
      // di miss e forza un nuovo tentativo immediato su tutte le fonti.
      if (!empty($_GET['force'])) {
        $service->clearDiscoCoverMiss($rg);
      }

      // Artista + titolo dal DB per il fallback Deezer: la riga di
      // discografia esiste sempre quando questo endpoint arriva dalla
      // view; se per qualche motivo manca, il service salta
      // semplicemente Deezer e prova solo CAA, come prima.
      $entry = $this->artistModel->getDiscographyEntryByRg($rg);
      $service->downloadDiscographyCover(
        $rg,
        (string) ($entry['artist_name'] ?? ''),
        (string) ($entry['title'] ?? '')
      );
    }

    if (is_file($file)) {
      header('Location: ' . BASE_URL . '/public/uploads/disco/' . $rg . '.jpg', true, 302);
      exit;
    }

    http_response_code(404);
    exit;
  }

  /**
   * Aggiunge a ogni voce di discografia l'URL cover migliore:
   * file locale già scaricato → URL statico (zero passaggi PHP),
   * miss recente in negative-cache → stringa vuota (placeholder
   * immediato nella view, senza round-trip verso il proxy),
   * altrimenti l'endpoint proxy che la scaricherà al primo accesso.
   */
  private function mapDiscographyCovers(array $items): array
  {
    require_once BASE_PATH . '/app/services/ArtistMetadataService.php';
    $service = new ArtistMetadataService();

    foreach ($items as &$it) {
      $rg = strtolower((string) ($it['mb_release_group_id'] ?? ''));
      if ($rg === '') {
        $it['cover'] = '';
        continue;
      }
      if (is_file(UPLOAD_PATH . '/disco/' . $rg . '.jpg')) {
        $it['cover'] = BASE_URL . '/public/uploads/disco/' . $rg . '.jpg';
      } elseif ($service->isDiscoCoverMissActive($rg)) {
        // Miss recente già confermato: la stringa vuota dice
        // ESPLICITAMENTE alla view "nessuna cover disponibile" —
        // placeholder subito, niente fallback CAA dal browser
        // (rifarebbe a ogni pageview la stessa chiamata che il
        // server ha già visto fallire).
        $it['cover'] = '';
      } else {
        $it['cover'] = BASE_URL . '/index.php?route=artists/disco-cover&rg=' . $rg;
      }
    }
    unset($it);
    return $items;
  }
}
