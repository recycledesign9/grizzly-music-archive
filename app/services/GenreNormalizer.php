<?php

/**
 * GenreNormalizer
 *
 * Riconduce un nome di genere grezzo (tag dei file audio, fonti esterne,
 * campo del form) a un genere già presente in archivio, e ne crea uno nuovo
 * solo quando nessun nome corrisponde.
 *
 * Perché esiste: i tag GENRE dei file arrivano dai programmi di rip e dai
 * negozi online, quindi contengono nomi localizzati ("Alternativa e indie",
 * "Alternatif et Indé"), più generi in un solo campo ("Alternative Rock;
 * Grunge; Blues Rock"), varianti di grafia ("Post Rock" / "Post-Rock") e
 * rumore ("disky.blogfree.net", "Unknown"). Senza normalizzazione ogni
 * variante diventava un genere nuovo.
 *
 * Ordine di risoluzione:
 *  1. il nome intero, poi le sue parti divise su ; , /
 *  2. per ogni candidato: prima la tabella ALIASES (che vince anche su un
 *     genere omonimo già esistente, così i doppioni smettono di ricevere
 *     dischi), poi il confronto per chiave con i generi esistenti
 *     (maiuscole, spazi, trattini e accenti ignorati);
 *  3. tra le parti di un nome composto si preferisce un genere specifico a
 *     "Rock" o "Pop" generici;
 *  4. se niente corrisponde, si crea un genere con il primo nome pulito
 *     (solo se la creazione è ammessa).
 * I nomi riconosciuti come rumore danno null: meglio nessun genere che uno
 * sbagliato.
 *
 * Compatibile PHP 7.4 e MySQL 5.7. Nessuna dipendenza da intl/iconv.
 *
 * Posizionare in: app/services/GenreNormalizer.php
 */
class GenreNormalizer
{
    /**
     * Alias: chiave normalizzata (vedi key()) => nome canonico del genere.
     * Il genere canonico viene creato se non esiste ancora.
     */
    const ALIASES = [
        // Alternative: nomi generici, localizzati (iTunes/Deezer) e abbreviati
        'alternative'          => 'Alternative Rock',
        'altrock'              => 'Alternative Rock',
        'alternativaeindie'    => 'Alternative Rock',
        'alternativeandindie'  => 'Alternative Rock',
        'alternatifetinde'     => 'Alternative Rock',
        'indiealternative'     => 'Alternative Rock',
        'alternativeindie'     => 'Alternative Rock',
        'alternativeandpunk'   => 'Alternative Rock',
        // Elettronica localizzata
        'electronique'         => 'Electronic',
        'elettronica'          => 'Electronic',
        'italianelectronic'    => 'Electronic',
        'italianalternative'   => 'Alternative Rock',
        // Decisioni di ottobre 2026 sull'accorpamento dei generi
        'punkrock'             => 'Punk',
        'punkennewwave'        => 'Punk',
        'postrock'             => 'Post-Rock',
        'posthardcore'         => 'Post-Hardcore',
        // Varianti di grafia con due forme già presenti in archivio
        'britpop'              => 'Britpop',
        'avantgarde'           => 'Avant-Garde',
        'rocknroll'            => 'Rock & Roll',
        'rockandroll'          => 'Rock & Roll',
        // Accorpamenti del 13/12/2026
        'psychedelic'          => 'Psychedelic Rock',
        'altpop'               => 'Alternative Pop',
    ];

    /** Chiavi che non indicano un genere */
    const JUNK_KEYS = [
        'unknown', 'unknowngenre', 'other', 'others', 'misc', 'miscellaneous',
        'genre', 'none', 'na', 'various', 'default', 'scannerprobe',
    ];

    /** Generi troppo generici per vincere su una parte più specifica */
    const GENERIC_KEYS = ['rock', 'pop'];

    const MAX_NAME_LENGTH = 60;

    /** @var PDO */
    private $db;

    /** @var array<string, int>|null chiave normalizzata => id genere */
    private $byKey = null;

    /** @var array<int, string> id => nome */
    private $names = [];

    /** @var array<string, int> nome in minuscolo => id (solo bersagli validi) */
    private $byName = [];

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?: Database::getInstance();
    }

    // ----------------------------------------------------------
    // API
    // ----------------------------------------------------------

    /**
     * Id del genere corrispondente al nome grezzo.
     * Con $allowCreate il genere viene creato se nessun nome corrisponde.
     * Restituisce null per un nome vuoto o di solo rumore.
     */
    public function resolveId(string $raw, bool $allowCreate = true): ?int
    {
        $plan = $this->plan($raw);
        if ($plan === null) {
            return null;
        }

        if ($plan['id'] !== null) {
            return $plan['id'];
        }

        if (!$allowCreate) {
            return null;
        }

        return $this->create($plan['name']);
    }

    /**
     * Nome con cui il genere comparirebbe in archivio, senza creare nulla.
     * Usato per mostrare nel form il nome canonico proposto dalle fonti.
     * Restituisce '' per un nome vuoto o di solo rumore.
     */
    public function canonicalName(string $raw): string
    {
        $plan = $this->plan($raw);
        if ($plan === null) {
            return '';
        }
        if ($plan['id'] !== null) {
            return $this->names[$plan['id']] ?? $plan['name'];
        }
        return $plan['name'];
    }

    /**
     * Chiave di confronto: minuscole, accenti tolti, "&" come "and",
     * solo lettere e cifre. "Post-Rock", "post rock" e "PostRock" danno
     * "postrock"; "Alternatif et Indé" dà "alternatifetinde".
     */
    public static function key(string $name): string
    {
        $s = function_exists('mb_strtolower') ? mb_strtolower($name, 'UTF-8') : strtolower($name);
        $s = strtr($s, self::accentMap());
        $s = str_replace('&', 'and', $s);
        return (string)preg_replace('/[^a-z0-9]+/', '', $s);
    }

    // ----------------------------------------------------------
    // Risoluzione
    // ----------------------------------------------------------

    /**
     * Decide il genere senza scrivere nulla.
     *
     * @return array{id: ?int, name: string}|null  null = nessun genere
     */
    private function plan(string $raw): ?array
    {
        $whole = $this->clean($raw);
        if ($whole === '') {
            return null;
        }
        // Un URL o un dominio nel campo genere è rumore per intero: non va
        // spezzato in parti ("http:", "x.y", ...).
        if (preg_match('~(https?://|www\.)~i', $whole)) {
            return null;
        }

        $this->loadGenres();

        // 1. Nome intero: copre "Indie / Alternative" e "Pop, Rock" prima
        //    che la divisione li spezzi.
        if (!$this->isJunk($whole)) {
            $hit = $this->match($whole);
            if ($hit !== null) {
                return $hit;
            }
        }

        // 2. Parti di un nome composto
        $parts = $this->splitParts($whole);
        if (count($parts) > 1) {
            $generic = null;
            foreach ($parts as $part) {
                $hit = $this->match($part);
                if ($hit === null) {
                    continue;
                }
                if (in_array(self::key($hit['name']), self::GENERIC_KEYS, true)) {
                    if ($generic === null) {
                        $generic = $hit;
                    }
                    continue;
                }
                return $hit;
            }
            if ($generic !== null) {
                return $generic;
            }
        }

        // 3. Nessuna corrispondenza: si propone il primo nome pulito
        foreach ($parts as $part) {
            if (!$this->isJunk($part)) {
                return ['id' => null, 'name' => $part];
            }
        }

        return null;
    }

    /**
     * Corrispondenza di un singolo nome: alias, poi generi esistenti.
     *
     * @return array{id: ?int, name: string}|null
     */
    private function match(string $name): ?array
    {
        $k = self::key($name);
        if ($k === '' || in_array($k, self::JUNK_KEYS, true)) {
            return null;
        }

        if (isset(self::ALIASES[$k])) {
            $canonical = self::ALIASES[$k];
            // Prima il nome canonico esatto, poi una sua variante di grafia
            $exact = $this->lower($canonical);
            if (isset($this->byName[$exact])) {
                $id = $this->byName[$exact];
                return ['id' => $id, 'name' => $this->names[$id]];
            }
            $ck = self::key($canonical);
            if (isset($this->byKey[$ck])) {
                $id = $this->byKey[$ck];
                return ['id' => $id, 'name' => $this->names[$id]];
            }
            return ['id' => null, 'name' => $canonical];
        }

        if (isset($this->byKey[$k])) {
            $id = $this->byKey[$k];
            return ['id' => $id, 'name' => $this->names[$id]];
        }

        return null;
    }

    /** Parti di un nome composto, separate da ; , / */
    private function splitParts(string $name): array
    {
        $out = [];
        foreach (preg_split('~\s*[;,/]\s*~u', $name) as $p) {
            $p = $this->clean($p);
            if ($p !== '') {
                $out[] = $p;
            }
        }
        return $out ?: [$name];
    }

    /** Spazi ridotti, lunghezza massima della colonna genres.name */
    private function clean(string $name): string
    {
        $name = trim((string)preg_replace('/\s+/u', ' ', $name));
        if (function_exists('mb_substr')) {
            return mb_substr($name, 0, self::MAX_NAME_LENGTH, 'UTF-8');
        }
        return substr($name, 0, self::MAX_NAME_LENGTH);
    }

    /**
     * Rumore: domini e URL, nomi senza lettere, chiavi note come
     * "Unknown". Non si scartano nomi solo perché sconosciuti.
     */
    private function isJunk(string $name): bool
    {
        if (preg_match('~(https?://|www\.)~i', $name)) {
            return true;
        }
        // Dominio senza spazi: "disky.blogfree.net"
        if (preg_match('~^[^\s]+\.[a-z]{2,}(/\S*)?$~i', $name)) {
            return true;
        }
        $k = self::key($name);
        if ($k === '' || ctype_digit($k)) {
            return true;
        }
        return in_array($k, self::JUNK_KEYS, true);
    }

    // ----------------------------------------------------------
    // Database
    // ----------------------------------------------------------

    /**
     * Carica i generi una volta per istanza. Se più generi hanno la stessa
     * chiave (doppioni non ancora accorpati) vince quello con l'id più
     * basso, cioè il più vecchio; gli alias hanno comunque la precedenza.
     *
     * Non diventano bersagli i generi già presenti che sono composti
     * ("Alternative Rock; Grunge; Blues Rock", "Pop, Rock") o rumore
     * ("disky.blogfree.net"): restano nel database finché non vengono
     * puliti, ma non ricevono dischi nuovi.
     */
    private function loadGenres(): void
    {
        if ($this->byKey !== null) {
            return;
        }
        $this->byKey  = [];
        $this->names  = [];
        $this->byName = [];

        $rows = $this->db->query('SELECT id, name FROM genres ORDER BY id ASC')->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $id   = (int)$r['id'];
            $name = (string)$r['name'];
            $this->names[$id] = $name;
            if (preg_match('~[;,/]~', $name) || $this->isJunk($name)) {
                continue;
            }
            $this->byName[$this->lower($name)] = $id;
            $k = self::key($name);
            if ($k !== '' && !isset($this->byKey[$k])) {
                $this->byKey[$k] = $id;
            }
        }
    }

    private function lower(string $s): string
    {
        return function_exists('mb_strtolower') ? mb_strtolower($s, 'UTF-8') : strtolower($s);
    }

    /** Crea il genere (o lo ritrova se creato nel frattempo) e aggiorna la cache. */
    private function create(string $name): ?int
    {
        $name = $this->clean($name);
        if ($name === '') {
            return null;
        }

        $ins = $this->db->prepare('INSERT IGNORE INTO genres (name) VALUES (:name)');
        $ins->execute([':name' => $name]);

        $sel = $this->db->prepare('SELECT id, name FROM genres WHERE name = :name LIMIT 1');
        $sel->execute([':name' => $name]);
        $row = $sel->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }

        $id = (int)$row['id'];
        $this->names[$id] = (string)$row['name'];
        $this->byName[$this->lower((string)$row['name'])] = $id;
        $k = self::key((string)$row['name']);
        if ($k !== '' && !isset($this->byKey[$k])) {
            $this->byKey[$k] = $id;
        }
        return $id;
    }

    /** Lettere accentate latine più comuni => lettera base (minuscole). */
    private static function accentMap(): array
    {
        return [
            'à' => 'a', 'á' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a', 'å' => 'a', 'æ' => 'ae',
            'ç' => 'c', 'è' => 'e', 'é' => 'e', 'ê' => 'e', 'ë' => 'e',
            'ì' => 'i', 'í' => 'i', 'î' => 'i', 'ï' => 'i', 'ñ' => 'n',
            'ò' => 'o', 'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o', 'ø' => 'o', 'œ' => 'oe',
            'ù' => 'u', 'ú' => 'u', 'û' => 'u', 'ü' => 'u', 'ý' => 'y', 'ÿ' => 'y', 'ß' => 'ss',
        ];
    }
}
