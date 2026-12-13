<?php

/**
 * MediaImportService
 *
 * Scansione stile Navidrome. Data una cartella di import, individua gli album,
 * legge i metadati dai tag (getID3, opzionale) con fallback sul nome cartella e
 * sul nome file, risolve il formato dalla cartella antenata, e scrive artista,
 * album, tracce e file audio riusando i modelli esistenti (Artist, Album,
 * Track) e la stessa convenzione di storage dell'upload manuale.
 *
 * Regola di raggruppamento: una cartella che contiene DIRETTAMENTE file audio
 * e' un album, a qualunque profondita' nell'albero. Le sottocartelle CD1/CD2/
 * Disc 2 confluiscono nell'album del genitore (multi-disco).
 *
 * Formato: si risale dalla cartella dell'album verso la root di import; la
 * prima cartella antenata il cui nome corrisponde a un formato della tabella
 * `formats` (con una mappa di alias) vince. Se nessun antenato e' un formato
 * riconosciuto, si applica 'Digital'.
 *
 * NON tocca il flusso di upload esistente: aggiunge solo un percorso di
 * inserimento. Gli album creati qui sono marcati needs_review = 1; quelli
 * inseriti a mano restano 0. review_note indica perche' un album e' incerto.
 *
 * Idempotenza: source_path identifica la posizione corrente del file visto nella
 * watched folder; i nuovi import vengono indicizzati sul posto
 * (storage_type=external), senza copia audio. source_mtime + filesize permettono
 * lo skip veloce. source_hash = SHA-1 resta un fingerprint diagnostico, NON una
 * chiave globale di unicita'. Se una traccia external si sposta e il vecchio path
 * scompare, il record viene riallineato sul nuovo path mantenendo lo stesso token.
 *
 * Dipendenze runtime gia' caricate dal bootstrap dell'app: Database,
 * MediaPathResolver, Artist, Album, Track e le costanti di config
 * (BASE_PATH, COVERS_PATH).
 *
 * getID3 e' opzionale: se non installata, lo scanner funziona in modalita'
 * degradata (metadati dedotti solo da nome cartella e nome file) e lo segnala.
 *
 * Posizionare in: app/services/MediaImportService.php
 */
class MediaImportService
{
    /** Estensioni audio riconosciute (case-insensitive). */
    private const AUDIO_EXT = ['mp3', 'flac'];

    /** Estensioni immagine per le cover di cartella (case-insensitive). */
    private const IMAGE_EXT = ['jpg', 'jpeg', 'png', 'webp'];

    /** @var PDO */
    private $db;

    /** Istanza getID3 oppure null se la libreria non e' installata. */
    private $id3 = null;

    /** @var array<string,int>|null cache: nome-formato-normalizzato => id */
    private $formatMap = null;

    /** @var array<int,string> cache: id formato => nome reale (per il report) */
    private $formatNames = [];

    /** @var array<string,?int> cache: nome-genere-minuscolo => id|null */
    private $genreCache = [];

    /** @var array<string,?int> cache: nome-etichetta-minuscolo => id|null */
    private $labelCache = [];

    /** @var AlbumImportFilesystemJournal|null journal attivo solo per import bound. */
    private $filesystemJournal = null;

    /**
     * Root host a cui gli external sono logicamente vincolati.
     * Cache per istanza: AlbumImportExecutor crea una nuova istanza per ogni
     * esecuzione; il worker ricrea il servizio dopo un cambio root.
     *
     * @var string|null null = non ancora letta
     */
    private $scannerBoundRoot = null;

    public function __construct()
    {
        $this->db  = Database::getInstance();
        $this->id3 = $this->loadGetID3();
    }

    // ==========================================================
    // API PUBBLICA
    // ==========================================================

    /**
     * Scansiona la cartella di import.
     *
     * @param string $importDir Cartella radice da cui scansionare.
     * @param bool   $dryRun    Se true non scrive nulla: rileva e riferisce soltanto.
     * @param int    $maxAlbums Limite di album per esecuzione (0 = nessun limite).
     * @return array Report strutturato (vedi struttura in coda al metodo).
     */
    public function scan(string $importDir, bool $dryRun = false, int $maxAlbums = 0, array $onlyAlbumKeys = []): array
    {
        @set_time_limit(0);

        $report = [
            'import_dir' => $importDir,
            'dry_run'    => $dryRun,
            'getid3'     => $this->id3 !== null,
            'albums'     => [],
            'totals'     => [
                'albums_found'    => 0,
                'albums_created'  => 0,
                'albums_existing' => 0,
                'audio_imported'  => 0,
                'audio_skipped'   => 0,
                'audio_deferred'  => 0,
                'errors'          => 0,
            ],
            'error' => null,
        ];

        $real = realpath($importDir);
        if ($real === false || !is_dir($real)) {
            $report['error'] = 'Cartella di import non trovata: ' . $importDir;
            return $report;
        }
        if (!is_readable($real)) {
            $report['error'] = 'Cartella di import non leggibile: ' . $real;
            return $report;
        }
        $importDir = rtrim(str_replace('\\', '/', $real), '/');

        $groups = $this->discoverAlbums($importDir);

        // Cartelle eliminate volontariamente dall'archivio: restano fisicamente
        // nella watched folder, ma non devono essere ricreate dallo scanner.
        $ignoredHashes = $this->ignoredAlbumPathHashes();
        if (!empty($ignoredHashes)) {
            $groups = array_filter($groups, function ($parts, $albumKey) use ($ignoredHashes) {
                $dbPath = $this->sourcePathForDb((string)$albumKey);
                return !isset($ignoredHashes[sha1($dbPath)]);
            }, ARRAY_FILTER_USE_BOTH);
        }

        // Il worker automatico puo' chiedere di elaborare solo album gia'
        // considerati stabili. Le chiamate esistenti non passano questo filtro
        // e continuano a scansionare l'intero albero come prima.
        if (!empty($onlyAlbumKeys)) {
            $wanted = [];
            foreach ($onlyAlbumKeys as $key) {
                $key = rtrim(str_replace('\\', '/', (string)$key), '/');
                if ($key !== '') {
                    $wanted[$key] = true;
                }
            }
            $groups = array_filter($groups, function ($parts, $key) use ($wanted) {
                return isset($wanted[rtrim(str_replace('\\', '/', (string)$key), '/')]);
            }, ARRAY_FILTER_USE_BOTH);
        }

        $report['totals']['albums_found'] = count($groups);

        $done = 0;
        foreach ($groups as $albumKey => $parts) {
            if ($maxAlbums > 0 && $done >= $maxAlbums) {
                break;
            }
            $done++;

            try {
                $entry = $this->processAlbum($importDir, (string)$albumKey, $parts, $dryRun);
            } catch (Throwable $e) {
                $entry = [
                    'artist'         => '',
                    'title'          => basename((string)$albumKey),
                    'year'           => null,
                    'format'         => '',
                    'status'         => 'error',
                    'tracks'         => 0,
                    'audio_imported' => 0,
                    'audio_skipped'  => 0,
                    'audio_deferred' => 0,
                    'deferred_sources' => [],
                    'cover'          => false,
                    'review_note'    => '',
                    'errors'         => ['Eccezione: ' . $e->getMessage()],
                ];
            }

            $report['albums'][] = $entry;

            if ($entry['status'] === 'created') {
                $report['totals']['albums_created']++;
            }
            if ($entry['status'] === 'exists') {
                $report['totals']['albums_existing']++;
            }
            $report['totals']['audio_imported'] += $entry['audio_imported'];
            $report['totals']['audio_skipped']  += $entry['audio_skipped'];
            $report['totals']['audio_deferred'] += $entry['audio_deferred'];
            $report['totals']['errors']         += count($entry['errors']);
        }

        return $report;
    }

    /**
     * Restituisce le directory-album individuate dallo stesso motore usato da
     * scan(). Mantiene la API legacy per i chiamanti che necessitano soltanto
     * delle chiavi.
     *
     * @return array<int,string>
     */
    public function discoverAlbumKeys(
        string $importDir,
        bool $strictFilesystem = false
    ): array {
        return array_keys(
            $this->discoverAlbumCandidates($importDir, $strictFilesystem)
        );
    }

    /**
     * Restituisce la discovery completa come:
     * albumKey => lista di [dir, disc].
     *
     * Il worker usa questa API per mantenere key e parts appartenenti alla
     * STESSA osservazione del filesystem. Non deve quindi ridiscoverire il
     * candidato con un secondo motore mentre il filesystem puo' cambiare.
     *
     * @return array<string,array<int,array{dir:string,disc:int}>>
     */
    public function discoverAlbumCandidates(
        string $importDir,
        bool $strictFilesystem = false
    ): array {
        $real = realpath($importDir);
        if ($real === false || !is_dir($real) || !is_readable($real)) {
            if ($strictFilesystem) {
                throw new RuntimeException(
                    'Discovery root missing or unreadable: ' . $importDir
                );
            }
            return [];
        }

        $root = rtrim(str_replace('\\', '/', $real), '/');
        return $this->discoverAlbums($root, $strictFilesystem);
    }


    /**
     * Discovery + candidate signatures from one coherent filesystem observation.
     *
     * This is an optimization-only API for the scanner worker:
     * - candidate grouping preserves discoverAlbumCandidates() semantics/order;
     * - signatures preserve candidateSnapshot()/albumSnapshot() semantics;
     * - configured excluded subtrees remain pruned from this traversal;
     * - when an excluded subtree could affect a historical recursive snapshot,
     *   that candidate is returned in signature_fallback so the worker can use
     *   the legacy candidateSnapshot() path for exact compatibility.
     *
     * No metadata/tag parsing and no import writes happen here.
     *
     * @return array{
     *   candidates:array<string,array<int,array{dir:string,disc:int}>>,
     *   signatures:array<string,?string>,
     *   signature_fallback:array<string,bool>
     * }
     */
    public function discoverAlbumCandidatesWithSignatures(
        string $importDir,
        bool $strictFilesystem = false
    ): array {
        $real = realpath($importDir);
        if ($real === false || !is_dir($real) || !is_readable($real)) {
            if ($strictFilesystem) {
                throw new RuntimeException(
                    'Discovery root missing or unreadable: ' . $importDir
                );
            }

            return [
                'candidates' => [],
                'signatures' => [],
                'signature_fallback' => [],
            ];
        }

        $root = rtrim(str_replace('\\', '/', $real), '/');

        if (!class_exists('MediaScanExclusionService')) {
            require_once __DIR__ . '/MediaScanExclusionService.php';
        }

        $exclusionService = new MediaScanExclusionService($this->db);
        $excludedRuntimeRoots = $exclusionService->runtimeExcludedRoots($root);

        if (
            MediaScanExclusionService::pathInAnySubtree(
                $root,
                $excludedRuntimeRoots
            )
        ) {
            return [
                'candidates' => [],
                'signatures' => [],
                'signature_fallback' => [],
            ];
        }

        $normalize = static function (string $path): string {
            return rtrim(str_replace('\\', '/', $path), '/');
        };

        $within = static function (string $path, string $base) use ($normalize): bool {
            $path = $normalize($path);
            $base = $normalize($base);

            if ($path === '' || $base === '') {
                return false;
            }

            return $path === $base
                || strpos($path, $base . '/') === 0;
        };

        $snapshotExt = array_values(
            array_unique(array_merge(self::AUDIO_EXT, self::IMAGE_EXT))
        );

        // allDirectories() exposes directories in discovery order when they are
        // first encountered, not when later popped from its LIFO stack.
        // Preserve that exact order so multidisc parts are not reordered.
        $directoryOrder = [$root];

        /** @var array<string,bool> */
        $directAudio = [];

        /**
         * Non-link files relevant to candidateSnapshot().
         *
         * @var array<int,array{path:string,size:?int,mtime:?int,ctime:?int}>
         */
        $snapshotFiles = [];

        /** @var array<string,bool> */
        $unreadableSnapshotDirs = [];

        /**
         * Excluded roots are deliberately NOT entered. If one lies inside a
         * candidate area historically traversed by candidateSnapshot(), that
         * candidate uses the legacy snapshot fallback.
         *
         * @var array<string,bool>
         */
        $skippedExcludedDirs = [];

        $stack = [
            [
                'dir' => $root,
                'discovery_visible' => true,
            ],
        ];

        while (!empty($stack)) {
            $item = array_pop($stack);

            $dir = $normalize((string)$item['dir']);
            $discoveryVisible = (bool)$item['discovery_visible'];

            $entries = @scandir($dir);
            if ($entries === false) {
                if ($strictFilesystem && $discoveryVisible) {
                    throw new RuntimeException(
                        'Discovery cannot read directory: ' . $dir
                    );
                }

                // Hidden/non-discovery descendants can still belong to the
                // historical recursive snapshot. Remember the failure so an
                // affected candidate gets the same empty signature.
                $unreadableSnapshotDirs[$dir] = true;
                continue;
            }

            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }

                $path = $dir . '/' . $entry;
                $hidden = $entry !== '' && $entry[0] === '.';
                $isLink = @is_link($path);

                if (!$isLink && @is_dir($path)) {
                    $child = $normalize($path);

                    if (
                        MediaScanExclusionService::pathInAnySubtree(
                            $child,
                            $excludedRuntimeRoots
                        )
                    ) {
                        $skippedExcludedDirs[$child] = true;
                        continue;
                    }

                    $childDiscoveryVisible =
                        $discoveryVisible && !$hidden;

                    if ($childDiscoveryVisible) {
                        $directoryOrder[] = $child;
                    }

                    // Hidden directories are not discovery candidates, but
                    // albumSnapshot()/candidateSnapshot() historically recurse
                    // through them. Traverse them snapshot-only.
                    $stack[] = [
                        'dir' => $child,
                        'discovery_visible' => $childDiscoveryVisible,
                    ];

                    continue;
                }

                // listByExt() uses is_file() and does not reject symlink files.
                // Preserve that for discovery candidate detection.
                if (!@is_file($path)) {
                    continue;
                }

                $name = basename($path);
                $ext = strtolower(
                    pathinfo($name, PATHINFO_EXTENSION)
                );

                if (
                    $discoveryVisible
                    && !$hidden
                    && in_array($ext, self::AUDIO_EXT, true)
                ) {
                    $directAudio[$dir] = true;
                }

                // Snapshot code rejects symlink files, hidden files and
                // extensions unrelated to scanner import/cover state.
                if (
                    $isLink
                    || $hidden
                    || !in_array($ext, $snapshotExt, true)
                ) {
                    continue;
                }

                $size = @filesize($path);
                $mtime = @filemtime($path);
                $ctime = @filectime($path);

                $snapshotFiles[] = [
                    'path' => str_replace('\\', '/', $path),
                    'size' => $size === false ? null : (int)$size,
                    'mtime' => $mtime === false ? null : (int)$mtime,
                    'ctime' => $ctime === false ? null : (int)$ctime,
                ];
            }
        }

        // Reproduce discoverAlbums() candidate order and grouping exactly.
        $groups = [];

        foreach ($directoryOrder as $dir) {
            if (!isset($directAudio[$dir])) {
                continue;
            }

            $disc = $this->discNumberFromName(basename($dir));

            if ($disc !== null && $dir !== $root) {
                $key = dirname($dir);
            } else {
                $key = $dir;
                $disc = ($disc === null) ? 1 : $disc;
            }

            if (
                $key === ''
                || strpos($key . '/', $root . '/') !== 0
            ) {
                $key = $dir;
                $disc = 1;
            }

            if (!isset($groups[$key])) {
                $groups[$key] = [];
            }

            $groups[$key][] = [
                'dir' => $dir,
                'disc' => ($disc === null ? 1 : $disc),
            ];
        }

        ksort($groups);

        $signatures = [];
        $signatureFallback = [];

        foreach ($groups as $albumKey => $parts) {
            $base = $normalize((string)$albumKey);

            if ($base === '' || empty($parts)) {
                $signatures[$albumKey] = '';
                continue;
            }

            $normalizedParts = [];
            $invalidParts = false;

            foreach ($parts as $part) {
                if (!is_array($part)) {
                    $invalidParts = true;
                    break;
                }

                $partDir = isset($part['dir'])
                    ? $normalize((string)$part['dir'])
                    : '';

                if ($partDir === '') {
                    $invalidParts = true;
                    break;
                }

                $normalizedParts[$partDir] = true;
            }

            if ($invalidParts || empty($normalizedParts)) {
                $signatures[$albumKey] = '';
                continue;
            }

            $standard =
                count($normalizedParts) === 1
                && isset($normalizedParts[$base]);

            // Do not read a configured excluded subtree merely to manufacture a
            // cache signature. Preserve exact historical behavior by requesting
            // the legacy snapshot only for an affected candidate.
            foreach (array_keys($skippedExcludedDirs) as $excludedDir) {
                $affects = false;

                if ($standard) {
                    $affects =
                        $excludedDir !== $base
                        && $within($excludedDir, $base);
                } else {
                    foreach (array_keys($normalizedParts) as $partDir) {
                        // In a mixed parent+CDn candidate, the parent part is
                        // direct-files-only; its descendants do not affect the
                        // candidateSnapshot() branch for that part.
                        if ($partDir === $base) {
                            continue;
                        }

                        if (
                            $excludedDir !== $partDir
                            && $within($excludedDir, $partDir)
                        ) {
                            $affects = true;
                            break;
                        }
                    }
                }

                if ($affects) {
                    $signatureFallback[$albumKey] = true;
                    $signatures[$albumKey] = null;
                    continue 2;
                }
            }

            // Preserve candidateSnapshot() fail-closed behavior for unreadable
            // snapshot-only descendants.
            foreach (array_keys($unreadableSnapshotDirs) as $unreadableDir) {
                $affects = false;

                if ($standard) {
                    $affects = $within($unreadableDir, $base);
                } else {
                    foreach (array_keys($normalizedParts) as $partDir) {
                        if ($partDir === $base) {
                            continue;
                        }

                        if ($within($unreadableDir, $partDir)) {
                            $affects = true;
                            break;
                        }
                    }
                }

                if ($affects) {
                    $signatures[$albumKey] = '';
                    continue 2;
                }
            }

            $rows = [];
            $seen = [];
            $snapshotValid = true;

            foreach ($snapshotFiles as $record) {
                $path = (string)$record['path'];
                $include = false;

                if ($standard) {
                    // albumSnapshot(base): recursive entire candidate tree.
                    $include =
                        $path !== $base
                        && $within($path, $base);
                } else {
                    foreach (array_keys($normalizedParts) as $partDir) {
                        if ($partDir === $base) {
                            // Mixed parent part: only direct files.
                            if (dirname($path) === $base) {
                                $include = true;
                                break;
                            }
                            continue;
                        }

                        // Selected CDn/DiscN part: recursive.
                        if (
                            $path !== $partDir
                            && $within($path, $partDir)
                        ) {
                            $include = true;
                            break;
                        }
                    }
                }

                if (!$include) {
                    continue;
                }

                if (
                    $record['size'] === null
                    || $record['mtime'] === null
                    || $record['ctime'] === null
                ) {
                    $snapshotValid = false;
                    break;
                }

                if (isset($seen[$path])) {
                    continue;
                }
                $seen[$path] = true;

                if (
                    $path === $base
                    || !$within($path, $base)
                ) {
                    $snapshotValid = false;
                    break;
                }

                $rel = substr($path, strlen($base) + 1);

                $rows[] =
                    $rel
                    . '|'
                    . (int)$record['size']
                    . '|'
                    . (int)$record['mtime']
                    . '|'
                    . (int)$record['ctime'];
            }

            if (!$snapshotValid) {
                $signatures[$albumKey] = '';
                continue;
            }

            sort($rows, SORT_STRING);
            $signatures[$albumKey] = sha1(implode("\n", $rows));
        }

        return [
            'candidates' => $groups,
            'signatures' => $signatures,
            'signature_fallback' => $signatureFallback,
        ];
    }

    /**
     * Esegue un AlbumImportPlan gia' autorizzato senza rifare identity matching.
     *
     * Il callback di revalidazione viene invocato:
     * - before-write: subito dopo BEGIN e prima della prima scrittura;
     * - before-commit: dopo tutte le scritture ma prima di COMMIT.
     *
     * @return array<string,mixed>
     */
    public function executeBoundAlbum(
        AlbumImportPlan $plan,
        AlbumImportFilesystemJournal $journal,
        callable $revalidate
    ): array {
        if ($this->db->inTransaction()) {
            throw new RuntimeException(
                'Bound import requires no active caller transaction.'
            );
        }

        $action = strtoupper(trim($plan->action()));
        if (!in_array($action, ['CREATE', 'RECONCILE'], true)) {
            throw new RuntimeException('Unsupported bound action: ' . $action);
        }

        $targetAlbumId = $plan->targetAlbumId();
        if ($action === 'CREATE' && $targetAlbumId !== null) {
            throw new RuntimeException(
                'CREATE bound import must not carry target_album_id.'
            );
        }
        if ($action === 'RECONCILE' && ($targetAlbumId === null || $targetAlbumId <= 0)) {
            throw new RuntimeException(
                'RECONCILE bound import requires target_album_id.'
            );
        }

        $importRootReal = realpath($plan->importRoot());
        $candidateReal = realpath($plan->candidatePath());

        if (
            $importRootReal === false
            || !is_dir($importRootReal)
            || !is_readable($importRootReal)
        ) {
            throw new RuntimeException('Bound import root is missing or unreadable.');
        }

        if (
            $candidateReal === false
            || !is_dir($candidateReal)
            || !is_readable($candidateReal)
        ) {
            throw new RuntimeException('Bound candidate is missing or unreadable.');
        }

        $importRoot = rtrim(str_replace('\\', '/', $importRootReal), '/');
        $candidatePath = rtrim(str_replace('\\', '/', $candidateReal), '/');

        if (!$this->pathWithinRoot($candidatePath, $importRoot)) {
            throw new RuntimeException('Bound candidate is outside import root.');
        }

        $parts = [];
        foreach ($plan->parts() as $index => $part) {
            if (!is_array($part)) {
                throw new RuntimeException('Invalid bound candidate part #' . $index);
            }

            $partReal = realpath((string)($part['dir'] ?? ''));
            if (
                $partReal === false
                || !is_dir($partReal)
                || !is_readable($partReal)
            ) {
                throw new RuntimeException(
                    'Bound candidate part is missing or unreadable #' . $index
                );
            }

            $dir = rtrim(str_replace('\\', '/', $partReal), '/');
            if (
                !$this->pathWithinRoot($dir, $importRoot)
                || !$this->pathWithinRoot($dir, $candidatePath)
            ) {
                throw new RuntimeException(
                    'Bound candidate part is outside authorized candidate.'
                );
            }

            $parts[] = [
                'dir' => $dir,
                'disc' => max(1, (int)($part['disc'] ?? 1)),
            ];
        }

        if (empty($parts)) {
            throw new RuntimeException('Bound import has no candidate parts.');
        }

        usort($parts, static function (array $a, array $b): int {
            $discCmp = ((int)$a['disc']) <=> ((int)$b['disc']);
            if ($discCmp !== 0) {
                return $discCmp;
            }
            return strcmp((string)$a['dir'], (string)$b['dir']);
        });

        $snapshot = $plan->candidateSnapshot();
        $snapshotExternalEvidence = isset($snapshot['external_evidence'])
            && is_array($snapshot['external_evidence'])
                ? $snapshot['external_evidence']
                : [];

        $binding = [
            'action' => $action,
            'target_album_id' => $targetAlbumId,

            // GRIZZLY_BOUND_IDENTITY_V1
            // Carry the exact identity already frozen in AlbumImportPlan.
            // MediaImportService must not rediscover album identity during a
            // bound CREATE/RECONCILE.
            'release_mbid' => (string)(
                $snapshot['release_mbid']
                ?? $snapshotExternalEvidence['release_mbid']
                ?? ''
            ),
            'release_group' => (string)(
                $snapshot['release_group']
                ?? $snapshotExternalEvidence['release_group']
                ?? ''
            ),
            'artist_mbid' => (string)(
                $snapshot['artist_mbid']
                ?? $snapshotExternalEvidence['artist_mbid']
                ?? ''
            ),
        ];

        $transactionStarted = false;
        $previousJournal = $this->filesystemJournal;
        $this->filesystemJournal = $journal;

        $beginWrite = function () use (&$transactionStarted, $revalidate): void {
            if ($this->db->inTransaction()) {
                throw new RuntimeException(
                    'Database transaction unexpectedly active before bound BEGIN.'
                );
            }

            // BEGIN precede il final write preflight: i lock DB acquisiti dal
            // callback (es. SELECT ... FOR UPDATE su RECONCILE) devono vivere
            // nella stessa transazione che applichera' le mutazioni.
            $this->db->beginTransaction();
            $transactionStarted = true;

            $revalidate('before-write');
        };

        try {
            $entry = $this->processAlbum(
                $importRoot,
                $candidatePath,
                $parts,
                false,
                $binding,
                $beginWrite
            );

            if (!$transactionStarted || !$this->db->inTransaction()) {
                throw new RuntimeException(
                    'Bound import reached completion without an active transaction.'
                );
            }

            if (!empty($entry['errors'])) {
                throw new RuntimeException(
                    'Bound import reported errors: '
                    . implode('; ', array_map('strval', (array)$entry['errors']))
                );
            }

            if (!empty($entry['audio_deferred'])) {
                if ($transactionStarted && $this->db->inTransaction()) {
                    $this->db->rollBack();
                }
                $transactionStarted = false;

                // Deferred relocation is an expected non-commit outcome, not a
                // generic execution failure. Preserve the exact source paths so
                // the worker can wait until the previous external disappears.
                $entry['execution_outcome'] = 'deferred';
                $entry['execution_reason'] = 'live-external-source-still-present';

                return $entry;
            }

            if (!empty($entry['unmatched_tracks'])) {
                if ($transactionStarted && $this->db->inTransaction()) {
                    $this->db->rollBack();
                }
                $transactionStarted = false;

                // A deterministic RECONCILE that cannot safely map every track
                // must not partially write. Surface it as REVIEW after rollback.
                $entry['execution_outcome'] = 'review';
                $entry['execution_reason'] = 'unmatched-tracks';

                return $entry;
            }

            $revalidate('before-commit');

            $this->db->commit();
            $transactionStarted = false;

            $entry['execution_outcome'] = 'committed';

            return $entry;
        } catch (Throwable $e) {
            if ($transactionStarted && $this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        } finally {
            $this->filesystemJournal = $previousJournal;
        }
    }

    // ==========================================================
    // SCOPERTA E RAGGRUPPAMENTO
    // ==========================================================

    /**
     * Individua gli album come mappa: albumKey => lista di [dir, disc].
     * albumKey e' la cartella dell'album (per i multi-disco, il genitore).
     */
    private function discoverAlbums(
        string $importDir,
        bool $strictFilesystem = false
    ): array
    {
        // Le directory escluse vengono applicate DURANTE la discovery: il
        // walker non entra nel sottoalbero, quindi file parziali/non definitivi
        // non arrivano mai alla stability window né al matcher album.
        if (!class_exists('MediaScanExclusionService')) {
            require_once __DIR__ . '/MediaScanExclusionService.php';
        }

        $exclusionService = new MediaScanExclusionService($this->db);
        $excludedRuntimeRoots = $exclusionService->runtimeExcludedRoots($importDir);

        // Single-pass discovery: while each directory is listed to discover
        // child directories, remember whether it contains direct audio files.
        // This preserves the historical candidate ordering and grouping while
        // avoiding a second scandir() of every directory.
        $candidates = $this->directoriesWithDirectAudio(
            $importDir,
            $excludedRuntimeRoots,
            $strictFilesystem
        );

        $groups = [];
        foreach ($candidates as $dir) {
            $disc = $this->discNumberFromName(basename($dir));

            if ($disc !== null && $dir !== $importDir) {
                $key = dirname($dir); // sottocartella disco: confluisce nel genitore
            } else {
                $key  = $dir;
                $disc = ($disc === null) ? 1 : $disc;
            }

            // Non risalire mai oltre la root di import.
            if ($key === '' || strpos($key . '/', $importDir . '/') !== 0) {
                $key  = $dir;
                $disc = 1;
            }

            if (!isset($groups[$key])) {
                $groups[$key] = [];
            }
            $groups[$key][] = ['dir' => $dir, 'disc' => ($disc === null ? 1 : $disc)];
        }

        ksort($groups);
        return $groups;
    }

    /**
     * Directory che contengono almeno un file audio DIRETTO.
     *
     * Mantiene esattamente l'ordine prodotto storicamente da allDirectories()
     * filtrato tramite listByExt(): le directory figlie vengono aggiunte a
     * $orderedDirectories durante la scansione del parent, mentre lo stack
     * continua a essere LIFO.
     *
     * La differenza e' solo operativa: ogni directory viene listata una volta
     * invece di una volta per scoprire le sottodirectory + una seconda volta
     * per verificare la presenza di audio.
     *
     * I symlink a directory non vengono attraversati. I symlink a file audio
     * continuano invece a contare come file diretti, come faceva listByExt()
     * tramite is_file().
     *
     * @return array<int,string>
     */
    private function directoriesWithDirectAudio(
        string $root,
        array $excludedRuntimeRoots = [],
        bool $strictFilesystem = false
    ): array
    {
        $root = rtrim(str_replace('\\', '/', $root), '/');

        if (MediaScanExclusionService::pathInAnySubtree($root, $excludedRuntimeRoots)) {
            return [];
        }

        $orderedDirectories = [$root];
        $stack = [$root];
        $hasDirectAudio = [];

        while (!empty($stack)) {
            $dir = array_pop($stack);
            $entries = @scandir($dir);

            if ($entries === false) {
                if ($strictFilesystem) {
                    throw new RuntimeException(
                        'Discovery cannot read directory: ' . $dir
                    );
                }
                continue;
            }

            foreach ($entries as $e) {
                if ($e === '.' || $e === '..') {
                    continue;
                }
                if ($e !== '' && $e[0] === '.') {
                    continue;
                }

                $path = $dir . '/' . $e;

                // Historical traversal rule: directory symlinks are never
                // followed. Do not apply this shortcut to file symlinks,
                // because listByExt() historically counted those via is_file().
                if (!is_link($path) && is_dir($path)) {
                    $path = rtrim(str_replace('\\', '/', $path), '/');

                    if (MediaScanExclusionService::pathInAnySubtree($path, $excludedRuntimeRoots)) {
                        continue;
                    }

                    $orderedDirectories[] = $path;
                    $stack[] = $path;
                    continue;
                }

                if (!is_file($path)) {
                    continue;
                }

                $ext = strtolower(pathinfo($e, PATHINFO_EXTENSION));
                if (in_array($ext, self::AUDIO_EXT, true)) {
                    $hasDirectAudio[$dir] = true;
                }
            }
        }

        $out = [];
        foreach ($orderedDirectories as $dir) {
            if (isset($hasDirectAudio[$dir])) {
                $out[] = $dir;
            }
        }

        return $out;
    }

    /**
     * Tutte le directory sotto $root (inclusa $root), senza symlink/nascoste.
     */
    private function allDirectories(
        string $root,
        array $excludedRuntimeRoots = [],
        bool $strictFilesystem = false
    ): array
    {
        $root = rtrim(str_replace('\\', '/', $root), '/');

        // Guardia supplementare per chiamate dirette/CLI: una root che ricade
        // dentro un'esclusione non deve essere attraversata.
        if (MediaScanExclusionService::pathInAnySubtree($root, $excludedRuntimeRoots)) {
            return [];
        }

        $out   = [$root];
        $stack = [$root];

        while (!empty($stack)) {
            $dir     = array_pop($stack);
            $entries = @scandir($dir);
            if ($entries === false) {
                if ($strictFilesystem) {
                    throw new RuntimeException(
                        'Discovery cannot read directory: ' . $dir
                    );
                }
                continue;
            }
            foreach ($entries as $e) {
                if ($e === '.' || $e === '..') {
                    continue;
                }
                if ($e !== '' && $e[0] === '.') {
                    continue; // salta nascosti
                }
                $path = $dir . '/' . $e;
                if (is_link($path)) {
                    continue; // niente symlink, evita loop
                }
                if (is_dir($path)) {
                    $path = rtrim(str_replace('\\', '/', $path), '/');

                    // PRUNE vero: non aggiungere la directory e soprattutto
                    // non inserirla nello stack da esplorare.
                    if (MediaScanExclusionService::pathInAnySubtree($path, $excludedRuntimeRoots)) {
                        continue;
                    }

                    $out[]   = $path;
                    $stack[] = $path;
                }
            }
        }
        return $out;
    }

    /**
     * File in $dir con una delle estensioni date (case-insensitive), ordinati.
     */
    private function listByExt(
        string $dir,
        array $exts,
        bool $strictFilesystem = false
    ): array
    {
        $out     = [];
        $entries = @scandir($dir);
        if ($entries === false) {
            if ($strictFilesystem) {
                throw new RuntimeException(
                    'Discovery cannot list candidate directory: ' . $dir
                );
            }
            return $out;
        }
        foreach ($entries as $e) {
            if ($e === '.' || $e === '..') {
                continue;
            }
            if ($e !== '' && $e[0] === '.') {
                continue;
            }
            $path = $dir . '/' . $e;
            if (!is_file($path)) {
                continue;
            }
            $ext = strtolower(pathinfo($e, PATHINFO_EXTENSION));
            if (in_array($ext, $exts, true)) {
                $out[] = $path;
            }
        }
        sort($out);
        return $out;
    }

    /**
     * Numero di disco da un nome cartella tipo "CD2", "Disc 1", "Disco 3".
     * Null se la cartella non e' una cartella-disco.
     */
    private function discNumberFromName(string $name): ?int
    {
        if (preg_match('/^(cd|disc|disco|disk)\s*[-_. ]?\s*(\d{1,2})$/i', trim($name), $m)) {
            return (int)$m[2];
        }
        return null;
    }

    // ==========================================================
    // ELABORAZIONE DI UN ALBUM
    // ==========================================================

    private function processAlbum(
        string $importDir,
        string $albumKey,
        array $parts,
        bool $dryRun,
        ?array $executionBinding = null,
        ?callable $beforeWrite = null
    ): array {
        $boundExecution = is_array($executionBinding);
        $boundAction = $boundExecution
            ? strtoupper(trim((string)($executionBinding['action'] ?? '')))
            : '';
        $boundTargetAlbumId = $boundExecution
            && isset($executionBinding['target_album_id'])
            && $executionBinding['target_album_id'] !== null
                ? (int)$executionBinding['target_album_id']
                : null;

        if ($boundExecution) {
            if ($dryRun) {
                throw new RuntimeException('Bound execution cannot run in dry-run mode.');
            }
            if (!in_array($boundAction, ['CREATE', 'RECONCILE'], true)) {
                throw new RuntimeException('Invalid bound action: ' . $boundAction);
            }
            if ($boundAction === 'CREATE' && $boundTargetAlbumId !== null) {
                throw new RuntimeException('Bound CREATE unexpectedly has target_album_id.');
            }
            if (
                $boundAction === 'RECONCILE'
                && ($boundTargetAlbumId === null || $boundTargetAlbumId <= 0)
            ) {
                throw new RuntimeException('Bound RECONCILE requires target_album_id.');
            }
        }

        // --- 1) Analizza tutte le tracce del gruppo (tutti i dischi) ---
        $files = [];
        foreach ($parts as $p) {
            $explicitDiscPart = $this->discNumberFromName(
                basename((string)$p['dir'])
            ) !== null;

            foreach ($this->listByExt($p['dir'], self::AUDIO_EXT) as $abs) {
                $files[] = [
                    'abs' => $abs,
                    'disc' => $p['disc'],
                    'explicit_disc_part' => $explicitDiscPart,
                ];
            }
        }

        $trackCandidates = [];
        $tagArtist      = '';
        $tagAlbumArtist = '';
        $tagAlbum       = '';
        $tagGenre       = '';
        $tagLabel       = '';
        $tagYear        = null;
        $tagReleaseMbid = '';
        $tagReleaseGroup = '';
        // MBID dell'album artist: raccogliamo tutti i valori distinti visti
        // nelle tracce e lo consideriamo affidabile solo se e' unico.
        $tagArtistMbids = [];
        $embeddedCover  = null;

        foreach ($files as $f) {
            $meta = $this->analyze($f['abs']);

            $filenameTrackNum = $this->trackNumberFromFilename(
                basename($f['abs'])
            );
            $order = $this->resolveScannerTrackOrder(
                (int)$f['disc'],
                !empty($f['explicit_disc_part']),
                $meta['disc'],
                $meta['track'],
                $filenameTrackNum
            );
            $disc = $order['disc'];
            $trackNum = $order['track'];

            $filenameTitle = $this->titleFromFilename(basename($f['abs']));
            $metaAlbum     = $this->cleanRepeatedParentheticalTitle($meta['album']);
            $title         = $this->chooseScannedTrackTitle($meta['title'], $filenameTitle, $metaAlbum);

            $trackCandidates[] = [
                'abs'            => $f['abs'],
                'disc'           => $disc ? $disc : 1,
                'num'            => $trackNum === null ? 0 : $trackNum,
                'title'          => $title,
                'filename_title' => $filenameTitle,
                'duration'       => $meta['duration'],
                'ext'            => strtolower(pathinfo($f['abs'], PATHINFO_EXTENSION)),
            ];

            if ($tagAlbumArtist === '' && $meta['albumartist'] !== '') {
                $tagAlbumArtist = $meta['albumartist'];
            }
            if ($tagArtist === '' && $meta['artist'] !== '') {
                $tagArtist = $meta['artist'];
            }
            if ($tagAlbum === '' && $metaAlbum !== '') {
                $tagAlbum = $metaAlbum;
            }
            if ($tagGenre === '' && $meta['genre'] !== '') {
                $tagGenre = $meta['genre'];
            }
            if ($tagLabel === '' && $meta['label'] !== '') {
                $tagLabel = $meta['label'];
            }
            if ($tagYear === null && $meta['year'] !== null) {
                $tagYear = $meta['year'];
            }
            if ($tagReleaseMbid === '' && !empty($meta['mbid'])) {
                $tagReleaseMbid = strtolower(trim((string)$meta['mbid']));
            }
            if ($tagReleaseGroup === '' && !empty($meta['release_group'])) {
                $tagReleaseGroup = strtolower(trim((string)$meta['release_group']));
            }
            if (!empty($meta['artist_mbid'])) {
                $artistMbid = strtolower(trim((string)$meta['artist_mbid']));
                if ($this->isUuid($artistMbid)) {
                    $tagArtistMbids[$artistMbid] = true;
                }
            }
            if ($embeddedCover === null && $meta['picture'] !== null) {
                $embeddedCover = $meta['picture'];
            }
        }

        // Un MP3 e un FLAC con lo stesso identico nome-base nella stessa
        // directory rappresentano due encoding della stessa traccia. Lo scanner
        // ne mantiene uno solo e preferisce FLAC, senza cancellare alcun file
        // sorgente e senza dedupliche globali per hash.
        $tracks = $this->deduplicateTrackCandidates($trackCandidates);

        usort($tracks, function ($a, $b) {
            if ($a['disc'] !== $b['disc']) {
                return $a['disc'] <=> $b['disc'];
            }
            if ($a['num'] !== $b['num']) {
                return $a['num'] <=> $b['num'];
            }
            return strcmp($a['abs'], $b['abs']);
        });

        // --- 2) Campi album con fallback e motivi di revisione ---
        $folder  = $this->parseFolderName(basename($albumKey));
        $reasons = [];

        $tagArtistMbid = count($tagArtistMbids) === 1
            ? (string)array_key_first($tagArtistMbids)
            : '';
        if (count($tagArtistMbids) > 1) {
            $reasons[] = 'MBID artista incoerente nei tag';
        }

        $artist = $tagAlbumArtist !== '' ? $tagAlbumArtist : $tagArtist;
        if ($artist === '') {
            $artist = $folder['artist'];
            if ($artist !== '') {
                $reasons[] = 'artista dedotto dal nome cartella';
            } else {
                $artist    = 'Sconosciuto';
                $reasons[] = 'artista non determinato';
            }
        }

        $title = $tagAlbum !== '' ? $tagAlbum : $folder['title'];
        if ($tagAlbum === '') {
            $reasons[] = 'titolo dedotto dal nome cartella';
        }
        if ($title === '') {
            $title = basename($albumKey);
        }
        $title = $this->cleanRepeatedParentheticalTitle($title);

        $year = $tagYear !== null ? $tagYear : $folder['year'];
        if ($year === null) {
            $reasons[] = 'anno assente';
        }

        if (!$this->id3) {
            $reasons[] = 'tag non letti (getID3 assente)';
        }

        // Nel percorso bound l'identita' album e' gia' stata decisa da
        // AlbumIdentityResolver e NON deve essere calcolata di nuovo.
        //
        // RECONCILE carica esclusivamente il target autorizzato dal piano.
        // CREATE non esegue source-path, relocation o fallback album matching.
        if ($boundExecution) {
            $sourceLinkedAlbum = $boundAction === 'RECONCILE'
                ? $this->loadBoundAlbumContext((int)$boundTargetAlbumId)
                : null;

            if ($boundAction === 'RECONCILE' && $sourceLinkedAlbum === null) {
                throw new RuntimeException(
                    'Bound RECONCILE target album no longer exists: '
                    . (int)$boundTargetAlbumId
                );
            }
        } else {
            // Se questi stessi file external sono gia' indicizzati, il source_path
            // e' un'identita' piu' forte dei tag embedded. Questo protegge le
            // correzioni manuali dell'utente (es. albumartist errato "Various
            // Artists" corretto in "Why") dalle scansioni successive.
            $sourceLinkedAlbum = $this->findExistingAlbumBySourcePaths($importDir, $tracks);

            // Se la cartella e' stata spostata, i source_path nuovi non possono
            // coincidere con quelli salvati in precedenza. Prima di fare lookup
            // esterni proviamo quindi una relocation conservativa: stesso album
            // locale (titolo/anno compatibili), tutti gli external precedenti non
            // piu' raggiungibili e fingerprint dei file coincidenti.
            //
            // Questo NON rende source_hash una chiave globale: il fingerprint viene
            // usato soltanto per riconoscere un MOVE di un album gia' noto. Se il
            // vecchio file esiste ancora, il candidato viene rifiutato come copia.
            if ($sourceLinkedAlbum === null) {
                $sourceLinkedAlbum = $this->findExistingAlbumByRelocatedExternalFingerprints(
                    $tracks,
                    $artist,
                    $title,
                    $year
                );
            }
        }

        if ($sourceLinkedAlbum !== null) {
            if (!empty($sourceLinkedAlbum['artist_name'])) {
                $artist = (string)$sourceLinkedAlbum['artist_name'];
            }
            if (!empty($sourceLinkedAlbum['title'])) {
                // Mantiene la correzione manuale, ma non propaga l'artefatto
                // scanner esatto "Titolo (Titolo)" gia' persistito.
                $title = $this->cleanRepeatedParentheticalTitle((string)$sourceLinkedAlbum['title']);
            }
            if ($year === null && !empty($sourceLinkedAlbum['year'])) {
                $year = (int)$sourceLinkedAlbum['year'];
            }
        }

        // --- 3) Formato dalla cartella antenata ---
        // Se nessun antenato dichiara un formato, Digital resta il fallback per
        // gli album nuovi ma NON viene considerato una classificazione autorevole
        // per un album che esiste già.
        $format      = $this->resolveFormat($albumKey, $importDir);
        $formatId    = (int)$format['id'];
        $formatExplicit = (bool)$format['explicit'];
        $formatName  = $this->formatNameById($formatId);

        // --- 4) Cover + completamento metadati ---
        // Priorita' assoluta ai tag/file locali. Le API vengono interpellate UNA
        // sola volta per album soltanto se manca almeno uno tra genere, etichetta
        // o cover. In questo modo lo scanner resta rapido quando i file sono ben
        // taggati e usa lo stesso AlbumMetadataService del form manuale come
        // fallback quando i tag sono incompleti.
        $coverSource      = $this->pickCover($parts, $embeddedCover);
        $externalMeta     = [];
        $externalCoverLocal = null;
        $externalCoverUrl   = null;
        $externalMbid       = $this->isUuid($tagReleaseMbid) ? $tagReleaseMbid : null;
        $externalMbidFromTags = $externalMbid !== null;
        $externalReleaseGroup = $this->isUuid($tagReleaseGroup) ? $tagReleaseGroup : null;
        $externalReleaseGroupFromTags = $externalReleaseGroup !== null;
        $externalArtistMbid   = $this->isUuid($tagArtistMbid) ? $tagArtistMbid : null;
        // Un MBID artista scritto nei file e' identita' esplicita. Un MBID
        // restituito da una ricerca API e' invece soltanto un suggerimento e
        // non deve scavalcare un artista locale omonimo gia' identificato.
        $externalArtistMbidFromTags = $externalArtistMbid !== null;

        // GRIZZLY_BOUND_IDENTITY_V1
        // In a bound execution AlbumImportPlan is the identity authority.
        // Tags remain first priority; missing identity fields are completed
        // only from the frozen plan snapshot. No cache lookup and no network.
        $externalMbidFromBound = false;
        $externalReleaseGroupFromBound = false;
        $externalArtistMbidFromBound = false;

        if ($boundExecution) {
            $boundReleaseMbid = strtolower(trim((string)(
                $executionBinding['release_mbid'] ?? ''
            )));
            $boundReleaseGroup = strtolower(trim((string)(
                $executionBinding['release_group'] ?? ''
            )));
            $boundArtistMbid = strtolower(trim((string)(
                $executionBinding['artist_mbid'] ?? ''
            )));

            if ($externalMbid === null && $this->isUuid($boundReleaseMbid)) {
                $externalMbid = $boundReleaseMbid;
                $externalMbidFromBound = true;
            }

            if (
                $externalReleaseGroup === null
                && $this->isUuid($boundReleaseGroup)
            ) {
                $externalReleaseGroup = $boundReleaseGroup;
                $externalReleaseGroupFromBound = true;
            }

            if (
                $externalArtistMbid === null
                && $this->isUuid($boundArtistMbid)
            ) {
                $externalArtistMbid = $boundArtistMbid;
                $externalArtistMbidFromBound = true;
            }
        }

        $externalMetadataAttempted = false;

        $boundExistingAlbum = $boundExecution && $boundAction === 'RECONCILE'
            ? $sourceLinkedAlbum
            : null;

        $boundExistingHasCover = is_array($boundExistingAlbum)
            && (
                trim((string)($boundExistingAlbum['cover_local'] ?? '')) !== ''
                || trim((string)($boundExistingAlbum['cover_url'] ?? '')) !== ''
            );

        $needExternalGenre = $tagGenre === ''
            && (
                !$boundExecution
                || $boundAction === 'CREATE'
                || empty($boundExistingAlbum['genre_id'])
            );

        $needExternalLabel = $tagLabel === ''
            && (
                !$boundExecution
                || $boundAction === 'CREATE'
                || empty($boundExistingAlbum['label_id'])
            );

        $needExternalCover = $coverSource['type'] === 'none'
            && !$boundExistingHasCover;

        if ($needExternalGenre || $needExternalLabel || $needExternalCover) {
            $externalMetadataAttempted = true;
            $externalMeta = $this->fetchExternalMetadata(
                $artist,
                $title,
                $year,
                $needExternalCover,
                !$dryRun
            );

            if ($needExternalGenre && !empty($externalMeta['genre'])) {
                $tagGenre = trim((string)$externalMeta['genre']);
            }
            if ($needExternalLabel && !empty($externalMeta['label'])) {
                $tagLabel = trim((string)$externalMeta['label']);
            }

            // Nel percorso bound le API possono arricchire solo metadata
            // descrittivi. Non possono cambiare l'identita' album gia'
            // autorizzata da AlbumIdentityResolver.
            if (!$boundExecution) {
                if ($year === null && !empty($externalMeta['year'])) {
                    $apiYear = (int)$externalMeta['year'];
                    if ($apiYear >= 1900 && $apiYear <= ((int)date('Y') + 1)) {
                        $year = $apiYear;
                    }
                }

                if ($externalMbid === null && !empty($externalMeta['mbid'])) {
                    $apiMbid = strtolower(trim((string)$externalMeta['mbid']));
                    if ($this->isUuid($apiMbid)) {
                        $externalMbid = $apiMbid;
                    }
                }
                if ($externalReleaseGroup === null && !empty($externalMeta['release_group'])) {
                    $rg = strtolower(trim((string)$externalMeta['release_group']));
                    if ($this->isUuid($rg)) {
                        $externalReleaseGroup = $rg;
                    }
                }
                if ($externalArtistMbid === null && !empty($externalMeta['artist_mbid'])) {
                    $apiArtistMbid = strtolower(trim((string)$externalMeta['artist_mbid']));
                    if ($this->isUuid($apiArtistMbid)) {
                        $externalArtistMbid = $apiArtistMbid;
                    }
                }
            }

            if ($needExternalCover && $coverSource['type'] === 'none') {
                if (!empty($externalMeta['cover_local'])) {
                    $externalCoverLocal = trim((string)$externalMeta['cover_local']);
                } elseif (!empty($externalMeta['cover'])) {
                    $externalCoverUrl = trim((string)$externalMeta['cover']);
                }
            }
        }

        // Ricerca MusicBrainz leggera SOLO per l'identita'. Viene usata se
        // manca il release-group oppure se manca l'MBID artista e il nome non
        // corrisponde gia' a un artista locale. Quest'ultimo caso e' quello che
        // impedisce alias come "Beatles" / "The Beatles" di creare due artisti.
        // Se il normale fallback metadata e' gia' stato eseguito, non ripetiamo
        // la stessa chiamata: search() restituisce gia' artist_mbid.
        $artistModel = new Artist();
        $artistFoundByName = ($sourceLinkedAlbum === null)
            ? $artistModel->findByName($artist)
            : null;
        $needArtistIdentity = $externalArtistMbid === null && $artistFoundByName === null;
        $needAlbumIdentity  = $externalReleaseGroup === null;

        if (!$boundExecution
            && ($needAlbumIdentity || $needArtistIdentity)
            && $sourceLinkedAlbum === null
            && !$externalMetadataAttempted) {
            $identity = $this->fetchExternalIdentity($artist, $title, $year);
            if ($externalMbid === null && !empty($identity['mbid']) && $this->isUuid((string)$identity['mbid'])) {
                $externalMbid = strtolower(trim((string)$identity['mbid']));
            }
            if ($externalReleaseGroup === null
                && !empty($identity['release_group'])
                && $this->isUuid((string)$identity['release_group'])) {
                $externalReleaseGroup = strtolower(trim((string)$identity['release_group']));
            }
            if ($externalArtistMbid === null
                && !empty($identity['artist_mbid'])
                && $this->isUuid((string)$identity['artist_mbid'])) {
                $externalArtistMbid = strtolower(trim((string)$identity['artist_mbid']));
            }
        }

        // Provenienza dell'identita' artista:
        // - MBID nei tag -> segnale esplicito, puo' distinguere omonimi;
        // - MBID solo da API -> non puo' contraddire un artista locale con lo
        //   stesso nome. In quel caso si usa l'identita' locale gia' posseduta.
        //
        // Se l'API contraddice un MBID artista locale gia' valido, scartiamo
        // anche release MBID / release-group ottenuti SOLO dalla stessa ricerca
        // esterna: l'intero blocco di identita' e' sospetto. I valori espliciti
        // scritti nei file non vengono mai rimossi.
        $externalArtistIdentityAuthoritative = $externalArtistMbidFromTags
            || $externalArtistMbidFromBound;

        if (!$externalArtistIdentityAuthoritative
            && $artistFoundByName !== null
            && $externalArtistMbid !== null) {
            $localArtistRow = $artistModel->getById((int)$artistFoundByName);
            $localArtistMbid = is_array($localArtistRow)
                ? strtolower(trim((string)($localArtistRow['mb_artist_id'] ?? '')))
                : '';

            if ($this->isUuid($localArtistMbid)
                && !hash_equals($localArtistMbid, strtolower($externalArtistMbid))) {
                $externalArtistMbid = null;

                if (!$externalMbidFromTags && !$externalMbidFromBound) {
                    $externalMbid = null;
                }
                if (
                    !$externalReleaseGroupFromTags
                    && !$externalReleaseGroupFromBound
                ) {
                    $externalReleaseGroup = null;
                }
            }
        }

        // Anche quando l'artista locale non ha ancora un MBID, una risposta API
        // non e' abbastanza forte da creare automaticamente un omonimo separato.
        // Solo un MBID artista presente nei tag puo' scavalcare il nome locale.
        $preferLocalArtistByName = !$externalArtistIdentityAuthoritative
            && $artistFoundByName !== null;
        $artistIdentityMbid = $externalArtistMbid !== null
            ? $externalArtistMbid
            : '';

        if ($coverSource['type'] === 'none' && $externalCoverLocal === null && $externalCoverUrl === null) {
            $reasons[] = 'cover assente';
        }
        if ($tagGenre === '') {
            $reasons[] = 'genere assente';
        }
        if ($tagLabel === '') {
            $reasons[] = 'etichetta assente';
        }

        $reviewNote = $this->clip(implode('; ', $reasons), 255);

        $entry = [
            'artist'         => $artist,
            'title'          => $title,
            'year'           => $year,
            'format'         => $formatName,
            'status'         => 'planned',
            'tracks'         => count($tracks),
            'audio_imported' => 0,
            'audio_skipped'  => 0,
            'audio_deferred' => 0,
            'deferred_sources' => [],
            'cover'          => $coverSource['type'] !== 'none' || $externalCoverLocal !== null || $externalCoverUrl !== null,
            'review_note'    => $reviewNote,
            'errors'         => [],
        ];

        // $artistModel e' gia' stato istanziato sopra per decidere se serve
        // il lookup identita' MusicBrainz senza introdurre chiamate inutili.
        $albumModel  = new Album();
        $trackModel  = new Track();

        // --- 5a) DRY-RUN: nessuna scrittura, solo diagnosi ---
        if ($dryRun) {
            $existing = null;
            if ($sourceLinkedAlbum !== null && !empty($sourceLinkedAlbum['id'])) {
                $existing = $albumModel->getById((int)$sourceLinkedAlbum['id']);
            }
            if (!$existing) {
                $artistId = $preferLocalArtistByName
                    ? (int)$artistFoundByName
                    : $artistModel->findByIdentity($artist, $artistIdentityMbid);

                $existing = $artistId
                    ? $this->findScannerAlbumCandidate($artistId, $artist, $title, $year, $externalMbid, $externalReleaseGroup, $externalMbidFromTags, $tracks)
                    : null;
            }
            $entry['status'] = $existing ? 'exists' : 'planned';

            // Il dry-run deve simulare anche la precedenza degli audio managed.
            // In precedenza controllava solo source_path+mtime+size e quindi un
            // album gia' presente con upload managed veniva mostrato come
            // "audio: +N /0 skip", anche se l'import reale li avrebbe saltati.
            // Questo rendeva il report diagnostico fuorviante.
            $dryTrackMap = [];
            $dryAlbumId = 0;
            if ($existing && !empty($existing['id'])) {
                $dryAlbumId = (int)$existing['id'];
                $dryExistingTracks = $this->uniqueTrackRows($trackModel->getByAlbum($dryAlbumId));
                $dryTrackMap = $this->matchExistingTracksForAlbumContext(
                    $tracks,
                    $dryExistingTracks,
                    $title,
                    (string)($existing['title'] ?? '')
                );
            }

            foreach ($tracks as $idx => $t) {
                if ($this->audioState($importDir, $t['abs']) === 'present') {
                    $entry['audio_skipped']++;
                    continue;
                }

                if ($dryAlbumId > 0 && isset($dryTrackMap[$idx])) {
                    $preview = $this->previewExistingTrackAudioAction(
                        $importDir,
                        $dryAlbumId,
                        (int)$dryTrackMap[$idx],
                        $t['abs']
                    );

                    if ($preview === 'skipped') {
                        $entry['audio_skipped']++;
                        continue;
                    }
                    if ($preview === 'deferred') {
                        $entry['audio_deferred']++;
                        continue;
                    }
                }

                $entry['audio_imported']++; // verrebbe importato/indicizzato
            }
            return $entry;
        }

        // --- 5b) IMPORT REALE ---
        // Nel percorso bound la transazione parte ESATTAMENTE qui, dopo lettura
        // tag / metadata enrichment e dopo una nuova revalidazione.
        if ($boundExecution) {
            if ($beforeWrite === null) {
                throw new RuntimeException(
                    'Bound execution requires a before-write callback.'
                );
            }

            $beforeWrite();

            if (!$this->db->inTransaction()) {
                throw new RuntimeException(
                    'Bound execution write phase requires an active transaction.'
                );
            }
        }

        $existing = null;
        $artistId = 0;

        if ($boundExecution) {
            if ($boundAction === 'RECONCILE') {
                $existing = $albumModel->getById((int)$boundTargetAlbumId);
                if (!$existing) {
                    throw new RuntimeException(
                        'Bound RECONCILE target disappeared before write: '
                        . (int)$boundTargetAlbumId
                    );
                }
                $artistId = (int)($existing['artist_id'] ?? 0);
            } else {
                // CREATE e' vincolante: risolve soltanto l'artista.
                // Nessun matcher album viene eseguito.
                $artistId = $preferLocalArtistByName
                    ? (int)$artistFoundByName
                    : $artistModel->findOrCreate($artist, $artistIdentityMbid);
                $existing = null;
            }
        } else {
        // Prima prova il legame gia' noto tramite source_path. In questo modo
        // una correzione manuale di artista/titolo non crea una seconda scheda
        // quando i tag embedded continuano a contenere valori sbagliati.
        if ($sourceLinkedAlbum !== null && !empty($sourceLinkedAlbum['id'])) {
            $existing = $albumModel->getById((int)$sourceLinkedAlbum['id']);
            if ($existing) {
                $artistId = (int)($existing['artist_id'] ?? 0);
            }
        }

        if (!$existing) {
            $artistId = $preferLocalArtistByName
                ? (int)$artistFoundByName
                : $artistModel->findOrCreate($artist, $artistIdentityMbid);

            $existing = $this->findScannerAlbumCandidate(
                $artistId,
                $artist,
                $title,
                $year,
                $externalMbid,
                $externalReleaseGroup,
                $externalMbidFromTags,
                $tracks
            );
        }
        }

        if ($existing) {
            // Album gia' in archivio: NON si duplica la scheda e NON si
            // sovrascrive una tracklist curata manualmente. Gli audio dello
            // scanner vengono associati alle tracce esistenti quando il match e'
            // affidabile; un audio manuale gia' presente sulla traccia ha priorita'.
            $albumId         = (int)$existing['id'];
            $entry['status'] = 'exists';

            // Su un album già presente aggiorniamo il formato scanner solo
            // quando il path dichiara davvero CD/Vinile/Musicassetta/Digital.
            // Cartelle generiche come complete/incoming usano Digital come fallback
            // per gli album nuovi, ma non devono aggiungerlo a una scheda esistente.
            if ($formatExplicit) {
                $albumModel->syncScannerFormat($albumId, $formatId);
            }

            $sameMbIdentity = false;
            if ($externalReleaseGroup !== null && !empty($existing['mb_release_group'])) {
                $sameMbIdentity = hash_equals(
                    strtolower((string)$existing['mb_release_group']),
                    strtolower($externalReleaseGroup)
                );
            } elseif ($externalMbid !== null && !empty($existing['mbid'])) {
                $sameMbIdentity = hash_equals(
                    strtolower((string)$existing['mbid']),
                    strtolower($externalMbid)
                );
            }

            if ($year !== null
                && !empty($existing['year'])
                && (int)$existing['year'] !== (int)$year) {
                $yearNote = $sameMbIdentity
                    ? 'release-group coincidente ma anno differente (archivio '
                        . (int)$existing['year'] . ', scanner ' . (int)$year . ')'
                    : 'album riconciliato ma anno differente (archivio '
                        . (int)$existing['year'] . ', scanner ' . (int)$year . ')';

                $entry['review_note'] = $this->appendReviewText($entry['review_note'], $yearNote);
                $this->updateReviewIfScannerOwned($albumId, $yearNote);
            }

            $this->maybeFillAlbumMetadataIfMissing($albumId, $tagGenre, $tagLabel, $year, $externalMbid, $externalReleaseGroup);
            $this->maybeSetCoverIfMissing($albumId, $coverSource, $externalCoverLocal, $externalCoverUrl);

            // Ripara solo artefatti inequivocabili prodotti dallo scanner:
            // album "X (X)" e titoli traccia contenenti due volte il titolo album.
            // Le tracce vengono ricostruite dal loro audio external gia' collegato
            // tramite track_id, senza fuzzy matching.
            $fixedAlbumTitle = $this->repairScannerAlbumTitle($albumId);
            if ($fixedAlbumTitle !== null) {
                $entry['title'] = $fixedAlbumTitle;
            }
            $this->repairScannerTrackTitlesFromExternal($albumId);

            $existingTracks = $this->uniqueTrackRows($trackModel->getByAlbum($albumId));

            // Se l'album esiste ma non ha ancora una tracklist, la crea dai tag
            // letti dallo scanner.
            if (empty($existingTracks) && !empty($tracks)) {
                $tl = [];
                foreach ($tracks as $t) {
                    $tl[] = ['title' => $t['title'], 'duration' => $t['duration']];
                }
                $trackModel->saveTracklist($albumId, $tl);
                $existingTracks = $this->uniqueTrackRows($trackModel->getByAlbum($albumId));
            }

            $trackMap = $this->matchExistingTracksForAlbumContext(
                $tracks,
                $existingTracks,
                $title,
                (string)($existing['title'] ?? '')
            );

            // Riparazione incrementale di una tracklist creata dallo scanner ma
            // rimasta incompleta perche' la watched folder era stata importata
            // durante una pausa del trasferimento.
            //
            // NON tocchiamo una tracklist manuale: il completamento e' consentito
            // solo quando:
            //   - ora lo scanner vede piu' tracce di quelle presenti nel DB;
            //   - TUTTE le tracce gia' presenti trovano un match affidabile;
            //   - l'album e' marcato come scanner/review;
            //   - ogni traccia esistente ha gia' un audio external associato.
            //
            // Gli ID delle tracce gia' presenti vengono passati esplicitamente a
            // saveTracklist(), quindi non vengono cancellati ne' sganciati dagli
            // audio. Vengono inserite soltanto le tracce che mancavano.
            if (
                count($tracks) > count($existingTracks)
                && $this->canExtendScannerTracklist($albumId, $existingTracks, $trackMap)
            ) {
                $tl = [];
                foreach ($tracks as $idx => $t) {
                    $row = [
                        'title'    => $t['title'],
                        'duration' => $t['duration'],
                    ];

                    if (isset($trackMap[$idx])) {
                        $row['id'] = (int)$trackMap[$idx];
                    }

                    $tl[] = $row;
                }

                $trackModel->saveTracklist($albumId, $tl);
                $existingTracks = $this->uniqueTrackRows($trackModel->getByAlbum($albumId));
                $trackMap = $this->matchExistingTracksForAlbumContext(
                    $tracks,
                    $existingTracks,
                    $title,
                    (string)($existing['title'] ?? '')
                );

                // Rimuove l'eventuale vecchia nota "N tracce non associate..."
                // riscrivendo la review corrente calcolata dai metadati.
                $this->updateReviewIfScannerOwned($albumId, $entry['review_note']);
            }

            $unmatched = 0;
            $deferredSources = [];

            foreach ($tracks as $idx => $t) {
                $trackId = isset($trackMap[$idx]) ? $trackMap[$idx] : null;
                if ($trackId === null) {
                    $unmatched++;
                    continue;
                }

                // Se il path e' invariato, importAudioFile gestisce skip/aggiornamento.
                // Se il path e' nuovo, la decisione non dipende piu' dal semplice
                // "trackHasAudio": distinguiamo managed, external ancora vivo e
                // external morto. Un external morto viene riallineato sul posto
                // riusando LO STESSO record e LO STESSO token pubblico.
                $sourceKnown = $this->audioSourcePathExists($importDir, $t['abs']);

                if (!$sourceKnown) {
                    $reconciled = $this->reconcileExistingTrackAudio(
                        $albumId,
                        $trackId,
                        $t['abs'],
                        $t['ext'],
                        $deferredSources
                    );

                    if ($reconciled === 'deferred') {
                        // Esiste ancora un external valido su un altro path. Non lo
                        // sostituiamo mentre e' raggiungibile: il worker manterra'
                        // questo album in riconciliazione e riprovera' dopo.
                        $entry['audio_deferred']++;
                        continue;
                    }

                    if ($reconciled !== null) {
                        $this->tallyAudio($entry, $reconciled);
                        continue;
                    }
                }

                $res = $this->importAudioFile($importDir, $albumId, $trackId, $t['abs'], $t['ext']);
                $this->tallyAudio($entry, $res);
            }

            $entry['deferred_sources'] = array_values(array_unique($deferredSources));

            if ($unmatched > 0) {
                $note = $unmatched . ' tracce non associate automaticamente alla tracklist esistente';
                $entry['review_note'] = $this->appendReviewText($entry['review_note'], $note);
                $this->updateReviewIfScannerOwned($albumId, $entry['review_note']);
            }

            if ($boundExecution) {
                $entry['unmatched_tracks'] = $unmatched;
            }

            // Cleanup negativo soltanto a riconciliazione conclusa. Se ci sono
            // tracce non abbinate o sorgenti DEFER, non si elimina nulla:
            // preserva il lifecycle V2.2 e il caso RECONCILE_TEST/EndSerenading.
            if ($unmatched === 0 && $entry['audio_deferred'] === 0) {
                $this->pruneMissingExternalAudio($albumId, $parts, $tracks);
            }

            return $entry;
        }

        // Album nuovo.
        $coverLocal = $externalCoverLocal !== null ? $externalCoverLocal : $this->storeCover($coverSource);
        $coverUrl   = $coverLocal === null ? $externalCoverUrl : null;

        $albumId = $albumModel->create([
            'artist_id'   => $artistId,
            'genre_id'    => $this->resolveOrCreateGenreId($tagGenre),
            'label_id'    => $this->resolveOrCreateLabelId($tagLabel),
            'format_id'   => $formatId,
            'title'       => $title,
            'year'        => $year,
            'condition'   => 'Very Good',
            'copies'      => 1,
            'notes'       => null,
            'cover_url'   => $coverUrl,
            'cover_local' => $coverLocal,
            'mbid'        => $externalMbid,
            'mb_release_group' => $externalReleaseGroup,
        ]);

        // Tabella ponte dei formati + marcatura revisione.
        $albumModel->syncScannerFormat($albumId, $formatId);
        $this->setReview($albumId, $reviewNote);

        // Tracklist (posizione = ordine calcolato).
        $tl = [];
        foreach ($tracks as $t) {
            $tl[] = ['title' => $t['title'], 'duration' => $t['duration']];
        }
        $trackModel->saveTracklist($albumId, $tl);

        // Rileggi le tracce salvate per mappare posizione => id traccia.
        $byPos = [];
        foreach ($trackModel->getByAlbum($albumId) as $row) {
            $byPos[(int)$row['position']] = (int)$row['id'];
        }

        if ($boundExecution && count($byPos) !== count($tracks)) {
            throw new RuntimeException(
                'Bound CREATE could not map every saved track position.'
            );
        }

        $pos = 0;
        foreach ($tracks as $t) {
            $pos++;
            $trackId = isset($byPos[$pos]) ? $byPos[$pos] : null;
            $res = $this->importAudioFile($importDir, $albumId, $trackId, $t['abs'], $t['ext']);
            $this->tallyAudio($entry, $res);
        }

        $entry['status'] = 'created';
        return $entry;
    }

    private function pathWithinRoot(string $path, string $root): bool
    {
        $path = rtrim(str_replace('\\', '/', $path), '/');
        $root = rtrim(str_replace('\\', '/', $root), '/');

        return $path === $root
            || strpos($path . '/', $root . '/') === 0;
    }

    private function journalCreatedFile(string $absolutePath): void
    {
        if ($this->filesystemJournal === null) {
            return;
        }

        $this->filesystemJournal->recordCreatedFile($absolutePath);
    }

    private function journalRelativeUploadFile(string $path): void
    {
        if ($this->filesystemJournal === null) {
            return;
        }

        $path = trim(str_replace('\\', '/', $path));
        if ($path === '') {
            return;
        }

        if (strpos($path, '/') === 0) {
            $candidate = $path;
        } elseif (defined('UPLOAD_PATH')) {
            $candidate = rtrim(str_replace('\\', '/', (string)UPLOAD_PATH), '/')
                . '/' . ltrim($path, '/');
        } else {
            return;
        }

        $real = realpath($candidate);
        if ($real === false || !is_file($real)) {
            return;
        }

        $real = str_replace('\\', '/', $real);

        if (defined('UPLOAD_PATH')) {
            $uploadRoot = realpath((string)UPLOAD_PATH);
            if ($uploadRoot !== false) {
                $uploadRoot = rtrim(str_replace('\\', '/', $uploadRoot), '/');
                if (!$this->pathWithinRoot($real, $uploadRoot)) {
                    return;
                }
            }
        }

        $this->filesystemJournal->recordCreatedFile($real);
    }

    // ==========================================================
    // FORMATO
    // ==========================================================

    /**
     * Risale dalla cartella dell'album verso la root di import.
     *
     * Ritorna sia l'id del formato sia la provenienza della decisione:
     * - explicit=true  => un antenato del path dichiara davvero il formato;
     * - explicit=false => nessun formato nel path, viene usato Digital come
     *                     fallback iniziale per gli album nuovi.
     *
     * @return array{id:int,explicit:bool}
     */
    private function resolveFormat(string $albumDir, string $importDir): array
    {
        $map       = $this->formats();
        $importDir = rtrim($importDir, '/');
        $dir       = dirname($albumDir);

        while ($dir !== '' && $dir !== '.' && $dir !== $importDir
               && strpos($dir . '/', $importDir . '/') === 0) {
            $canon = $this->canonicalFormat(basename($dir));
            if ($canon !== null && isset($map[$canon])) {
                return [
                    'id'       => (int)$map[$canon],
                    'explicit' => true,
                ];
            }
            $parent = dirname($dir);
            if ($parent === $dir) {
                break;
            }
            $dir = $parent;
        }

        if (isset($map['digital'])) {
            return [
                'id'       => (int)$map['digital'],
                'explicit' => false,
            ];
        }

        $first = reset($map);
        return [
            'id'       => $first !== false ? (int)$first : 0,
            'explicit' => false,
        ];
    }

    /**
     * Nome cartella => nome-formato canonico normalizzato, se riconducibile a
     * un formato presente nella tabella `formats`. Null altrimenti.
     */
    private function canonicalFormat(string $name): ?string
    {
        $n = $this->norm($name);
        if ($n === '') {
            return null;
        }

        $map   = $this->formats();
        $alias = [
            'vinile' => 'vinile', 'vinili' => 'vinile', 'vinyl' => 'vinile', 'lp' => 'vinile',
            '12"' => 'vinile', '7"' => 'vinile', '45 giri' => 'vinile', '33 giri' => 'vinile',
            'cd' => 'cd', 'cds' => 'cd', 'compact disc' => 'cd',
            'musicassetta' => 'musicassetta', 'musicassette' => 'musicassetta',
            'cassetta' => 'musicassetta', 'cassette' => 'musicassetta', 'mc' => 'musicassetta', 'k7' => 'musicassetta',
            'tape' => 'tape', 'tapes' => 'tape',
            'digital' => 'digital', 'digitale' => 'digital', 'flac' => 'digital',
            'web' => 'digital', 'mp3' => 'digital', 'lossless' => 'digital',
        ];

        if (isset($alias[$n])) {
            $canon = $alias[$n];
            if (isset($map[$canon])) {
                return $canon;
            }
            // Famiglia cassetta: ripiega sull'etichetta che esiste nel DB.
            if ($canon === 'tape' || $canon === 'musicassetta') {
                if (isset($map['musicassetta'])) {
                    return 'musicassetta';
                }
                if (isset($map['tape'])) {
                    return 'tape';
                }
            }
            return null;
        }

        // Nome cartella che coincide direttamente con un formato del DB.
        return isset($map[$n]) ? $n : null;
    }

    private function formats(): array
    {
        if ($this->formatMap !== null) {
            return $this->formatMap;
        }
        $this->formatMap   = [];
        $this->formatNames = [];
        $rows = $this->db->query("SELECT id, name FROM formats")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $id = (int)$r['id'];
            $this->formatMap[$this->norm($r['name'])] = $id;
            $this->formatNames[$id] = (string)$r['name'];
        }
        return $this->formatMap;
    }

    private function formatNameById(int $id): string
    {
        $this->formats();
        return isset($this->formatNames[$id]) ? $this->formatNames[$id] : '';
    }

    // ==========================================================
    // GENERE / ETICHETTA
    // ==========================================================

    /**
     * Risolve un genere esistente oppure lo crea quando arriva dai tag/API.
     * Il form manuale supporta gia' la creazione di nuovi generi; lo scanner
     * deve avere lo stesso comportamento, altrimenti un tag valido viene perso.
     */
    private function resolveOrCreateGenreId(string $genreName): ?int
    {
        $raw = $this->clip(trim($genreName), 60);
        if ($raw === '') {
            return null;
        }

        $key = strtolower($raw);
        if (array_key_exists($key, $this->genreCache) && $this->genreCache[$key] !== null) {
            return $this->genreCache[$key];
        }

        // Il nome del tag passa dal normalizzatore condiviso con il form:
        // varianti di grafia, nomi localizzati e generi multipli finiscono
        // sul genere già esistente; si crea un genere solo se niente
        // corrisponde, e un tag di solo rumore (dominio, "Unknown") non
        // assegna alcun genere. Istanza nuova a ogni nome non ancora in
        // cache, così vede anche i generi creati nel frattempo dal form.
        require_once __DIR__ . '/GenreNormalizer.php';
        $normalizer = new GenreNormalizer($this->db);
        $val = $normalizer->resolveId($raw, true);

        $this->genreCache[$key] = $val;
        return $val;
    }

    /**
     * Risolve un'etichetta esistente oppure la crea quando arriva dai tag/API.
     */
    private function resolveOrCreateLabelId(string $labelName): ?int
    {
        $raw = $this->clip(trim($labelName), 100);
        if ($raw === '') {
            return null;
        }

        $key = strtolower($raw);
        if (array_key_exists($key, $this->labelCache) && $this->labelCache[$key] !== null) {
            return $this->labelCache[$key];
        }

        $stmt = $this->db->prepare("SELECT id FROM labels WHERE LOWER(name) = LOWER(:n) LIMIT 1");
        $stmt->execute([':n' => $raw]);
        $id = $stmt->fetchColumn();

        if ($id === false) {
            $ins = $this->db->prepare("INSERT IGNORE INTO labels (name) VALUES (:n)");
            $ins->execute([':n' => $raw]);
            $stmt->execute([':n' => $raw]);
            $id = $stmt->fetchColumn();
        }

        $val = ($id !== false) ? (int)$id : null;
        $this->labelCache[$key] = $val;
        return $val;
    }

    /**
     * Per album gia' presenti completa SOLO campi mancanti. Non sovrascrive
     * metadati curati manualmente.
     */
    private function maybeFillAlbumMetadataIfMissing(
        int $albumId,
        string $genreName,
        string $labelName,
        ?int $year,
        ?string $mbid,
        ?string $releaseGroup
    ): void {
        $stmt = $this->db->prepare(
            "SELECT genre_id, label_id, year, mbid, mb_release_group FROM albums WHERE id = :id LIMIT 1"
        );
        $stmt->execute([':id' => $albumId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return;
        }

        $sets = [];
        $params = [':id' => $albumId];

        if (empty($row['genre_id']) && trim($genreName) !== '') {
            $genreId = $this->resolveOrCreateGenreId($genreName);
            if ($genreId !== null) {
                $sets[] = 'genre_id = :genre_id';
                $params[':genre_id'] = $genreId;
            }
        }

        if (empty($row['label_id']) && trim($labelName) !== '') {
            $labelId = $this->resolveOrCreateLabelId($labelName);
            if ($labelId !== null) {
                $sets[] = 'label_id = :label_id';
                $params[':label_id'] = $labelId;
            }
        }

        if (empty($row['year']) && $year !== null) {
            $sets[] = 'year = :year';
            $params[':year'] = $year;
        }

        if (empty($row['mbid']) && $mbid !== null && trim($mbid) !== '') {
            $sets[] = 'mbid = :mbid';
            $params[':mbid'] = trim($mbid);
        }

        if (empty($row['mb_release_group']) && $releaseGroup !== null && $this->isUuid($releaseGroup)) {
            $sets[] = 'mb_release_group = :mb_release_group';
            $params[':mb_release_group'] = strtolower(trim($releaseGroup));
        }

        if (!empty($sets)) {
            $sql = "UPDATE albums SET " . implode(', ', $sets) . " WHERE id = :id";
            $u = $this->db->prepare($sql);
            $u->execute($params);
        }
    }

    // ==========================================================
    // CARTELLE IGNORATE / FORMATO SCANNER
    // ==========================================================

    /**
     * Hash delle directory-album che l'utente ha eliminato volontariamente
     * dall'archivio lasciandole nella watched folder.
     *
     * @return array<string,bool>
     */
    private function ignoredAlbumPathHashes(): array
    {
        $out = [];
        $stmt = $this->db->query("SELECT path_hash FROM media_scan_ignored");
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $hash) {
            $hash = trim((string)$hash);
            if ($hash !== '') {
                $out[$hash] = true;
            }
        }
        return $out;
    }


    /**
     * Associa le tracce scansionate alle tracce gia' presenti nell'album.
     * Prima prova posizione+titolo normalizzato, poi un titolo univoco.
     * La chiave del risultato e' l'indice zero-based di $scannedTracks.
     */
    private function matchExistingTracks(array $scannedTracks, array $existingTracks): array
    {
        $map = [];
        $byPosition = [];
        $byTitle = [];
        $usedTrackIds = [];

        foreach ($existingTracks as $row) {
            $id = isset($row['id']) ? (int)$row['id'] : 0;
            if ($id <= 0) {
                continue;
            }

            $position = isset($row['position']) ? (int)$row['position'] : 0;
            if ($position > 0) {
                $byPosition[$position] = $row;
            }

            $titleKey = $this->normTrackTitle(isset($row['title']) ? (string)$row['title'] : '');
            if ($titleKey !== '') {
                if (!isset($byTitle[$titleKey])) {
                    $byTitle[$titleKey] = [];
                }
                $byTitle[$titleKey][] = $id;
            }
        }

        foreach ($scannedTracks as $idx => $track) {
            $position = $idx + 1;
            $scanTrackNum = isset($track['num']) ? (int)$track['num'] : 0;
            $scanTitle = isset($track['title']) ? (string)$track['title'] : '';
            $fileTitle = isset($track['filename_title']) ? (string)$track['filename_title'] : '';

            // 1) Posizione/numero coerenti + titolo sufficientemente simile.
            // Stessa soglia minima usata dal caricamento in blocco della UI:
            // sotto 0.30 un numero uguale NON basta a collegare due tracce.
            if (isset($byPosition[$position])) {
                $candidate = $byPosition[$position];
                $candidateId = (int)$candidate['id'];

                if (!isset($usedTrackIds[$candidateId])
                    && ($scanTrackNum <= 0 || $scanTrackNum === $position)) {
                    $candidateTitle = isset($candidate['title']) ? (string)$candidate['title'] : '';
                    $scoreTag  = $this->trackTitleSimilarity($scanTitle, $candidateTitle);
                    $scoreFile = $this->trackTitleSimilarity($fileTitle, $candidateTitle);
                    $score     = max($scoreTag, $scoreFile);

                    $overlap = max(
                        $this->trackTitleTokenOverlap($scanTitle, $candidateTitle),
                        $this->trackTitleTokenOverlap($fileTitle, $candidateTitle)
                    );

                    // Filename puramente numerico / titolo non disponibile:
                    // conserva il comportamento storico solo quando non esiste
                    // alcun testo significativo da confrontare.
                    // "Track 01" o un numero non sono titoli significativi.
                    $hasMeaningfulTitle = !$this->isGenericTrackTitle($scanTitle)
                        || !$this->isGenericTrackTitle($fileTitle);

                    // Il solo Levenshtein >=0.30 puo' produrre falsi positivi
                    // ("Glorious Day" vs "Holiday"). Richiediamo anche almeno
                    // meta' dei token del titolo piu corto in comune.
                    $safeTitleMatch = $score >= 0.30 && $overlap >= 0.50;

                    if ((!$hasMeaningfulTitle && $scanTrackNum === $position) || $safeTitleMatch) {
                        $map[$idx] = $candidateId;
                        $usedTrackIds[$candidateId] = true;
                        continue;
                    }
                }
            }

            // 2) Titolo normalizzato esatto e univoco.
            $exactKeys = [];
            foreach ([$scanTitle, $fileTitle] as $rawTitle) {
                $key = $this->normTrackTitle($rawTitle);
                if ($key !== '') {
                    $exactKeys[$key] = true;
                }
            }

            $matchedExact = false;
            foreach (array_keys($exactKeys) as $key) {
                if (!isset($byTitle[$key]) || count($byTitle[$key]) !== 1) {
                    continue;
                }
                $candidateId = (int)$byTitle[$key][0];
                if (isset($usedTrackIds[$candidateId])) {
                    continue;
                }

                $map[$idx] = $candidateId;
                $usedTrackIds[$candidateId] = true;
                $matchedExact = true;
                break;
            }
            if ($matchedExact) {
                continue;
            }

            // 3) Fallback fuzzy solo su un match chiaramente forte e univoco.
            // 0.70 e' la soglia "ok" gia' usata dal modale di upload massivo.
            $bestId = null;
            $bestScore = 0.0;
            $secondScore = 0.0;

            foreach ($existingTracks as $candidate) {
                $candidateId = isset($candidate['id']) ? (int)$candidate['id'] : 0;
                if ($candidateId <= 0 || isset($usedTrackIds[$candidateId])) {
                    continue;
                }

                $candidateTitle = isset($candidate['title']) ? (string)$candidate['title'] : '';
                $score = max(
                    $this->trackTitleSimilarity($scanTitle, $candidateTitle),
                    $this->trackTitleSimilarity($fileTitle, $candidateTitle)
                );

                if ($score > $bestScore) {
                    $secondScore = $bestScore;
                    $bestScore = $score;
                    $bestId = $candidateId;
                } elseif ($score > $secondScore) {
                    $secondScore = $score;
                }
            }

            if ($bestId !== null && $bestScore >= 0.70 && ($bestScore - $secondScore) >= 0.05) {
                $map[$idx] = $bestId;
                $usedTrackIds[$bestId] = true;
            }
        }

        return $map;
    }

    /**
     * Elimina eventuali duplicati prodotti dalla LEFT JOIN di Track::getByAlbum()
     * quando una traccia ha piu' record audio associati.
     *
     * @return array<int,array<string,mixed>>
     */
    private function uniqueTrackRows(array $rows): array
    {
        $out = [];
        $seen = [];

        foreach ($rows as $row) {
            $id = isset($row['id']) ? (int)$row['id'] : 0;
            if ($id <= 0 || isset($seen[$id])) {
                continue;
            }

            $seen[$id] = true;
            $out[] = $row;
        }

        return $out;
    }

    /**
     * Stabilisce se una tracklist parziale puo' essere completata in automatico
     * senza rischiare di riscrivere una tracklist manuale.
     *
     * Condizioni conservative:
     *   - ogni traccia gia' presente deve essere stata riconosciuta nel nuovo scan;
     *   - l'album deve essere marcato needs_review dallo scanner;
     *   - ogni traccia esistente deve avere almeno un audio external associato.
     */
    private function canExtendScannerTracklist(int $albumId, array $existingTracks, array $trackMap): bool
    {
        if ($albumId <= 0 || empty($existingTracks) || empty($trackMap)) {
            return false;
        }

        $existingIds = [];
        foreach ($existingTracks as $row) {
            $id = isset($row['id']) ? (int)$row['id'] : 0;
            if ($id > 0) {
                $existingIds[$id] = true;
            }
        }

        if (empty($existingIds)) {
            return false;
        }

        $matchedIds = [];
        foreach ($trackMap as $trackId) {
            $trackId = (int)$trackId;
            if ($trackId > 0) {
                $matchedIds[$trackId] = true;
            }
        }

        // Se anche una sola traccia esistente non e' riconosciuta, fermarsi:
        // potrebbe trattarsi di una tracklist modificata manualmente.
        if (count($matchedIds) !== count($existingIds)) {
            return false;
        }

        foreach ($existingIds as $id => $_) {
            if (!isset($matchedIds[$id])) {
                return false;
            }
        }

        $stmt = $this->db->prepare("
            SELECT
                a.needs_review,
                COUNT(DISTINCT t.id) AS track_count,
                COUNT(DISTINCT CASE
                    WHEN af.storage_type = 'external'
                     AND af.source_path IS NOT NULL
                     AND af.source_path <> ''
                    THEN t.id
                END) AS external_track_count
            FROM albums a
            JOIN tracks t
              ON t.album_id = a.id
            LEFT JOIN audio_files af
              ON af.track_id = t.id
            WHERE a.id = :album_id
            GROUP BY a.id, a.needs_review
            LIMIT 1
        ");
        $stmt->execute([':album_id' => $albumId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row || (int)($row['needs_review'] ?? 0) !== 1) {
            return false;
        }

        $trackCount = (int)($row['track_count'] ?? 0);
        $externalTrackCount = (int)($row['external_track_count'] ?? 0);

        return $trackCount === count($existingIds)
            && $externalTrackCount === $trackCount;
    }

    private function normTrackTitle(string $title): string
    {
        $title = trim($title);
        if ($title === '') {
            return '';
        }
        $title = function_exists('mb_strtolower') ? mb_strtolower($title, 'UTF-8') : strtolower($title);
        $title = str_replace(["\xE2\x80\x93", "\xE2\x80\x94", '_'], ' ', $title);
        $title = preg_replace('/[^\pL\pN]+/u', ' ', $title);
        $title = preg_replace('/\s+/u', ' ', (string)$title);
        return trim((string)$title);
    }

    private function trackTitleSimilarity(string $a, string $b): float
    {
        $na = $this->normTrackTitleForSimilarity($a);
        $nb = $this->normTrackTitleForSimilarity($b);

        if ($na === '' || $nb === '') {
            return 0.0;
        }
        if ($na === $nb) {
            return 1.0;
        }

        $dist = levenshtein($na, $nb);
        $maxLen = max(strlen($na), strlen($nb));
        if ($maxLen <= 0) {
            return 1.0;
        }

        $score = 1.0 - ($dist / $maxLen);

        // Suffissi descrittivi (remix, edition, label note...) non devono
        // annullare un titolo che contiene integralmente l'altro.
        $shorter = strlen($na) <= strlen($nb) ? $na : $nb;
        $longer  = strlen($na) > strlen($nb) ? $na : $nb;
        if ($shorter !== '' && strpos($longer, $shorter) !== false) {
            $score = max($score, strlen($shorter) / max(1, strlen($longer)));
        }

        return max(0.0, min(1.0, $score));
    }

    private function trackTitleTokenOverlap(string $a, string $b): float
    {
        $na = $this->normTrackTitleForSimilarity($a);
        $nb = $this->normTrackTitleForSimilarity($b);

        if ($na === '' || $nb === '') {
            return 0.0;
        }

        $ta = array_values(array_unique(array_filter(explode(' ', $na), 'strlen')));
        $tb = array_values(array_unique(array_filter(explode(' ', $nb), 'strlen')));

        if (empty($ta) || empty($tb)) {
            return 0.0;
        }

        $common = array_intersect($ta, $tb);
        return count($common) / min(count($ta), count($tb));
    }

    private function normTrackTitleForSimilarity(string $title): string
    {
        $title = trim($title);
        if ($title === '') {
            return '';
        }

        if (function_exists('iconv')) {
            $ascii = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $title);
            if ($ascii !== false) {
                $title = $ascii;
            }
        }

        $title = strtolower($title);
        $title = preg_replace('/\.(mp3|flac|wav|aac|ogg)$/i', '', $title);
        $title = preg_replace('/[^a-z0-9]+/', ' ', (string)$title);
        $title = preg_replace('/\s+/', ' ', (string)$title);
        return trim((string)$title);
    }

    /**
     * MP3 e FLAC con identico nome-base nella stessa directory sono due encoding
     * della stessa traccia. Lo scanner preferisce FLAC ma non cancella file.
     */
    /**
     * Resolve the ordering coordinates used by the scanner for one audio file.
     *
     * Explicit CD1/CD2/Disc N folders are authoritative album-part boundaries.
     * When an embedded DISCNUMBER contradicts that structural boundary, the
     * tag must not move the file to another disc. In that conflict case the
     * leading track number from the filename is preferred when available,
     * because real-world broken tags can also restart TRACKNUMBER incorrectly.
     *
     * Ordinary/flat folders preserve the historical tag-first behaviour.
     *
     * @return array{disc:int,track:?int}
     */
    private function resolveScannerTrackOrder(
        int $partDisc,
        bool $explicitDiscPart,
        ?int $tagDisc,
        ?int $tagTrack,
        ?int $filenameTrack
    ): array {
        $disc = max(1, $partDisc);
        $tagDisc = $tagDisc !== null && $tagDisc > 0 ? (int)$tagDisc : null;
        $trackNum = $tagTrack !== null ? (int)$tagTrack : null;
        $filenameTrack = $filenameTrack !== null ? (int)$filenameTrack : null;

        if ($explicitDiscPart) {
            if (
                $tagDisc !== null
                && $tagDisc !== $disc
                && $filenameTrack !== null
            ) {
                $trackNum = $filenameTrack;
            }
        } elseif ($tagDisc !== null && $disc === 1) {
            $disc = $tagDisc;
        }

        if ($trackNum === null) {
            $trackNum = $filenameTrack;
        }

        return [
            'disc' => $disc,
            'track' => $trackNum,
        ];
    }

    private function deduplicateTrackCandidates(array $candidates): array
    {
        $out = [];
        $indexByKey = [];

        foreach ($candidates as $candidate) {
            $abs = isset($candidate['abs']) ? (string)$candidate['abs'] : '';
            if ($abs === '') {
                continue;
            }

            $dir  = str_replace('\\', '/', dirname($abs));
            $stem = pathinfo(basename($abs), PATHINFO_FILENAME);
            $stemKey = function_exists('mb_strtolower')
                ? mb_strtolower($stem, 'UTF-8')
                : strtolower($stem);

            $key = $dir . "\0" . $stemKey;

            if (!isset($indexByKey[$key])) {
                $indexByKey[$key] = count($out);
                $out[] = $candidate;
                continue;
            }

            $idx = $indexByKey[$key];
            $current = $out[$idx];

            if ($this->audioFormatPriority((string)($candidate['ext'] ?? ''))
                > $this->audioFormatPriority((string)($current['ext'] ?? ''))) {
                $out[$idx] = $candidate;
            }
        }

        return array_values($out);
    }

    private function audioFormatPriority(string $ext): int
    {
        $ext = strtolower(trim($ext));
        if ($ext === 'flac') {
            return 20;
        }
        if ($ext === 'mp3') {
            return 10;
        }
        return 0;
    }

    /**
     * Mantiene i tag come fonte primaria, ma se il TITLE incorpora ripetutamente
     * il titolo album (artefatto osservato su alcuni file) usa il filename pulito.
     */

    private function chooseScannedTrackTitle(string $tagTitle, string $filenameTitle, string $albumTitle): string

    {

        $tagTitle      = trim($tagTitle);

        $filenameTitle = trim($filenameTitle);

        $albumTitle    = trim($albumTitle);

        // Some rips store the complete source filename in TITLE. Normalize only
        // the strict "Artist - Album - NN - Track" convention; leave every other
        // tagged title untouched.
        $compoundTag = $this->compoundTrackLabelParts($tagTitle);
        if ($compoundTag !== null) {
            $tagTitle = (string)$compoundTag['title'];
        }


        if ($tagTitle === '') {

            return $filenameTitle;

        }

        if ($filenameTitle === '') {

            return $tagTitle;

        }


        $tagNorm  = $this->normTrackTitle($tagTitle);

        $fileNorm = $this->normTrackTitle($filenameTitle);

        if ($tagNorm !== '' && $tagNorm === $fileNorm) {

            return $tagTitle;

        }


        $albumNorm = $this->normTrackTitle($this->cleanRepeatedParentheticalTitle($albumTitle));

        $baseNorm  = $this->baseFilenameTitleForComparison($filenameTitle);


        // Caso osservato: "Track (Album) (Album)" oppure "Track (Album)".

        // Richiediamo anche che il titolo del filename inizi con la stessa parte

        // significativa della traccia, cosi' un tag scorretto non fa scegliere un

        // filename non correlato.

        if ($albumNorm !== '' && $baseNorm !== ''

            && strpos($tagNorm, $baseNorm) === 0

            && strpos($tagNorm, $albumNorm) !== false) {

            return $filenameTitle;

        }


        return $tagTitle;

    }

    /**
     * Parte significativa del titolo filename, senza eventuali qualificatori
     * finali tra parentesi/quadro. Usata solo per confronti conservativi.
     */
    private function baseFilenameTitleForComparison(string $title): string
    {
        $base = trim($title);
        if ($base === '') {
            return '';
        }

        $base = preg_replace('/(?:\s*[\(\[][\s\S]*?[\)\]])+\s*$/u', '', $base);
        $base = trim((string)$base);
        if ($base === '') {
            $base = trim($title);
        }

        return $this->normTrackTitle($base);
    }


    /**
     * Corregge esclusivamente il pattern "Titolo (Titolo)".
     */

    private function cleanRepeatedParentheticalTitle(string $title): string

    {

        $title = trim($title);

        if ($title === '' || substr($title, -1) !== ')') {

            return $title;

        }


        $pos = strrpos($title, ' (');

        if ($pos === false) {

            return $title;

        }


        $prefix = trim(substr($title, 0, $pos));

        $inside = trim(substr($title, $pos + 2, -1));

        if ($prefix !== '' && $this->normTrackTitle($prefix) === $this->normTrackTitle($inside)) {

            return $prefix;

        }


        return $title;

    }

    /**
     * Lookup specifico dello scanner. source_path viene risolto prima di
     * entrare qui; poi MBID release esatto, release-group come supporto e
     * titolo/anno/tracklist come conferma conservativa.
     */
    /** Titolo album senza la parte finale tra parentesi, ridotto a lettere e cifre. */
    private function scannerAlbumBaseKey(string $title): string
    {
        $t = trim($title);
        $t = preg_replace('/\s*[\(\[][^\)\]]*[\)\]]\s*$/u', '', $t) ?? $t;
        $t = function_exists('mb_strtolower') ? mb_strtolower($t, 'UTF-8') : strtolower($t);
        return (string)preg_replace('/[^\pL\pN]+/u', '', $t);
    }

    /** Titoli che non identificano il brano: "Track 01", "Traccia 3", "05". */
    private function isGenericTrackTitle(string $title): bool
    {
        $t = $this->normTrackTitle($title);
        return $t === ''
            || (bool)preg_match('/^(track|traccia|pista|piste|titel)?\s*\d+$/u', $t);
    }

    /**
     * Verifica conservativa usata per l'identita' album quando il release MBID
     * non coincide. In questo fallback la tracklist e' una condizione obbligatoria:
     * stesso numero di tracce, stessi titoli normalizzati, stesso ordine.
     *
     * Le durate non fanno parte dell'identita': release/API diverse possono
     * riportare arrotondamenti o valori differenti per la stessa sequenza.
     */
    private function scannerTracklistsExactlyEquivalent(array $scannedTracks, array $existingTracks): bool
    {
        $scannedTracks = array_values($scannedTracks);
        $existingTracks = array_values($existingTracks);

        $count = count($scannedTracks);
        if ($count === 0 || $count !== count($existingTracks)) {
            return false;
        }

        for ($i = 0; $i < $count; $i++) {
            $scannedTitle = $this->normTrackTitle((string)($scannedTracks[$i]['title'] ?? ''));
            $existingTitle = $this->normTrackTitle((string)($existingTracks[$i]['title'] ?? ''));

            if ($scannedTitle === '' || $existingTitle === '' || $scannedTitle !== $existingTitle) {
                return false;
            }
        }

        return true;
    }

    /**
     * Estrae il qualificatore editoriale finale da un titolo traccia, ad esempio
     * "The 2025 Remixes" da "Waves (The 2025 Remixes)".
     *
     * Ritorna una chiave normalizzata oppure stringa vuota se il titolo non ha
     * un qualificatore finale tra parentesi tonde o quadre.
     */
    private function scannerTrailingQualifierKey(string $title): string
    {
        $title = trim($title);
        if ($title === '') {
            return '';
        }

        if (!preg_match('/\s*[\(\[]([^\)\]]+)[\)\]]\s*$/u', $title, $m)) {
            return '';
        }

        return $this->normTrackTitle((string)$m[1]);
    }

    /**
     * Rimuove il qualificatore finale soltanto quando coincide con quello atteso.
     * Non modifica mai il valore persistito: viene usato solo su copie temporanee
     * delle tracce durante il matching strutturale.
     */
    private function stripScannerTrailingQualifier(string $title, string $qualifierKey): string
    {
        $title = trim($title);
        if ($title === '' || $qualifierKey === '') {
            return $title;
        }

        if (!preg_match('/^(.*?)(?:\s*[\(\[]([^\)\]]+)[\)\]])\s*$/u', $title, $m)) {
            return $title;
        }

        if ($this->normTrackTitle((string)$m[2]) !== $qualifierKey) {
            return $title;
        }

        $base = trim((string)$m[1]);
        return $base !== '' ? $base : $title;
    }

    /**
     * Fallback strettamente editoriale per varianti di tracklist.
     *
     * Viene accettato soltanto se:
     *   - scanner e archivio hanno lo stesso numero di tracce;
     *   - TUTTE le tracce scanner espongono lo stesso qualificatore finale
     *     (dal tag oppure dal filename);
     *   - quel qualificatore compare sia nel titolo album scanner sia nel titolo
     *     album gia' presente;
     *   - rimosso solo quel qualificatore su copie temporanee, la tracklist viene
     *     associata completamente 1:1 dal matcher gia' esistente.
     *
     * Serve per casi come:
     *   "Waves (The 2025 Remixes)" <-> "Waves"
     * quando entrambe le schede album dichiarano "The 2025 Remixes".
     */
    private function scannerEditionTrackMap(
        array $scannedTracks,
        array $existingTracks,
        string $scannedAlbumTitle,
        string $candidateAlbumTitle
    ): array {
        $scannedTracks  = array_values($scannedTracks);
        $existingTracks = array_values($existingTracks);

        $count = count($scannedTracks);
        if ($count === 0 || $count !== count($existingTracks)) {
            return [];
        }

        $qualifierKey = '';
        foreach ($scannedTracks as $track) {
            $q = $this->scannerTrailingQualifierKey((string)($track['title'] ?? ''));
            if ($q === '') {
                $q = $this->scannerTrailingQualifierKey((string)($track['filename_title'] ?? ''));
            }
            if ($q === '') {
                return [];
            }
            if ($qualifierKey === '') {
                $qualifierKey = $q;
            } elseif ($q !== $qualifierKey) {
                return [];
            }
        }

        if ($qualifierKey === '') {
            return [];
        }

        $scannerAlbumKey   = $this->normTrackTitle($scannedAlbumTitle);
        $candidateAlbumKey = $this->normTrackTitle($candidateAlbumTitle);

        if ($scannerAlbumKey === '' || $candidateAlbumKey === ''
            || strpos($scannerAlbumKey, $qualifierKey) === false
            || strpos($candidateAlbumKey, $qualifierKey) === false) {
            return [];
        }

        $normalizedTracks = [];
        foreach ($scannedTracks as $track) {
            $copy = $track;
            $copy['title'] = $this->stripScannerTrailingQualifier(
                (string)($track['title'] ?? ''),
                $qualifierKey
            );
            $copy['filename_title'] = $this->stripScannerTrailingQualifier(
                (string)($track['filename_title'] ?? ''),
                $qualifierKey
            );
            $normalizedTracks[] = $copy;
        }

        $map = $this->matchExistingTracks($normalizedTracks, $existingTracks);
        return count($map) === $count ? $map : [];
    }

    private function scannerTracklistsEditionEquivalent(
        array $scannedTracks,
        array $existingTracks,
        string $scannedAlbumTitle,
        string $candidateAlbumTitle
    ): bool {
        $count = count($scannedTracks);
        if ($count === 0) {
            return false;
        }

        return count($this->scannerEditionTrackMap(
            $scannedTracks,
            $existingTracks,
            $scannedAlbumTitle,
            $candidateAlbumTitle
        )) === $count;
    }

    /**
     * Una volta che l'album e' stato riconosciuto, riusa lo stesso fallback
     * editoriale anche per associare gli audio alle tracce esistenti.
     *
     * Il matcher generale resta invariato. Il fallback viene accettato soltanto
     * se produce una mappa completa 1:1 secondo le stesse regole conservative
     * usate dall'identita' album.
     */
    private function matchExistingTracksForAlbumContext(
        array $scannedTracks,
        array $existingTracks,
        string $scannedAlbumTitle,
        string $candidateAlbumTitle
    ): array {
        $map = $this->matchExistingTracks($scannedTracks, $existingTracks);

        if (!empty($scannedTracks) && count($map) === count($scannedTracks)) {
            return $map;
        }

        $editionMap = $this->scannerEditionTrackMap(
            $scannedTracks,
            $existingTracks,
            $scannedAlbumTitle,
            $candidateAlbumTitle
        );

        return !empty($editionMap) ? $editionMap : $map;
    }

    private function findScannerAlbumCandidate(
        int $artistId,
        string $artistName,
        string $title,
        ?int $year,
        ?string $mbid,
        ?string $releaseGroup,
        bool $mbidFromTags,
        array $scannedTracks
    ): ?array {
        if ($artistId <= 0 || trim($title) === '') {
            return null;
        }

        $mbid = strtolower(trim((string)$mbid));
        if (!$this->isUuid($mbid)) {
            $mbid = '';
        }

        $releaseGroup = strtolower(trim((string)$releaseGroup));
        if (!$this->isUuid($releaseGroup)) {
            $releaseGroup = '';
        }

        $candidates = [];
        $seenIds = [];

        // Release-group: amplia il set di candidate ma NON decide da solo.
        // Dati reali verificati: release diverse possono condividere lo stesso
        // gruppo (Marlene Kuntz, OK Computer/OKNOTOK).
        if ($releaseGroup !== '') {
            $rgStmt = $this->db->prepare("
                SELECT id, artist_id, title, year, mbid, mb_release_group
                FROM albums
                WHERE artist_id = :artist_id
                  AND mb_release_group = :release_group
                ORDER BY id ASC
            ");
            $rgStmt->execute([
                ':artist_id'     => $artistId,
                ':release_group' => $releaseGroup,
            ]);
            foreach ($rgStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $id = (int)($row['id'] ?? 0);
                if ($id > 0 && !isset($seenIds[$id])) {
                    $seenIds[$id] = true;
                    $candidates[] = $row;
                }
            }
        }

        $titleBaseKey = $this->scannerAlbumBaseKey($title);
        $stmt = $this->db->prepare("
            SELECT id, artist_id, title, year, mbid, mb_release_group
            FROM albums
            WHERE artist_id = :artist_id
            ORDER BY id ASC
        ");
        $stmt->execute([':artist_id' => $artistId]);

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $id = (int)($row['id'] ?? 0);
            if ($id <= 0 || isset($seenIds[$id])) {
                continue;
            }
            if ($titleBaseKey === ''
                || $this->scannerAlbumBaseKey((string)($row['title'] ?? '')) !== $titleBaseKey) {
                continue;
            }
            $seenIds[$id] = true;
            $candidates[] = $row;
        }

        if ($mbid !== '') {
            $m = $this->db->prepare("
                SELECT id, artist_id, title, year, mbid, mb_release_group
                FROM albums
                WHERE artist_id = :artist_id
                  AND mbid = :mbid
                ORDER BY id ASC
                LIMIT 2
            ");
            $m->execute([
                ':artist_id' => $artistId,
                ':mbid'      => $mbid,
            ]);
            foreach ($m->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $id = (int)($row['id'] ?? 0);
                if ($id > 0 && !isset($seenIds[$id])) {
                    $seenIds[$id] = true;
                    $candidates[] = $row;
                }
            }
        }

        if (empty($candidates)) {
            return null;
        }

        $ranked = [];

        foreach ($candidates as $row) {
            $candidateId = (int)$row['id'];
            $candidateYear = !empty($row['year']) ? (int)$row['year'] : null;

            $candidateMbid = strtolower(trim((string)($row['mbid'] ?? '')));
            if (!$this->isUuid($candidateMbid)) {
                $candidateMbid = '';
            }
            $candidateGroup = strtolower(trim((string)($row['mb_release_group'] ?? '')));
            if (!$this->isUuid($candidateGroup)) {
                $candidateGroup = '';
            }

            $exactRelease = $mbid !== ''
                && $candidateMbid !== ''
                && hash_equals($mbid, $candidateMbid);
            $sameGroupCandidate = $releaseGroup !== ''
                && $candidateGroup !== ''
                && hash_equals($releaseGroup, $candidateGroup);

            // Un release-group differente non viene scartato prima di leggere
            // la tracklist. L'eventuale eccezione cross-group viene valutata piu'
            // avanti con un controllo editoriale completo e molto restrittivo.

            $sameTitleBase = $titleBaseKey !== ''
                && $this->scannerAlbumBaseKey((string)($row['title'] ?? '')) === $titleBaseKey;

            $trackStmt = $this->db->prepare("
                SELECT id, position, title
                FROM tracks
                WHERE album_id = :album_id
                ORDER BY position ASC, id ASC
            ");
            $trackStmt->execute([':album_id' => $candidateId]);
            $existingTracks = $trackStmt->fetchAll(PDO::FETCH_ASSOC);

            $trackRatio = null;
            $trackCountRatio = null;
            $fullTrackMatch = false;
            $editionTrackMatch = false;
            $strictTrackMatch = $this->scannerTracklistsExactlyEquivalent($scannedTracks, $existingTracks);
            if (!empty($existingTracks) && !empty($scannedTracks)) {
                $map = $this->matchExistingTracks($scannedTracks, $existingTracks);

                $existingCount = count($existingTracks);
                $scannedCount = count($scannedTracks);
                $minCount = min($existingCount, $scannedCount);
                $maxCount = max($existingCount, $scannedCount);

                if ($minCount > 0) {
                    $matched = count($map);
                    $required = $minCount <= 2 ? $minCount : (int)ceil($minCount * 0.60);
                    $trackRatio = $matched / $minCount;
                    $trackCountRatio = $maxCount > 0 ? ($minCount / $maxCount) : null;
                    $fullTrackMatch = $existingCount === $scannedCount
                        && $matched === $existingCount;

                    // Fallback editoriale, valutato soltanto se i matcher ordinari
                    // non hanno gia' riconosciuto l'intera tracklist. E' indipendente
                    // dal release-group (vuoto, uguale o diverso) e non modifica le
                    // soglie del matcher generale: rimuove solo un qualificatore
                    // editoriale comune a TUTTE le tracce e presente in entrambi i
                    // titoli album (es. "The 2025 Remixes").
                    if (!$strictTrackMatch
                        && !$fullTrackMatch
                        && $sameTitleBase) {
                        $editionTrackMatch = $this->scannerTracklistsEditionEquivalent(
                            $scannedTracks,
                            $existingTracks,
                            $title,
                            (string)($row['title'] ?? '')
                        );
                    }

                    // Se il fallback editoriale ha verificato l'intera tracklist 1:1,
                    // non scartare il candidato soltanto perche' il matcher ordinario
                    // resta sotto la soglia minima.
                    if (!$exactRelease && $matched < $required && !$editionTrackMatch) {
                        continue;
                    }
                }
            }

            $yearDiff = ($year !== null && $candidateYear !== null)
                ? abs($year - $candidateYear)
                : null;
            $differentKnownRelease = $mbid !== ''
                && $candidateMbid !== ''
                && !$exactRelease;

            if (!$exactRelease) {
                // Qualunque fallback diverso dal release MBID esatto deve essere
                // confermato dai dati locali reali. Il fatto che il MBID provenga
                // dai tag o dal lookup API non puo' scavalcare anno/tracklist.
                //
                // Regola conservativa sul concetto di ALBUM LOGICO:
                //   - tracklist completa e associabile 1:1 in modo affidabile;
                //     il match letterale resta il segnale piu' forte, ma una
                //     variante editoriale del titolo non deve scartare un album
                //     quando tutte le tracce sono comunque abbinate;
                //   - inoltre deve coincidere il titolo-base OPPURE il release-group.
                //
                // L'anno non e' una chiave di identita': una scheda manuale puo'
                // avere un anno di stampa diverso dall'anno canonico dell'album.
                // Un year mismatch resta disponibile come warning/ranking, ma non
                // puo' annullare una tracklist completa gia' verificata.
                //
                // Questo copre alias reali dello stesso album (es. "The Beatles"
                // / "The White Album") e release/edizioni diverse senza rendere
                // il release-group, da solo, una prova sufficiente di identita'.
                $structuralTrackMatch = $strictTrackMatch || $fullTrackMatch || $editionTrackMatch;

                $structuralIdentity = $structuralTrackMatch
                    && ($sameTitleBase || $sameGroupCandidate);

                if (!$structuralIdentity) {
                    continue;
                }

                // Release-group diversi restano normalmente un veto.
                // L'unica eccezione e' il caso editoriale verificato sopra:
                // stesso titolo-base, stesso numero di tracce, qualificatore
                // comune all'intera tracklist e match 1:1 completo.
                if ($releaseGroup !== ''
                    && $candidateGroup !== ''
                    && !$sameGroupCandidate
                    && !$editionTrackMatch) {
                    continue;
                }
            }

            $score = 1.0;
            if ($exactRelease) {
                $score += 1000.0;
            } elseif ($sameGroupCandidate) {
                $score += 50.0;
            }
            if ($strictTrackMatch) {
                $score += 100.0;
            } elseif ($fullTrackMatch || $editionTrackMatch) {
                $score += 80.0;
            } elseif ($trackRatio !== null) {
                $score += 40.0 * $trackRatio;
                if ($trackCountRatio !== null) {
                    $score += 10.0 * $trackCountRatio;
                }
            }
            if ($yearDiff === 0) {
                $score += 20.0;
            } elseif ($yearDiff === 1) {
                $score += 10.0;
            }
            if ($sameTitleBase) {
                $score += 5.0;
            }
            if ($this->normTrackTitle((string)($row['title'] ?? ''))
                === $this->normTrackTitle($title)) {
                $score += 1.0;
            }

            $ranked[] = [
                'row'                     => $row,
                'score'                   => $score,
                'full_track_match'        => $fullTrackMatch,
                'edition_track_match'     => $editionTrackMatch,
                'strict_track_match'      => $strictTrackMatch,
                'exact_release'           => $exactRelease,
                'different_known_release' => $differentKnownRelease,
            ];
        }

        if (empty($ranked)) {
            return null;
        }

        usort($ranked, function ($a, $b) {
            if (abs((float)$a['score'] - (float)$b['score']) < 0.0001) {
                return (int)$a['row']['id'] <=> (int)$b['row']['id'];
            }
            return ($a['score'] < $b['score']) ? 1 : -1;
        });

        if (count($ranked) > 1
            && abs((float)$ranked[0]['score'] - (float)$ranked[1]['score']) < 0.0001) {
            if ($ranked[0]['exact_release'] && $ranked[1]['exact_release']) {
                return $ranked[0]['row'];
            }
            if ($ranked[0]['different_known_release']
                || $ranked[1]['different_known_release']) {
                return null;
            }
            if (!empty($ranked[0]['strict_track_match']) && empty($ranked[1]['strict_track_match'])) {
                return $ranked[0]['row'];
            }
            if ($ranked[0]['full_track_match'] && $ranked[1]['full_track_match']) {
                return $ranked[0]['row'];
            }
            return null;
        }

        return $ranked[0]['row'];
    }

    /**
     * Carica ESCLUSIVAMENTE il target gia' deciso da AlbumIdentityResolver.
     * Nessun fallback o secondo album matching.
     *
     * @return array<string,mixed>|null
     */
    private function loadBoundAlbumContext(int $albumId): ?array
    {
        if ($albumId <= 0) {
            return null;
        }

        $stmt = $this->db->prepare("
            SELECT a.id, a.artist_id, a.genre_id, a.label_id, a.format_id,
                   a.title, a.year, a.cover_local, a.cover_url,
                   a.mbid, a.mb_release_group,
                   ar.name AS artist_name
            FROM albums a
            JOIN artists ar ON ar.id = a.artist_id
            WHERE a.id = :id
            LIMIT 1
        ");
        $stmt->execute([':id' => $albumId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ?: null;
    }

    /**
     * Cerca un album gia' collegato ad almeno uno dei file scansionati tramite
     * source_path. Se i path puntano a piu' album diversi non prende decisioni.
     *
     * @return array<string,mixed>|null
     */
    private function findExistingAlbumBySourcePaths(string $importDir, array $tracks): ?array
    {
        $stmt = $this->db->prepare("
            SELECT DISTINCT af.album_id
            FROM audio_files af
            WHERE af.album_id IS NOT NULL
              AND af.source_path IS NOT NULL
              AND (af.source_path = :source_path OR af.source_path = :legacy_rel)
            LIMIT 2
        ");

        $albumIds = [];

        foreach ($tracks as $track) {
            if (empty($track['abs'])) {
                continue;
            }

            $srcAbs = (string)$track['abs'];
            $stmt->execute([
                ':source_path' => $this->sourcePathForDb($srcAbs),
                ':legacy_rel'  => $this->relPath($importDir, $srcAbs),
            ]);

            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $albumId) {
                $albumId = (int)$albumId;
                if ($albumId > 0) {
                    $albumIds[$albumId] = true;
                }
            }

            if (count($albumIds) > 1) {
                return null;
            }
        }

        if (count($albumIds) !== 1) {
            return null;
        }

        $albumId = (int)array_key_first($albumIds);
        $albumStmt = $this->db->prepare("
            SELECT a.id, a.artist_id, a.title, a.year, ar.name AS artist_name
            FROM albums a
            JOIN artists ar ON ar.id = a.artist_id
            WHERE a.id = :id
            LIMIT 1
        ");
        $albumStmt->execute([':id' => $albumId]);
        $row = $albumStmt->fetch(PDO::FETCH_ASSOC);

        return $row ?: null;
    }

    /**
     * Riconosce in modo conservativo lo spostamento fisico di un album gia'
     * indicizzato quando i source_path precedenti sono diventati orfani.
     *
     * source_hash NON diventa una chiave globale di deduplica. Viene usato qui
     * soltanto come prova di relocation, con queste guardie obbligatorie:
     *   - il vecchio external non deve essere piu' raggiungibile;
     *   - l'intero insieme dei fingerprint del nuovo gruppo deve coincidere con
     *     l'intero insieme dei fingerprint dell'album precedente;
     *   - un solo album locale deve soddisfare tutte le condizioni;
     *   - per album con un solo fingerprint si richiedono anche artista,
     *     titolo-base e anno compatibili, per evitare collisioni deboli.
     *
     * Il primo hash viene usato come probe per restringere i candidati; gli
     * altri file vengono hashati solo se il DB contiene realmente una possibile
     * sorgente precedente. In questo modo i nuovi album normali non pagano il
     * costo di hashare due volte l'intera directory.
     *
     * @return array<string,mixed>|null
     */
    private function findExistingAlbumByRelocatedExternalFingerprints(
        array $tracks,
        string $artist,
        string $title,
        ?int $year
    ): ?array {
        if (empty($tracks)) {
            return null;
        }

        // Scegli come probe il file piu' piccolo: e' sufficiente per interrogare
        // il DB e minimizza il costo nel caso comune di album realmente nuovo.
        $probeAbs = '';
        $probeSize = null;

        foreach ($tracks as $track) {
            $abs = trim((string)($track['abs'] ?? ''));
            if ($abs === '' || !is_file($abs) || !is_readable($abs)) {
                return null;
            }

            $size = @filesize($abs);
            if ($size === false) {
                return null;
            }

            $size = (int)$size;
            if ($probeAbs === '' || $probeSize === null || $size < $probeSize) {
                $probeAbs = $abs;
                $probeSize = $size;
            }
        }

        if ($probeAbs === '') {
            return null;
        }

        $probeHash = @sha1_file($probeAbs);
        if ($probeHash === false || $probeHash === '') {
            return null;
        }
        $probeHash = strtolower($probeHash);

        $probeStmt = $this->db->prepare("
            SELECT DISTINCT album_id
            FROM audio_files
            WHERE storage_type = 'external'
              AND album_id IS NOT NULL
              AND source_hash = :source_hash
            ORDER BY album_id ASC
        ");
        $probeStmt->execute([':source_hash' => $probeHash]);

        $candidateIds = [];
        foreach ($probeStmt->fetchAll(PDO::FETCH_COLUMN) as $candidateId) {
            $candidateId = (int)$candidateId;
            if ($candidateId > 0) {
                $candidateIds[$candidateId] = true;
            }
        }

        if (empty($candidateIds)) {
            return null;
        }

        // Calcolato solo se il probe ha trovato almeno un candidato storico.
        $scannedHashes = [$probeHash => true];
        foreach ($tracks as $track) {
            $abs = trim((string)($track['abs'] ?? ''));
            if ($abs === $probeAbs) {
                continue;
            }

            $hash = @sha1_file($abs);
            if ($hash === false || $hash === '') {
                return null;
            }
            $scannedHashes[strtolower($hash)] = true;
        }

        $audioStmt = $this->db->prepare("
            SELECT id, source_hash, source_path
            FROM audio_files
            WHERE album_id = :album_id
              AND storage_type = 'external'
            ORDER BY id ASC
        ");
        $albumStmt = $this->db->prepare("
            SELECT a.id, a.artist_id, a.title, a.year, ar.name AS artist_name
            FROM albums a
            JOIN artists ar ON ar.id = a.artist_id
            WHERE a.id = :id
            LIMIT 1
        ");

        $matched = [];

        foreach (array_keys($candidateIds) as $candidateId) {
            $audioStmt->execute([':album_id' => $candidateId]);
            $audioRows = $audioStmt->fetchAll(PDO::FETCH_ASSOC);
            if (empty($audioRows)) {
                continue;
            }

            $oldHashes = [];
            $hasLiveOldSource = false;

            foreach ($audioRows as $audioRow) {
                $oldPath = (string)($audioRow['source_path'] ?? '');
                $runtime = $oldPath !== '' ? $this->sourcePathForRuntime($oldPath) : '';

                // Se almeno una vecchia sorgente esiste ancora, potrebbe essere
                // una seconda copia valida: non la trattiamo come spostamento.
                if ($runtime !== '' && is_file($runtime) && is_readable($runtime)) {
                    $hasLiveOldSource = true;
                    break;
                }

                $oldHash = strtolower(trim((string)($audioRow['source_hash'] ?? '')));
                if ($oldHash !== '') {
                    $oldHashes[$oldHash] = true;
                }
            }

            if ($hasLiveOldSource || empty($oldHashes)) {
                continue;
            }

            // Deve coincidere l'INTERO insieme, non una singola traccia.
            if (count($oldHashes) !== count($scannedHashes)) {
                continue;
            }

            $sameSet = true;
            foreach ($scannedHashes as $hash => $_) {
                if (!isset($oldHashes[$hash])) {
                    $sameSet = false;
                    break;
                }
            }
            if (!$sameSet) {
                continue;
            }

            $albumStmt->execute([':id' => $candidateId]);
            $row = $albumStmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                continue;
            }

            // Un solo fingerprint e' un segnale piu' debole: aggiungiamo le
            // verifiche strutturali senza applicarle ai normali album multi-track,
            // cosi' una correzione manuale di titolo/artista resta protetta anche
            // dopo lo spostamento fisico della cartella.
            if (count($scannedHashes) === 1) {
                $scanArtist = function_exists('mb_strtolower')
                    ? mb_strtolower(trim($artist), 'UTF-8')
                    : strtolower(trim($artist));
                $candidateArtist = function_exists('mb_strtolower')
                    ? mb_strtolower(trim((string)($row['artist_name'] ?? '')), 'UTF-8')
                    : strtolower(trim((string)($row['artist_name'] ?? '')));

                if ($scanArtist === '' || $candidateArtist === '' || $scanArtist !== $candidateArtist) {
                    continue;
                }

                $scanTitleKey = $this->scannerAlbumBaseKey($title);
                $candidateTitleKey = $this->scannerAlbumBaseKey((string)($row['title'] ?? ''));
                if ($scanTitleKey === '' || $candidateTitleKey === '' || $scanTitleKey !== $candidateTitleKey) {
                    continue;
                }

                $candidateYear = !empty($row['year']) ? (int)$row['year'] : null;
                if ($year !== null && $candidateYear !== null && $candidateYear !== $year) {
                    continue;
                }
            }

            $matched[$candidateId] = $row;

            // Due album storici con lo stesso identico set di fingerprint sono
            // ambigui: non prendere decisioni automatiche.
            if (count($matched) > 1) {
                return null;
            }
        }

        if (count($matched) !== 1) {
            return null;
        }

        return reset($matched) ?: null;
    }

    private function audioSourcePathExists(string $importDir, string $srcAbs): bool
    {
        $sourcePath = $this->sourcePathForDb($srcAbs);
        $legacyRel  = $this->relPath($importDir, $srcAbs);

        $stmt = $this->db->prepare("
            SELECT id
            FROM audio_files
            WHERE source_path = :source_path
               OR source_path = :legacy_rel
            LIMIT 1
        ");
        $stmt->execute([
            ':source_path' => $sourcePath,
            ':legacy_rel'  => $legacyRel,
        ]);
        return $stmt->fetchColumn() !== false;
    }


    /**
     * Simula in sola lettura la decisione di reconcileExistingTrackAudio().
     * Serve esclusivamente al dry-run per mantenere il report coerente con
     * l'import reale senza modificare alcun record.
     *
     * @return string|null 'skipped' | 'deferred' | 'imported' | null
     */
    private function previewExistingTrackAudioAction(
        string $importDir,
        int $albumId,
        int $trackId,
        string $srcAbs
    ): ?string {
        // Se il source_path e' gia' noto, sara' importAudioFile() a decidere tra
        // skip e aggiornamento. audioState() ha gia' gestito il caso invariato.
        if ($this->audioSourcePathExists($importDir, $srcAbs)) {
            return null;
        }

        $stmt = $this->db->prepare("
            SELECT album_id, source_path, storage_type
            FROM audio_files
            WHERE track_id = :track_id
            ORDER BY id DESC
        ");
        $stmt->execute([':track_id' => $trackId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if (!$rows) {
            return null;
        }

        $hasManaged = false;
        $hasLiveExternal = false;
        $hasDeadExternal = false;

        foreach ($rows as $row) {
            $storage = (string)($row['storage_type'] ?? 'managed');
            if ($storage !== 'external') {
                $hasManaged = true;
                continue;
            }

            if ((int)($row['album_id'] ?? 0) !== $albumId) {
                continue;
            }

            $oldDbPath = (string)($row['source_path'] ?? '');
            $runtime = $oldDbPath !== '' ? $this->sourcePathForRuntime($oldDbPath) : '';
            if ($runtime !== '' && is_file($runtime) && is_readable($runtime)) {
                $hasLiveExternal = true;
            } else {
                $hasDeadExternal = true;
            }
        }

        // Stessa precedenza dell'import reale: managed vince sempre.
        if ($hasManaged) {
            return 'skipped';
        }
        if ($hasLiveExternal) {
            return 'deferred';
        }
        if ($hasDeadExternal) {
            return 'imported';
        }

        return null;
    }

    /**
     * Gestisce un nuovo candidato audio per una traccia gia' esistente.
     *
     * Regole:
     *   - un audio managed ha sempre priorita' e non viene toccato;
     *   - se esiste un external ancora raggiungibile su un altro path, la
     *     decisione viene rinviata: il worker riprovera' finche' la situazione
     *     non si stabilizza;
     *   - se gli external precedenti non esistono piu', il candidato viene
     *     associato allo stesso record audio, anche quando l'hash e' cambiato
     *     (caso tipico: file indicizzato mentre era ancora in download);
     *   - dopo un rebind riuscito, eventuali altri external morti della stessa
     *     traccia vengono rimossi dal DB, lasciando un solo riferimento attivo.
     *
     * Il token pubblico filename resta invariato durante il rebind: identifica
     * il record audio, non la sua posizione sul filesystem.
     *
     * @return string|null 'imported' | 'skipped' | 'deferred' | null
     */
    private function reconcileExistingTrackAudio(
        int $albumId,
        int $trackId,
        string $srcAbs,
        string $ext,
        array &$deferredSources
    ): ?string {
        $stmt = $this->db->prepare("
            SELECT id, album_id, track_id, filename, original_name, filesize,
                   source_hash, source_path, source_mtime, storage_type
            FROM audio_files
            WHERE track_id = :track_id
            ORDER BY id DESC
        ");
        $stmt->execute([':track_id' => $trackId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if (!$rows) {
            return null;
        }

        $hasManaged   = false;
        $externalRows = [];
        $liveRows     = [];
        $deadRows     = [];

        foreach ($rows as $row) {
            if (($row['storage_type'] ?? 'managed') !== 'external') {
                $hasManaged = true;
                continue;
            }

            // Non toccare record external appartenenti ad altri album: un track_id
            // coerente dovrebbe gia' implicare lo stesso album, ma manteniamo una
            // guardia esplicita contro dati storici incoerenti.
            if ((int)($row['album_id'] ?? 0) !== $albumId) {
                continue;
            }

            $externalRows[] = $row;

            $oldDbPath = (string)($row['source_path'] ?? '');
            $runtime   = $oldDbPath !== '' ? $this->sourcePathForRuntime($oldDbPath) : '';

            if ($runtime !== '' && is_file($runtime) && is_readable($runtime)) {
                $liveRows[] = $row;
            } else {
                $deadRows[] = $row;
            }
        }

        // Upload/manuale managed: priorita' assoluta. Non modifichiamo ne'
        // eliminiamo nessun record audio esistente: comportamento originale.
        if ($hasManaged) {
            return 'skipped';
        }

        if (empty($externalRows)) {
            return null;
        }

        // Finche' un external precedente e' realmente disponibile non assumiamo
        // che il nuovo path sia un move: potrebbe essere una seconda copia valida.
        // Il worker manterra' il nuovo candidato in stato deferred e riprovera'.
        if (!empty($liveRows)) {
            foreach ($liveRows as $row) {
                $waitPath = (string)($row['source_path'] ?? '');
                if ($waitPath !== '') {
                    $deferredSources[] = $waitPath;
                }
            }
            return 'deferred';
        }

        if (empty($deadRows)) {
            return null;
        }

        $newSourcePath = $this->sourcePathForDb($srcAbs);
        $newHash       = @sha1_file($srcAbs);
        $newHash       = ($newHash === false) ? null : $newHash;

        // Se tra i record morti esiste un fingerprint identico lo preferiamo.
        // Altrimenti, dato che tutti i record appartengono alla stessa track_id,
        // sono external e nessuno e' piu' raggiungibile, riusiamo il piu' recente.
        $chosen = null;
        if ($newHash !== null && $newHash !== '') {
            foreach ($deadRows as $row) {
                $oldHash = trim((string)($row['source_hash'] ?? ''));
                if ($oldHash !== '' && hash_equals($oldHash, $newHash)) {
                    $chosen = $row;
                    break;
                }
            }
        }
        if ($chosen === null) {
            $chosen = $deadRows[0]; // ORDER BY id DESC
        }

        $size  = @filesize($srcAbs);
        $size  = ($size === false) ? null : (int)$size;
        $mtime = @filemtime($srcAbs);
        $mtime = ($mtime === false) ? null : (int)$mtime;

        $cleanExt = preg_replace('/[^a-z0-9]+/', '', strtolower($ext));
        if ($cleanExt === '') {
            return null;
        }

        $chosenId = (int)$chosen['id'];
        $token    = trim((string)($chosen['filename'] ?? ''));
        if ($token === '') {
            // Fallback solo per record storici anomali: token stabile basato
            // sull'id DB, non sul path corrente.
            $token = 'external-' . sha1('audio:' . $chosenId) . '.' . $cleanExt;
        }

        $ownTransaction = !$this->db->inTransaction();

        if ($ownTransaction) {
            $this->db->beginTransaction();
        }

        try {
            $upd = $this->db->prepare("
                UPDATE audio_files
                SET album_id = :album_id,
                    track_id = :track_id,
                    filename = :filename,
                    original_name = :original_name,
                    filesize = :filesize,
                    source_hash = :source_hash,
                    source_path = :source_path,
                    source_mtime = :source_mtime,
                    storage_type = 'external'
                WHERE id = :id
                  AND storage_type = 'external'
            ");
            $upd->execute([
                ':album_id'      => $albumId,
                ':track_id'      => $trackId,
                ':filename'      => $token,
                ':original_name' => basename($srcAbs),
                ':filesize'      => $size,
                ':source_hash'   => $newHash,
                ':source_path'   => $newSourcePath,
                ':source_mtime'  => $mtime,
                ':id'            => $chosenId,
            ]);

            // Tutti gli altri record external della stessa traccia sono morti:
            // dopo il rebind non devono restare riferimenti 404 duplicati.
            $staleIds = [];
            foreach ($deadRows as $row) {
                $id = (int)($row['id'] ?? 0);
                if ($id > 0 && $id !== $chosenId) {
                    $staleIds[] = $id;
                }
            }

            if (!empty($staleIds)) {
                $placeholders = implode(',', array_fill(0, count($staleIds), '?'));
                $del = $this->db->prepare("DELETE FROM audio_files WHERE storage_type = 'external' AND id IN ($placeholders)");
                $del->execute($staleIds);
            }

            if ($ownTransaction) {
                $this->db->commit();
            }
        } catch (Throwable $e) {
            if ($ownTransaction && $this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }

        return 'imported';
    }

    /**
     * Converte un source_path persistito (path host) nel path visibile al
     * processo corrente.
     *
     * Un external assoluto che non appartiene piu' alla media_scan_bound_root
     * corrente viene trattato come sorgente LOGICAMENTE non attiva anche quando
     * il vecchio disco e' ancora fisicamente montato. Questo permette al normale
     * reconcile di riallineare lo stesso record audio dopo un cambio watched
     * folder senza confondere la vecchia copia con una seconda sorgente valida.
     *
     * I vecchi source_path non vengono cancellati: restano nel DB finche' un
     * reconcile certo non aggiorna il record alla nuova posizione.
     */
    private function sourcePathForRuntime(string $dbPath): string
    {
        $dbPath = str_replace('\\', '/', trim($dbPath));
        if ($dbPath === '') {
            return '';
        }

        // Solo i path assoluti host sono soggetti al bound-root guard.
        // I legacy relativi continuano a seguire il comportamento storico.
        if (isset($dbPath[0]) && $dbPath[0] === '/') {
            $boundRoot = $this->scannerBoundRoot();
            if (
                $boundRoot !== ''
                && !$this->hostPathWithinRoot($dbPath, $boundRoot)
            ) {
                return '';
            }
        }

        $prefix = trim((string)getenv('MEDIA_SCAN_HOST_PREFIX'));
        if ($prefix === '') {
            return $dbPath;
        }

        $prefix = rtrim(str_replace('\\', '/', $prefix), '/');

        if ($dbPath === '/') {
            return $prefix;
        }

        if (strpos($dbPath, '/') === 0) {
            return $prefix . $dbPath;
        }

        return $prefix . '/' . $dbPath;
    }

    /**
     * Root durevole degli external. Fallback su media_scan_path per database
     * legacy non ancora migrati.
     */
    private function scannerBoundRoot(): string
    {
        if ($this->scannerBoundRoot !== null) {
            return $this->scannerBoundRoot;
        }

        $this->scannerBoundRoot = '';

        try {
            $stmt = $this->db->prepare("
                SELECT `value`
                FROM settings
                WHERE `key` = :key
                LIMIT 1
            ");

            foreach (['media_scan_bound_root', 'media_scan_path'] as $key) {
                $stmt->execute([':key' => $key]);
                $value = $stmt->fetchColumn();
                if ($value === false) {
                    continue;
                }

                $value = str_replace('\\', '/', (string)$value);
                if ($value === '' || !isset($value[0]) || $value[0] !== '/') {
                    continue;
                }

                $this->scannerBoundRoot = $value === '/'
                    ? '/'
                    : rtrim($value, '/');
                break;
            }
        } catch (Throwable $e) {
            // Compatibilita' upgrade: se la setting non e' leggibile non
            // cambiamo il comportamento storico.
            $this->scannerBoundRoot = '';
        }

        return $this->scannerBoundRoot;
    }

    /**
     * Confronto lessicale host-path/root con boundary di directory.
     * Non usa realpath(): un riferimento storico puo' legittimamente puntare
     * a un mount non piu' disponibile.
     */
    private function hostPathWithinRoot(string $path, string $root): bool
    {
        $path = str_replace('\\', '/', $path);
        $root = str_replace('\\', '/', $root);

        if ($path === '' || $root === '') {
            return false;
        }

        if ($root !== '/') {
            $root = rtrim($root, '/');
        }

        if (strtoupper(substr(PHP_OS, 0, 3)) === 'WIN') {
            $path = strtolower($path);
            $root = strtolower($root);
        }

        if ($root === '/') {
            return isset($path[0]) && $path[0] === '/';
        }

        return $path === $root || strpos($path, $root . '/') === 0;
    }

    /**
     * Path persistito per i nuovi external.
     *
     * In locale/MAMP coincide con il path assoluto reale.
     * In Docker il worker vede /hostfs/... ma nel DB salviamo il path host
     * (/storage/...), così il record non dipende dal mount interno del container.
     */
    private function sourcePathForDb(string $runtimePath): string
    {
        $real = realpath($runtimePath);
        $path = $real !== false ? $real : $runtimePath;
        $path = str_replace('\\', '/', $path);

        $prefix = trim((string)getenv('MEDIA_SCAN_HOST_PREFIX'));
        if ($prefix === '') {
            return $path;
        }

        $prefix = rtrim(str_replace('\\', '/', $prefix), '/');

        if ($path === $prefix) {
            return '/';
        }

        if (strpos($path, $prefix . '/') === 0) {
            $hostPath = substr($path, strlen($prefix));
            return $hostPath === '' ? '/' : $hostPath;
        }

        return $path;
    }



    /**
     * Corregge "Titolo (Titolo)" solo per album marcati needs_review dallo scanner.
     * Ritorna il titolo corretto quando ha modificato il DB, altrimenti null.
     */
    private function repairScannerAlbumTitle(int $albumId): ?string
    {
        if ($albumId <= 0) {
            return null;
        }

        $stmt = $this->db->prepare("
            SELECT title, needs_review
            FROM albums
            WHERE id = :id
            LIMIT 1
        ");
        $stmt->execute([':id' => $albumId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row || (int)($row['needs_review'] ?? 0) !== 1) {
            return null;
        }

        $current = trim((string)($row['title'] ?? ''));
        $clean   = $this->cleanRepeatedParentheticalTitle($current);

        if ($clean === '' || $clean === $current) {
            return null;
        }

        $upd = $this->db->prepare("UPDATE albums SET title = :title WHERE id = :id AND needs_review = 1");
        $upd->execute([
            ':title' => $clean,
            ':id'    => $albumId,
        ]);

        return $clean;
    }

    /**
     * Ripara titoli track scanner contaminati dal titolo album usando il nome
     * dell'audio external gia' collegato alla stessa track_id.
     *
     * Non interviene se:
     * - l'album non e' needs_review;
     * - la traccia ha almeno un audio managed;
     * - gli external puntano a nomi-file logici differenti;
     * - il titolo corrente non contiene almeno due volte il titolo album.
     */

    private function repairScannerTrackTitlesFromExternal(int $albumId): void

    {

        if ($albumId <= 0) {

            return;

        }


        $albumStmt = $this->db->prepare("SELECT needs_review, title FROM albums WHERE id = :id LIMIT 1");

        $albumStmt->execute([':id' => $albumId]);

        $album = $albumStmt->fetch(PDO::FETCH_ASSOC);

        if (!$album || (int)($album['needs_review'] ?? 0) !== 1) {

            return;

        }


        $albumDbTitle = $this->cleanRepeatedParentheticalTitle((string)($album['title'] ?? ''));

        $albumNorm = $this->normTrackTitle($albumDbTitle);

        if ($albumNorm === '') {

            return;

        }


        $stmt = $this->db->prepare("

            SELECT t.id AS track_id, t.title, af.storage_type, af.original_name

            FROM tracks t

            LEFT JOIN audio_files af ON af.track_id = t.id

            WHERE t.album_id = :album_id

            ORDER BY t.position, af.id

        ");

        $stmt->execute([':album_id' => $albumId]);


        $byTrack = [];

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {

            $trackId = (int)($row['track_id'] ?? 0);

            if ($trackId <= 0) {

                continue;

            }


            if (!isset($byTrack[$trackId])) {

                $byTrack[$trackId] = [

                    'title'   => (string)($row['title'] ?? ''),

                    'managed' => false,

                    'titles'  => [],

                ];

            }


            $storage = (string)($row['storage_type'] ?? '');

            if ($storage !== '' && $storage !== 'external') {

                $byTrack[$trackId]['managed'] = true;

                continue;

            }

            if ($storage !== 'external') {

                continue;

            }


            $name = trim((string)($row['original_name'] ?? ''));

            if ($name === '') {

                continue;

            }


            $candidate = $this->titleFromFilename($name);

            $key = $this->normTrackTitle($candidate);

            if ($key !== '') {

                $byTrack[$trackId]['titles'][$key] = $candidate;

            }

        }


        $upd = $this->db->prepare("UPDATE tracks SET title = :title WHERE id = :id AND album_id = :album_id");


        foreach ($byTrack as $trackId => $info) {

            if ($info['managed'] || count($info['titles']) !== 1) {

                continue;

            }


            $current = trim((string)$info['title']);

            $expected = (string)reset($info['titles']);

            if ($current === '' || $expected === '') {

                continue;

            }


            $currentNorm  = $this->normTrackTitle($current);

            $expectedNorm = $this->normTrackTitle($expected);

            if ($currentNorm === $expectedNorm) {

                continue;

            }


            $baseNorm = $this->baseFilenameTitleForComparison($expected);

            if ($baseNorm === '' || strpos($currentNorm, $baseNorm) !== 0) {

                continue;

            }


            // Il caso Hooverphonic contiene due copie complete del titolo album.

            // Una sola occorrenza potrebbe invece essere intenzionale: non toccarla.

            if (substr_count($currentNorm, $albumNorm) < 2) {

                continue;

            }


            $upd->execute([

                ':title'    => $expected,

                ':id'       => $trackId,

                ':album_id' => $albumId,

            ]);

        }

    }

    /**
     * Elimina soltanto record audio external realmente scomparsi dal filesystem,
     * e soltanto quando tutte le directory dell'album sono ancora disponibili.
     * Non cancella mai file fisici e non tocca storage_type=managed.
     */
    private function pruneMissingExternalAudio(int $albumId, array $parts, array $tracks): int
    {
        if ($albumId <= 0 || empty($parts)) {
            return 0;
        }

        $albumDirs = [];
        foreach ($parts as $part) {
            $dir = isset($part['dir']) ? (string)$part['dir'] : '';
            $dir = rtrim(str_replace('\\', '/', $dir), '/');

            if ($dir === '' || !is_dir($dir) || !is_readable($dir)) {
                return 0;
            }

            $albumDirs[] = $dir;
        }

        // Snapshot instabile: se un file appena scansionato e' gia' sparito,
        // non fare cleanup in questa esecuzione.
        foreach ($tracks as $track) {
            $abs = isset($track['abs']) ? (string)$track['abs'] : '';
            if ($abs === '' || !is_file($abs) || !is_readable($abs)) {
                return 0;
            }
        }

        $stmt = $this->db->prepare("
            SELECT id, source_path
            FROM audio_files
            WHERE album_id = :album_id
              AND storage_type = 'external'
              AND source_path IS NOT NULL
              AND source_path <> ''
            ORDER BY id ASC
        ");
        $stmt->execute([':album_id' => $albumId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $staleIds = [];

        foreach ($rows as $row) {
            $runtime = $this->sourcePathForRuntime((string)$row['source_path']);
            $runtime = str_replace('\\', '/', $runtime);

            if ($runtime !== '' && is_file($runtime)) {
                continue;
            }

            $belongsToAlbum = false;
            foreach ($albumDirs as $dir) {
                if ($runtime === $dir || strpos($runtime, $dir . '/') === 0) {
                    $belongsToAlbum = true;
                    break;
                }
            }

            if (!$belongsToAlbum) {
                continue;
            }

            // Parent non disponibile = possibile mount/path temporaneamente offline.
            $parent = dirname($runtime);
            if (!is_dir($parent) || !is_readable($parent)) {
                return 0;
            }

            $id = (int)($row['id'] ?? 0);
            if ($id > 0) {
                $staleIds[] = $id;
            }
        }

        if (empty($staleIds)) {
            return 0;
        }

        $placeholders = implode(',', array_fill(0, count($staleIds), '?'));
        $sql = "DELETE FROM audio_files
                WHERE storage_type = 'external'
                  AND album_id = ?
                  AND id IN ($placeholders)";

        $params = array_merge([$albumId], $staleIds);
        $del = $this->db->prepare($sql);
        $del->execute($params);

        return $del->rowCount();
    }


    private function appendReviewText(string $current, string $extra): string
    {
        $current = trim($current);
        $extra   = trim($extra);
        if ($extra === '') {
            return $current;
        }
        if ($current === '') {
            return $this->clip($extra, 255);
        }
        return $this->clip($current . '; ' . $extra, 255);
    }

    // ==========================================================
    // REVISIONE
    // ==========================================================

    private function setReview(int $albumId, string $note): void
    {
        $stmt = $this->db->prepare("UPDATE albums SET needs_review = 1, review_note = :n WHERE id = :id");
        $stmt->execute([
            ':n'  => ($note === '' ? null : $note),
            ':id' => $albumId,
        ]);
    }


    /**
     * RECONCILE: aggiorna la nota soltanto per album gia' scanner-owned.
     *
     * Un album manuale/curato (needs_review=0) non deve mai essere degradato
     * automaticamente a needs_review=1 dal semplice collegamento di audio
     * esterno o da metadati raw dei file.
     */
    private function updateReviewIfScannerOwned(int $albumId, string $note): void
    {
        $stmt = $this->db->prepare(
            "UPDATE albums
             SET review_note = :n
             WHERE id = :id
               AND needs_review = 1"
        );
        $stmt->execute([
            ':n'  => ($note === '' ? null : $note),
            ':id' => $albumId,
        ]);
    }

    // ==========================================================
    // COVER
    // ==========================================================

    /**
     * Sceglie la cover: prima un file di cartella con nome noto (cover/folder/
     * front/...), poi la cover incorporata nei tag, poi una qualsiasi immagine.
     */
    private function pickCover(array $parts, ?array $embedded): array
    {
        $named = [];
        $any   = [];
        foreach ($parts as $p) {
            foreach ($this->listByExt($p['dir'], self::IMAGE_EXT) as $img) {
                $base = strtolower(pathinfo($img, PATHINFO_FILENAME));
                if (preg_match('/^(cover|folder|front|artwork|albumart|album)/', $base)) {
                    $named[] = $img;
                } else {
                    $any[] = $img;
                }
            }
        }

        if (!empty($named)) {
            sort($named);
            return ['type' => 'file', 'path' => $named[0]];
        }
        if ($embedded !== null) {
            return ['type' => 'embedded', 'data' => $embedded['data'], 'ext' => $embedded['ext']];
        }
        if (!empty($any)) {
            sort($any);
            return ['type' => 'file', 'path' => $any[0]];
        }
        return ['type' => 'none'];
    }

    /**
     * Salva la cover scelta in COVERS_PATH con nome casuale. Ritorna il path
     * relativo a public/uploads (covers/nomefile), stessa convenzione usata
     * da AlbumMetadataService e dalle view.
     */
    private function storeCover(array $cover): ?string
    {
        if ($cover['type'] === 'none') {
            return null;
        }
        if (!is_dir(COVERS_PATH) && !@mkdir(COVERS_PATH, 0755, true)) {
            return null;
        }

        if ($cover['type'] === 'file') {
            $ext = strtolower(pathinfo($cover['path'], PATHINFO_EXTENSION));
            if (!in_array($ext, self::IMAGE_EXT, true)) {
                $ext = 'jpg';
            }
            $name = bin2hex(random_bytes(10)) . '.' . $ext;
            $dest = COVERS_PATH . '/' . $name;

            if (!@copy($cover['path'], $dest)) {
                return null;
            }

            $this->journalCreatedFile($dest);
            return 'covers/' . $name;
        }

        // embedded
        $ext  = $cover['ext'] !== '' ? $cover['ext'] : 'jpg';
        $name = bin2hex(random_bytes(10)) . '.' . $ext;
        $dest = COVERS_PATH . '/' . $name;

        if (@file_put_contents($dest, $cover['data']) === false) {
            return null;
        }

        $this->journalCreatedFile($dest);
        return 'covers/' . $name;
    }

    /**
     * Imposta la cover su un album esistente solo se non ne ha gia' una.
     * Ripara anche i record creati dalle prime versioni dello scanner che
     * salvarono soltanto il filename invece di "covers/filename".
     */
    private function maybeSetCoverIfMissing(
        int $albumId,
        array $cover,
        ?string $externalCoverLocal = null,
        ?string $externalCoverUrl = null
    ): void {
        $stmt = $this->db->prepare("SELECT cover_local, cover_url FROM albums WHERE id = :id LIMIT 1");
        $stmt->execute([':id' => $albumId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return;
        }

        $existingLocal = trim((string)($row['cover_local'] ?? ''));
        $existingUrl   = trim((string)($row['cover_url'] ?? ''));

        // Compatibilita' con le prime importazioni scanner:
        // DB = "abc.jpg", file fisico = public/uploads/covers/abc.jpg.
        if ($existingLocal !== '' && strpos($existingLocal, '/') === false) {
            $candidate = COVERS_PATH . '/' . basename($existingLocal);
            if (is_file($candidate)) {
                $fixed = 'covers/' . basename($existingLocal);
                $u = $this->db->prepare("UPDATE albums SET cover_local = :c WHERE id = :id");
                $u->execute([':c' => $fixed, ':id' => $albumId]);
                return;
            }
        }

        if ($existingLocal !== '' || $existingUrl !== '') {
            return;
        }

        $local = null;

        if ($externalCoverLocal !== null && trim($externalCoverLocal) !== '') {
            $local = trim($externalCoverLocal);
        } elseif ($cover['type'] !== 'none') {
            $local = $this->storeCover($cover);
        }

        if ($local !== null) {
            $u = $this->db->prepare("UPDATE albums SET cover_local = :c, cover_url = NULL WHERE id = :id");
            $u->execute([':c' => $local, ':id' => $albumId]);
            return;
        }

        if ($externalCoverUrl !== null && trim($externalCoverUrl) !== '') {
            $u = $this->db->prepare("UPDATE albums SET cover_url = :u WHERE id = :id");
            $u->execute([':u' => trim($externalCoverUrl), ':id' => $albumId]);
        }
    }

    /**
     * Usa lo stesso servizio metadati del form manuale come fallback.
     * Nessuna eccezione esterna deve bloccare l'import dell'album.
     */
    private function fetchExternalIdentity(string $artist, string $title, ?int $year): array
    {
        try {
            if (!class_exists('AlbumMetadataService')) {
                $file = BASE_PATH . '/app/services/AlbumMetadataService.php';
                if (is_file($file)) {
                    require_once $file;
                }
            }
            if (!class_exists('AlbumMetadataService')) {
                return [];
            }

            $service = new AlbumMetadataService();
            $data = $service->identifyRelease($artist, $title, $year === null ? 0 : $year);
            return is_array($data) ? $data : [];
        } catch (Throwable $e) {
            return [];
        }
    }

    private function fetchExternalMetadata(
        string $artist,
        string $title,
        ?int $year,
        bool $needCover,
        bool $allowDownload
    ): array {
        try {
            if (!class_exists('AlbumMetadataService')) {
                $file = BASE_PATH . '/app/services/AlbumMetadataService.php';
                if (is_file($file)) {
                    require_once $file;
                }
            }

            if (!class_exists('AlbumMetadataService')) {
                return [];
            }

            $service = new AlbumMetadataService();
            $data = $service->search($artist, $title, $year === null ? 0 : $year);

            if (!is_array($data)) {
                return [];
            }

            if (
                $needCover
                && $allowDownload
                && empty($data['cover_local'])
                && !empty($data['cover'])
            ) {
                $local = $service->downloadCover((string)$data['cover']);
                if ($local !== null) {
                    $data['cover_local'] = $local;
                    $this->journalRelativeUploadFile((string)$local);
                }
            }

            return $data;
        } catch (Throwable $e) {
            return [];
        }
    }

    // ==========================================================
    // IMPORT AUDIO (idempotente)
    // ==========================================================

    /**
     * Importa un file audio nella cartella audio (piatta, come l'upload) e ne
     * registra il record con le chiavi di idempotenza.
     *
     * @return string 'imported' | 'skipped' | 'error'
     */
    private function importAudioFile(string $importDir, int $albumId, ?int $trackId, string $srcAbs, string $ext): string
    {
        $sourcePath = $this->sourcePathForDb($srcAbs);
        $legacyRel  = $this->relPath($importDir, $srcAbs);

        $size  = @filesize($srcAbs);
        $size  = ($size === false) ? null : (int)$size;
        $mtime = @filemtime($srcAbs);
        $mtime = ($mtime === false) ? null : (int)$mtime;

        // Cerca prima il nuovo path assoluto host e, come fallback, il vecchio
        // path relativo. In questo modo i 95 import scanner storici restano
        // managed e continuano a essere riconosciuti senza migrazione.
        $stmt = $this->db->prepare("
            SELECT id, album_id, track_id, filename, filesize,
                   source_hash, source_mtime, source_path, storage_type
            FROM audio_files
            WHERE source_path = :source_path
               OR source_path = :legacy_rel
            ORDER BY CASE WHEN source_path = :source_path_order THEN 0 ELSE 1 END, id DESC
            LIMIT 1
        ");
        $stmt->execute([
            ':source_path'       => $sourcePath,
            ':legacy_rel'        => $legacyRel,
            ':source_path_order' => $sourcePath,
        ]);
        $existing = $stmt->fetch(PDO::FETCH_ASSOC);

        // Skip economico: stesso path + mtime + dimensione.
        if ($existing && $size !== null && $mtime !== null
            && (int)$existing['source_mtime'] === $mtime
            && (int)$existing['filesize'] === $size) {
            if ($trackId !== null && empty($existing['track_id'])) {
                $stmt = $this->db->prepare("
                    UPDATE audio_files
                    SET album_id = :album_id,
                        track_id = :track_id
                    WHERE id = :id
                ");
                $stmt->execute([
                    ':album_id' => $albumId,
                    ':track_id' => $trackId,
                    ':id'       => (int)$existing['id'],
                ]);
            }
            return 'skipped';
        }

        // L'hash resta esattamente un fingerprint diagnostico/di variazione.
        // Non viene introdotta alcuna nuova deduplica globale in questa fase.
        $hash = @sha1_file($srcAbs);
        $hash = ($hash === false) ? null : $hash;

        if ($existing) {
            $storageType = (string)($existing['storage_type'] ?? 'managed');

            // Timestamp/metadata filesystem cambiati ma contenuto identico.
            if ($hash !== null && !empty($existing['source_hash'])
                && hash_equals((string)$existing['source_hash'], $hash)) {
                $stmt = $this->db->prepare("
                    UPDATE audio_files
                    SET source_mtime = :m,
                        filesize = :s,
                        original_name = :o,
                        track_id = COALESCE(track_id, :track_id)
                    WHERE id = :id
                ");
                $stmt->execute([
                    ':m'        => $mtime,
                    ':s'        => $size,
                    ':o'        => basename($srcAbs),
                    ':track_id' => $trackId,
                    ':id'       => (int)$existing['id'],
                ]);
                return 'skipped';
            }

            if ($storageType === 'external') {
                // External: il file resta nella watched folder. Se il contenuto
                // cambia, aggiorniamo solo fingerprint e metadata DB.
                $stmt = $this->db->prepare("
                    UPDATE audio_files
                    SET album_id = :album_id,
                        track_id = COALESCE(track_id, :track_id),
                        original_name = :original_name,
                        filesize = :filesize,
                        source_hash = :source_hash,
                        source_path = :source_path,
                        source_mtime = :source_mtime
                    WHERE id = :id
                ");
                $stmt->execute([
                    ':album_id'      => $albumId,
                    ':track_id'      => $trackId,
                    ':original_name' => basename($srcAbs),
                    ':filesize'      => $size,
                    ':source_hash'   => $hash,
                    ':source_path'   => $sourcePath,
                    ':source_mtime'  => $mtime,
                    ':id'            => (int)$existing['id'],
                ]);

                return 'imported';
            }

            // Legacy managed: conserva il comportamento storico. Un file che
            // era già stato copiato dentro Grizzly resta managed anche dopo
            // l'aggiornamento, senza conversioni implicite.
            $audioDir = MediaPathResolver::getAudioDir();
            if (!is_dir($audioDir) && !@mkdir($audioDir, 0755, true)) {
                return 'error';
            }

            $ext = preg_replace('/[^a-z0-9]+/', '', strtolower($ext));
            if ($ext === '') {
                $ext = 'bin';
            }

            $stored = bin2hex(random_bytes(10)) . '.' . $ext;
            $dest   = $audioDir . '/' . $stored;
            if (!@copy($srcAbs, $dest)) {
                return 'error';
            }

            $this->journalCreatedFile($dest);

            $oldFilename = isset($existing['filename']) ? (string)$existing['filename'] : '';

            try {
                $stmt = $this->db->prepare("
                    UPDATE audio_files
                    SET album_id = :album_id,
                        track_id = COALESCE(track_id, :track_id),
                        filename = :filename,
                        original_name = :original_name,
                        filesize = :filesize,
                        source_hash = :source_hash,
                        source_mtime = :source_mtime,
                        storage_type = 'managed'
                    WHERE id = :id
                ");
                $stmt->execute([
                    ':album_id'      => $albumId,
                    ':track_id'      => $trackId,
                    ':filename'      => $stored,
                    ':original_name' => basename($srcAbs),
                    ':filesize'      => $size,
                    ':source_hash'   => $hash,
                    ':source_mtime'  => $mtime,
                    ':id'            => (int)$existing['id'],
                ]);
            } catch (Throwable $e) {
                if ($this->filesystemJournal === null) {
                    @unlink($dest);
                }
                throw $e;
            }

            if ($oldFilename !== '' && $oldFilename !== $stored) {
                $oldPath = $audioDir . '/' . basename($oldFilename);

                if ($this->filesystemJournal !== null) {
                    $this->filesystemJournal->deferDeleteFile($oldPath);
                } else {
                    @unlink($oldPath);
                }
            }

            return 'imported';
        }

        // Nuovo file scannerizzato: INDICIZZA SUL POSTO.
        // Non crea alcuna copia in public/uploads/audio.
        $ext = preg_replace('/[^a-z0-9]+/', '', strtolower($ext));
        if ($ext === '') {
            return 'error';
        }

        $stored = 'external-' . sha1($sourcePath) . '.' . $ext;

        $stmt = $this->db->prepare("
            INSERT INTO audio_files
                (album_id, track_id, filename, original_name, filesize,
                 source_hash, source_path, source_mtime, storage_type)
            VALUES
                (:album_id, :track_id, :filename, :original_name, :filesize,
                 :source_hash, :source_path, :source_mtime, 'external')
        ");
        $stmt->execute([
            ':album_id'      => $albumId,
            ':track_id'      => $trackId,
            ':filename'      => $stored,
            ':original_name' => basename($srcAbs),
            ':filesize'      => $size,
            ':source_hash'   => $hash,
            ':source_path'   => $sourcePath,
            ':source_mtime'  => $mtime,
        ]);

        return 'imported';
    }

    /**
     * Stato read-only di un file audio per il dry-run: 'present' | 'new'.
     * L'identita' e' source_path; l'hash NON rende globalmente duplicati due
     * file uguali collocati in album diversi.
     */
    private function audioState(string $importDir, string $abs): string
    {
        $sourcePath = $this->sourcePathForDb($abs);
        $legacyRel  = $this->relPath($importDir, $abs);

        $size  = @filesize($abs);
        $size  = ($size === false) ? null : (int)$size;
        $mtime = @filemtime($abs);
        $mtime = ($mtime === false) ? null : (int)$mtime;

        if ($size !== null && $mtime !== null) {
            $stmt = $this->db->prepare("
                SELECT id
                FROM audio_files
                WHERE (source_path = :source_path OR source_path = :legacy_rel)
                  AND source_mtime = :m
                  AND filesize = :s
                LIMIT 1
            ");
            $stmt->execute([
                ':source_path' => $sourcePath,
                ':legacy_rel'  => $legacyRel,
                ':m'           => $mtime,
                ':s'           => $size,
            ]);
            if ($stmt->fetchColumn()) {
                return 'present';
            }
        }

        return 'new';
    }

    private function tallyAudio(array &$entry, string $res): void
    {
        if ($res === 'imported') {
            $entry['audio_imported']++;
        } elseif ($res === 'skipped') {
            $entry['audio_skipped']++;
        } else {
            $entry['errors'][] = 'Indicizzazione audio fallita.';
        }
    }

    // ==========================================================
    // LETTURA TAG (getID3)
    // ==========================================================

    private function analyze(string $path): array
    {
        $out = [
            'artist'      => '',
            'albumartist' => '',
            'album'       => '',
            'title'       => '',
            'genre'       => '',
            'label'       => '',
            'year'        => null,
            'track'       => null,
            'disc'        => null,
            'duration'    => null,
            'mbid'        => '',
            'release_group' => '',
            'artist_mbid' => '',
            'picture'     => null,
        ];

        if (!$this->id3) {
            return $out;
        }

        try {
            $info = $this->id3->analyze($path);
        } catch (Throwable $e) {
            return $out;
        }
        if (!is_array($info)) {
            return $out;
        }

        // getID3 espone i tag grezzi in $info['tags']; questa helper li
        // normalizza in $info['comments'], che e' la struttura letta sotto.
        if (class_exists('getid3_lib')) {
            getid3_lib::CopyTagsToComments($info);
        }

        $c = (isset($info['comments']) && is_array($info['comments'])) ? $info['comments'] : [];

        $out['artist']      = $this->firstComment($c, ['artist']);
        $out['albumartist'] = $this->firstComment($c, ['albumartist', 'album_artist', 'band', 'ensemble']);
        $out['album']       = $this->firstComment($c, ['album']);
        $out['title']       = $this->firstComment($c, ['title']);
        $out['genre']       = $this->firstComment($c, ['genre']);
        $out['label']       = $this->firstComment($c, ['label', 'publisher', 'organization', 'record_label']);

        // Anno dell'album. Ogni scheda rappresenta l'album, non la singola
        // stampa: l'anno ORIGINALE ha quindi la precedenza su quello della
        // ristampa (es. MoFi 1983 di un album del 1967).
        //
        // Ogni chiave viene provata finche' non contiene un anno valido. In
        // precedenza si usava solo il primo valore non vuoto: nei tag ID3v2.3
        // 'date' contiene TDAT (giorno/mese, es. "0106") e l'anno andava perso
        // anche se presente in 'year' e 'original_year'.
        //
        // Chiavi verificate con getID3 1.9.26:
        //   ID3v2.3 TORY -> original_year      ID3v2.4 TDOR -> original_release_time
        //   TXXX ORIGINALYEAR/ORIGINALDATE -> comments['text'][...]
        //   Vorbis ORIGINALDATE/ORIGINALYEAR -> originaldate / originalyear
        $out['year'] = $this->firstYearFromComments(
            $c,
            ['original_year', 'originalyear', 'originaldate', 'original_release_time'],
            ['ORIGINALYEAR', 'ORIGINALDATE', 'ORIGINAL YEAR', 'ORIGINAL DATE']
        );
        if ($out['year'] === null) {
            $out['year'] = $this->firstYearFromComments(
                $c,
                ['year', 'date', 'recording_time', 'creation_date'],
                []
            );
        }
        $out['track'] = $this->parseLeadingInt($this->firstComment($c, ['track_number', 'tracknumber', 'track']));
        $out['disc']  = $this->parseLeadingInt($this->firstComment($c, ['part_of_a_set', 'discnumber', 'disc_number', 'disc']));

        // Tag Picard / MusicBrainz comuni in FLAC/Vorbis e ID3 TXXX.
        $out['mbid'] = strtolower($this->firstComment($c, [
            'musicbrainz_albumid', 'musicbrainz_releaseid', 'musicbrainz_release_id'
        ]));
        $out['release_group'] = strtolower($this->firstComment($c, [
            'musicbrainz_releasegroupid', 'musicbrainz_release_group_id', 'musicbrainz_releasegroup_id'
        ]));
        $out['artist_mbid'] = $this->singleMusicBrainzArtistId($c, [
            'musicbrainz_albumartistid',
            'musicbrainz_albumartist_id',
            'musicbrainz_album_artistid',
            'musicbrainz_album_artist_id',
        ]);

        if (isset($info['playtime_seconds']) && $info['playtime_seconds'] > 0) {
            $d = (int)round($info['playtime_seconds']);
            $out['duration'] = $d > 65535 ? 65535 : $d; // colonna duration_sec smallint
        }

        if (isset($c['picture'][0]['data']) && $c['picture'][0]['data'] !== '') {
            $mime = isset($c['picture'][0]['image_mime']) ? (string)$c['picture'][0]['image_mime'] : '';
            $out['picture'] = ['data' => $c['picture'][0]['data'], 'ext' => $this->extFromMime($mime)];
        }

        return $out;
    }

    private function firstComment(array $comments, array $keys): string
    {
        foreach ($keys as $k) {
            if (isset($comments[$k])) {
                $v = $comments[$k];
                if (is_array($v)) {
                    $v = reset($v);
                }
                $v = trim((string)$v);
                if ($v !== '') {
                    return $v;
                }
            }
        }
        return '';
    }


    /**
     * Estrae MUSICBRAINZ_ALBUMARTISTID dai commenti getID3 senza scegliere
     * arbitrariamente il primo valore nelle collaborazioni multi-artista.
     * Ritorna l'UUID solo se tutti i tag contengono una singola identita'
     * MusicBrainz distinta; con zero o piu' artisti ritorna stringa vuota.
     */
    private function singleMusicBrainzArtistId(array $comments, array $keys): string
    {
        $ids = [];
        $uuidPattern = '/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i';

        foreach ($keys as $key) {
            if (!isset($comments[$key])) {
                continue;
            }

            $values = is_array($comments[$key]) ? $comments[$key] : [$comments[$key]];
            foreach ($values as $value) {
                if (preg_match_all($uuidPattern, (string)$value, $matches)) {
                    foreach ($matches[0] as $id) {
                        $ids[strtolower($id)] = true;
                    }
                }
            }
        }

        if (count($ids) !== 1) {
            return '';
        }

        return (string)array_key_first($ids);
    }

    // ==========================================================
    // PARSING NOMI E UTILITY
    // ==========================================================

    private function isUuid(string $value): bool
    {
        return (bool)preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', trim($value));
    }

    /**
     * Primo anno valido trovato nelle chiavi indicate, nell'ordine dato.
     * Considera tutti i valori di ogni chiave (getID3 puo' esporne piu' di
     * uno) e, per i TXXX ID3, i campi in comments['text'] confrontati senza
     * distinzione tra maiuscole e minuscole. Valori senza un anno 19xx/20xx
     * (es. TDAT "0106") vengono saltati.
     */
    private function firstYearFromComments(array $comments, array $keys, array $textKeys): ?int
    {
        foreach ($keys as $k) {
            if (!isset($comments[$k])) {
                continue;
            }
            $values = is_array($comments[$k]) ? $comments[$k] : [$comments[$k]];
            foreach ($values as $v) {
                if (is_array($v)) {
                    continue;
                }
                $year = $this->parseYear(trim((string)$v));
                if ($year !== null) {
                    return $year;
                }
            }
        }

        if (!empty($textKeys) && isset($comments['text']) && is_array($comments['text'])) {
            foreach ($textKeys as $wanted) {
                $wanted = strtoupper($wanted);
                foreach ($comments['text'] as $desc => $v) {
                    if (!is_string($desc) || strtoupper(trim($desc)) !== $wanted || is_array($v)) {
                        continue;
                    }
                    $year = $this->parseYear(trim((string)$v));
                    if ($year !== null) {
                        return $year;
                    }
                }
            }
        }

        return null;
    }

    private function parseYear(string $raw): ?int
    {
        if ($raw !== '' && preg_match('/(19|20)\d{2}/', $raw, $m)) {
            return (int)$m[0];
        }
        return null;
    }

    private function parseLeadingInt(string $raw): ?int
    {
        $raw = trim($raw);
        if ($raw !== '' && preg_match('/^\d+/', $raw, $m)) {
            return (int)$m[0];
        }
        return null;
    }

    /**
     * Parse only the strict compound scanner convention:
     * "Artist - Album - 01 - Track title".
     *
     * @return array{track:int,title:string}|null
     */
    private function compoundTrackLabelParts(string $value): ?array
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }

        if (!preg_match(
            '/^.+\s[-–—]\s.+\s[-–—]\s(\d{1,3})\s[-–—]\s(.+)$/u',
            $value,
            $m
        )) {
            return null;
        }

        $track = (int)$m[1];
        $title = trim((string)$m[2]);
        if ($track <= 0 || $title === '') {
            return null;
        }

        return ['track' => $track, 'title' => $title];
    }

    private function trackNumberFromFilename(string $name): ?int
    {
        $base = (string)pathinfo($name, PATHINFO_FILENAME);
        $compound = $this->compoundTrackLabelParts($base);
        if ($compound !== null) {
            return (int)$compound['track'];
        }

        if (preg_match('/^\s*(\d{1,3})\b/', $name, $m)) {
            return (int)$m[1];
        }
        return null;
    }

    private function titleFromFilename(string $name): string
    {
        $base = (string)pathinfo($name, PATHINFO_FILENAME);

        $compound = $this->compoundTrackLabelParts($base);
        if ($compound !== null) {
            return (string)$compound['title'];
        }

        // Togli numero traccia iniziale e separatori: "08 - Titolo", "08. Titolo", "08_Titolo".
        $base = preg_replace('/^\s*\d{1,3}\s*[-_.)\]]*\s*/u', '', $base);
        $base = str_replace('_', ' ', $base);
        $base = preg_replace('/\s+/u', ' ', $base);
        return trim((string)$base);
    }

    /**
     * Deduce artista/titolo/anno dal nome cartella. Best-effort, usato come
     * fallback quando i tag mancano.
     */
    private function parseFolderName(string $name): array
    {
        $out = ['artist' => '', 'title' => '', 'year' => null];

        // en-dash / em-dash => trattino semplice
        $s = str_replace(["\xE2\x80\x93", "\xE2\x80\x94"], '-', $name);
        $s = trim($s);

        // Anno: primo token 19xx/20xx, tra parentesi/graffe o isolato.
        if (preg_match('/[\(\[\{]?\b(19|20)\d{2}\b[\)\]\}]?/', $s, $m)) {
            $out['year'] = (int)preg_replace('/\D/', '', $m[0]);
            $s = trim(str_replace($m[0], ' ', $s));
        }

        $s = trim(preg_replace('/\s+/u', ' ', $s));

        // "Artista - Titolo" sul primo " - ".
        $parts = preg_split('/\s+-\s+/u', $s, 2);
        if (count($parts) === 2 && trim($parts[0]) !== '' && trim($parts[1]) !== '') {
            $out['artist'] = trim($parts[0]);
            $out['title']  = trim($parts[1]);
        } else {
            $out['title'] = trim($s);
        }

        // Ripulisci code tipo "[FLAC]", "{Label 123}" e trattini/spazi residui.
        $out['artist'] = $this->cleanFolderPiece($out['artist']);
        $out['title']  = $this->cleanFolderPiece($out['title']);

        return $out;
    }

    private function cleanFolderPiece(string $s): string
    {
        $s = preg_replace('/[\[\{\(][^\]\}\)]*[\]\}\)]/u', ' ', $s);
        $s = preg_replace('/^[.\-_\s]+/u', '', $s);
        $s = preg_replace('/[.\-_\s]+$/u', '', $s);
        $s = preg_replace('/\s+/u', ' ', $s);
        return trim((string)$s);
    }

    private function relPath(string $importDir, string $abs): string
    {
        $importDir = rtrim(str_replace('\\', '/', $importDir), '/') . '/';
        $abs       = str_replace('\\', '/', $abs);
        if (strpos($abs, $importDir) === 0) {
            return substr($abs, strlen($importDir));
        }
        return basename($abs);
    }

    private function extFromMime(string $mime): string
    {
        $mime = strtolower(trim($mime));
        if (strpos($mime, 'png') !== false) {
            return 'png';
        }
        if (strpos($mime, 'webp') !== false) {
            return 'webp';
        }
        if (strpos($mime, 'gif') !== false) {
            return 'gif';
        }
        return 'jpg';
    }

    private function norm(string $s): string
    {
        $s = trim($s);
        $s = function_exists('mb_strtolower') ? mb_strtolower($s, 'UTF-8') : strtolower($s);
        $s = preg_replace('/\s+/u', ' ', $s);
        return trim((string)$s);
    }

    private function clip(string $s, int $max): string
    {
        if (function_exists('mb_substr')) {
            return mb_substr($s, 0, $max, 'UTF-8');
        }
        return substr($s, 0, $max);
    }

    // ==========================================================
    // getID3
    // ==========================================================

    /**
     * Carica getID3 se presente. Ritorna un'istanza oppure null.
     * Cerca la libreria in alcune posizioni note del repo.
     */
    private function loadGetID3()
    {
        if (class_exists('getID3')) {
            return new getID3();
        }

        $candidates = [
            BASE_PATH . '/app/lib/getid3/getid3/getid3.php',
            BASE_PATH . '/app/lib/getID3/getid3/getid3.php',
            BASE_PATH . '/lib/getid3/getid3/getid3.php',
            BASE_PATH . '/vendor/james-heinrich/getid3/getid3/getid3.php',
        ];

        foreach ($candidates as $path) {
            if (is_file($path)) {
                require_once $path;
                if (class_exists('getID3')) {
                    return new getID3();
                }
            }
        }
        return null;
    }
}
