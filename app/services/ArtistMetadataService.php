<?php

require_once __DIR__ . '/ExternalApiConfig.php';
require_once __DIR__ . '/ImageOptimizer.php';

/**
 * ArtistMetadataService
 * ------------------------------------------------------------
 * Recupera bio + immagine artista da fonti esterne, privilegiando
 * l'ITALIANO. Pipeline:
 *
 *   1) MusicBrainz  -> match affidabile (score>=85) + relation Wikidata
 *                      (con disambiguazione omonimi: tra i candidati vince
 *                      chi ha a catalogo almeno un album dell'archivio locale)
 *   2) Wikidata     -> titolo pagina Wikipedia IT + nazionalita + immagine P18
 *   3) Wikipedia IT -> bio italiana COMPLETA (intro) + immagine
 *   4) [fallback]   -> Wikipedia EN
 *
 * Un errore transitorio di Wikidata o Wikipedia (rete, timeout, 429,
 * 5xx) rende fetch_ok=false: lo stato bio diventa 'error' e il recupero
 * viene ripetuto dopo il cooldown, invece di salvare come "non trovato"
 * una bio che esiste.
 *
 * IMMAGINE — identita' prima del contenuto:
 *   a) Deezer artist ID persistito, oppure derivato in modo verificato da
 *      MusicBrainz e dagli album locali; poi lookup diretto /artist/{id}
 *   b) Wikipedia/Wikimedia solo via Wikidata collegato al MusicBrainz
 *      verificato (mai per semplice omonimia testuale)
 *   c) se l'identita' resta ambigua: nessuna foto, non si indovina
 *
 * Compatibile PHP 7.4 (no match(), no union types).
 */
class ArtistMetadataService
{
    /** Pausa fra le chiamate a MusicBrainz: rate limit 1 req/sec */
    private const MB_THROTTLE_US = 1100000;

    /** Soglia minima di confidenza sul match MusicBrainz */
    private const MB_MIN_SCORE = 85;

    /**
     * Vero se, durante il fetch in corso, una chiamata della catena bio
     * (Wikidata, Wikipedia) è fallita per un errore transitorio. Viene
     * azzerato all'inizio di fetchByName() e letto alla fine: con bio
     * richiesta, rende fetch_ok=false.
     */
    private $bioTransient = false;

    /**
     * Dettaglio degli errori transitori del fetch in corso: una voce
     * [status, url] per chiamata fallita. Solo diagnostica, letto da
     * lastTransientErrors(); non viene salvato da nessuna parte.
     *
     * @var array<int,array{status:int,url:string}>
     */
    private $bioTransientLog = [];

    /**
     * Distanza minima fra due richieste a Wikipedia/Wikidata nello stesso
     * processo. Le API Wikimedia rispondono 429 (troppe richieste) quando
     * arrivano chiamate ravvicinate: misurato su MAMP il 21/11/2026, 11
     * artisti su 24 in errore con chiamate senza pausa.
     */
    private const WIKIMEDIA_GAP_US = 300000;

    /** Attesa massima per un singolo 429, anche se Retry-After chiede di più. */
    private const WIKIMEDIA_MAX_WAIT_US = 5000000;

    /**
     * Attese complessive concesse ai nuovi tentativi Wikimedia in un solo
     * fetchByName(): oltre questo tetto la chiamata fallisce subito e la
     * bio va in stato 'error' (nuovo tentativo dopo il cooldown), così la
     * richiesta della pagina artista non si allunga oltre misura.
     */
    private const WIKIMEDIA_WAIT_BUDGET_US = 8000000;

    /** Istante (microtime) dell'ultima richiesta Wikimedia del processo. */
    private static $wikimediaLastAt = 0.0;

    /** Budget di attesa residuo per il fetchByName() in corso (µs). */
    private $wikimediaWaitBudget = self::WIKIMEDIA_WAIT_BUDGET_US;

    /**
     * Versioni della logica di fetch. Da incrementare OGNI VOLTA che si
     * modifica in modo sostanziale l'algoritmo di recupero — non la
     * frequenza di chiamata, ma cosa/come viene cercato o filtrato.
     * ArtistController confronta questi valori con quelli salvati sul
     * singolo artista (Artist::needsBioRefetch/needsDiscographyRefetch):
     * se la versione salvata è più vecchia, il fetch riparte da solo alla
     * prossima visita, senza bisogno di toccare il DB a mano.
     *
     * BIO e DISCOGRAFIA hanno versioni indipendenti perché evolvono per
     * conto proprio (oggi cambia la discografia, la bio no: non ha senso
     * ri-martellare bio/immagini di tutti gli artisti per un fix che le
     * riguarda solo di striscio).
     */
    // v2: scarta le schede Wikipedia di album/singoli pescate per nome
    // quando il nome artista coincide col titolo di un'opera (Modern Nature).
    //
    // 2026-11: la catena bio usa solo MusicBrainz, Wikidata e Wikipedia e
    // distingue l'errore transitorio dal "non trovato". La versione resta 2
    // di proposito: un incremento ricalcolerebbe la bio di TUTTI gli
    // artisti. Le schede da ricalcolare vengono azzerate nel database
    // dalla migration della release.
    public const BIO_LOGIC_VERSION = 2;

    /**
     * Versione separata della logica immagine artista.
     *
     * Regola di progetto: un cambio nella pipeline delle immagini NON deve
     * provocare un refetch della bio e NON deve sostituire automaticamente
     * un'immagine gia' valida. Gli artisti senza immagine possono invece
     * essere rivalidati in modo indipendente.
     *
     * v1: identita' Deezer persistente + risoluzione deterministica
     * MusicBrainz -> Deezer ID -> /artist/{id}; nessun ranking per fan.
     *
     * v2: con MBID gia' salvato e MusicBrainz che non risponde, la foto
     * non viene piu' rimandata a priori: si usa la prova degli album
     * locali su Deezer (stessa prova degli artisti senza relazione Deezer
     * su MusicBrainz). Senza prova l'esito resta 'error' e si riprova
     * dopo il cooldown. Il download scarta le risposte che non sono
     * immagini. Il bump riguarda solo gli artisti SENZA foto: per una
     * foto gia' presente needsImageRefetch() non rifa' mai il recupero.
     */
    public const IMAGE_LOGIC_VERSION = 2;

    /**
     * v2: fix del 2026-07 — la discografia veniva letta da /release
     * (una entry per ogni edizione fisica ufficiale) invece che da
     * /release-group (una entry per album), il che troncava la
     * discografia di artisti con molte ristampe prima di arrivare agli
     * album più recenti (bug riscontrato su Pearl Jam, fermo al 2009).
     *
     * v3: fix del 2026-07 — il passaggio a /release-group in v2 aveva
     * eliminato per distrazione il controllo status=official che il
     * vecchio codice su /release faceva gratuitamente. Risultato: un
     * release-group con primary-type Album e nessun secondary-type ma
     * SENZA alcuna release ufficiale dietro (bootleg, ristampe grigie
     * di registrazioni radio/broadcast) passava comunque il filtro.
     * Casi confermati: "Tilburg 1993" (Alice in Chains, release con
     * status=Bootleg), "Radio Transmissions 1995-2000" (Pearl Jam,
     * raccolta di broadcast ripubblicata da un'etichetta di bootleg).
     *
     * v4: fix del 2026-07 — l'implementazione di v3 aggiungeva
     * '&inc=releases' alla STESSA query browse-per-artista paginata:
     * questa combinazione specifica è tornata sempre con lista di
     * release annidate vuota per OGNI release-group (non solo i
     * bootleg), quindi la verifica "ha una release ufficiale" falliva
     * sempre e la discografia risultava vuota per tutti — bug peggiore
     * di quello che doveva risolvere, perché scriveva quel vuoto in
     * cache con stato 'ok'. v4 verifica ogni album candidato con una
     * lookup dedicata (/release-group/{id}?inc=releases&status=official),
     * più lenta ma su un comportamento documentato in modo inequivocabile.
     *
     * v5: fix del 2026-07 — v4 era corretta ma troppo lenta: una
     * chiamata HTTP throttled per OGNI candidato (15-30 album = 15-30
     * secondi abbondanti, superando anche il minuto). v5 sostituisce le
     * N lookup singole con una scansione unica a blocchi da 100 release
     * (stessa query del vecchio codice pre-v2, usata pero' solo per
     * CONFERMARE i candidati già noti, non più come fonte primaria di
     * titoli/anni): tipicamente 1-3 chiamate invece di N.
     *
     * v12: riscrittura del criterio "album ufficiale in studio", che con
     * l'endpoint /release?status=official (v5-v6) faceva sparire interi
     * cataloghi. Ora: (a) scansione dei soli release-group Album senza
     * secondary-type; (b) filtro artist-credit per ID artista, che scarta
     * le collaborazioni (Soundwalk Collective) ma tiene i credit-name
     * storici dello stesso MBID (Umberto Palazzo e il Santo niente); (c)
     * data a due livelli — data con mese = ufficiale certo, solo-anno =
     * verifica mirata con una chiamata (hasOfficialRelease) per
     * distinguere album veri mal datati dai bootleg; (d) merge delle band
     * omonime collegate via "member of band" (Patti Smith + Patti Smith
     * Group); (e) dedup titolo+anno per non collassare omonimi di anni
     * diversi. Veloce e preciso anche sui cataloghi enormi (Springsteen).
     *
     * v15: fix del 2026-09 — il criterio (c) di v12 considerava ufficiale
     * senza verifica ogni release-group con data completa (YYYY-MM). I
     * bootleg recenti hanno spesso data completa su MusicBrainz e
     * passavano: Rolling Stones ("Forty Licks Sessions", "A Second
     * Helping of Goats Head Soup", "On Tour '64", "The Complete British
     * Radio Broadcasts"), Coldplay ("Postcards From Glasgow"). Ora i
     * candidati arrivano dall'endpoint di RICERCA release-group con
     * status:official nella query: ogni release-group mostrato ha almeno
     * una release ufficiale, qualunque sia la sua data. Rimossa la
     * conferma a campione confirmOfficialAmbiguous(), non più necessaria.
     *
     * v16: fix del 2026-09 — la deduplica finale per solo TITOLO
     * collassava gli album omonimi dello stesso artista in un'unica voce
     * (la più vecchia). Caso confermato: American Football, i cui album in
     * studio si chiamano tutti "American Football" (1999, LP2 2016, LP3
     * 2019, LP4 2026): restava solo il 1999. Stesso rischio per Peter
     * Gabriel 1-4, Weezer, Seal. MusicBrainz distingue i release-group
     * omonimi con il campo "disambiguation" (LP2, LP3, Blue Album...):
     * ora la chiave di deduplica è titolo + disambiguation. Due gruppi
     * con stesso titolo e stessa disambiguation (o entrambi senza) restano
     * trattati come riedizione dello stesso album, e si tiene il più
     * vecchio come prima.
     *
     * v17: fix del 2026-10 — release-group DUPLICATI su MusicBrainz per
     * lo stesso album (due gruppi Album ufficiali con stesso titolo e
     * stessa data, non ancora uniti dai curatori: frequente per le uscite
     * recenti). La deduplica titolo+anno teneva il primo incontrato
     * nell'ordine della ricerca, a caso rispetto alla scheda in archivio:
     * caso confermato Quicksand "Bring on the Psychics" (2026), scheda su
     * de928b96…, discografia su afe02725…, quindi l'album compariva due
     * volte nella pagina artista ("Non in archivio" + "Fuori dagli album
     * in studio"). Ora il controller passa gli MBID release-group delle
     * schede dell'artista e, a parità di chiave titolo+anno, vince il
     * release-group presente in archivio. Gli album con anni diversi
     * restano regolati come prima (si tiene il più vecchio).
     *
     * v18: fix del 2026-11 — la ricerca di v15 veniva letta su PIÙ PAGINE
     * (offset 0, 100, 200...). I risultati della ricerca MusicBrainz sono
     * ordinati per punteggio e qui hanno tutti lo stesso punteggio: tra
     * una richiesta e l'altra l'ordine cambia, quindi la seconda pagina
     * ripete album già ricevuti nella prima e ne salta altrettanti. Caso
     * confermato The Beatles: 165 righe ricevute, 125 release-group
     * unici, 40 album mai arrivati e diversi a ogni scansione ("Sgt.
     * Pepper's Lonely Hearts Club Band" in archivio finiva in "Fuori
     * dagli album in studio", "Revolver" spariva). Il risultato veniva
     * comunque salvato come completo. Ora: (a) i secondary-type sono
     * esclusi già nella query (NOT secondarytype:*), così la risposta
     * contiene solo gli album candidati e sta quasi sempre in una pagina
     * (Beatles: 18 risultati invece di 165); (b) i release-group vengono
     * raccolti per ID e confrontati con il totale dichiarato: se servono
     * più pagine e gli ID unici sono meno del totale la scansione viene
     * ripetuta accumulando, e se non si arriva al totale il risultato è
     * marcato partial invece che completo. Filtri e deduplica invariati.
     */
    public const DISCOGRAPHY_LOGIC_VERSION = 18;

    /** Lunghezza massima bio salvata (caratteri) per non esagerare */
    private const BIO_MAX_CHARS = 2200;

    /**
     * Negative-cache cover discografia: giorni prima di ritentare un
     * miss CONFERMATO (CAA risponde 404 E Deezer non ha match esatto).
     * Senza questo marker un album senza cover da nessuna parte
     * costerebbe due chiamate esterne a ogni pageview, per sempre;
     * 7 giorni è il compromesso: le fonti non cambiano così in fretta,
     * ma una cover aggiunta dopo arriva comunque entro una settimana.
     */
    private const DISCO_COVER_MISS_TTL_DAYS = 7;

    /**
     * Minuti prima di ritentare dopo un esito TRANSITORIO (timeout,
     * 429, 5xx, body non-immagine): non è "la cover non esiste",
     * quindi niente TTL lungo — ma nemmeno martellare a ogni pageview
     * mentre la fonte è giù.
     */
    private const DISCO_COVER_TRANSIENT_RETRY_MINUTES = 45;

    /**
     * @param string $name              Nome artista da cercare
     * @param array  $localAlbumTitles  Titoli degli album di questo artista
     *                                  presenti nell'archivio locale. Usati per
     *                                  disambiguare artisti omonimi su MusicBrainz
     *                                  (es. "Beck" musicista vs Rufus Beck attore).
     *                                  Con array vuoto il comportamento è identico
     *                                  a prima (nessuna verifica).
     */
    public function fetchByName(
        string $name,
        array $localAlbumTitles = [],
        string $knownMbArtistId = '',
        string $knownDeezerArtistId = '',
        bool $wantBio = true,
        bool $wantImage = true
    ): array {
        $result = $this->emptyResult();
        $name   = trim($name);

        $this->bioTransient        = false;
        $this->bioTransientLog     = [];
        $this->wikimediaWaitBudget = self::WIKIMEDIA_WAIT_BUDGET_US;

        if ($name === '') {
            return $result;
        }

        $knownMbArtistId     = $this->normalizeMusicBrainzId($knownMbArtistId);
        $knownDeezerArtistId = $this->normalizeDeezerArtistId($knownDeezerArtistId);

        // ---------- 1) MUSICBRAINZ : identita' + metadati ----------
        //
        // Se l'MBID e' gia' salvato nel DB NON rifacciamo una ricerca per
        // nome: un'identita' persistita e verificata e' piu' forte di
        // qualunque ranking/fuzzy-search successivo.
        //
        // Se stiamo recuperando SOLO l'immagine e deezer_artist_id e' gia'
        // persistito, non serve nemmeno interrogare MusicBrainz: l'identita'
        // esterna e' gia' determinata e si va direttamente su /artist/{id}.
        $needMusicBrainz = $wantBio
            || ($wantImage && $knownDeezerArtistId === '');

        if (!$needMusicBrainz && $knownMbArtistId !== '') {
            $result['mb_artist_id'] = $knownMbArtistId;
            $mb = ['_fetch_ok' => true];
        } elseif ($knownMbArtistId !== '') {
            $result['mb_artist_id'] = $knownMbArtistId;
            $mb = $this->fetchMusicBrainzArtistById($knownMbArtistId);
        } else {
            $mb = $this->searchMusicBrainzArtist($name, $localAlbumTitles);
        }

        $fetchOk = true;
        if (array_key_exists('_fetch_ok', $mb)) {
            $fetchOk = (bool) $mb['_fetch_ok'];
            unset($mb['_fetch_ok']);
        }

        $wikidataId = '';

        if (!empty($mb['id'])) {
            $resolvedMbid = $this->normalizeMusicBrainzId((string) $mb['id']);

            // Con MBID gia' persistito non accettiamo MAI un'identita' diversa.
            if ($knownMbArtistId === '' || hash_equals($knownMbArtistId, $resolvedMbid)) {
                $result['mb_artist_id'] = $resolvedMbid;
                $result['country']      = $mb['area']['name'] ?? ($mb['country'] ?? '');

                if (!empty($mb['life-span']['begin'])) {
                    $result['active_from'] = (int) substr($mb['life-span']['begin'], 0, 4) ?: null;
                }
                if (!empty($mb['life-span']['end'])) {
                    $result['active_to'] = (int) substr($mb['life-span']['end'], 0, 4) ?: null;
                }

                $wikidataId = $this->extractWikidataId($mb['relations'] ?? []);
            } else {
                $fetchOk = false;
            }
        }

        // ---------- IMMAGINE: identita' Deezer deterministica ----------
        $imageFetchOk = true;

        if ($wantImage) {
            $deezer = $this->resolveDeezerArtist(
                $name,
                $localAlbumTitles,
                $mb['relations'] ?? [],
                $knownDeezerArtistId,
                $knownMbArtistId !== '' && !$fetchOk
            );

            $imageFetchOk = (bool) ($deezer['ok'] ?? true);

            if (!empty($deezer['id'])) {
                $result['deezer_artist_id'] = (string) $deezer['id'];
            }

            if (!empty($deezer['image_url'])) {
                $result['image_url']    = (string) $deezer['image_url'];
                $result['image_source'] = 'deezer';
            }
        }

        // ---------- 2+3) WIKIPEDIA IT / EN ----------
        //
        // Per la BIO conserviamo il fallback storico per nome. Per una FOTO,
        // invece, Wikipedia e' accettata solo quando la pagina e' raggiunta
        // dall'identita' Wikidata collegata al MusicBrainz gia' verificato.
        // Un nome come Air/Palace/Fink non puo' mai scegliere una foto solo
        // per omonimia testuale.
        $needWikipedia = $wantBio
            || ($wantImage
                && $result['image_url'] === ''
                && $wikidataId !== '');
        $wiki          = [];
        $wikiTitle     = '';
        $wikiLang      = 'it';

        if ($needWikipedia) {
            $wiki = $this->fetchWikipedia($wikidataId, $name, 'it');

            if (empty($wiki['extract'])) {
                $wiki = $this->fetchWikipedia($wikidataId, $name, 'en');
            }

            if (!empty($wiki['extract'])) {
                if ($wantBio) {
                    $result['bio']        = $this->trimBio($wiki['extract']);
                    $result['bio_source'] = 'wikipedia';
                    $result['bio_lang']   = $wiki['lang'];
                    $result['bio_url']    = $wiki['url'];
                }

                if ($wantImage
                    && $wikidataId !== ''
                    && $result['image_url'] === ''
                    && !empty($wiki['image'])) {
                    $result['image_url']    = $wiki['image'];
                    $result['image_source'] = 'wikimedia';
                }

                $wikiTitle = $wiki['title'] ?? '';
                $wikiLang  = $wiki['lang']  ?? 'it';
            }
        }

        if ($wantImage
            && $wikidataId !== ''
            && $result['image_url'] === '') {
            if ($wikiTitle !== '') {
                $img = $this->wikipediaSummaryImage($wikiTitle, $wikiLang);
                if ($img !== '') {
                    $result['image_url']    = $img;
                    $result['image_source'] = 'wikimedia';
                }
            }
        }

        if ($wantImage && $result['image_url'] === '' && $wikidataId !== '') {
            $p18 = $this->wikidataImage($wikidataId);
            if ($p18 !== '') {
                $result['image_url']    = $p18;
                $result['image_source'] = 'wikidata';
            }
        }

        if ($wantImage && $result['image_url'] !== '') {
            $imageFetchOk = true;
        }

        if ($wantBio && $result['country'] === '' && $wikidataId !== '') {
            $country = $this->wikidataCountry($wikidataId);
            if ($country !== '') {
                $result['country'] = $country;
            }
        }

        // Un errore transitorio su Wikidata o Wikipedia non è un "non
        // trovato": lo stato bio diventa 'error' e il controller ripete il
        // recupero dopo il cooldown. Una bio trovata in questo giro viene
        // salvata comunque (updateBioMeta non cancella mai un dato buono).
        if ($wantBio && $this->bioTransient) {
            $fetchOk = false;
        }

        $result['fetch_ok']       = $fetchOk;
        $result['image_fetch_ok'] = $imageFetchOk;

        return $result;
    }

    // ============================================================
    // MUSICBRAINZ
    // ============================================================

    private function fetchMusicBrainzArtistById(string $mbid): array
    {
        $mbid = $this->normalizeMusicBrainzId($mbid);
        if ($mbid === '') {
            return ['_fetch_ok' => false];
        }

        $url  = 'https://musicbrainz.org/ws/2/artist/' . rawurlencode($mbid)
              . '?inc=url-rels&fmt=json';
        $resp = $this->httpGetJsonWithStatus($url);
        usleep(self::MB_THROTTLE_US);

        if (!$resp['ok']) {
            return ['_fetch_ok' => false];
        }

        $data = $resp['data'];
        if (empty($data['id'])) {
            return ['_fetch_ok' => true];
        }

        $data['_fetch_ok'] = true;
        return $data;
    }

    /**
     * Solo l'identità MusicBrainz di un artista, senza bio né immagini.
     *
     * Usa la stessa ricerca e la stessa prova d'identità della pagina
     * artista: con dischi locali il candidato deve possederne almeno uno,
     * e un solo candidato deve superare la prova. Serve ai consigli della
     * scheda disco quando l'artista non ha ancora un MBID salvato.
     *
     * ok=false se MusicBrainz non ha risposto: un MBID vuoto in quel caso
     * non significa "artista inesistente".
     *
     * @param string[] $localAlbumTitles
     * @return array{ok:bool,mbid:string}
     */
    public function resolveArtistMbid(string $name, array $localAlbumTitles = []): array
    {
        $name = trim($name);
        if ($name === '') {
            return ['ok' => true, 'mbid' => ''];
        }

        $mb = $this->searchMusicBrainzArtist($name, $localAlbumTitles);
        $ok = !array_key_exists('_fetch_ok', $mb) || (bool) $mb['_fetch_ok'];

        $mbid = !empty($mb['id'])
            ? $this->normalizeMusicBrainzId((string) $mb['id'])
            : '';

        return ['ok' => $ok, 'mbid' => $mbid];
    }

    private function normalizeMusicBrainzId(string $mbid): string
    {
        $mbid = strtolower(trim($mbid));

        return preg_match(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/',
            $mbid
        ) ? $mbid : '';
    }

    private function searchMusicBrainzArtist(string $name, array $localAlbumTitles = []): array
    {
        $url = 'https://musicbrainz.org/ws/2/artist/'
            . '?query=' . urlencode('artist:"' . $name . '"')
            . '&fmt=json&limit=5';

        $resp = $this->httpGetJsonWithStatus($url);
        usleep(self::MB_THROTTLE_US);

        $fetchOk = $resp['ok'];
        $data    = $resp['data'];

        if (empty($data['artists'])) {
            return ['_fetch_ok' => $fetchOk];
        }

        $candidates = [];
        foreach ($data['artists'] as $a) {
            $score = (int) ($a['score'] ?? 0);
            if ($score >= self::MB_MIN_SCORE && !empty($a['id'])) {
                $candidates[] = $a;
            }
        }

        if (empty($candidates)) {
            return ['_fetch_ok' => $fetchOk];
        }

        // Se abbiamo album locali, la loro presenza nel catalogo MB e'
        // la prova d'identita' anche quando la ricerca ha restituito un solo
        // candidato. Questo elimina l'ultimo affidamento implicito al ranking.
        $normLocal = [];
        foreach ($localAlbumTitles as $t) {
            $n = $this->normalizeTitleForMatch((string) $t);
            if ($n !== '') {
                $normLocal[$n] = true;
            }
        }

        if (!empty($normLocal)) {
            $matched       = [];
            $checkFailed   = false;
            $normLocalList = array_keys($normLocal);

            foreach ($candidates as $a) {
                $owns = $this->artistOwnsLocalAlbum((string) $a['id'], $normLocalList);
                if ($owns === null) {
                    $checkFailed = true;
                    continue;
                }
                if ($owns) {
                    $matched[] = $a;
                }
            }

            // Una verifica fallita per errore (503, timeout) non è un "non
            // possiede il disco": senza quella risposta non si può dire se
            // l'identità è univoca. Nessuna scelta e fetch_ok=false, così il
            // tentativo viene ripetuto dopo il cooldown.
            if ($checkFailed) {
                return ['_fetch_ok' => false];
            }

            // Zero prove o piu' prove compatibili = ambiguo. Non indovinare.
            if (count($matched) !== 1) {
                return ['_fetch_ok' => $fetchOk];
            }

            $best = $matched[0];
        } elseif (count($candidates) === 1) {
            // Compatibilita' per eventuali artisti senza album locale:
            // accettiamo solo un unico candidato sopra soglia.
            $best = $candidates[0];
        } else {
            return ['_fetch_ok' => $fetchOk];
        }

        return $this->fetchMusicBrainzArtistById((string) $best['id']);
    }

    /**
     * Verifica se l'artista MusicBrainz possiede almeno uno degli album
     * locali (confronto su titoli normalizzati dei release-group).
     * Costa una richiesta MB (throttled) per candidato verificato.
     *
     * Restituisce null quando MusicBrainz non ha risposto (503, 429,
     * timeout anche dopo i nuovi tentativi): il chiamante non deve
     * leggerlo come "non possiede il disco".
     *
     * @param string   $mbid       MBID artista candidato
     * @param string[] $normLocal  Titoli locali già normalizzati
     */
    private function artistOwnsLocalAlbum(string $mbid, array $normLocal): ?bool
    {
        $url = 'https://musicbrainz.org/ws/2/release-group'
            . '?artist=' . urlencode($mbid)
            . '&type=album&limit=100&fmt=json';

        $resp = $this->httpGetJsonWithStatus($url);
        usleep(self::MB_THROTTLE_US);

        if (!$resp['ok']) {
            return null;
        }
        $data = $resp['data'];

        foreach ($data['release-groups'] ?? [] as $rg) {
            $t = $this->normalizeTitleForMatch((string) ($rg['title'] ?? ''));
            if ($t !== '' && in_array($t, $normLocal, true)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Normalizza un titolo album per il confronto: minuscolo, senza
     * annotazioni tra parentesi (deluxe, remaster...), senza punteggiatura,
     * spazi compattati. Stessa filosofia del matching Wikipedia degli album.
     */
    private function normalizeTitleForMatch(string $t): string
    {
        $t = mb_strtolower(trim($t));
        $t = preg_replace('/\s*[\(\[][^\)\]]*[\)\]]\s*/u', ' ', $t);
        $t = preg_replace('/[^\p{L}\p{N}\s]/u', '', $t);
        $t = preg_replace('/\s+/u', ' ', $t);
        return trim($t);
    }

    private function extractWikidataId(array $relations): string
    {
        foreach ($relations as $rel) {
            $type = $rel['type'] ?? '';
            $res  = $rel['url']['resource'] ?? '';
            if ($type === 'wikidata' && $res !== '') {
                if (preg_match('~/(Q\d+)~', $res, $m)) {
                    return $m[1];
                }
            }
        }
        return '';
    }

    /**
     * Restituisce tutti gli ID artista Deezer presenti nelle url-rels
     * MusicBrainz, senza assumere che la relazione sia unica.
     *
     * @return string[]
     */
    private function extractDeezerArtistIds(array $relations): array
    {
        $ids = [];

        foreach ($relations as $rel) {
            $res = trim((string) ($rel['url']['resource'] ?? ''));
            if ($res === '') {
                continue;
            }

            if (preg_match(
                '~^https?://(?:www\.)?deezer\.com/(?:[a-z]{2}/)?artist/(\d+)(?:[/?#]|$)~i',
                $res,
                $m
            )) {
                $ids[] = $m[1];
            }
        }

        return array_values(array_unique($ids));
    }

    // ============================================================
    // WIKIDATA -> WIKIPEDIA
    // ============================================================

    /**
     * Recupera l'INTRODUZIONE COMPLETA + immagine da Wikipedia.
     * Restituisce anche 'title' (titolo pagina risolto) per i fallback img.
     *
     * @return array{extract:string,image:string,url:string,lang:string,title:string}
     */
    private function fetchWikipedia(string $wikidataId, string $name, string $lang): array
    {
        $empty = ['extract' => '', 'image' => '', 'url' => '', 'lang' => $lang, 'title' => ''];

        // Titolo pagina via Wikidata (matching certo), altrimenti nome.
        // $fromSitelink distingue i due casi: le pagine raggiunte via
        // sitelink Wikidata sono garantite essere DELL'ARTISTA; quelle
        // trovate per semplice nome vanno validate (vedi sotto).
        $title        = '';
        $fromSitelink = false;
        if ($wikidataId !== '') {
            $title        = $this->wikidataSitelinkTitle($wikidataId, $lang);
            $fromSitelink = ($title !== '');
        }
        if ($title === '') {
            $title = $name;
        }

        // action API: intro completa in testo semplice + immagine pagina
        $apiUrl = 'https://' . $lang . '.wikipedia.org/w/api.php'
            . '?action=query&format=json&redirects=1'
            . '&prop=extracts|pageimages|info'
            . '&inprop=url'
            . '&exintro=1&explaintext=1'
            . '&piprop=original|thumbnail&pithumbsize=600'
            . '&titles=' . rawurlencode($title);

        $data  = $this->httpGetJsonTracked($apiUrl);
        $pages = $data['query']['pages'] ?? [];

        if (empty($pages)) {
            return $empty;
        }

        $page = reset($pages);

        if (isset($page['missing'])) {
            return $empty;
        }

        $extract = trim($page['extract'] ?? '');
        if ($extract === '') {
            return $empty;
        }

        if (stripos($extract, 'puo riferirsi a') !== false
            || stripos($extract, "pu\xC3\xB2 riferirsi a") !== false
            || stripos($extract, 'may refer to') !== false) {
            return $empty;
        }

        // GUARDIA ANTI-OMONIMI da sostantivo comune (es. artista
        // "Packaging" -> articolo sugli imballaggi, "Television" ->
        // articolo sulla televisione). Si applica SOLO alle pagine
        // trovate per semplice nome: l'estratto deve descrivere un
        // soggetto musicale, altrimenti viene scartato — meglio
        // nessuna bio che una sbagliata. Le pagine raggiunte via
        // sitelink Wikidata sono match certi e passano senza esame.
        if (!$fromSitelink) {
            // Deve parlare di musica...
            if (!$this->looksLikeMusicBio($extract)) {
                return $empty;
            }
            // ...ed essere un artista, non un album/singolo/canzone.
            if ($this->looksLikeReleaseNotArtist($extract)) {
                return $empty;
            }
        }

        $image = $page['original']['source']
              ?? ($page['thumbnail']['source'] ?? '');

        // titolo reale dopo eventuali redirect
        $resolvedTitle = $page['title'] ?? $title;

        $url = $page['fullurl']
            ?? ('https://' . $lang . '.wikipedia.org/wiki/' . rawurlencode(str_replace(' ', '_', $resolvedTitle)));

        return [
            'extract' => $extract,
            'image'   => $image,
            'url'     => $url,
            'lang'    => $lang,
            'title'   => $resolvedTitle,
        ];
    }

    /**
     * Euristica: l'estratto Wikipedia descrive un soggetto musicale?
     * Wikipedia dichiara "chi/cosa è" il soggetto nelle prime frasi
     * dell'intro, quindi il controllo avviene su una finestra iniziale.
     * Usata SOLO per le pagine trovate per nome (fallback), mai per
     * quelle raggiunte via sitelink Wikidata (match certo).
     * Nota: ' band' ha lo spazio davanti per non matchare "husband",
     * "contraband" ecc.; 'cantautor'/'compositor' coprono le varianti
     * maschili/femminili.
     */
    private function looksLikeMusicBio(string $extract): bool
    {
        $window = mb_strtolower(mb_substr($extract, 0, 800));

        $keywords = [
            // italiano
            'gruppo musicale', 'duo musicale', 'trio musicale',
            'progetto musicale', 'cantante', 'cantautor', 'musicista',
            ' band', 'rapper', 'compositor', 'chitarrista', 'batterista',
            'bassista', 'tastierista', 'polistrumentista', 'violinista',
            'pianista', 'disc jockey', 'produttore discografico',
            'etichetta discografica', 'discografia', 'direttore d\'orchestra',
            // inglese
            'musical group', 'music group', 'singer', 'musician',
            'songwriter', 'record producer', 'music project', 'composer',
            'music duo', 'discography', 'guitarist', 'drummer',
        ];

        foreach ($keywords as $kw) {
            if (mb_strpos($window, $kw) !== false) {
                return true;
            }
        }

        return false;
    }

    // L'estratto apre descrivendo un'opera invece di un artista?
    // ("X è il dodicesimo album in studio...", "X is the debut single by...").
    // Finestra stretta sulle prime frasi, dove Wikipedia dichiara il tipo.
    private function looksLikeReleaseNotArtist(string $extract): bool
    {
        $window = mb_strtolower(mb_substr($extract, 0, 350));

        $patterns = [
            '/\bè\s+(?:un|uno|il|lo|la|l\'|il primo|il secondo|il terzo|il \w+esimo)?\s*'
            . '(?:album|ep|extended play|singolo|brano|canzone|traccia|raccolta|'
            . 'compilation|colonna sonora|mixtape|demo|disco)\b/u',
            '/\bis\s+(?:a|an|the|the \w+|their|his|her)?\s*'
            . '(?:studio\s+|debut\s+|second\s+|third\s+|fourth\s+|fifth\s+|live\s+|'
            . 'compilation\s+|greatest\s+hits\s+)*'
            . '(?:album|ep|extended play|single|song|track|mixtape|soundtrack|'
            . 'record|demo|compilation)\b/u',
        ];

        foreach ($patterns as $re) {
            if (preg_match($re, $window)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Fallback immagine via REST summary: spesso restituisce la thumbnail
     * dell'infobox anche quando pageimages la lascia vuota (es. collage).
     */
    private function wikipediaSummaryImage(string $title, string $lang): string
    {
        $url = 'https://' . $lang . '.wikipedia.org/api/rest_v1/page/summary/'
            . rawurlencode(str_replace(' ', '_', $title));

        $data = $this->httpGetJson($url);

        return $data['thumbnail']['source']
            ?? ($data['originalimage']['source'] ?? '');
    }

    private function wikidataSitelinkTitle(string $wikidataId, string $lang): string
    {
        $url = 'https://www.wikidata.org/wiki/Special:EntityData/'
            . rawurlencode($wikidataId) . '.json';

        $data = $this->httpGetJsonTracked($url);

        $sitelinks = $data['entities'][$wikidataId]['sitelinks'] ?? [];
        $key       = $lang . 'wiki';

        if (!empty($sitelinks[$key]['title'])) {
            return $sitelinks[$key]['title'];
        }
        return '';
    }

    /**
     * Immagine da Wikidata P18 -> URL diretto del file su Wikimedia Commons.
     */
    private function wikidataImage(string $wikidataId): string
    {
        $url = 'https://www.wikidata.org/wiki/Special:EntityData/'
            . rawurlencode($wikidataId) . '.json';

        $data   = $this->httpGetJson($url);
        $claims = $data['entities'][$wikidataId]['claims'] ?? [];

        if (empty($claims['P18'][0]['mainsnak']['datavalue']['value'])) {
            return '';
        }

        $filename = $claims['P18'][0]['mainsnak']['datavalue']['value'];

        return 'https://commons.wikimedia.org/wiki/Special:FilePath/'
            . rawurlencode($filename) . '?width=600';
    }

    /**
     * Nazionalita da Wikidata: prova P495 (country of origin) poi P17.
     */
    // ============================================================
    // DEEZER — identita' artista persistente e deterministica
    // ============================================================

    private function normalizeDeezerArtistId(string $artistId): string
    {
        $artistId = trim($artistId);
        return preg_match('/^\d+$/', $artistId) ? $artistId : '';
    }

    /**
     * @return array{id:string,image_url:string,ok:bool}
     */
    private function resolveDeezerArtist(
        string $artistName,
        array $localAlbumTitles,
        array $mbRelations,
        string $knownDeezerArtistId = '',
        bool $musicBrainzUnavailableForKnownIdentity = false
    ): array {
        $empty = ['id' => '', 'image_url' => '', 'ok' => true];

        $knownDeezerArtistId = $this->normalizeDeezerArtistId($knownDeezerArtistId);

        if ($knownDeezerArtistId !== '') {
            $direct = $this->deezerArtistById($knownDeezerArtistId);
            if (!$direct['ok']) {
                return ['id' => $knownDeezerArtistId, 'image_url' => '', 'ok' => false];
            }
            return [
                'id'        => $knownDeezerArtistId,
                'image_url' => $direct['image_url'],
                'ok'        => true,
            ];
        }

        // MBID gia' salvato ma MusicBrainz non ha risposto: le relazioni
        // url-rels (eventuale link Deezer) non sono note. Resta valida la
        // prova degli album locali, che non dipende da MusicBrainz: nome
        // artista identico + titolo album identico su Deezer, con un solo
        // ID artista coerente. E' la stessa prova usata quando MusicBrainz
        // risponde ma non ha alcuna relazione Deezer. Senza prova univoca
        // l'esito e' ok=false (errore transitorio): nessun "non trovato",
        // si riprova dopo il cooldown, quando MusicBrainz risponde.
        //
        // L'ID Deezer trovato cosi' NON viene restituito, quindi non viene
        // salvato in deezer_artist_id: senza MusicBrainz non si puo'
        // escludere una relazione Deezer esplicita diversa, e un mapping
        // salvato non viene piu' cambiato in automatico
        // (Artist::attachDeezerIdIfEmpty). Si salva solo la foto; l'identita'
        // Deezer resta da stabilire con MusicBrainz raggiungibile.
        if ($musicBrainzUnavailableForKnownIdentity) {
            $resolved = $this->deezerArtistIdFromLocalAlbums(
                $artistName,
                $localAlbumTitles
            );

            if (!$resolved['ok'] || $resolved['id'] === '') {
                return ['id' => '', 'image_url' => '', 'ok' => false];
            }

            $direct = $this->deezerArtistById($resolved['id']);
            if (!$direct['ok']) {
                return ['id' => '', 'image_url' => '', 'ok' => false];
            }

            return [
                'id'        => '',
                'image_url' => $direct['image_url'],
                'ok'        => true,
            ];
        }

        $deezerIds = $this->extractDeezerArtistIds($mbRelations);

        if (count($deezerIds) === 1) {
            $id     = $deezerIds[0];
            $direct = $this->deezerArtistById($id);

            if (!$direct['ok']) {
                return ['id' => $id, 'image_url' => '', 'ok' => false];
            }

            return ['id' => $id, 'image_url' => $direct['image_url'], 'ok' => true];
        }

        if (count($deezerIds) > 1) {
            $resolved = $this->deezerArtistIdFromLocalAlbums(
                $artistName,
                $localAlbumTitles,
                $deezerIds
            );

            if (!$resolved['ok']) {
                return ['id' => '', 'image_url' => '', 'ok' => false];
            }

            if ($resolved['id'] === '') {
                return $empty;
            }

            $direct = $this->deezerArtistById($resolved['id']);
            if (!$direct['ok']) {
                return ['id' => $resolved['id'], 'image_url' => '', 'ok' => false];
            }

            return [
                'id'        => $resolved['id'],
                'image_url' => $direct['image_url'],
                'ok'        => true,
            ];
        }

        $resolved = $this->deezerArtistIdFromLocalAlbums(
            $artistName,
            $localAlbumTitles
        );

        if (!$resolved['ok']) {
            return ['id' => '', 'image_url' => '', 'ok' => false];
        }

        if ($resolved['id'] !== '') {
            $direct = $this->deezerArtistById($resolved['id']);
            if (!$direct['ok']) {
                return ['id' => $resolved['id'], 'image_url' => '', 'ok' => false];
            }

            return [
                'id'        => $resolved['id'],
                'image_url' => $direct['image_url'],
                'ok'        => true,
            ];
        }

        // Nessuna relazione MusicBrainz e nessun album locale ha prodotto
        // un ID univoco: NON usare una search per solo nome. Gli omonimi
        // renderebbero il mapping non deterministico; passa ai fallback
        // Wikipedia/Wikidata.
        return $empty;
    }

    /**
     * @return array{image_url:string,ok:bool}
     */
    private function deezerArtistById(string $artistId): array
    {
        $artistId = $this->normalizeDeezerArtistId($artistId);
        if ($artistId === '') {
            return ['image_url' => '', 'ok' => true];
        }

        $resp = $this->httpGetJsonOneShot(
            'https://api.deezer.com/artist/' . rawurlencode($artistId)
        );

        if (!$resp['ok']) {
            return ['image_url' => '', 'ok' => false];
        }

        $data = $resp['data'];
        $img  = (string) ($data['picture_xl'] ?? ($data['picture_big'] ?? ''));

        return [
            'image_url' => $this->isValidDeezerArtistImage($img) ? $img : '',
            'ok'        => true,
        ];
    }

    /**
     * @param string[] $localAlbumTitles
     * @param string[] $allowedIds
     * @return array{id:string,ok:bool}
     */
    private function deezerArtistIdFromLocalAlbums(
        string $artistName,
        array $localAlbumTitles,
        array $allowedIds = []
    ): array {
        $wantedArtist = $this->normalizeArtistName($artistName);

        if ($wantedArtist === '' || empty($localAlbumTitles)) {
            return ['id' => '', 'ok' => true];
        }

        $allowed = [];
        foreach ($allowedIds as $id) {
            $id = $this->normalizeDeezerArtistId((string) $id);
            if ($id !== '') {
                $allowed[$id] = true;
            }
        }

        $evidence = [];
        $checked  = 0;

        foreach ($localAlbumTitles as $albumTitle) {
            $albumTitle = trim((string) $albumTitle);
            if ($albumTitle === '') {
                continue;
            }

            $checked++;
            if ($checked > 3) {
                break;
            }

            $wantedTitle = $this->normalizeTitleForMatch($albumTitle);
            if ($wantedTitle === '') {
                continue;
            }

            $queries = [
                'artist:"' . $artistName . '" album:"' . $albumTitle . '"',
                $artistName . ' ' . $albumTitle,
            ];

            $matches = [];

            foreach ($queries as $query) {
                $resp = $this->httpGetJsonOneShot(
                    'https://api.deezer.com/search/album?q=' . rawurlencode($query)
                    . '&limit=10'
                );

                if (!$resp['ok']) {
                    return ['id' => '', 'ok' => false];
                }

                $data = $resp['data'];

                foreach ($data['data'] ?? [] as $album) {
                    $aName = (string) ($album['artist']['name'] ?? '');
                    $aId   = $this->normalizeDeezerArtistId((string) ($album['artist']['id'] ?? ''));
                    $title = (string) ($album['title'] ?? '');

                    if ($aName === '' || $aId === '' || $title === '') {
                        continue;
                    }

                    if ($this->normalizeArtistName($aName) !== $wantedArtist) {
                        continue;
                    }

                    if ($this->normalizeTitleForMatch($title) !== $wantedTitle) {
                        continue;
                    }

                    if (!empty($allowed) && !isset($allowed[$aId])) {
                        continue;
                    }

                    $matches[$aId] = true;
                }

                // Appena una query converge su un solo ID abbiamo una prova
                // sufficiente; la query semplice serve solo come fallback.
                if (count($matches) === 1) {
                    break;
                }
            }

            if (count($matches) === 1) {
                $id = (string) array_key_first($matches);
                $evidence[$id] = true;
            }
        }

        return count($evidence) === 1
            ? ['id' => (string) array_key_first($evidence), 'ok' => true]
            : ['id' => '', 'ok' => true];
    }

    private function isValidDeezerArtistImage(string $img): bool
    {
        if ($img === '') {
            return false;
        }

        if (strpos($img, '/artist//') !== false) {
            return false;
        }

        if (strpos($img, '/d41d8cd98f00b204e9800998ecf8427e/') !== false) {
            return false;
        }

        return true;
    }

    private function normalizeArtistName(string $n): string
    {
        $n = mb_strtolower(trim($n));
        return preg_replace('/\s+/', ' ', $n);
    }

    private function wikidataCountry(string $wikidataId): string
    {
        $url = 'https://www.wikidata.org/wiki/Special:EntityData/'
            . rawurlencode($wikidataId) . '.json';

        $data   = $this->httpGetJsonTracked($url);
        $claims = $data['entities'][$wikidataId]['claims'] ?? [];

        $countryQid = '';
        foreach (['P495', 'P17'] as $prop) {
            if (!empty($claims[$prop][0]['mainsnak']['datavalue']['value']['id'])) {
                $countryQid = $claims[$prop][0]['mainsnak']['datavalue']['value']['id'];
                break;
            }
        }
        if ($countryQid === '') {
            return '';
        }

        $cUrl = 'https://www.wikidata.org/wiki/Special:EntityData/'
            . rawurlencode($countryQid) . '.json';
        $cData   = $this->httpGetJsonTracked($cUrl);
        $labels  = $cData['entities'][$countryQid]['labels'] ?? [];

        if (!empty($labels['it']['value'])) {
            return $labels['it']['value'];
        }
        if (!empty($labels['en']['value'])) {
            return $labels['en']['value'];
        }
        return '';
    }

    // ============================================================
    // IMMAGINE — download locale opzionale
    // ============================================================

    public function downloadImage(string $imageUrl): ?string
    {
        if ($imageUrl === '') {
            return null;
        }

        $dir = UPLOAD_PATH . '/artists';
        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            return null;
        }

        $bytes = $this->httpGetBinary($imageUrl);
        if ($bytes === '' || strlen($bytes) < 512) {
            return null;
        }

        // Solo vere immagini su disco: una pagina HTML di errore abbastanza
        // lunga passerebbe il controllo sulla dimensione e verrebbe salvata
        // come foto. Stessa verifica delle copertine della discografia.
        if (!$this->isImageBytes($bytes)) {
            return null;
        }

        $ext = strtolower(pathinfo(parse_url($imageUrl, PHP_URL_PATH) ?? '', PATHINFO_EXTENSION));
        if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'gif'], true)) {
            $ext = $this->guessExtension($bytes);
        }

        $name = bin2hex(random_bytes(8)) . '.' . $ext;
        $dest = $dir . '/' . $name;

        if (@file_put_contents($dest, $bytes) === false) {
            return null;
        }

        // Normalizza alla fonte (max 1200px, q85) — best-effort
        ImageOptimizer::optimize($dest);

        return 'artists/' . $name;
    }

    /**
     * Scarica e salva in locale la cover front-250 di un release-group
     * (miniature della discografia ufficiale). Cache immutabile con
     * chiave = MBID: una volta scritto, il file non viene mai
     * ri-scaricato — le copertine dei dischi usciti non cambiano.
     * Un release-group nuovo (album nuovo) ha un MBID nuovo, quindi
     * genera semplicemente un file nuovo.
     *
     * FONTI, in ordine:
     *   1) Cover Art Archive (release-group front-250);
     *   2) Deezer search album — SOLO con match di uguaglianza esatta
     *      normalizzata su artista E titolo (stessa disciplina
     *      anti-omonimi della risoluzione artista, lezione "Packaging").
     *      Copre i casi (rari ma reali, es. Santo Niente) in cui CAA
     *      non ha proprio nessuna immagine per l'album: 404 sul
     *      release-group significa che NESSUNA release del gruppo ha
     *      artwork caricato.
     *
     * NEGATIVE-CACHE dei miss: un fallimento viene registrato in un
     * marker JSON fuori dalla directory pubblica (vedi
     * discoCoverMissPath) con un retry_after — TTL lungo (7 giorni) se
     * il "non trovato" è CONFERMATO da tutte le fonti interrogate
     * (CAA 404 + Deezer senza match), breve (~45 minuti) se almeno una
     * fonte ha avuto un errore transitorio (timeout, 429, 5xx, body
     * non-immagine). Scaduto il retry_after si riprova da soli;
     * cancellare il marker (o ?force=1 sul proxy) forza subito.
     *
     * Non salva MAI risposte non-immagine (pagina "Temporarily Offline"
     * di Internet Archive, body di errori 404...): un fallimento
     * transitorio non deve avvelenare la cache. Ritorna true se al
     * termine il file esiste.
     *
     * $artistName/$albumTitle sono opzionali per retrocompatibilità:
     * senza di essi il fallback Deezer viene saltato (outcome
     * 'skipped') e la catena si riduce alla sola CAA, come prima.
     */
    public function downloadDiscographyCover(string $rgMbid, string $artistName = '', string $albumTitle = ''): bool
    {
        $rgMbid = strtolower(trim($rgMbid));
        if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $rgMbid)) {
            return false;
        }

        $dir  = UPLOAD_PATH . '/disco';
        $dest = $dir . '/' . $rgMbid . '.jpg';

        if (is_file($dest)) {
            return true;
        }

        // Negative-cache: miss recente già registrato → nessuna chiamata.
        // Eccezione: se il marker fu scritto SENZA poter interrogare
        // Deezer (chiamata senza artista/titolo, deezer='skipped') e ORA
        // i dati ci sono, si procede comunque — quel marker non copre la
        // fonte in più che adesso possiamo consultare.
        $miss = $this->readDiscoCoverMiss($rgMbid);
        if ($miss !== null) {
            $retryAfter    = strtotime((string) ($miss['retry_after'] ?? '')) ?: 0;
            $deezerSkipped = (($miss['deezer'] ?? '') === 'skipped');
            $canAddDeezer  = $deezerSkipped && $artistName !== '' && $albumTitle !== '';
            if (time() < $retryAfter && !$canAddDeezer) {
                return false;
            }
        }

        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            return false;
        }

        // ---- 1) COVER ART ARCHIVE --------------------------------
        $caa = $this->httpGetBinaryWithStatus(
            'https://coverartarchive.org/release-group/' . $rgMbid . '/front-250',
            'image/*'
        );

        // Validazione STRETTA sui magic bytes: guessExtension() ha 'jpg'
        // come fallback e qui NON basta — una pagina HTML di errore la
        // passerebbe. Su disco finiscono solo vere immagini.
        // Estensione sempre .jpg per avere una chiave file prevedibile
        // (file_exists su un solo nome): i browser riconoscono il
        // contenuto dai bytes, non dall'estensione.
        if ($caa['status'] === 200
            && strlen($caa['bytes']) >= 512
            && $this->isImageBytes($caa['bytes'])) {
            if (@file_put_contents($dest, $caa['bytes']) !== false) {
                $this->clearDiscoCoverMiss($rgMbid);
                return true;
            }
            return false; // filesystem KO: inutile insistere con Deezer
        }

        // 404 (o 400 su MBID che CAA non riconosce): miss DEFINITIVO per
        // questa fonte — l'endpoint release-group fa redirect alla cover
        // di una release del gruppo, quindi 404 = nessuna edizione ha
        // artwork. Tutto il resto — status 0 (rete/DNS/TLS), 429, 5xx,
        // oppure 200 con body non-immagine (pagina "Temporarily Offline"
        // di Internet Archive) — è transitorio.
        $caaOutcome = in_array($caa['status'], [400, 404], true) ? 'not_found' : 'transient';

        // ---- 2) FALLBACK DEEZER ----------------------------------
        $deezerOutcome = 'skipped';
        if ($artistName !== '' && $albumTitle !== '') {
            $dz            = $this->deezerAlbumCover($artistName, $albumTitle);
            $deezerOutcome = $dz['outcome'];

            if ($deezerOutcome === 'found') {
                $bytes = $this->httpGetBinary($dz['url'], 'image/*');
                if (strlen($bytes) >= 512 && $this->isImageBytes($bytes)) {
                    if (@file_put_contents($dest, $bytes) !== false) {
                        $this->clearDiscoCoverMiss($rgMbid);
                        return true;
                    }
                    return false;
                }
                // URL trovato ma download andato male: transitorio, non
                // "la cover non esiste".
                $deezerOutcome = 'transient';
            }
        }

        // ---- 3) NESSUNA COVER: registra il miss ------------------
        $transient = ($caaOutcome === 'transient') || ($deezerOutcome === 'transient');
        $this->writeDiscoCoverMiss($rgMbid, $caaOutcome, $deezerOutcome, $transient);

        return false;
    }

    /**
     * Cerca la cover di un album su Deezer. Due query in cascata:
     * prima la sintassi avanzata (artist:"..." album:"..."), poi — solo
     * se la prima non produce match — la query semplice concatenata,
     * più permissiva coi titoli pieni di punteggiatura (apostrofi
     * dentro le virgolette possono confondere il parser avanzato,
     * es. "'sei na ru mo'no wa na 'i"). In ENTRAMBI i casi vale il
     * match di uguaglianza esatta normalizzata su artista E titolo:
     * la ricerca Deezer è fuzzy e senza questa disciplina un album di
     * nicchia pescherebbe l'omonimo sbagliato (stessa lezione
     * "Packaging" della risoluzione artista). normalizeTitleForMatch toglie
     * anche le annotazioni tra parentesi, quindi "Album (Remastered)"
     * su Deezer matcha "Album" della discografia MusicBrainz.
     *
     * @return array{outcome:string,url:string}
     *         outcome: 'found' | 'not_found' | 'transient'
     */
    private function deezerAlbumCover(string $artistName, string $albumTitle): array
    {
        $wantedArtist = $this->normalizeArtistName($artistName);
        $wantedTitle  = $this->normalizeTitleForMatch($albumTitle);
        if ($wantedArtist === '' || $wantedTitle === '') {
            return ['outcome' => 'not_found', 'url' => ''];
        }

        $queries = [
            'artist:"' . $artistName . '" album:"' . $albumTitle . '"',
            $artistName . ' ' . $albumTitle,
        ];

        $sawTransient = false;

        foreach ($queries as $q) {
            $resp = $this->httpGetJsonWithStatus(
                'https://api.deezer.com/search/album?q=' . rawurlencode($q)
            );

            if (!$resp['ok']) {
                $sawTransient = true;
                continue;
            }
            $data = $resp['data'];

            // Deezer segnala quota/errori dentro un body JSON valido
            // ({"error":{...}}): è un fallimento della CHIAMATA, non
            // un "album inesistente" — non va inciso come not_found.
            if (!empty($data['error'])) {
                $sawTransient = true;
                continue;
            }

            foreach (array_slice($data['data'] ?? [], 0, 10) as $al) {
                $aName = (string) ($al['artist']['name'] ?? '');
                $title = (string) ($al['title'] ?? '');
                if ($aName === '' || $title === '') {
                    continue;
                }
                if ($this->normalizeArtistName($aName) !== $wantedArtist) {
                    continue;
                }
                if ($this->normalizeTitleForMatch($title) !== $wantedTitle) {
                    continue;
                }

                $img = $al['cover_xl'] ?? ($al['cover_big'] ?? '');
                if ($img !== '') {
                    return ['outcome' => 'found', 'url' => $img];
                }
            }
        }

        return ['outcome' => $sawTransient ? 'transient' : 'not_found', 'url' => ''];
    }

    // ------------------------------------------------------------
    // NEGATIVE-CACHE dei miss cover discografia (marker JSON su file)
    // ------------------------------------------------------------

    /**
     * Path del marker di miss per un release-group. FUORI dalla
     * directory pubblica di proposito: è stato interno dell'app, non
     * contenuto da servire. La cartella va tenuta scrivibile dal
     * webserver e ignorata da git (cache/ in .gitignore).
     */
    private function discoCoverMissPath(string $rgMbid): string
    {
        return BASE_PATH . '/cache/discography-cover-misses/' . $rgMbid . '.json';
    }

    private function readDiscoCoverMiss(string $rgMbid): ?array
    {
        $file = $this->discoCoverMissPath($rgMbid);
        if (!is_file($file)) {
            return null;
        }
        $json = json_decode((string) @file_get_contents($file), true);
        return is_array($json) ? $json : null;
    }

    /**
     * Best-effort: se la cartella non è creabile/scrivibile il marker
     * semplicemente non viene scritto e si torna al comportamento
     * storico (retry a ogni accesso) — mai un errore fatale per una
     * cache di cortesia.
     */
    private function writeDiscoCoverMiss(string $rgMbid, string $caa, string $deezer, bool $transient): void
    {
        $file = $this->discoCoverMissPath($rgMbid);
        $dir  = dirname($file);
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            return;
        }

        $ttl = $transient
            ? self::DISCO_COVER_TRANSIENT_RETRY_MINUTES * 60
            : self::DISCO_COVER_MISS_TTL_DAYS * 86400;

        @file_put_contents($file, json_encode([
            'checked_at'  => date('c'),
            'retry_after' => date('c', time() + $ttl),
            'caa'         => $caa,
            'deezer'      => $deezer,
        ], JSON_PRETTY_PRINT));
    }

    /**
     * Cancella il marker di miss. Pubblico: usato come "forza nuovo
     * tentativo" dal parametro amministrativo ?force=1 dell'endpoint
     * proxy (ArtistController::discoCover).
     */
    public function clearDiscoCoverMiss(string $rgMbid): void
    {
        $rgMbid = strtolower(trim($rgMbid));
        $file   = $this->discoCoverMissPath($rgMbid);
        if (is_file($file)) {
            @unlink($file);
        }
    }

    /**
     * Vero se per questo release-group esiste un miss registrato ancora
     * dentro la finestra di retry: usato dal controller per servire
     * subito il placeholder senza nemmeno il round-trip verso il proxy.
     */
    public function isDiscoCoverMissActive(string $rgMbid): bool
    {
        $rgMbid = strtolower(trim($rgMbid));
        $miss   = $this->readDiscoCoverMiss($rgMbid);
        if ($miss === null) {
            return false;
        }
        $retryAfter = strtotime((string) ($miss['retry_after'] ?? '')) ?: 0;
        return time() < $retryAfter;
    }

    /** Vero solo se i bytes iniziano con la firma di un formato immagine noto. */
    private function isImageBytes(string $bytes): bool
    {
        $head = substr($bytes, 0, 12);
        return strncmp($head, "\xFF\xD8\xFF", 3) === 0
            || strncmp($head, "\x89PNG", 4) === 0
            || strncmp($head, "GIF8", 4) === 0
            || (substr($head, 0, 4) === 'RIFF' && substr($head, 8, 4) === 'WEBP');
    }

    // ============================================================
    // DISCOGRAFIA UFFICIALE (MusicBrainz release-groups)
    // ============================================================

    /**
     * Recupera l'elenco degli ALBUM IN STUDIO UFFICIALI dell'artista.
     *
     * Strategia: interroga direttamente i RELEASE-GROUP dell'artista
     * (endpoint /release-group, non /release), filtrando per primary-type
     * "Album" senza secondary-type (niente live, compilation, remix...).
     *
     * NOTA IMPORTANTE (fix): la versione precedente interrogava /release
     * (una entry per OGNI edizione/pressaggio fisico ufficiale — ogni
     * paese, ogni formato, ogni ristampa) e poi raggruppava per
     * release-group lato PHP. Per artisti con un catalogo di ristampe
     * ampio (es. Pearl Jam ha centinaia di release ufficiali distinte
     * contando tutte le edizioni nazionali dei primi album) questo
     * esauriva il guard di paginazione (max 6 pagine × 100 = 600 release)
     * prima ancora di raggiungere le release degli album più recenti,
     * perché MusicBrainz non restituisce le release in ordine
     * cronologico di uscita. Risultato: la discografia si fermava a
     * metà, dando l'illusione (falsa) che MusicBrainz non conoscesse
     * gli album successivi. Interrogando /release-group si ottiene
     * invece UNA riga per album (indipendentemente da quante edizioni
     * fisiche esistano), quindi per la stragrande maggioranza degli
     * artisti basta una sola pagina.
     *
     * @return array[] ['title' => string, 'year' => ?int,
     *                  'mb_release_group_id' => string] ordinato per anno.
     */
    /**
     * Marcatori nel titolo che indicano un release NON-studio (live,
     * bootleg, rough mix, demo, raccolte, remix). Scarta i release-group
     * che MusicBrainz classifica male (Album senza secondary-type) ma dal
     * titolo inequivocabile. NON include marcatori-edizione
     * (deluxe/remaster/anniversary/edition/ep): a livello di release-group
     * il titolo è di norma pulito, includerli scarterebbe album veri.
     */
    private function isNonStudioDiscographyTitle(string $title): bool
    {
        $t = mb_strtolower(trim($title), 'UTF-8');
        $t = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $t);
        $t = ' ' . preg_replace('/\s+/u', ' ', trim($t)) . ' ';

        $markers = [
            'live', 'dal vivo', 'unplugged', 'in concert',
            'rough mix', 'rough mixes', 'demo', 'demos', 'bootleg',
            'rehearsal', 'rehearsals',
            'greatest hits', 'best of', 'the best',
            'anthology', 'antologia', 'raccolta', 'compilation',
            'rarities', 'b sides', 'outtakes',
            'remix', 'remixes', 'remixed', 'soundtrack', 'colonna sonora',
            'tribute', 'karaoke', 'megamix', 'mixtape',
        ];

        foreach ($markers as $m) {
            if (strpos($t, ' ' . $m . ' ') !== false) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param string[] $preferredRgIds MBID release-group delle schede
     *        dell'artista in archivio. Usati per scegliere tra gruppi
     *        equivalenti e per ammettere un gruppo studio ufficiale con
     *        crediti congiunti solo se contiene un ID artista ammesso.
     */
    public function fetchDiscography(string $mbArtistId, array $preferredRgIds = []): array
    {
        $mbArtistId = trim($mbArtistId);
        if ($mbArtistId === '') {
            return ['ok' => true, 'items' => []];
        }

        $preferred = [];
        foreach ($preferredRgIds as $prg) {
            $prg = $this->normalizeMusicBrainzId((string) $prg);
            if ($prg !== '') {
                $preferred[$prg] = true;
            }
        }

        // Alcuni artisti sono splittati su MusicBrainz tra il solista e la
        // band omonima (es. "Patti Smith" e "Patti Smith Group": Horses è
        // sotto la prima, Radio Ethiopia/Easter/Wave sotto la seconda).
        // Nell'archivio l'utente ha un solo artista, quindi la discografia
        // deve unire entrambe. Si seguono le relazioni "member of band" MA
        // solo verso band il cui nome contiene quello dell'artista, per
        // NON tirare dentro band vere e proprie (es. un membro dei Beatles
        // non deve ereditare la discografia dei Beatles).
        $rel       = $this->linkedSameNameBands($mbArtistId);
        $bands     = $rel['bands']; // [['id','name'],...]
        $artistIds = array_merge([$mbArtistId], array_column($bands, 'id'));

        // Set di ID artista ammessi nell'artist-credit: l'artista
        // principale e le sue band omonime. Serve a scartare le
        // COLLABORAZIONI (es. "Soundwalk Collective with Patti Smith") che
        // MusicBrainz classifica come Album senza secondary-type ma che
        // non sono dischi dell'artista. Si confrontano gli ID, non i nomi:
        // MusicBrainz può accreditare lo STESSO artista con un credit-name
        // storico diverso (es. il primo album di Santo Niente è
        // accreditato "Umberto Palazzo e il Santo niente" ma punta allo
        // stesso MBID). Restano escluse le collaborazioni non possedute.
        // Eccezione: gruppo studio ufficiale già in archivio per questo
        // artista e con almeno un credito verificato nel set ammesso.
        $allowedIds = array_merge([$mbArtistId], array_column($bands, 'id'));
        $allowedIds = array_values(array_filter(array_unique($allowedIds)));

        // SCANSIONE UNICA (v15) tramite l'endpoint di RICERCA dei
        // release-group, con il vincolo di stato ufficiale applicato lato
        // MusicBrainz nella query Lucene:
        //
        //   arid:"<mbid>" AND primarytype:album AND status:official
        //   AND NOT secondarytype:*
        //
        // Il campo "status" dell'indice release-group corrisponde allo
        // stato delle release contenute nel gruppo: un release-group entra
        // nei risultati solo se almeno una sua release è Official. I
        // bootleg (tutte le release con status=Bootleg) restano fuori a
        // prescindere dalla data, che era il punto debole di v12-v14: lì
        // un release-group con data completa (YYYY-MM-DD) veniva
        // considerato ufficiale senza verifica, e i bootleg recenti ben
        // datati passavano (Rolling Stones: "Forty Licks Sessions",
        // "A Second Helping of Goats Head Soup", "On Tour '64";
        // Coldplay: "Postcards From Glasgow").
        //
        // Rispetto alla vecchia conferma via /release?status=official non
        // c'è più il tetto di pagine sulle release: la ricerca restituisce
        // una riga per release-group, quindi anche i cataloghi enormi
        // stanno in poche pagine e ogni candidato è verificato.
        //
        // v18: la lettura delle pagine sta in
        // scanOfficialStudioReleaseGroups(), che raccoglie i release-group
        // per ID e segnala se l'elenco ricevuto è completo. Qui restano
        // solo i filtri e la deduplica, invariati.
        $candidates = []; // "titolo|anno" => ['rgId','title','year']
        $fetchOk    = true;

        foreach ($artistIds as $aid) {
            $scan = $this->scanOfficialStudioReleaseGroups((string) $aid);

            // Elenco non completo (pagina fallita, oppure meno
            // release-group unici del totale dichiarato dalla ricerca):
            // ciò che è arrivato si usa, ma l'esito è partial.
            if (!$scan['complete']) {
                $fetchOk = false;
            }

            foreach ($scan['groups'] as $rg) {
                $primary   = $rg['primary-type'] ?? '';
                $secondary = $rg['secondary-types'] ?? [];
                if (strcasecmp($primary, 'Album') !== 0 || !empty($secondary)) {
                    continue;
                }

                $rgId  = $rg['id'] ?? '';
                $title = trim($rg['title'] ?? '');
                if ($rgId === '' || $title === '') {
                    continue;
                }
                // Disambiguation MusicBrainz: distingue gli album
                // omonimi dello stesso artista (es. "LP2", "LP3").
                $disamb = trim((string) ($rg['disambiguation'] ?? ''));

                // Controllo difensivo sullo stato: se la risposta
                // include l'elenco delle release del gruppo con il
                // loro status, si pretende almeno una Official anche
                // lato PHP. Se l'elenco manca ci si affida al vincolo
                // status:official già presente nella query.
                if (!empty($rg['releases']) && is_array($rg['releases'])) {
                    $hasOfficial = false;
                    foreach ($rg['releases'] as $r) {
                        if (strcasecmp((string) ($r['status'] ?? ''), 'Official') === 0) {
                            $hasOfficial = true;
                            break;
                        }
                    }
                    if (!$hasOfficial) {
                        continue;
                    }
                }

                // FILTRO-TITOLO NON-STUDIO: MusicBrainz a volte
                // classifica live/rough-mix come "Album senza
                // secondary-type" anche su release ufficiali. Questi
                // marcatori nel titolo sono un segnale forte e si
                // scarta qui. Precisione prima di completezza.
                if ($this->isNonStudioDiscographyTitle($title)) {
                    continue;
                }

                // Mantiene il filtro sui crediti esterni. Per un gruppo
                // già associato all'archivio (MBID esatto), un credito
                // congiunto non lo rende automaticamente non-studio:
                // almeno un ID deve appartenere all'artista ammesso.
                if (!empty($allowedIds)) {
                    $hasAllowedCredit = false;
                    $hasOtherCredit = false;
                    foreach ($rg['artist-credit'] ?? [] as $ac) {
                        $acId = $ac['artist']['id'] ?? '';
                        if ($acId === '') {
                            continue;
                        }
                        if (in_array($acId, $allowedIds, true)) {
                            $hasAllowedCredit = true;
                        } else {
                            $hasOtherCredit = true;
                        }
                    }
                    $ownedGroup = isset($preferred[$this->normalizeMusicBrainzId((string) $rgId)]);
                    if ($hasOtherCredit && !($ownedGroup && $hasAllowedCredit)) {
                        continue;
                    }
                }

                // Anno dalla first-release-date (completa o solo
                // anno: dopo v15 la data non decide più l'ufficialità,
                // serve solo per ordinare). Senza anno non è databile
                // e viene scartato come prima.
                $fr = $rg['first-release-date'] ?? '';
                if (!preg_match('/^(\d{4})/', $fr, $mYear)) {
                    continue;
                }
                $year = (int) $mYear[1];

                // Dedup per TITOLO + DISAMBIGUATION + ANNO: due
                // release-group omonimi di anni diversi sono album
                // distinti, non duplicati.
                $key = $this->discographyTitleKey($title, $disamb) . '|' . $year;

                // A parità di chiave (release-group duplicati dello
                // stesso album su MusicBrainz) vince quello collegato a
                // una scheda in archivio, così l'aggancio per
                // release-group nella pagina artista funziona. Senza
                // preferenza resta il primo incontrato, come prima.
                $isPreferred = isset($preferred[strtolower($rgId)]);
                $replace     = isset($candidates[$key])
                    && $isPreferred
                    && !isset($preferred[strtolower($candidates[$key]['rgId'])]);

                if (!isset($candidates[$key]) || $replace) {
                    $candidates[$key] = [
                        'rgId'   => $rgId,
                        'title'  => $title,
                        'year'   => $year,
                        'disamb' => $disamb,
                    ];
                }
            }
        } // fine foreach ($artistIds)

        $out = [];
        foreach ($candidates as $cand) {
            $out[] = [
                'title'               => $cand['title'],
                'year'                => $cand['year'],
                'mb_release_group_id' => $cand['rgId'],
                'disamb'              => $cand['disamb'],
            ];
        }

        // Dedup finale per TITOLO + DISAMBIGUATION: se restano due entry
        // con lo stesso titolo e la stessa disambiguation (raro: album +
        // riedizione in anni diversi, entrambe con release ufficiali),
        // tiene la più vecchia, cioè l'uscita originale. Album omonimi
        // distinti da MusicBrainz con una disambiguation diversa (American
        // Football LP2/LP3, Peter Gabriel 1-4) restano voci separate.
        // Si ordina prima per anno così la prima vista è quella corretta.
        usort($out, function ($a, $b) {
            $ya = $a['year'] ?? 99999;
            $yb = $b['year'] ?? 99999;
            if ($ya === $yb) {
                return strcasecmp($a['title'], $b['title']);
            }
            return $ya - $yb;
        });

        $byTitle = [];
        foreach ($out as $item) {
            $tkey = $this->discographyTitleKey($item['title'], $item['disamb']);
            if (!isset($byTitle[$tkey])) {
                unset($item['disamb']);
                $byTitle[$tkey] = $item;
            }
        }
        $out = array_values($byTitle);

        // Tre esiti distinti:
        //  - $out VUOTO                 → ok=false: il controller marca
        //    'error' e si ritenta (quasi sempre un fallimento mascherato
        //    di MusicBrainz, non un artista senza dischi).
        //  - $out PIENO + scan riuscita → ok=true, partial=false.
        //  - $out PIENO + scansione incompleta (pagina fallita o meno
        //    ID unici del totale dichiarato) → ok=true, partial=true: ciò
        //    che si mostra è corretto (solo release-group con release
        //    ufficiali) ma può essere incompleto; il retry breve completa.
        $partial = false;

        if (empty($out)) {
            $ok = false;
        } elseif (!$fetchOk) {
            $ok      = true;
            $partial = true;
        } else {
            $ok = true;
        }

        return ['ok' => $ok, 'partial' => $partial, 'items' => $out];
    }

    /**
     * Legge dall'endpoint di ricerca i release-group "Album ufficiale
     * senza secondary-type" di UNA entità artista e li restituisce una
     * sola volta ciascuno (chiave: MBID del release-group), insieme a un
     * flag che dice se l'elenco è completo.
     *
     * Perché non basta scorrere le pagine: la ricerca ordina per
     * punteggio e i risultati di questa query hanno tutti lo stesso
     * punteggio, quindi l'ordine non è stabile tra una richiesta e
     * l'altra. Con offset diversi le pagine si sovrappongono: alcuni
     * release-group arrivano due volte, altri mai (The Beatles: 165
     * righe, 125 ID unici). Tre difese:
     *
     *  1) NOT secondarytype:* nella query: compilation, live e colonne
     *     sonore restano fuori già lato MusicBrainz, quindi il totale
     *     scende agli album candidati e per quasi tutti gli artisti sta
     *     in una pagina sola, dove il problema non può presentarsi;
     *  2) raccolta per ID: una riga ripetuta non conta due volte;
     *  3) confronto con il totale dichiarato ("count"): se servono più
     *     pagine e gli ID unici sono meno del totale, la scansione viene
     *     ripetuta accumulando gli ID (ogni passaggio perde un insieme
     *     diverso) e si ferma appena il totale è raggiunto. C'è un tetto
     *     di richieste per non superare i tempi di risposta della
     *     pagina: se il totale non è raggiunto entro il tetto,
     *     complete=false e il chiamante marca partial.
     *
     * complete=false anche quando una richiesta fallisce o quando il
     * totale supera il tetto di pagine. Riguarda solo gli artisti con
     * più di 100 album in studio ufficiali; per tutti gli altri è una
     * richiesta sola, come prima.
     *
     * @return array{groups:array<int,array>,complete:bool}
     */
    private function scanOfficialStudioReleaseGroups(string $aid): array
    {
        $query = 'arid:"' . $aid . '" AND primarytype:album'
            . ' AND status:official AND NOT secondarytype:*';

        $limit       = 100;
        $pageCap     = 6;  // come prima: al massimo 600 righe per passaggio
        $maxRequests = 16; // tetto complessivo (~25 s con il throttle)

        $byId     = []; // MBID release-group => riga della ricerca
        $declared = 0;
        $requests = 0;
        $failed   = false;

        while ($requests < $maxRequests) {
            $offset = 0;
            $guard  = 0;
            $total  = 0;

            do {
                $url = 'https://musicbrainz.org/ws/2/release-group'
                    . '?query=' . rawurlencode($query)
                    . '&fmt=json&limit=' . $limit . '&offset=' . $offset;

                $resp = $this->httpGetJsonWithStatus($url);
                usleep(self::MB_THROTTLE_US);
                $requests++;

                if (!$resp['ok']) {
                    $failed = true;
                    break 2;
                }

                $data   = $resp['data'];
                $groups = $data['release-groups'] ?? [];
                // L'endpoint di ricerca riporta il totale in "count"
                // (il browse usava "release-group-count").
                $total  = (int) ($data['count'] ?? count($groups));

                foreach ($groups as $rg) {
                    $id = strtolower(trim((string) ($rg['id'] ?? '')));
                    if ($id !== '' && !isset($byId[$id])) {
                        $byId[$id] = $rg;
                    }
                }

                $offset += $limit;
                $guard++;
            } while (!empty($groups)
                && $offset < $total
                && $guard < $pageCap
                && count($byId) < $total
                && $requests < $maxRequests);

            $declared = $total;

            // Tutti gli ID dichiarati sono arrivati: elenco completo.
            if (count($byId) >= $declared) {
                break;
            }

            // Totale oltre il tetto di pagine: ripetere non può
            // completarlo, si esce con ciò che si ha (complete=false).
            if ($declared > $limit * $pageCap) {
                break;
            }
        }

        return [
            'groups'   => array_values($byId),
            'complete' => !$failed && count($byId) >= $declared,
        ];
    }

    /**
     * Chiave di deduplica della discografia: titolo normalizzato più la
     * disambiguation MusicBrainz, se presente. Senza disambiguation la
     * chiave coincide con quella usata fino a v15.
     */
    private function discographyTitleKey(string $title, string $disamb): string
    {
        $key = preg_replace('/\s+/', ' ', mb_strtolower(trim($title)));
        $disamb = preg_replace('/\s+/', ' ', mb_strtolower(trim($disamb)));
        return $disamb === '' ? $key : $key . ' [' . $disamb . ']';
    }

    /**
     * Relazioni omonime dell'artista in UNA chiamata: ritorna il nome
     * dell'artista principale e le band collegate via "member of band" il
     * cui nome CONTIENE quello dell'artista (es. "Patti Smith" → "Patti
     * Smith Group"). Il vincolo sul nome evita di ereditare la
     * discografia di band vere e proprie di cui l'artista è solo un
     * membro (un ex Beatle non deve ricevere gli album dei Beatles). Su
     * errore ritorna solo il nome vuoto e nessuna band.
     *
     * @return array{name:string,bands:array<array{id:string,name:string}>}
     */
    private function linkedSameNameBands(string $mbArtistId): array
    {
        $url = 'https://musicbrainz.org/ws/2/artist/' . rawurlencode($mbArtistId)
            . '?inc=artist-rels&fmt=json';
        $resp = $this->httpGetJsonWithStatus($url);
        usleep(self::MB_THROTTLE_US);
        if (!$resp['ok']) {
            return ['name' => '', 'bands' => []];
        }

        $selfName     = trim($resp['data']['name'] ?? '');
        $selfNameNorm = mb_strtolower($selfName);
        if ($selfNameNorm === '') {
            return ['name' => '', 'bands' => []];
        }

        $bands = [];
        foreach ($resp['data']['relations'] ?? [] as $rel) {
            if (($rel['type'] ?? '') !== 'member of band') {
                continue;
            }
            $band     = $rel['artist'] ?? [];
            $bandId   = $band['id'] ?? '';
            $bandName = trim($band['name'] ?? '');
            if ($bandId === '' || $bandName === '') {
                continue;
            }
            // Entità omonima collegata: si accetta se UNO dei due nomi
            // contiene l'altro, in QUALSIASI direzione. Necessario perché
            // l'MBID salvato in DB può essere il solista o la band (la
            // pagina usa l'MBID in DB, non cerca per nome): il merge deve
            // funzionare sia da "Patti Smith" → "Patti Smith Group" sia dal
            // Group verso il solista. I membri individuali (Lenny Kaye,
            // ecc.) non hanno inclusione reciproca col nome dell'entità,
            // quindi restano esclusi.
            $bandNameNorm = mb_strtolower($bandName);
            if (mb_strpos($bandNameNorm, $selfNameNorm) !== false
                || mb_strpos($selfNameNorm, $bandNameNorm) !== false) {
                $bands[] = ['id' => $bandId, 'name' => $bandName];
            }
        }
        return ['name' => $selfName, 'bands' => $bands];
    }
    private function guessExtension(string $bytes): string
    {
        $head = substr($bytes, 0, 12);
        if (strncmp($head, "\xFF\xD8\xFF", 3) === 0)          return 'jpg';
        if (strncmp($head, "\x89PNG", 4) === 0)               return 'png';
        if (strncmp($head, "GIF8", 4) === 0)                  return 'gif';
        if (substr($head, 0, 4) === 'RIFF'
            && substr($head, 8, 4) === 'WEBP')                return 'webp';
        return 'jpg';
    }

    // ============================================================
    // HELPERS
    // ============================================================

    private function emptyResult(): array
    {
        return [
            'mb_artist_id'     => '',
            'deezer_artist_id' => '',
            'bio'              => '',
            'bio_source'       => '',
            'bio_lang'         => '',
            'bio_url'          => '',
            'image_url'        => '',
            'image_source'     => '',
            'country'          => '',
            'active_from'      => null,
            'active_to'        => null,
            'fetch_ok'         => true,
            'image_fetch_ok'   => true,
        ];
    }

    private function trimBio(string $bio): string
    {
        $bio = trim(preg_replace('/\n{3,}/', "\n\n", $bio));
        if (mb_strlen($bio) <= self::BIO_MAX_CHARS) {
            return $bio;
        }
        $cut = mb_substr($bio, 0, self::BIO_MAX_CHARS);
        $lastDot = mb_strrpos($cut, '. ');
        if ($lastDot !== false && $lastDot > 400) {
            $cut = mb_substr($cut, 0, $lastDot + 1);
        }
        return trim($cut);
    }

    private function httpGetJson(string $url): array
    {
        $raw = $this->httpGetBinary($url, 'application/json');
        if ($raw === '') {
            return [];
        }
        $json = json_decode($raw, true);
        return is_array($json) ? $json : [];
    }

    /**
     * GET JSON per la catena bio (Wikidata, Wikipedia) con registrazione
     * degli errori transitori in $this->bioTransient. Restituisce i dati,
     * oppure [] sia per "non trovato" sia per errore: la differenza la
     * legge fetchByName() dal flag.
     */
    private function httpGetJsonTracked(string $url): array
    {
        $res = $this->httpGetJsonOptional($url);
        if (!$res['ok']) {
            $this->bioTransient      = true;
            $this->bioTransientLog[] = ['status' => (int) $res['status'], 'url' => $url];
        }
        return $res['data'];
    }

    /**
     * Errori transitori dell'ultimo fetchByName() (status HTTP e URL).
     * Status 0 = nessuna risposta (rete, DNS, TLS, timeout).
     *
     * @return array<int,array{status:int,url:string}>
     */
    public function lastTransientErrors(): array
    {
        return $this->bioTransientLog;
    }

    /**
     * GET JSON per Wikipedia/Wikidata che distingue un errore transitorio
     * da un "non trovato".
     *
     *   ok=false  rete, timeout, 429, 5xx, oppure 200 con corpo non JSON;
     *   ok=true   risposta valida, oppure 404/altro 4xx (risorsa inesistente:
     *             esito definitivo, dati vuoti).
     *
     * Rispetta i limiti Wikimedia: tiene una pausa minima fra le richieste
     * (WIKIMEDIA_GAP_US) e, su 429, attende quanto indicato da Retry-After
     * (al massimo WIKIMEDIA_MAX_WAIT_US; 2 s e poi 4 s se l'header manca)
     * prima di riprovare. Fino a 3 tentativi, entro il budget di attesa del
     * fetch in corso.
     *
     * @return array{ok:bool,data:array,status:int}
     */
    private function httpGetJsonOptional(string $url): array
    {
        $status    = 0;
        $raw       = '';
        $transient = true;

        for ($attempt = 1; $attempt <= 3; $attempt++) {
            $this->wikimediaPace();

            $res       = $this->httpGetBinaryWithStatus($url, 'application/json');
            $status    = (int) $res['status'];
            $raw       = (string) $res['bytes'];
            $transient = ($status === 0 || $status === 429 || $status >= 500);

            if (!$transient || $attempt === 3) {
                break;
            }

            if ($status === 429) {
                $retryAfter = (int) ($res['retry_after'] ?? 0);
                $waitUs     = $retryAfter > 0
                    ? min($retryAfter * 1000000, self::WIKIMEDIA_MAX_WAIT_US)
                    : 2000000 * $attempt;
            } else {
                $waitUs = 1000000;
            }

            // Budget esaurito: niente altre attese, la chiamata resta
            // fallita e la bio verrà riprovata dopo il cooldown.
            if ($waitUs > $this->wikimediaWaitBudget) {
                break;
            }
            $this->wikimediaWaitBudget -= $waitUs;
            usleep($waitUs);
        }

        if ($transient) {
            return ['ok' => false, 'data' => [], 'status' => $status];
        }
        if ($status >= 400) {
            return ['ok' => true, 'data' => [], 'status' => $status];
        }

        $json = json_decode($raw, true);
        if (!is_array($json)) {
            return ['ok' => false, 'data' => [], 'status' => $status];
        }

        return ['ok' => true, 'data' => $json, 'status' => $status];
    }

    /**
     * Attende quanto serve perché fra due richieste Wikimedia dello stesso
     * processo passino almeno WIKIMEDIA_GAP_US.
     */
    private function wikimediaPace(): void
    {
        $elapsedUs = (int) ((microtime(true) - self::$wikimediaLastAt) * 1000000);
        if ($elapsedUs < self::WIKIMEDIA_GAP_US) {
            usleep(self::WIKIMEDIA_GAP_US - $elapsedUs);
        }
        self::$wikimediaLastAt = microtime(true);
    }

    /**
     * GET JSON singolo con stato HTTP, usato per Deezer.
     *
     * @return array{ok:bool,data:array}
     */
    private function httpGetJsonOneShot(string $url): array
    {
        $res    = $this->httpGetBinaryWithStatus($url, 'application/json');
        $status = (int) $res['status'];
        $raw    = (string) $res['bytes'];

        if ($status === 0 || $status === 429 || $status >= 500 || $raw === '') {
            return ['ok' => false, 'data' => []];
        }

        $json = json_decode($raw, true);
        if (!is_array($json)) {
            return ['ok' => false, 'data' => []];
        }

        if ($status >= 400 || isset($json['error'])) {
            return ['ok' => false, 'data' => $json];
        }

        return ['ok' => true, 'data' => $json];
    }

    /**
     * Come httpGetJson() ma segnala anche se la chiamata è andata
     * DAVVERO a buon fine (bytes ricevuti + JSON valido), a differenza
     * di httpGetJson() che restituisce [] sia per "nessun risultato" sia
     * per "richiesta fallita" — ambiguità accettabile per le chiamate di
     * fallback (immagini Wikipedia/Wikidata, Deezer, dove un fallimento è
     * un esito normale e già previsto della catena), ma NON per i due
     * punti che decidono se la cache va marcata come confermata:
     * la ricerca artista su MusicBrainz e la discografia.
     *
     * @return array{ok:bool,data:array}
     */
    private function httpGetJsonWithStatus(string $url): array
    {
        // Guarda lo STATUS HTTP, non solo il body. Senza questo, un 503 di
        // MusicBrainz (throttling: risponde con un JSON d'errore, body NON
        // vuoto e decodificabile) verrebbe scambiato per un successo con
        // lista vuota — rompendo il fail-open dei chiamanti (la discografia
        // scartava gli ambigui e si svuotava, marcando 'error' un artista
        // valido). Ora un 429/5xx/timeout è ok=false: il chiamante ritenta
        // dopo il cooldown invece di congelare un vuoto.
        //
        // RETRY CENTRALIZZATO sui 503/429/timeout: MusicBrainz è spesso in
        // throttling e risponde a intermittenza (due chiamate identiche a
        // secondi di distanza: una 503, una 200). Senza retry, un singolo
        // intoppo in mezzo al recupero discografia (che fa più chiamate:
        // release-group paginati, verifica ambigui, linked bands) faceva
        // uscire tutto con ok=false → disco_status=error → discografia
        // vuota, costringendo a un refetch manuale. Fino a 3 tentativi con
        // pausa crescente tra l'uno e l'altro; ci si ferma appena riesce.
        // Vale per OGNI chiamata MusicBrainz che passa di qui (ricerca
        // artista, discografia, conferma ufficiali, linked bands).
        $res    = ['status' => 0, 'bytes' => ''];
        $status = 0;
        $raw    = '';
        for ($attempt = 1; $attempt <= 3; $attempt++) {
            $res    = $this->httpGetBinaryWithStatus($url, 'application/json');
            $status = (int) $res['status'];
            $raw    = (string) $res['bytes'];

            // Transitori (503/429/timeout/DNS): riprova, se restano tentativi.
            $transient = ($status === 0 || $status === 429 || $status >= 500);

            // 200 ma con oggetto errore MusicBrainz ({"error":"...busy..."}):
            // anche questo è transitorio, va ritentato come un 503.
            if (!$transient && $status === 200 && $raw !== '') {
                $peek = json_decode($raw, true);
                if (is_array($peek) && isset($peek['error'])) {
                    $transient = true;
                }
            }

            if (!$transient) {
                break; // risposta definitiva (buona o errore non-transitorio)
            }
            if ($attempt < 3) {
                // Pausa crescente (~1.1s, 2.2s) prima del prossimo tentativo,
                // oltre al throttle già applicato dai chiamanti.
                usleep((int) (self::MB_THROTTLE_US * $attempt));
            }
        }

        // status 0 = richiesta mai arrivata a risposta (DNS/TLS/timeout).
        // 429 = rate-limit. 5xx = errore server. Tutti transitori.
        if ($status === 0 || $status === 429 || $status >= 500) {
            return ['ok' => false, 'data' => []];
        }

        // Body vuoto o non-JSON: trattalo come fallimento (non "vuoto ok").
        if ($raw === '') {
            return ['ok' => false, 'data' => []];
        }
        $json = json_decode($raw, true);
        if (!is_array($json)) {
            return ['ok' => false, 'data' => []];
        }

        // MusicBrainz può rispondere 200 ma con un oggetto errore
        // ({"error":"..."}): anche questo è un fallimento, non dati vuoti.
        if (isset($json['error'])) {
            return ['ok' => false, 'data' => []];
        }

        return ['ok' => true, 'data' => $json];
    }

    /**
     * GET generico che SEGUE i redirect (necessario per Special:FilePath)
     * e invia uno User-Agent (richiesto da MusicBrainz/Wikimedia).
     */
    private function httpGetBinary(string $url, string $accept = '*/*'): string
    {
        $ua = defined('APP_USER_AGENT') ? APP_USER_AGENT : 'GrizzlyMusicArchive/1.0';

        $ctx = stream_context_create([
            'http' => [
                'method'          => 'GET',
                'header'          => "User-Agent: {$ua}\r\nAccept: {$accept}\r\n",
                'timeout'         => 15,
                'follow_location' => 1,
                'max_redirects'   => 5,
                'ignore_errors'   => true,
            ],
            'ssl' => [
                'verify_peer'      => false,
                'verify_peer_name' => false,
            ],
        ]);

        $raw = @file_get_contents($url, false, $ctx);
        return ($raw === false) ? '' : $raw;
    }

    /**
     * Come httpGetBinary() ma restituisce anche lo status HTTP FINALE
     * (dopo eventuali redirect): serve dove bisogna distinguere un 404
     * definitivo ("la risorsa non esiste") da un errore transitorio
     * (rete giù, 429, 5xx) — distinzione impossibile col solo body.
     * status = 0 quando la richiesta non è nemmeno arrivata a una
     * risposta HTTP (DNS, TLS, timeout di connessione).
     *
     * @return array{status:int,bytes:string,retry_after:int}
     */
    private function httpGetBinaryWithStatus(string $url, string $accept = '*/*'): array
    {
        $ua = defined('APP_USER_AGENT') ? APP_USER_AGENT : 'GrizzlyMusicArchive/1.0';

        $ctx = stream_context_create([
            'http' => [
                'method'          => 'GET',
                'header'          => "User-Agent: {$ua}\r\nAccept: {$accept}\r\n",
                'timeout'         => 15,
                'follow_location' => 1,
                'max_redirects'   => 5,
                'ignore_errors'   => true,
            ],
            'ssl' => [
                'verify_peer'      => false,
                'verify_peer_name' => false,
            ],
        ]);

        $raw = @file_get_contents($url, false, $ctx);

        // $http_response_header accumula gli header di TUTTE le risposte
        // attraversate nella catena di redirect (301/302/307 compresi):
        // lo status che conta è quello dell'ULTIMA riga "HTTP/...",
        // non della prima.
        $status     = 0;
        $retryAfter = 0;
        if (isset($http_response_header) && is_array($http_response_header)) {
            foreach ($http_response_header as $h) {
                if (preg_match('~^HTTP/\S+\s+(\d{3})~', $h, $m)) {
                    $status     = (int) $m[1];
                    $retryAfter = 0; // vale solo l'header della risposta finale
                } elseif (preg_match('~^Retry-After:\s*(\d+)~i', $h, $m)) {
                    $retryAfter = (int) $m[1];
                }
            }
        }

        return [
            'status'      => $status,
            'bytes'       => ($raw === false) ? '' : $raw,
            'retry_after' => $retryAfter,
        ];
    }
}
