<?php

/**
 * InstantMixService
 *
 * Genera un mix al volo a partire da criteri semplici (generi, intervallo
 * di anni, numero di tracce, ordine). Il mix non viene salvato: è una lista
 * di tracce che il player riceve nello stesso formato delle playlist.
 *
 * Regole di selezione:
 * - entrano solo tracce con un file audio associato (audio_files.track_id)
 *   e il cui file risulta raggiungibile al momento della generazione;
 * - le tracce sotto MIN_DURATION secondi sono escluse (intro, intermezzi);
 *   le tracce senza durata restano ammesse;
 * - al massimo MAX_LONG_TRACKS tracce oltre LONG_TRACK_SEC per mix;
 * - estrazione pesata per traccia: il peso di partenza di un brano è
 *   1 / sqrt(brani dell'artista nel bacino), così un artista con molti
 *   brani non compare in ogni mix e uno con pochi non li ripropone sempre
 *   (a quello pensa anche la memoria dei mix);
 * - il peso cala con il numero di ascolti (track_plays), con un ascolto
 *   recente (RECENT_PLAY_DAYS) e con una proposta recente in un altro mix
 *   (instant_mix_tracks, MIX_MEMORY_DAYS): sono penalità, mai esclusioni,
 *   quindi un bacino piccolo riempie comunque il mix;
 * - memoria per artista: i brani di un artista proposto spesso negli
 *   ultimi MIX_MEMORY_DAYS giorni pesano meno, così in un genere dominato
 *   da pochi artisti non compaiono sempre gli stessi;
 * - rotazione degli artisti: quando il bacino ha pochi artisti rispetto ai
 *   brani richiesti (es. un genere con 50 artisti e un mix da 50), il mix
 *   usa al massimo metà degli artisti, scelti tra quelli assenti dai mix
 *   recenti, con due o tre brani ciascuno ben distanziati. Così mix
 *   consecutivi sullo stesso genere hanno gruppi di artisti diversi;
 * - priorità "discover": prima i brani mai ascoltati, poi i meno ascoltati;
 * - varietà con limiti per artista e per album; se le tracce non bastano
 *   si allentano i limiti di varietà, mai i filtri.
 *
 * La casualità è guidata da un seed esadecimale. Il mix dipende anche da
 * ascolti e mix precedenti, quindi lo stesso seed in momenti diversi può
 * dare un mix diverso.
 *
 * Compatibile con PHP 7.4 e MySQL 5.7 (nessuna window function).
 *
 * Posizionare in: app/services/InstantMixService.php
 */
class InstantMixService
{
    const MIN_DURATION_SEC = 45;
    const LONG_TRACK_SEC   = 720;
    const MAX_LONG_TRACKS  = 1;
    const DEFAULT_TRACKS   = 20;
    const MAX_TRACKS       = 100;
    const MAX_GENRES       = 12;
    const YEAR_MIN         = 1900;

    /** Numeri di tracce proposti nell'interfaccia */
    const TRACK_PRESETS = [20, 30, 50, 100];

    /** Priorità: balanced (predefinita) o discover (prima i mai ascoltati) */
    const PRIORITY_BALANCED = 'balanced';
    const PRIORITY_DISCOVER = 'discover';

    /** Ascolto recente: penalità che si esaurisce in questi giorni */
    const RECENT_PLAY_DAYS  = 30;
    const RECENT_PLAY_FLOOR = 0.1;

    /** Brano proposto da un mix recente: penalità che si esaurisce in questi giorni */
    const MIX_MEMORY_DAYS  = 7;
    const MIX_MEMORY_FLOOR = 0.05;

    /** Giorni di storico dei mix conservati in instant_mix_tracks */
    const MIX_LOG_RETENTION_DAYS = 30;

    /**
     * Rotazione: peso di un artista =
     *   sqrt(brani nel bacino)
     *   * ROTATION_COOLDOWN[quanti mix fa è comparso l'ultima volta]
     *   / (1 + ROTATION_PENALTY * presenza nei mix degli ultimi giorni).
     * Il primo fattore conta l'ordine dei mix, non la loro somma: resta
     * efficace anche dopo molti mix ravvicinati, quando la presenza
     * cumulata è alta per tutti. Il secondo, leggero, livella nel tempo.
     */
    const ROTATION_COOLDOWN = [0.1, 0.35, 0.7];
    const ROTATION_PENALTY  = 0.3;

    /** @var PDO */
    private $db;

    public function __construct()
    {
        $this->db = Database::getInstance();
    }

    // ----------------------------------------------------------
    // Criteri
    // ----------------------------------------------------------

    /**
     * Normalizza i criteri ricevuti dalla request.
     *
     * Parametri accettati:
     *   g      id generi, "1,5,9" oppure array
     *   from   anno iniziale
     *   to     anno finale
     *   n      numero tracce
     *   order  random | chrono
     *   p      balanced | discover (assente = balanced)
     *   seed   esadecimale 4-12 caratteri (se assente viene creato)
     */
    public function normalizeCriteria(array $input, bool $withSeed = true): array
    {
        $rawGenres = $input['g'] ?? [];
        if (!is_array($rawGenres)) {
            $rawGenres = explode(',', (string)$rawGenres);
        }
        $genres = [];
        foreach ($rawGenres as $g) {
            $g = (int)$g;
            if ($g > 0 && !in_array($g, $genres, true)) {
                $genres[] = $g;
            }
            if (count($genres) >= self::MAX_GENRES) {
                break;
            }
        }
        sort($genres);

        $maxYear = (int)date('Y') + 1;
        $from = $this->yearOrNull($input['from'] ?? null, $maxYear);
        $to   = $this->yearOrNull($input['to'] ?? null, $maxYear);
        if ($from !== null && $to !== null && $from > $to) {
            $tmp  = $from;
            $from = $to;
            $to   = $tmp;
        }

        $n = (int)($input['n'] ?? self::DEFAULT_TRACKS);
        if ($n <= 0) {
            $n = self::DEFAULT_TRACKS;
        }
        $n = min($n, self::MAX_TRACKS);

        $order = (string)($input['order'] ?? 'random');
        if ($order !== 'chrono') {
            $order = 'random';
        }

        $priority = (string)($input['p'] ?? self::PRIORITY_BALANCED);
        if ($priority !== self::PRIORITY_DISCOVER) {
            $priority = self::PRIORITY_BALANCED;
        }

        $criteria = [
            'g'     => $genres,
            'from'  => $from,
            'to'    => $to,
            'n'     => $n,
            'order' => $order,
            'p'     => $priority,
        ];

        if ($withSeed) {
            $seed = strtolower(trim((string)($input['seed'] ?? '')));
            if (!preg_match('/^[0-9a-f]{4,12}$/', $seed)) {
                $seed = bin2hex(random_bytes(3));
            }
            $criteria['seed'] = $seed;
        }

        return $criteria;
    }

    private function yearOrNull($value, int $maxYear): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        $y = (int)$value;
        if ($y < self::YEAR_MIN || $y > $maxYear) {
            return null;
        }
        return $y;
    }

    /**
     * Nome leggibile del mix, usato come titolo e come nome proposto
     * per il salvataggio in playlist.
     */
    public function label(array $criteria): string
    {
        $parts = [];

        if (!empty($criteria['g'])) {
            $names = $this->genreNames($criteria['g']);
            if (!empty($names)) {
                $parts[] = implode(', ', $names);
            }
        }

        $years = $this->yearsLabel($criteria['from'] ?? null, $criteria['to'] ?? null);
        if ($years !== '') {
            $parts[] = $years;
        }

        if (empty($parts)) {
            $parts[] = 'Tutto l\'archivio';
        }

        if (($criteria['p'] ?? self::PRIORITY_BALANCED) === self::PRIORITY_DISCOVER) {
            $parts[] = 'da scoprire';
        }

        return implode(' · ', $parts);
    }

    private function yearsLabel(?int $from, ?int $to): string
    {
        if ($from === null && $to === null) {
            return '';
        }
        if ($from !== null && $to !== null) {
            if ($from === $to) {
                return (string)$from;
            }
            // Decennio esatto: "anni '90", "anni 2000"
            if ($from % 10 === 0 && $to === $from + 9) {
                return $from >= 2000 ? 'anni ' . $from : "anni '" . substr((string)$from, 2);
            }
            return $from . '–' . $to;
        }
        if ($from !== null) {
            return 'dal ' . $from;
        }
        return 'fino al ' . $to;
    }

    // ----------------------------------------------------------
    // Dati per i filtri
    // ----------------------------------------------------------

    /**
     * Generi con almeno una traccia ascoltabile, con il relativo conteggio.
     */
    public function availableGenres(): array
    {
        $sql = "
            SELECT g.id, g.name, COUNT(DISTINCT t.id) AS tracks
            FROM genres g
            JOIN albums a       ON a.genre_id  = g.id
            JOIN tracks t       ON t.album_id  = a.id
            JOIN audio_files af ON af.track_id = t.id
            WHERE (t.duration_sec IS NULL OR t.duration_sec >= :min_dur)
            GROUP BY g.id, g.name
            ORDER BY g.name ASC
        ";
        $stmt = $this->db->prepare($sql);
        $stmt->execute([':min_dur' => self::MIN_DURATION_SEC]);

        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[] = [
                'id'     => (int)$row['id'],
                'name'   => (string)$row['name'],
                'tracks' => (int)$row['tracks'],
            ];
        }
        return $out;
    }

    /**
     * Decenni con almeno una traccia ascoltabile (per i chip rapidi).
     */
    public function availableDecades(): array
    {
        $sql = "
            SELECT FLOOR(a.year / 10) * 10 AS decade, COUNT(DISTINCT t.id) AS tracks
            FROM albums a
            JOIN tracks t       ON t.album_id  = a.id
            JOIN audio_files af ON af.track_id = t.id
            WHERE a.year IS NOT NULL
              AND (t.duration_sec IS NULL OR t.duration_sec >= :min_dur)
            GROUP BY decade
            ORDER BY decade ASC
        ";
        $stmt = $this->db->prepare($sql);
        $stmt->execute([':min_dur' => self::MIN_DURATION_SEC]);

        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $decade = (int)$row['decade'];
            if ($decade < self::YEAR_MIN) {
                continue;
            }
            $out[] = [
                'decade' => $decade,
                'label'  => $decade >= 2000 ? (string)$decade : "'" . substr((string)$decade, 2),
                'tracks' => (int)$row['tracks'],
            ];
        }
        return $out;
    }

    // ----------------------------------------------------------
    // Conteggi
    // ----------------------------------------------------------

    /**
     * playable: tracce che possono entrare nel mix (audio associato,
     *           durata ammessa). Non verifica l'esistenza dei file.
     * catalog:  tracce a catalogo che rispettano genere e anni, con o
     *           senza audio.
     * unplayed: tracce ascoltabili mai ascoltate (nessuna riga in
     *           track_plays); null se la tabella non esiste ancora.
     */
    public function count(array $criteria): array
    {
        $params = [];
        $where  = $this->filterWhere($criteria, $params);

        $sqlPlayable = "
            SELECT COUNT(*)
            FROM tracks t
            JOIN albums a ON a.id = t.album_id
            JOIN (
                SELECT DISTINCT track_id FROM audio_files WHERE track_id IS NOT NULL
            ) af ON af.track_id = t.id
            WHERE {$where}
              AND (t.duration_sec IS NULL OR t.duration_sec >= :min_dur)
        ";
        $stmt = $this->db->prepare($sqlPlayable);
        $stmt->execute($params + [':min_dur' => self::MIN_DURATION_SEC]);
        $playable = (int)$stmt->fetchColumn();

        $sqlCatalog = "
            SELECT COUNT(*)
            FROM tracks t
            JOIN albums a ON a.id = t.album_id
            WHERE {$where}
        ";
        $stmt = $this->db->prepare($sqlCatalog);
        $stmt->execute($params);
        $catalog = (int)$stmt->fetchColumn();

        $unplayed = null;
        try {
            $sqlUnplayed = "
                SELECT COUNT(*)
                FROM tracks t
                JOIN albums a ON a.id = t.album_id
                JOIN (
                    SELECT DISTINCT track_id FROM audio_files WHERE track_id IS NOT NULL
                ) af ON af.track_id = t.id
                LEFT JOIN (
                    SELECT DISTINCT track_id FROM track_plays
                ) tp ON tp.track_id = t.id
                WHERE {$where}
                  AND (t.duration_sec IS NULL OR t.duration_sec >= :min_dur)
                  AND tp.track_id IS NULL
            ";
            $stmt = $this->db->prepare($sqlUnplayed);
            $stmt->execute($params + [':min_dur' => self::MIN_DURATION_SEC]);
            $unplayed = (int)$stmt->fetchColumn();
        } catch (PDOException $e) {
            // Installazione senza track_plays: il conteggio resta assente.
            if (!$this->isMissingTable($e)) {
                error_log('[instant-mix] unplayed: ' . $e->getMessage());
            }
        }

        return [
            'playable' => $playable,
            'catalog'  => $catalog,
            'unplayed' => $unplayed,
        ];
    }

    // ----------------------------------------------------------
    // Generazione
    // ----------------------------------------------------------

    public function generate(array $criteria): array
    {
        $n = (int)$criteria['n'];

        $candidates = $this->fetchCandidates($criteria);
        $counts     = $this->count($criteria);

        $discover = ($criteria['p'] ?? self::PRIORITY_BALANCED) === self::PRIORITY_DISCOVER;
        $plays    = $this->fetchPlayStats();
        $memory   = $this->fetchMixMemory();
        $artistLoad = $this->fetchArtistLoad();
        $presence   = $this->fetchArtistPresence();

        mt_srand((int)hexdec(substr((string)$criteria['seed'], 0, 7)));

        $rotation  = $this->rotationPlan($candidates, $n, $presence, $this->fetchRecentMixArtists());
        $ordered   = $this->weightedOrder($candidates, $plays, $memory, $artistLoad, $discover, $rotation['chosen']);
        $selection = $this->selectWithVariety($ordered, $n, $discover, $rotation);
        $picked    = $selection['picked'];

        // Priorità discover: quanti brani già ascoltati sono serviti a
        // completare il mix perché i mai ascoltati non bastavano.
        $fallback = 0;
        if ($discover) {
            foreach ($picked as $p) {
                if (isset($plays[$p['track_id']])) {
                    $fallback++;
                }
            }
        }

        if ($criteria['order'] === 'chrono') {
            usort($picked, function (array $a, array $b): int {
                $ya = $a['year'] === null ? 9999 : (int)$a['year'];
                $yb = $b['year'] === null ? 9999 : (int)$b['year'];
                if ($ya !== $yb) {
                    return $ya <=> $yb;
                }
                if ($a['album_id'] !== $b['album_id']) {
                    return $a['album_id'] <=> $b['album_id'];
                }
                return $a['position'] <=> $b['position'];
            });
        } else {
            $this->shuffle($picked);
            // Con la rotazione ogni artista ha due o tre brani: si
            // distanziano di più (metà degli artisti del mix, da 3 a 10).
            $gap = 3;
            if ($rotation['chosen'] !== null) {
                $gap = min(10, max(3, intdiv($rotation['artists'], 2)));
            }
            $picked = $this->spaceArtists($picked, $gap);
        }

        $tracks = $this->buildTracks($picked);
        $this->logMix($tracks);

        $artists  = [];
        $albums   = [];
        $duration = 0;
        foreach ($tracks as $t) {
            $artists[$t['artist_id']] = true;
            $albums[$t['albumId']]    = true;
            $duration += (int)($t['duration'] ?? 0);
        }

        $stats = [
            'requested'    => $n,
            'selected'     => count($tracks),
            'artists'      => count($artists),
            'albums'       => count($albums),
            'duration_sec' => $duration,
            'playable'     => $counts['playable'],
            'catalog'      => $counts['catalog'],
            'relaxed'      => $selection['relaxed'],
            'missing'      => $selection['missing'],
            'unplayed'     => $counts['unplayed'],
            'discover_fallback' => $fallback,
            'rotation_artists'  => $rotation['chosen'] !== null ? $rotation['artists'] : null,
        ];

        return [
            'criteria'     => $criteria,
            'label'        => $this->label($criteria),
            'tracks'       => $tracks,
            'stats'        => $stats,
            'alternatives' => count($tracks) < $n ? $this->alternatives($criteria, $counts['playable']) : [],
        ];
    }

    /**
     * Candidati con un solo file audio per traccia (il più vecchio):
     * un eventuale doppione in audio_files non duplica la traccia.
     */
    private function fetchCandidates(array $criteria): array
    {
        $params = [];
        $where  = $this->filterWhere($criteria, $params);

        $sql = "
            SELECT
                t.id           AS track_id,
                t.album_id,
                t.position,
                t.duration_sec,
                a.artist_id,
                a.year,
                af.filename,
                af.storage_type,
                af.source_path
            FROM tracks t
            JOIN albums a ON a.id = t.album_id
            JOIN (
                SELECT track_id, MIN(id) AS af_id
                FROM audio_files
                WHERE track_id IS NOT NULL
                GROUP BY track_id
            ) pick ON pick.track_id = t.id
            JOIN audio_files af ON af.id = pick.af_id
            WHERE {$where}
              AND (t.duration_sec IS NULL OR t.duration_sec >= :min_dur)
            ORDER BY t.id ASC
        ";
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params + [':min_dur' => self::MIN_DURATION_SEC]);

        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[] = [
                'track_id'     => (int)$row['track_id'],
                'album_id'     => (int)$row['album_id'],
                'artist_id'    => (int)$row['artist_id'],
                'position'     => (int)$row['position'],
                'year'         => $row['year'] !== null ? (int)$row['year'] : null,
                'duration'     => $row['duration_sec'] !== null ? (int)$row['duration_sec'] : null,
                'filename'     => (string)$row['filename'],
                'storage_type' => (string)$row['storage_type'],
                'source_path'  => $row['source_path'],
            ];
        }
        return $out;
    }

    /**
     * Condizione WHERE condivisa da conteggi e candidati.
     * Ogni valore ha un parametro nominato distinto (emulate prepares off).
     */
    private function filterWhere(array $criteria, array &$params): string
    {
        $conds = ['1 = 1'];

        if (!empty($criteria['g'])) {
            $names = [];
            foreach (array_values($criteria['g']) as $i => $gid) {
                $key = ':genre_' . $i;
                $names[] = $key;
                $params[$key] = (int)$gid;
            }
            $conds[] = 'a.genre_id IN (' . implode(', ', $names) . ')';
        }

        if (($criteria['from'] ?? null) !== null) {
            $conds[] = 'a.year >= :year_from';
            $params[':year_from'] = (int)$criteria['from'];
        }
        if (($criteria['to'] ?? null) !== null) {
            $conds[] = 'a.year <= :year_to';
            $params[':year_to'] = (int)$criteria['to'];
        }

        return implode(' AND ', $conds);
    }

    // ----------------------------------------------------------
    // Segnali di ascolto e memoria dei mix
    // ----------------------------------------------------------

    /**
     * Ascolti per traccia: numero e secondi trascorsi dall'ultimo.
     * L'età è calcolata da MySQL (TIMESTAMPDIFF con NOW()), così non
     * dipende dal fuso orario di PHP.
     *
     * @return array<int, array{count:int, age:int}>
     */
    private function fetchPlayStats(): array
    {
        try {
            $rows = $this->db->query("
                SELECT track_id,
                       COUNT(*) AS c,
                       TIMESTAMPDIFF(SECOND, MAX(played_at), NOW()) AS age
                FROM track_plays
                GROUP BY track_id
            ")->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            // Senza ascolti il mix funziona lo stesso: tutti i brani
            // risultano mai ascoltati.
            if (!$this->isMissingTable($e)) {
                error_log('[instant-mix] track_plays: ' . $e->getMessage());
            }
            return [];
        }

        $out = [];
        foreach ($rows as $r) {
            $out[(int)$r['track_id']] = [
                'count' => (int)$r['c'],
                'age'   => max(0, (int)$r['age']),
            ];
        }
        return $out;
    }

    /**
     * Brani proposti dai mix degli ultimi MIX_MEMORY_DAYS giorni, con i
     * secondi trascorsi dalla proposta più recente.
     *
     * @return array<int, int>
     */
    private function fetchMixMemory(): array
    {
        try {
            $stmt = $this->db->prepare("
                SELECT track_id,
                       TIMESTAMPDIFF(SECOND, MAX(mixed_at), NOW()) AS age
                FROM instant_mix_tracks
                WHERE mixed_at >= NOW() - INTERVAL :days DAY
                GROUP BY track_id
            ");
            $stmt->bindValue(':days', self::MIX_MEMORY_DAYS, PDO::PARAM_INT);
            $stmt->execute();
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            if (!$this->isMissingTable($e)) {
                error_log('[instant-mix] instant_mix_tracks: ' . $e->getMessage());
            }
            return [];
        }

        $out = [];
        foreach ($rows as $r) {
            $out[(int)$r['track_id']] = max(0, (int)$r['age']);
        }
        return $out;
    }

    /**
     * Presenza recente di ogni artista nei mix: somma dei suoi brani
     * proposti negli ultimi MIX_MEMORY_DAYS giorni, ognuno pesato da 1
     * (appena proposto) a 0 (a fine finestra). Un artista con 16 brani
     * proposti oggi vale circa 16; uno con un brano di sei giorni fa
     * vale circa 0,14.
     *
     * @return array<int, float>
     */
    private function fetchArtistLoad(): array
    {
        try {
            $stmt = $this->db->prepare("
                SELECT a.artist_id,
                       SUM(GREATEST(0, 1 - TIMESTAMPDIFF(SECOND, m.mixed_at, NOW()) / :window_sec)) AS load_value
                FROM instant_mix_tracks m
                JOIN tracks t ON t.id = m.track_id
                JOIN albums a ON a.id = t.album_id
                WHERE m.mixed_at >= NOW() - INTERVAL :days DAY
                GROUP BY a.artist_id
            ");
            $stmt->bindValue(':window_sec', self::MIX_MEMORY_DAYS * 86400, PDO::PARAM_INT);
            $stmt->bindValue(':days', self::MIX_MEMORY_DAYS, PDO::PARAM_INT);
            $stmt->execute();
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            if (!$this->isMissingTable($e)) {
                error_log('[instant-mix] artist load: ' . $e->getMessage());
            }
            return [];
        }

        $out = [];
        foreach ($rows as $r) {
            $out[(int)$r['artist_id']] = max(0.0, (float)$r['load_value']);
        }
        return $out;
    }

    /**
     * Presenza recente di ogni artista nei mix: numero di mix degli ultimi
     * MIX_MEMORY_DAYS giorni che lo contenevano, ognuno pesato da 1 (mix
     * appena generato) a 0 (fine finestra). I brani di uno stesso mix
     * hanno lo stesso mixed_at (un solo INSERT), quindi la coppia
     * (mixed_at, artista) identifica la presenza in un mix.
     *
     * @return array<int, float>
     */
    private function fetchArtistPresence(): array
    {
        try {
            $stmt = $this->db->prepare("
                SELECT x.artist_id,
                       SUM(GREATEST(0, 1 - TIMESTAMPDIFF(SECOND, x.mixed_at, NOW()) / :window_sec)) AS presence
                FROM (
                    SELECT DISTINCT m.mixed_at, a.artist_id
                    FROM instant_mix_tracks m
                    JOIN tracks t ON t.id = m.track_id
                    JOIN albums a ON a.id = t.album_id
                    WHERE m.mixed_at >= NOW() - INTERVAL :days DAY
                ) x
                GROUP BY x.artist_id
            ");
            $stmt->bindValue(':window_sec', self::MIX_MEMORY_DAYS * 86400, PDO::PARAM_INT);
            $stmt->bindValue(':days', self::MIX_MEMORY_DAYS, PDO::PARAM_INT);
            $stmt->execute();
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            if (!$this->isMissingTable($e)) {
                error_log('[instant-mix] artist presence: ' . $e->getMessage());
            }
            return [];
        }

        $out = [];
        foreach ($rows as $r) {
            $out[(int)$r['artist_id']] = max(0.0, (float)$r['presence']);
        }
        return $out;
    }

    /**
     * Artisti degli ultimi mix: artista => quanti mix fa è comparso
     * l'ultima volta (0 = nel mix più recente), per i mix degli ultimi
     * MIX_MEMORY_DAYS giorni, fino a count(ROTATION_COOLDOWN) mix.
     *
     * @return array<int, int>
     */
    private function fetchRecentMixArtists(): array
    {
        $limit = count(self::ROTATION_COOLDOWN);
        try {
            $stmt = $this->db->prepare("
                SELECT x.mixed_at, a.artist_id
                FROM (
                    SELECT DISTINCT mixed_at
                    FROM instant_mix_tracks
                    WHERE mixed_at >= NOW() - INTERVAL :days DAY
                    ORDER BY mixed_at DESC
                    LIMIT {$limit}
                ) x
                JOIN instant_mix_tracks m ON m.mixed_at = x.mixed_at
                JOIN tracks t ON t.id = m.track_id
                JOIN albums a ON a.id = t.album_id
                GROUP BY x.mixed_at, a.artist_id
                ORDER BY x.mixed_at DESC
            ");
            $stmt->bindValue(':days', self::MIX_MEMORY_DAYS, PDO::PARAM_INT);
            $stmt->execute();
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            if (!$this->isMissingTable($e)) {
                error_log('[instant-mix] recent mix artists: ' . $e->getMessage());
            }
            return [];
        }

        $mixIndex = [];
        $out = [];
        foreach ($rows as $r) {
            $mx = (string)$r['mixed_at'];
            if (!isset($mixIndex[$mx])) {
                $mixIndex[$mx] = count($mixIndex);
            }
            $aid = (int)$r['artist_id'];
            if (!isset($out[$aid])) {
                $out[$aid] = $mixIndex[$mx];
            }
        }
        return $out;
    }

    /**
     * Rotazione degli artisti.
     *
     * Con P artisti nel bacino e n brani richiesti il mix usa
     * A = max(ceil(n/3), min(n, floor(P/2))) artisti. Se A copre tutto il
     * bacino la rotazione non serve e il mix resta com'era (chosen null):
     * succede quando gli artisti sono molti rispetto ai brani, come con
     * tutto l'archivio.
     *
     * Gli A artisti si estraggono senza reinserimento con il peso
     * descritto in ROTATION_COOLDOWN / ROTATION_PENALTY.
     *
     * @param array<int, float> $presence presenza nei mix recenti
     * @param array<int, int>   $recent   quanti mix fa è comparso l'artista
     * @return array{chosen: array<int, bool>|null, artists: int, pool: int}
     */
    private function rotationPlan(array $candidates, int $n, array $presence, array $recent = []): array
    {
        $size = [];
        foreach ($candidates as $c) {
            $size[$c['artist_id']] = ($size[$c['artist_id']] ?? 0) + 1;
        }
        $pool = count($size);

        $target = max((int)ceil($n / 3), min($n, intdiv($pool, 2)));
        if ($pool === 0 || $target >= $pool) {
            return ['chosen' => null, 'artists' => $pool, 'pool' => $pool];
        }

        $max = mt_getrandmax();
        $keys = [];
        foreach ($size as $aid => $count) {
            $w = sqrt($count) / (1 + self::ROTATION_PENALTY * ($presence[$aid] ?? 0.0));
            if (isset($recent[$aid]) && isset(self::ROTATION_COOLDOWN[$recent[$aid]])) {
                $w *= self::ROTATION_COOLDOWN[$recent[$aid]];
            }
            $u = mt_rand(1, $max) / $max;
            $keys[$aid] = log($u) / $w;
        }
        arsort($keys);

        $chosen = [];
        foreach (array_slice(array_keys($keys), 0, $target) as $aid) {
            $chosen[(int)$aid] = true;
        }

        return ['chosen' => $chosen, 'artists' => $target, 'pool' => $pool];
    }

    /**
     * Registra i brani del mix appena generato e cancella lo storico più
     * vecchio di MIX_LOG_RETENTION_DAYS. Un errore qui non blocca il mix.
     */
    private function logMix(array $tracks): void
    {
        if (empty($tracks)) {
            return;
        }

        $marks  = [];
        $params = [];
        foreach ($tracks as $t) {
            $marks[]  = '(?)';
            $params[] = (int)$t['id'];
        }

        try {
            $stmt = $this->db->prepare(
                'INSERT INTO instant_mix_tracks (track_id) VALUES ' . implode(', ', $marks)
            );
            $stmt->execute($params);

            $prune = $this->db->prepare(
                'DELETE FROM instant_mix_tracks WHERE mixed_at < NOW() - INTERVAL :days DAY'
            );
            $prune->bindValue(':days', self::MIX_LOG_RETENTION_DAYS, PDO::PARAM_INT);
            $prune->execute();
        } catch (PDOException $e) {
            if (!$this->isMissingTable($e)) {
                error_log('[instant-mix] log: ' . $e->getMessage());
            }
        }
    }

    /** Errore MySQL 1146: tabella inesistente (installazione non migrata). */
    private function isMissingTable(PDOException $e): bool
    {
        return (int)($e->errorInfo[1] ?? 0) === 1146;
    }

    // ----------------------------------------------------------
    // Selezione
    // ----------------------------------------------------------

    /**
     * Peso di una traccia, tra 0 (escluso) e 1.
     *
     * - ascolti: 1 / sqrt(1 + ascolti); un brano ascoltato 3 volte vale
     *   la metà di uno mai ascoltato;
     * - ascolto recente: fattore che sale in modo lineare da
     *   RECENT_PLAY_FLOOR (appena ascoltato) a 1 dopo RECENT_PLAY_DAYS;
     * - proposta recente in un mix: fattore che sale da MIX_MEMORY_FLOOR
     *   a 1 dopo MIX_MEMORY_DAYS;
     * - presenza recente dell'artista nei mix: 1 / (1 + presenza).
     *   Lineare e non con la radice: in un genere dove un artista ha il
     *   16% delle tracce, con la radice comparirebbe ancora quasi in ogni
     *   mix. Quando l'artista non viene proposto la presenza cala da sola
     *   e il peso risale: nessuno sparisce.
     */
    private function weightFor(?array $play, ?int $mixAge, float $artistLoad = 0.0): float
    {
        $w = 1.0;

        if ($play !== null) {
            $w /= sqrt(1 + $play['count']);
            $w *= $this->decay($play['age'], self::RECENT_PLAY_DAYS, self::RECENT_PLAY_FLOOR);
        }

        if ($mixAge !== null) {
            $w *= $this->decay($mixAge, self::MIX_MEMORY_DAYS, self::MIX_MEMORY_FLOOR);
        }

        if ($artistLoad > 0) {
            $w /= 1 + $artistLoad;
        }

        return $w;
    }

    private function decay(int $ageSec, int $days, float $floor): float
    {
        $window = $days * 86400;
        if ($ageSec >= $window) {
            return 1.0;
        }
        return $floor + (1.0 - $floor) * ($ageSec / $window);
    }

    /**
     * Il peso di ogni brano è diviso per la radice del numero di brani
     * del suo artista nel bacino corrente: il peso complessivo di un
     * artista cresce con la radice della sua presenza, non in proporzione.
     *
     * Ordine casuale pesato (Efraimidis-Spirakis): a ogni traccia una
     * chiave log(u) / peso con u uniforme in (0, 1]; le chiavi più alte
     * vengono prima. Scorrere l'elenco in quest'ordine equivale a estrarre
     * senza reinserimento con probabilità proporzionale al peso.
     *
     * Gruppi, ciascuno ordinato per peso:
     *   0 artisti scelti dalla rotazione (o tutti, senza rotazione),
     *     brani mai ascoltati o priorità balanced;
     *   1 come 0 ma brani già ascoltati, con priorità discover;
     *   2 e 3 come 0 e 1 per gli artisti non scelti (riserva).
     */
    private function weightedOrder(array $candidates, array $plays, array $memory, array $artistLoad, bool $discover, ?array $chosen = null): array
    {
        $max = mt_getrandmax();
        $keyed = [];

        // Brani di ogni artista nel bacino (dopo i filtri del mix)
        $artistSize = [];
        foreach ($candidates as $c) {
            $artistSize[$c['artist_id']] = ($artistSize[$c['artist_id']] ?? 0) + 1;
        }

        foreach ($candidates as $c) {
            $tid  = $c['track_id'];
            $play = $plays[$tid] ?? null;
            $w    = $this->weightFor($play, $memory[$tid] ?? null, $artistLoad[$c['artist_id']] ?? 0.0);
            $w   /= sqrt($artistSize[$c['artist_id']]);
            $u    = mt_rand(1, $max) / $max;

            $c['_group'] = (($chosen !== null && !isset($chosen[$c['artist_id']])) ? 2 : 0)
                + (($discover && $play !== null) ? 1 : 0);
            $c['_key']  = log($u) / $w;
            $keyed[] = $c;
        }

        usort($keyed, function (array $a, array $b): int {
            if ($a['_group'] !== $b['_group']) {
                return $a['_group'] <=> $b['_group'];
            }
            return $b['_key'] <=> $a['_key'];
        });

        return $keyed;
    }

    /**
     * Scorre le tracce nell'ordine pesato rispettando i limiti di varietà,
     * in passaggi successivi sempre meno restrittivi. Ogni passaggio è
     * [brani per album, brani per artista, gruppo massimo, livello di
     * allentamento segnalato all'utente].
     *
     * Senza rotazione (base = max(2, ceil(n/10))):
     *   1 per album e base per artista; 2 per album e 2*base; nessun limite.
     * Discover: gli stessi primi due passaggi prima solo sui brani mai
     *   ascoltati (gruppo 0), poi su tutti.
     * Rotazione (per = ceil(n / artisti scelti)): prima solo gli artisti
     *   scelti, con al massimo "per" brani ciascuno (1 e poi 2 per album;
     *   con discover prima i mai ascoltati); poi, se il mix non è pieno,
     *   i passaggi normali su tutto il bacino come riserva.
     *
     * Il file di ogni traccia scelta viene verificato subito; se manca,
     * la traccia viene scartata e si passa alla successiva.
     */
    private function selectWithVariety(array $ordered, int $n, bool $discover = false, ?array $rotation = null): array
    {
        $picked   = [];
        $taken    = [];
        $byArtist = [];
        $byAlbum  = [];
        $longUsed = 0;
        $missing  = 0;
        $relaxed  = 0;
        $base     = max(2, (int)ceil($n / 10));
        $inf      = PHP_INT_MAX;

        $all = [
            [1, $base, 3, 0],
            [2, $base * 2, 3, 1],
            [$inf, $inf, 3, 2],
        ];

        if ($rotation !== null && $rotation['chosen'] !== null) {
            $per = max(1, (int)ceil($n / max(1, $rotation['artists'])));
            $passes = [];
            foreach ($discover ? [0, 1] : [0] as $g) {
                $passes[] = [1, $per, $g, 0];
                $passes[] = [2, $per, $g, 0];
            }
            $passes = array_merge($passes, $all);
        } elseif ($discover) {
            $passes = array_merge([[1, $base, 0, 0], [2, $base * 2, 0, 1]], $all);
        } else {
            $passes = $all;
        }

        foreach ($passes as $pass) {
            if (count($picked) >= $n) {
                break;
            }
            list($perAlbum, $perArtist, $maxGroup, $relaxLevel) = $pass;
            $added = 0;

            // Un solo giro per passaggio basta: nello stesso passaggio i
            // contatori crescono soltanto, quindi una traccia esclusa da un
            // limite non diventa ammissibile più avanti.
            foreach ($ordered as $i => $t) {
                if (count($picked) >= $n) {
                    break;
                }
                if (isset($taken[$i])) {
                    continue;
                }
                if ($t['_group'] > $maxGroup) {
                    continue;
                }
                if (($byArtist[$t['artist_id']] ?? 0) >= $perArtist) {
                    continue;
                }
                if (($byAlbum[$t['album_id']] ?? 0) >= $perAlbum) {
                    continue;
                }
                $isLong = $t['duration'] !== null && $t['duration'] > self::LONG_TRACK_SEC;
                if ($isLong && $longUsed >= self::MAX_LONG_TRACKS) {
                    continue;
                }

                // Tolta dal pool in ogni caso: scelta oppure non raggiungibile
                $taken[$i] = true;

                if (MediaPathResolver::resolveAudioFile($t) === null) {
                    $missing++;
                    continue;
                }

                unset($t['_group'], $t['_key']);
                $picked[] = $t;
                $byArtist[$t['artist_id']] = ($byArtist[$t['artist_id']] ?? 0) + 1;
                $byAlbum[$t['album_id']]   = ($byAlbum[$t['album_id']] ?? 0) + 1;
                if ($isLong) {
                    $longUsed++;
                }
                $added++;
            }

            if ($relaxLevel > 0 && $added > 0) {
                $relaxed = max($relaxed, $relaxLevel);
            }
        }

        return [
            'picked'  => $picked,
            'relaxed' => $relaxed,
            'missing' => $missing,
        ];
    }

    /**
     * Distanzia i brani dello stesso artista: a ogni posizione si sceglie
     * tra le tracce i cui artisti non compaiono nelle ultime ($gap - 1)
     * posizioni, preferendo l'artista con più brani ancora da piazzare
     * (così i suoi brani non restano tutti per la fine, dove finirebbero
     * vicini); a parità vale l'ordine casuale ricevuto. Se nessuna traccia
     * è ammissibile si prende quella dell'artista usato più indietro.
     */
    private function spaceArtists(array $tracks, int $gap): array
    {
        $tracks    = array_values($tracks);
        $out       = [];
        $remaining = [];
        foreach ($tracks as $t) {
            $remaining[$t['artist_id']] = ($remaining[$t['artist_id']] ?? 0) + 1;
        }
        $lastPos = [];

        while (!empty($tracks)) {
            $pos       = count($out);
            $chosenKey = null;
            $bestLeft  = -1;
            $fallbackKey  = null;
            $fallbackLast = PHP_INT_MAX;

            foreach ($tracks as $k => $t) {
                $aid  = $t['artist_id'];
                $last = $lastPos[$aid] ?? null;
                if ($last === null || $pos - $last >= $gap) {
                    if ($remaining[$aid] > $bestLeft) {
                        $bestLeft  = $remaining[$aid];
                        $chosenKey = $k;
                    }
                } elseif ($last < $fallbackLast) {
                    $fallbackLast = $last;
                    $fallbackKey  = $k;
                }
            }
            if ($chosenKey === null) {
                $chosenKey = $fallbackKey !== null ? $fallbackKey : array_key_first($tracks);
            }

            $t = $tracks[$chosenKey];
            unset($tracks[$chosenKey]);
            $out[] = $t;
            $lastPos[$t['artist_id']] = $pos;
            $remaining[$t['artist_id']]--;
        }

        return $out;
    }

    /**
     * Fisher-Yates con mt_rand: deterministico dato il seed.
     */
    private function shuffle(array &$items): void
    {
        $items = array_values($items);
        for ($i = count($items) - 1; $i > 0; $i--) {
            $j = mt_rand(0, $i);
            if ($j !== $i) {
                $tmp = $items[$i];
                $items[$i] = $items[$j];
                $items[$j] = $tmp;
            }
        }
    }

    /**
     * Arricchisce le tracce scelte con titolo, artista, album e cover,
     * nel formato che Player.load() accetta (come playlists/api-tracks).
     */
    private function buildTracks(array $picked): array
    {
        if (empty($picked)) {
            return [];
        }

        $names  = [];
        $params = [];
        foreach (array_values($picked) as $i => $p) {
            $key = ':t_' . $i;
            $names[] = $key;
            $params[$key] = $p['track_id'];
        }

        $sql = "
            SELECT
                t.id, t.title, t.position, t.duration_sec, t.youtube_id,
                a.id AS album_id, a.title AS album_title, a.year,
                a.cover_local, a.cover_url,
                ar.id AS artist_id, ar.name AS artist_name
            FROM tracks t
            JOIN albums a   ON a.id  = t.album_id
            JOIN artists ar ON ar.id = a.artist_id
            WHERE t.id IN (" . implode(', ', $names) . ")
        ";
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);

        $info = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $info[(int)$row['id']] = $row;
        }

        $out = [];
        $pos = 0;
        foreach ($picked as $p) {
            $row = $info[$p['track_id']] ?? null;
            if ($row === null) {
                continue;
            }
            $pos++;
            $out[] = [
                'id'         => (int)$row['id'],
                'title'      => (string)$row['title'],
                // Posizione nel mix, come nelle playlist (il player la
                // mostra davanti al titolo)
                'position'   => $pos,
                'src'        => MediaPathResolver::getStreamUrl($p['filename']),
                'cover'      => $this->coverSrc($row['cover_local'], $row['cover_url']),
                'artist'     => (string)$row['artist_name'],
                'artist_id'  => (int)$row['artist_id'],
                'albumId'    => (int)$row['album_id'],
                'album_id'   => (int)$row['album_id'],
                'album'      => (string)$row['album_title'],
                'year'       => $row['year'] !== null ? (int)$row['year'] : null,
                'duration'   => $row['duration_sec'] !== null ? (int)$row['duration_sec'] : null,
                'youtube_id' => $row['youtube_id'] ?: null,
            ];
        }

        return $out;
    }

    /**
     * Alternative concrete quando il mix resta sotto il numero richiesto.
     * Ogni proposta è applicabile con un clic e riporta quante tracce
     * ascoltabili darebbe. Si propone solo ciò che amplia il risultato.
     */
    private function alternatives(array $criteria, int $currentPlayable): array
    {
        $base = [
            'g'     => $criteria['g'],
            'from'  => $criteria['from'],
            'to'    => $criteria['to'],
            'n'     => $criteria['n'],
            'order' => $criteria['order'],
            'p'     => $criteria['p'] ?? self::PRIORITY_BALANCED,
        ];

        $proposals = [];
        $hasYears  = $criteria['from'] !== null || $criteria['to'] !== null;

        if ($hasYears) {
            $wide = $base;
            $maxYear = (int)date('Y') + 1;
            if ($wide['from'] !== null) {
                $wide['from'] = max(self::YEAR_MIN, $wide['from'] - 5);
            }
            if ($wide['to'] !== null) {
                $wide['to'] = min($maxYear, $wide['to'] + 5);
            }
            $proposals[] = $wide;
        }

        if (!empty($criteria['g']) && $hasYears) {
            $noGenre = $base;
            $noGenre['g'] = [];
            $proposals[] = $noGenre;

            $noYears = $base;
            $noYears['from'] = null;
            $noYears['to'] = null;
            $proposals[] = $noYears;
        }

        $out = [];
        foreach ($proposals as $p) {
            $c = $this->count($p);
            if ($c['playable'] <= $currentPlayable) {
                continue;
            }
            $out[] = [
                'label'    => $this->label($p),
                'playable' => $c['playable'],
                'criteria' => $p,
            ];
        }

        return $out;
    }

    // ----------------------------------------------------------
    // Utility
    // ----------------------------------------------------------

    private function genreNames(array $ids): array
    {
        if (empty($ids)) {
            return [];
        }
        $names  = [];
        $params = [];
        foreach (array_values($ids) as $i => $gid) {
            $key = ':gn_' . $i;
            $names[] = $key;
            $params[$key] = (int)$gid;
        }
        $stmt = $this->db->prepare(
            'SELECT name FROM genres WHERE id IN (' . implode(', ', $names) . ') ORDER BY name ASC'
        );
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    }

    /** Stessa priorità di PlaylistController::coverSrc(), con placeholder. */
    private function coverSrc(?string $local, ?string $url): string
    {
        if (!empty($local)) {
            return BASE_URL . '/public/uploads/' . $local;
        }
        if (!empty($url)) {
            return strpos($url, 'http') === 0 ? $url : BASE_URL . '/public/uploads/' . $url;
        }
        return BASE_URL . '/public/img/placeholder.png';
    }
}

