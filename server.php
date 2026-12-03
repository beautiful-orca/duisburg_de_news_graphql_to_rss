<?php
// Duisburg Pressemeldungen Kategorien - RSS Feed Adapter
// Usage: GET /server.php?category=stadtentwicklung
// Optional: ?no-cache=1 to bypass all caches for this request
// Optional: ?max-entries=N to limit the feed to N entries (default 25, max 100)

const BASE_URL = 'https://www.duisburg.de';
const GRAPHQL_URL = BASE_URL . '/api/graphql/';

const CATEGORY_CONFIG = [
    'alle_news'                => ['groups' => ['8678'], 'categories' => ['1912', '2028']],
    'besondere_ereignisse'      => ['groups' => ['8678'], 'categories' => ['1912', '2034']],
    'bezirk_hamborn'           => ['groups' => ['8697'], 'categories' => ['1912', '2043']],
    'bezirk_homberg_ruhrort_baerl' => ['groups' => ['8678'], 'categories' => ['1912', '2045']],
    'bezirk_meiderich_beeck'   => ['groups' => ['8678'], 'categories' => ['1912', '2042']],
    'bezirk_mitte'             => ['groups' => ['8678'], 'categories' => ['1912', '2048']],
    'bezirk_rheinhausen'       => ['groups' => ['8678'], 'categories' => ['1912', '2046']],
    'bezirk_sued'              => ['groups' => ['8678'], 'categories' => ['1912', '2047']],
    'bezirk_walsum'            => ['groups' => ['8678'], 'categories' => ['1912', '2044']],
    'digitalisierung'          => ['groups' => ['8678'], 'categories' => ['1912', '2033']],
    'feuerwehr'                => ['groups' => ['8678'], 'categories' => ['1912', '2040']],
    'interkulturelles'         => ['groups' => ['8678'], 'categories' => ['1912', '2025']],
    'kinder_familien_senioren' => ['groups' => ['8678'], 'categories' => ['1912', '2039']],
    'kultur'                   => ['groups' => ['8678'], 'categories' => ['1912', '2026']],
    'soziales'                 => ['groups' => ['8678'], 'categories' => ['1912', '2024']],
    'sport'                    => ['groups' => ['8678'], 'categories' => ['1912', '2036']],
    'stadtbibliothek'          => ['groups' => ['8678'], 'categories' => ['1912', '2031']],
    'stadtentwicklung'         => ['groups' => ['8678'], 'categories' => ['1912', '2030']],
    'stadtverwaltung'          => ['groups' => ['8678'], 'categories' => ['1912', '2032']],
    'tourismus'                => ['groups' => ['8678'], 'categories' => ['1912', '2029']],
    'umwelt'                   => ['groups' => ['8678'], 'categories' => ['1912', '2027']],
    'veranstaltungen'          => ['groups' => ['8678'], 'categories' => ['1912', '2038']],
    'verkehr'                  => ['groups' => ['8678'], 'categories' => ['1912', '2041']],
    'vhs'                      => ['groups' => ['8678'], 'categories' => ['1912', '2037']],
    'wirtschaft'               => ['groups' => ['8678'], 'categories' => ['1912', '2035']],
];

const GQL_QUERY = 'query Search($searchInput: SearchInput!) {
  search(input: $searchInput) {
    total
    results {
      id
      teaser {
        ... on NewsTeaser {
          headline
          text
          date
          link { url }
        }
      }
    }
  }
}';

// ---- Caching ----
// File-based cache in the system temp dir (works regardless of web-root
// write permissions). Three tiers:
//   - FEED:    the fully-assembled Atom XML for a category and entry limit.
//              A hit here skips the GraphQL call, every article fetch, and
//              XML assembly entirely — this is the fast path.
//   - SEARCH:  the raw GraphQL search results (used to rebuild the feed
//              when the feed cache is stale but articles might still be
//              cached individually).
//   - ARTICLE: individual article bodies, which change far less often
//              than the list of headlines.
//
// The directory defaults to the system temp dir but can be overridden with
// the ADAPTER_CACHE_DIR env var — point it at a mounted volume in a container
// so the cache survives container restarts.
define('CACHE_DIR', getenv('ADAPTER_CACHE_DIR') ?: sys_get_temp_dir() . '/duisburg_pressemeldungen_kategorien_cache');
const CACHE_TTL_FEED    = 3300;    // 55 minutes
const CACHE_TTL_SEARCH  = 3300;    // 55 minutes
const CACHE_TTL_ARTICLE = 86400;  // 24 hours

// Article bodies are fetched over a bounded queue so one rebuild never opens
// a connection per hit: 25 GraphQL results used to mean 25 simultaneous
// connections to duisburg.de, times every category a poller refreshes.
const ARTICLE_FETCH_CONCURRENCY = 8;
const ARTICLE_FETCH_BUDGET      = 45; // seconds for the whole article phase

// ---- Entry limit ----
// Optional ?max-entries=N controls how many entries the feed carries
// (default 25). It is clamped to MAX_ENTRIES_LIMIT because every entry
// triggers detail-page fetches: an unbounded value would mean an unbounded
// fetch batch and minutes of runtime on a single request.
const DEFAULT_ENTRIES_LIMIT = 25;
const MAX_ENTRIES_LIMIT     = 100;

$noCache = isset($_GET['no-cache']) && $_GET['no-cache'] == '1';
$maxEntries = parseMaxEntries($_GET['max-entries'] ?? null);

function ensureCacheDir(): void {
    if (!is_dir(CACHE_DIR)) {
        @mkdir(CACHE_DIR, 0775, true);
    }
}

function cacheFilePath(string $key): string {
    return CACHE_DIR . '/' . $key . '.json';
}

function cacheGet(string $key, int $ttl) {
    $file = cacheFilePath($key);
    if (!is_file($file)) {
        return null;
    }
    if (time() - filemtime($file) > $ttl) {
        return null; // expired; caller will refetch and overwrite
    }
    $raw = @file_get_contents($file);
    if ($raw === false) {
        return null;
    }
    $decoded = json_decode($raw, true);
    return $decoded === null ? null : $decoded;
}

/** Like cacheGet, but also returns the entry's age in seconds (for ETag/Last-Modified). */
function cacheGetWithAge(string $key, int $ttl): ?array {
    $file = cacheFilePath($key);
    if (!is_file($file)) {
        return null;
    }
    $mtime = filemtime($file);
    if (time() - $mtime > $ttl) {
        return null;
    }
    $raw = @file_get_contents($file);
    if ($raw === false) {
        return null;
    }
    $decoded = json_decode($raw, true);
    if ($decoded === null) {
        return null;
    }
    return ['value' => $decoded, 'mtime' => $mtime];
}

function cacheSet(string $key, $value): void {
    ensureCacheDir();
    $file = cacheFilePath($key);

    // Encode before touching the file system: a value that cannot be encoded
    // must not replace a good entry with a broken one.
    $json = json_encode($value);
    if ($json === false) {
        logEvent('WARN', sprintf('cache: %s is not JSON-encodable: %s', $key, json_last_error_msg()));
        return;
    }

    $tmp = $file . '.' . getmypid() . '.tmp';
    $written = @file_put_contents($tmp, $json);

    // A short write (full disk, quota) renamed into place would be served as
    // a truncated feed for the whole TTL, so compare the byte count first.
    if ($written !== strlen($json)) {
        @unlink($tmp);
        logEvent('WARN', sprintf(
            'cache: short write for %s (%s of %d bytes), kept previous entry',
            $key,
            var_export($written, true),
            strlen($json)
        ));
        return;
    }

    @rename($tmp, $file); // avoids readers seeing a half-written file
}

function cacheKey(string $prefix, string $input): string {
    return $prefix . '_' . sha1($input);
}

/**
 * Opportunistically remove expired cache files.
 * Runs on a small fraction of requests to keep overhead low.
 */
function cacheCleanup(int $maxAge): void {
    if (!is_dir(CACHE_DIR)) {
        return;
    }
    if (mt_rand(1, 100) > 5) {
        return; // only run cleanup ~5% of the time
    }
    foreach (glob(CACHE_DIR . '/*.json') ?: [] as $file) {
        if (time() - filemtime($file) > $maxAge) {
            @unlink($file);
        }
    }
}

// ---- Rebuild locking ----
// One rebuild per category at a time. With more than one PHP worker (FPM, or
// php -S with PHP_CLI_SERVER_WORKERS) two pollers can miss the feed cache
// simultaneously; without a lock each would fire a full GraphQL + article
// fetch storm at the CMS. flock() is used because the kernel releases it when
// the process dies — a crashed rebuild cannot leave a stale lock behind the
// way a pid file would. Lock files use a .lock suffix so cacheCleanup()'s
// *.json glob ignores them.

/**
 * @return resource|false|null the lock handle, false on IO error (proceed
 *                              without locking), null when another process
 *                              holds the lock
 */
function acquireRebuildLock(string $category, bool $nonBlocking) {
    ensureCacheDir();
    $dir = CACHE_DIR . '/locks';
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    $fh = @fopen($dir . '/' . sha1($category) . '.lock', 'c');
    if ($fh === false) {
        logEvent('WARN', 'lock: cannot open lock file for category=' . $category . ', proceeding without lock');
        return false;
    }
    $ok = flock($fh, $nonBlocking ? LOCK_EX | LOCK_NB : LOCK_EX);
    if (!$ok) {
        fclose($fh);
        return null;
    }
    return $fh;
}

/** @param resource|false|null $fh */
function releaseRebuildLock($fh): void {
    if (is_resource($fh)) {
        flock($fh, LOCK_UN);
        fclose($fh);
    }
}

// ---- Logging ----
// Diagnostics go to a file next to the cache, size-rotated so it can run
// unattended: once the active file reaches LOG_MAX_BYTES it becomes .1, the
// older rotations shift up, and anything past LOG_KEEP is dropped. Only
// problems and feed builds are logged — a cache hit writes nothing.
const LOG_MAX_BYTES = 1048576; // 1 MiB per file
const LOG_KEEP      = 3;       // rotated files kept, newest first: .1 .. .3

function logFilePath(): string {
    return CACHE_DIR . '/logs/adapter.log';
}

function rotateLogFile(): void {
    $file = logFilePath();
    clearstatcache(true, $file);
    if (!is_file($file) || @filesize($file) < LOG_MAX_BYTES) {
        return;
    }
    for ($i = LOG_KEEP - 1; $i >= 1; $i--) {
        if (is_file($file . '.' . $i)) {
            @rename($file . '.' . $i, $file . '.' . ($i + 1));
        }
    }
    @rename($file, $file . '.1');
}

/**
 * Append one diagnostic line. Best-effort only: logging must never throw,
 * print, or otherwise disturb the feed response, so every IO call is
 * suppressed and failures are silently ignored.
 */
function logEvent(string $level, string $message): void {
    $file = logFilePath();
    $dir = dirname($file);
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    rotateLogFile();

    $line = sprintf(
        "[%s] %s %s\n",
        date('c'),
        $level,
        str_replace(["\r", "\n"], ' ', $message)
    );
    @file_put_contents($file, $line, FILE_APPEND | LOCK_EX);
}

/**
 * Drop characters that XML 1.0 does not allow at all.
 *
 * htmlspecialchars() escapes markup but passes C0 controls straight through,
 * and a single stray 0x08 turns the assembled feed into unparsable XML — one
 * bad byte in one headline would take the whole response down. Valid UTF-8 is
 * required for the /u pattern, so call this on already-escaped text.
 */
function stripInvalidXmlChars(string $text): string {
    $stripped = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text);
    return $stripped ?? $text;
}

/**
 * Reverse the classic double-encoding (UTF-8 bytes misread as Latin-1 /
 * Windows-1252 and re-encoded, producing "Ã¤" for "ä", "â€ž" for "„").
 *
 * Only applied when the string carries the telltale lead characters AND the
 * reversal yields valid UTF-8 — a legitimate "Ã" in the source (e.g.
 * "Ã propos") reverses to an invalid byte sequence and is left alone. The
 * reversal is lossless per character and needs no extension: U+0080–U+00FF
 * map back to the single byte they were mistaken for, the Windows-1252
 * punctuation block maps back to 0x80–0x9F, and anything else (ASCII, emoji,
 * already-correct text) keeps its original bytes.
 */
function fixDoubleEncodedUtf8(string $text): string {
    // Lead byte of a 2/3-byte UTF-8 sequence misread as Latin-1/cp1252 (Ã, Â,
    // â), followed by any non-ASCII char. The reversal-validity check below
    // is what rejects false positives.
    if (preg_match('/[ÃÂâ][^\x00-\x7F]/u', $text) !== 1) {
        return $text;
    }

    // Windows-1252 chars for the 0x80–0x9F byte range, as they appear after a
    // cp1252 misread of UTF-8 lead/trail bytes.
    static $cp1252 = [
        0x20AC => 0x80, 0x201A => 0x82, 0x0192 => 0x83, 0x201E => 0x84, 0x2026 => 0x85,
        0x2020 => 0x86, 0x2021 => 0x87, 0x02C6 => 0x88, 0x2030 => 0x89, 0x0160 => 0x8A,
        0x2039 => 0x8B, 0x0152 => 0x8C, 0x017D => 0x8E, 0x2018 => 0x91, 0x2019 => 0x92,
        0x201C => 0x93, 0x201D => 0x94, 0x2022 => 0x95, 0x2013 => 0x96, 0x2014 => 0x97,
        0x02DC => 0x98, 0x2122 => 0x99, 0x0161 => 0x9A, 0x203A => 0x9B, 0x0153 => 0x9C,
        0x017E => 0x9E, 0x0178 => 0x9F,
    ];

    $reversed = preg_replace_callback(
        '/[^\x00-\x7F]/u',
        function (array $m) use ($cp1252): string {
            $b = unpack('C*', $m[0]);
            if ($b === false) {
                return $m[0];
            }
            if (count($b) === 2) {
                $cp = (($b[1] & 0x1F) << 6) | ($b[2] & 0x3F);        // U+0080–U+00FF
            } elseif (count($b) === 3) {
                $cp = (($b[1] & 0x0F) << 12) | (($b[2] & 0x3F) << 6) | ($b[3] & 0x3F);
            } else {
                return $m[0]; // 4-byte char (emoji etc.): keep the original bytes
            }
            if ($cp <= 0xFF) {
                return chr($cp);
            }
            return isset($cp1252[$cp]) ? chr($cp1252[$cp]) : $m[0];
        },
        $text
    );

    if ($reversed === null || preg_match('//u', $reversed) !== 1) {
        return $text;
    }
    return $reversed;
}

function cleanText(string $text): string {
    $text = fixDoubleEncodedUtf8($text);

    // ENT_SUBSTITUTE: without it htmlspecialchars() returns '' for a string
    // that is not valid UTF-8, silently deleting the value instead of
    // replacing only the broken bytes.
    $escaped = htmlspecialchars($text, ENT_XML1 | ENT_SUBSTITUTE, 'UTF-8');

    return stripInvalidXmlChars($escaped);
}

function cleanHref(string $href): string {
    // The CMS obfuscates email addresses in the markup by replacing @ and .
    // with look-alike glyphs (U+26B9, U+25E6). In the raw HTML those glyphs
    // are percent-encoded; the DOM may also hand them over already decoded,
    // so both forms are mapped.
    //
    // There is deliberately no blanket urldecode(): getAttribute() has
    // already entity-decoded the value, and decoding percent sequences a
    // second time corrupts URLs that legitimately contain %2F, %23, %3F or
    // %C3%A4 (path segments, fragments, umlauts in file names). Only the
    // known obfuscation marks are translated; everything else stays exactly
    // as the server sent it, which is the correct form for a URL.
    return strtr($href, [
        '%E2%9A%B9' => '@', "\u{26B9}" => '@',
        '%E2%97%A6' => '.', "\u{25E6}" => '.',
    ]);
}

/**
 * Turn a raw href from the CMS into a safe absolute URL for the feed:
 * de-obfuscate, absolutize relative paths against the site root, and allow
 * only http/https/mailto. Anything else (javascript:, in-page fragments)
 * yields '' and the caller renders the link text without a link.
 */
function sanitizeArticleHref(string $href): string {
    $href = stripInvalidXmlChars(trim(cleanHref($href)));
    if ($href === '') {
        return '';
    }
    if (preg_match('#^([a-z][a-z0-9+.-]*):#i', $href, $m) === 1) {
        return in_array(strtolower($m[1]), ['http', 'https', 'mailto'], true) ? $href : '';
    }
    if (str_starts_with($href, '//')) {
        return 'https:' . $href;
    }
    if (str_starts_with($href, '#')) {
        return ''; // in-page fragment: meaningless inside a feed entry
    }
    return BASE_URL . '/' . ltrim($href, '/');
}

/** Render an <img> as a self-closed XHTML tag, or '' when it has no usable src. */
function renderImg(DOMElement $img): string {
    $src = $img->getAttribute('src');
    if ($src === '') {
        $src = $img->getAttribute('data-src'); // lazy-loaded images
    }
    $src = sanitizeArticleHref($src);
    if ($src === '') {
        return '';
    }
    return sprintf(
        '<img src="%s" alt="%s"/>',
        htmlspecialchars($src, ENT_XML1 | ENT_SUBSTITUTE, 'UTF-8'),
        cleanText(trim($img->getAttribute('alt')))
    );
}

/**
 * Render the inline content of a block node (paragraph, list item) as an
 * XHTML fragment. The child nodes are walked exactly once, so text inside a
 * link or formatting element is never emitted twice — the old XPath union
 * `.//text() | .//a` matched link text in both branches and duplicated it.
 * Only a small allowlist of inline tags is kept; any other element
 * contributes its text content.
 */
function renderInline(DOMNode $node): string {
    $result = '';
    foreach ($node->childNodes as $child) {
        if ($child->nodeType === XML_TEXT_NODE) {
            $collapsed = preg_replace('/\s+/u', ' ', $child->nodeValue);
            $text = trim(is_string($collapsed) ? $collapsed : $child->nodeValue);
            if ($text !== '') {
                $result .= cleanText($text) . ' ';
            }
            continue;
        }
        if ($child->nodeType !== XML_ELEMENT_NODE) {
            continue;
        }
        $tag = strtolower($child->nodeName);
        if ($tag === 'a') {
            $href = sanitizeArticleHref($child->getAttribute('href'));
            $collapsed = preg_replace('/\s+/u', ' ', $child->nodeValue);
            $text = trim(is_string($collapsed) ? $collapsed : $child->nodeValue);
            if ($text !== '') {
                $label = cleanText($text);
                // An unsafe or unusable href (javascript:, in-page fragment)
                // degrades to plain text instead of a dangerous/broken link.
                $result .= $href !== ''
                    ? sprintf('<a href="%s">%s</a> ', htmlspecialchars($href, ENT_XML1 | ENT_SUBSTITUTE, 'UTF-8'), $label)
                    : $label . ' ';
            }
        } elseif ($tag === 'img') {
            $img = renderImg($child);
            if ($img !== '') {
                $result .= $img . ' ';
            }
        } elseif (in_array($tag, ['strong', 'b', 'em', 'i'], true)) {
            $inner = trim(renderInline($child));
            if ($inner !== '') {
                $result .= "<$tag>$inner</$tag> ";
            }
        } elseif ($tag === 'br') {
            $result .= '<br/>';
        } else {
            // Unknown inline element (span, sub, ...): keep its content.
            $inner = trim(renderInline($child));
            if ($inner !== '') {
                $result .= $inner . ' ';
            }
        }
    }
    return $result;
}

function processParagraph(DOMNode $p): string {
    $result = trim(renderInline($p));
    return $result !== '' ? "<p>$result</p>" : '';
}

/**
 * Build a curl handle with shared sane defaults (gzip transfer, timeouts, UA).
 *
 * @throws RuntimeException when the handle cannot be created at all
 */
function newCurlHandle(string $url, array $extraOpts = []) {
    $ch = curl_init($url);
    if ($ch === false) {
        throw new RuntimeException('curl_init() failed for ' . $url);
    }
    curl_setopt_array($ch, $extraOpts + [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS      => 5, // a redirect loop fails fast instead of burning the timeout
        CURLOPT_ENCODING       => '', // accept & auto-decode gzip/deflate/br
        CURLOPT_TIMEOUT        => 10,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TCP_KEEPALIVE  => 1,
        CURLOPT_HTTPHEADER     => [
            'User-Agent: Mozilla/5.0 (compatible; FreshRSS-Adapter/1.0)',
        ],
    ]);
    return $ch;
}

/**
 * Whether a failed request is worth one retry: transport errors (HTTP code 0
 * — the request never got a response), WAF/rate-limit answers (403, 429) and
 * server errors. The WAF in front of the API intermittently answers perfectly
 * valid requests with a 403 block page, so those count as transient here.
 * Other 4xx are permanent for this request and fail immediately.
 */
function isTransientFailure(int $code): bool {
    return $code === 0 || $code === 403 || $code === 429 || $code >= 500;
}

/**
 * Parse the optional ?max-entries= parameter. Anything that is not a plain
 * non-negative integer falls back to the default; numeric values are clamped
 * to [1, MAX_ENTRIES_LIMIT].
 */
function parseMaxEntries($raw): int {
    if (!is_string($raw) || preg_match('/^\d+$/', trim($raw)) !== 1) {
        return DEFAULT_ENTRIES_LIMIT;
    }
    return max(1, min(MAX_ENTRIES_LIMIT, (int) $raw));
}

function fetchGraphQL(array $config, bool $noCache, int $limit): array {
    $payload = json_encode([
        'operationName' => 'Search',
        'query'         => GQL_QUERY,
        'variables'     => [
            'searchInput' => [
                'filter' => [
                    ['query' => 'sp_contenttype:article'],
                    ['groups' => $config['groups']],
                    ['categories' => $config['categories']],
                    ['relativeDateRange' => ['from' => '-P365D']],
                ],
                'limit'     => $limit,
                'offset'    => 0,
                'sort'      => [['date' => 'DESC']],
                'spellcheck'=> false,
            ],
        ],
    ]);

    // Cache key is derived from the actual request payload, so if the
    // filter/limit/sort ever changes, it naturally gets a fresh cache entry.
    $key = cacheKey('search', $payload);
    if (!$noCache) {
        $cached = cacheGet($key, CACHE_TTL_SEARCH);
        if ($cached !== null) {
            return $cached;
        }
    }

    // One retry on transient failures before falling back to stale cache or
    // failing: a single blip (transport error, WAF block page, 5xx) should
    // not cost a whole rebuild. Non-transient statuses fail immediately.
    $response = false;
    $error = '';
    $code = 0;
    for ($attempt = 1; $attempt <= 2; $attempt++) {
        $ch = newCurlHandle(GRAPHQL_URL, [
            CURLOPT_POST       => true,
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'Referer: ' . BASE_URL,
                'User-Agent: Mozilla/5.0 (compatible; FreshRSS-Adapter/1.0)',
            ],
        ]);

        $response = curl_exec($ch);
        $error = curl_error($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        // A non-2xx (rate limit, WAF, maintenance page) must not be mistaken
        // for a valid answer — treat it like a transport failure.
        if ($error === '' && ($code < 200 || $code >= 300)) {
            $error = sprintf('HTTP %d', $code);
        }

        if ($error === '' || $attempt === 2 || !isTransientFailure($code)) {
            break;
        }
        logEvent('WARN', sprintf('graphql: transient failure (%s), retrying once', $error));
        usleep(300000);
    }

    if ($error !== '') {
        // Fall back to a stale cache entry (if any) rather than failing outright
        $stale = cacheGet($key, PHP_INT_MAX);
        logEvent('WARN', 'graphql: request failed: ' . $error . ($stale !== null ? ' (served stale search results)' : ''));
        if ($stale !== null) {
            return $stale;
        }
        throw new RuntimeException('GraphQL request failed: ' . $error);
    }

    $data = json_decode($response, true);
    if (!is_array($data)) {
        $stale = cacheGet($key, PHP_INT_MAX);
        logEvent('WARN', sprintf('graphql: response is not valid JSON (HTTP %d)', $code) . ($stale !== null ? ' (served stale search results)' : ''));
        if ($stale !== null) {
            return $stale;
        }
        throw new RuntimeException(sprintf('JSON parse error (HTTP %d)', $code));
    }

    if (!empty($data['errors'])) {
        logEvent('WARN', 'graphql: ' . json_encode($data['errors']));
    }

    $results = $data['data']['search']['results'] ?? null;
    if ($results === null && !empty($data['errors'])) {
        // Errors with no data at all are indistinguishable from a failed
        // request — same stale fallback, distinct log line.
        $stale = cacheGet($key, PHP_INT_MAX);
        logEvent('WARN', 'graphql: errors without data: ' . json_encode($data['errors']) . ($stale !== null ? ' (served stale search results)' : ''));
        if ($stale !== null) {
            return $stale;
        }
        throw new RuntimeException('GraphQL returned errors without data');
    }
    if (!is_array($results)) {
        $results = [];
    }

    // Never cache an empty result set. "No results" is far more often a
    // GraphQL hiccup than an empty category, and cached it would look like
    // "no news" to every reader for the whole TTL. The caller fails the build
    // instead and the previously cached feed keeps being served.
    if ($results !== []) {
        cacheSet($key, $results);
    } else {
        logEvent('WARN', 'graphql: empty result set, not cached');
    }

    return $results;
}

/**
 * Convert a document to UTF-8 with the given source charset.
 * Returns null when the conversion is not usable, so callers can fall back.
 */
function convertToUtf8(string $html, string $charset): ?string {
    try {
        if (function_exists('mb_convert_encoding')) {
            $converted = @mb_convert_encoding($html, 'UTF-8', $charset);
        } elseif (function_exists('iconv')) {
            $converted = @iconv($charset, 'UTF-8//TRANSLIT', $html);
            if ($converted === false) {
                // Windows-1252 leaves 0x81/0x8D/0x8F/0x90/0x9D undefined, which
                // makes iconv bail out entirely. Dropping those bytes still
                // beats handing invalid UTF-8 to the XML assembly.
                $converted = @iconv($charset, 'UTF-8//IGNORE', $html);
            }
        } else {
            // Neither mbstring nor iconv is loaded: no converter, let the
            // caller fall back instead of fataling on an undefined function.
            return null;
        }
    } catch (Throwable $e) {
        // mbstring throws on an unknown encoding name, which the remote
        // document can declare.
        return null;
    }

    return is_string($converted) && $converted !== '' ? $converted : null;
}

/**
 * Normalize a fetched document to UTF-8.
 *
 * Deliberately does not require mbstring: the php:cli-alpine image ships
 * without it, and a hard dependency there silently produced empty article
 * bodies. Valid UTF-8 (what duisburg.de serves) is passed through untouched;
 * anything else is converted with iconv.
 *
 * The fallback charset is Windows-1252, not ISO-8859-1: German CMS text uses
 * „ “ – — € from the 0x80–0x9F block, which ISO-8859-1 maps to C1 control
 * characters. Those are illegal in XML and would poison the feed later on.
 */
function toUtf8(string $html): string {
    if (preg_match('//u', $html) === 1) {
        return $html;
    }

    $charset = 'Windows-1252';
    if (preg_match('/<meta[^>]+charset=["\']?([\w-]+)/i', $html, $m) === 1) {
        $declared = strtoupper($m[1]);
        // We only end up in this branch because the document is *not* valid
        // UTF-8, so a declared UTF-8 label is simply wrong — don't follow it.
        if ($declared !== 'UTF-8' && $declared !== 'UTF8') {
            // A Latin-1 label means Windows-1252 in practice (that is what
            // browsers assume): identical below 0x80, but the 0x80–0x9F block
            // carries typographic punctuation instead of C1 controls.
            $charset = in_array($declared, ['ISO-8859-1', 'ISO8859-1', 'ISO88591', 'LATIN1'], true)
                ? 'Windows-1252'
                : $declared;
        }
    }

    $converted = convertToUtf8($html, $charset);
    if ($converted === null && $charset !== 'Windows-1252') {
        // Unknown or unusable label: the safe default still beats invalid UTF-8.
        $converted = convertToUtf8($html, 'Windows-1252');
    }

    return $converted ?? $html;
}

/**
 * XPath predicate that matches a class attribute by whitespace-separated
 * token, not substring: contains(@class, "SP-Content") would also match
 * "SP-Content__header" or a BEM modifier like "SP-Content__body--wide",
 * which the CMS does emit. This requires the exact token to be present.
 */
function hasClass(string $class): string {
    return "contains(concat(' ', normalize-space(@class), ' '), ' " . $class . " ')";
}

/**
 * Extract article body HTML from a fetched HTML document.
 *
 * The body container is located first and everything is then read from it in
 * document order, so paragraphs, list items, headings and images keep their
 * original sequence — and a page that nests the body div inside an
 * SP-Content article no longer yields every paragraph twice.
 */
function extractArticleContent(string $html): string {
    $html = toUtf8($html);

    $dom = new DOMDocument();
    // The encoding declaration pins libxml to UTF-8. Without it loadHTML()
    // re-decodes the string according to the document's own <meta charset>,
    // which undoes exactly the conversion toUtf8() just made.
    @$dom->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
    $xpath = new DOMXPath($dom);

    $container = $xpath->query(
        '//div[' . hasClass('SP-Content__body') . '] | //article[' . hasClass('SP-Content') . ']'
    )->item(0);
    if ($container === null) {
        return '';
    }

    $content = '';

    // One query in document order. p/li/img nested inside another matched
    // block are excluded so nothing is emitted twice — an img inside a p or
    // li is handled by renderInline() as part of that block instead.
    $nodes = $xpath->query(
        './/p[not(ancestor::p or ancestor::li)]'
        . ' | .//li[not(ancestor::li)]'
        . ' | .//h2 | .//h3'
        . ' | .//img[not(ancestor::p or ancestor::li)]',
        $container
    );
    foreach ($nodes as $node) {
        switch ($node->nodeName) {
            case 'p':
                // Skip paragraphs that only contain dates (e.g. "21. Januar 2026")
                $text = trim($node->nodeValue);
                if (preg_match('/^\d{1,2}\.\s?\w+\s\d{4}$/u', $text) === 1
                    || preg_match('/^\d{1,2}\.\d{1,2}\.\d{4}$/', $text) === 1) {
                    continue 2;
                }
                $content .= processParagraph($node);
                break;
            case 'li':
                $content .= processParagraph($node);
                break;
            case 'h2':
            case 'h3':
                $collapsed = preg_replace('/\s+/u', ' ', $node->nodeValue);
                $text = trim(is_string($collapsed) ? $collapsed : $node->nodeValue);
                if ($text !== '') {
                    $tag = $node->nodeName;
                    $content .= "<$tag>" . cleanText($text) . "</$tag>";
                }
                break;
            case 'img':
                $content .= renderImg($node);
                break;
        }
    }

    $linkItems = $xpath->query('//div[' . hasClass('SP-LinkList__item') . ']');
    foreach ($linkItems as $item) {
        $link = $item->getElementsByTagName('a')->item(0);
        if ($link) {
            $href = sanitizeArticleHref($link->getAttribute('href'));
            $textNode = $xpath->query('.//span[' . hasClass('SP-Link__text') . ']', $item)->item(0);
            $text = cleanText($textNode ? trim($textNode->nodeValue) : 'Link');
            $content .= $href !== ''
                ? sprintf('<p><a href="%s">%s</a></p>', htmlspecialchars($href, ENT_XML1 | ENT_SUBSTITUTE, 'UTF-8'), $text)
                : '<p>' . $text . '</p>';
        }
    }

    return trim($content);
}

/**
 * Detect the CMS error page.
 *
 * A missing page is not served as a bare 404 body: the CMS answers with
 * HTTP 404 *and* its complete layout, including a real SP-Content__body
 * holding "SERVER FEHLER 404" and a paragraph of error text. Left alone,
 * that paragraph is extracted as if it were the article body. The status
 * is the reliable signal; the marker catches the same page should it ever
 * come back with HTTP 200.
 */
function isCmsErrorPage(string $html): bool {
    return str_contains($html, 'SERVER FEHLER')
        || str_contains($html, 'Die angeforderte Datei oder das angeforderte Verzeichnis wurde nicht gefunden');
}

/**
 * Fetch article bodies for multiple URLs concurrently using curl_multi.
 * Returns [url => content]. Cache hits are resolved without any network
 * call; cache misses go out over the wire with at most
 * ARTICLE_FETCH_CONCURRENCY transfers in flight at a time.
 *
 * @return array<string,string>
 */
function fetchArticlesContent(array $urls, bool $noCache): array {
    $urls = array_values(array_unique($urls));
    $results = [];
    $toFetch = []; // url => cache key

    foreach ($urls as $url) {
        $key = cacheKey('article', $url);
        if (!$noCache) {
            $cached = cacheGet($key, CACHE_TTL_ARTICLE);
            // An empty body is never useful, so treat it as a miss and retry
            // instead of serving it for the rest of the 24h article TTL.
            if ($cached !== null && ($cached['content'] ?? '') !== '') {
                $results[$url] = $cached['content'];
                continue;
            }
        }
        $toFetch[$url] = $key;
    }

    if (empty($toFetch)) {
        return $results;
    }

    $mh = curl_multi_init();
    // Bound the connection pool as well, not just the live transfers: curl
    // would otherwise keep a socket per URL open for the rest of the request.
    curl_multi_setopt($mh, CURLMOPT_MAXCONNECTS, ARTICLE_FETCH_CONCURRENCY);

    $pending = $toFetch; // url => cache key, not started yet
    $active = [];        // spl_object_id => ['ch' => handle, 'url' => url]
    $done = [];          // finished transfers: ['ch', 'url', 'result']
    $deadline = microtime(true) + ARTICLE_FETCH_BUDGET;

    // Refill freed slots. Queueing instead of adding every handle at once
    // keeps a rebuild at ARTICLE_FETCH_CONCURRENCY connections to the CMS
    // rather than one per hit.
    $fillSlots = function () use (&$pending, &$active, $mh): void {
        while (count($active) < ARTICLE_FETCH_CONCURRENCY && $pending !== []) {
            $url = array_key_first($pending);
            unset($pending[$url]);
            $ch = newCurlHandle($url);
            curl_multi_add_handle($mh, $ch);
            $active[spl_object_id($ch)] = ['ch' => $ch, 'url' => $url];
        }
    };

    $fillSlots();
    while ($active !== []) {
        do {
            $status = curl_multi_exec($mh, $running);
        } while ($status === CURLM_CALL_MULTI_PERFORM);

        // Transport failures are not visible through curl_error() on a multi
        // handle — they only surface together with the completion, so the
        // result is recorded as each transfer finishes.
        while (($info = curl_multi_info_read($mh)) !== false) {
            $id = spl_object_id($info['handle']);
            if (!isset($active[$id])) {
                continue;
            }
            $done[] = [
                'ch'     => $active[$id]['ch'],
                'url'    => $active[$id]['url'],
                'result' => $info['result'],
            ];
            unset($active[$id]);
        }

        $fillSlots();

        if ($active === []) {
            break;
        }
        if ($status !== CURLM_OK) {
            logEvent('WARN', 'article fetch: curl_multi_exec failed: ' . curl_multi_strerror($status));
            break;
        }
        // Hard cap on the whole phase: without it a transfer that never
        // finishes keeps this loop alive for as long as the request lives.
        if (microtime(true) >= $deadline) {
            logEvent('WARN', sprintf(
                'article fetch: %d second budget exhausted with %d transfer(s) in flight',
                ARTICLE_FETCH_BUDGET,
                count($active)
            ));
            break;
        }
        if ($running) {
            // select() returns -1 when there is nothing to wait on; sleeping
            // briefly keeps that case from spinning the CPU until the deadline.
            if (curl_multi_select($mh, 1.0) === -1) {
                usleep(10000);
            }
        }
    }

    // Anything still in flight (budget or multi error) counts as failed.
    foreach ($active as $entry) {
        $done[] = ['ch' => $entry['ch'], 'url' => $entry['url'], 'result' => CURLE_OPERATION_TIMEDOUT];
    }

    foreach ($done as $transfer) {
        $ch = $transfer['ch'];
        $url = $transfer['url'];
        $key = $toFetch[$url];
        $html = curl_multi_getcontent($ch);
        $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = $transfer['result'] !== CURLE_OK ? curl_strerror($transfer['result']) : curl_error($ch);

        curl_multi_remove_handle($mh, $ch);
        curl_close($ch);

        // Everything that must not be treated as an article body, in the
        // order the evidence becomes available.
        $reason = '';
        if ($error !== '') {
            $reason = $error;
        } elseif (empty($html)) {
            $reason = sprintf('empty response (HTTP %d)', $code);
        } elseif ($code >= 400 || isCmsErrorPage($html)) {
            $reason = sprintf('CMS error page (HTTP %d)', $code);
        }

        if ($reason !== '') {
            // Fall back to a stale cache entry (if any); otherwise leave
            // this article out so the caller can fall back to the teaser text.
            $stale = cacheGet($key, PHP_INT_MAX);
            logEvent('WARN', sprintf('article unavailable for %s: %s', $url, $reason));
            $results[$url] = $stale['content'] ?? '';
        } else {
            try {
                $content = extractArticleContent($html);
                if ($content !== '') {
                    cacheSet($key, ['content' => $content]);
                } else {
                    // Either the page carried no body or the markup we key on
                    // moved — this is the failure that stays invisible in the
                    // feed itself, so it gets a line of its own.
                    logEvent('WARN', sprintf(
                        'no article body extracted from %s (HTTP %d, %d bytes)',
                        $url,
                        $code,
                        strlen($html)
                    ));
                }
                $results[$url] = $content;
            } catch (Throwable $e) {
                logEvent('ERROR', sprintf(
                    'article extraction failed for %s: %s: %s',
                    $url,
                    get_class($e),
                    $e->getMessage()
                ));
                $stale = cacheGet($key, PHP_INT_MAX);
                $results[$url] = $stale['content'] ?? '';
            }
        }
    }

    curl_multi_close($mh);

    return $results;
}

/**
 * Resolve a teaser's link to an absolute article URL, or null when the
 * teaser carries no usable link. Shared by the URL collection in main and by
 * toAtom(), so the URL that gets fetched and the URL emitted as <id>/<link>
 * can never diverge. Relative paths are resolved against the site root
 * (which also fixes links without a leading slash, previously concatenated
 * as "https://www.duisburg.defoo"); non-http(s) schemes are rejected.
 */
function teaserUrl(array $teaser): ?string {
    $raw = $teaser['link']['url'] ?? null;
    if (!is_string($raw) || $raw === '') {
        return null;
    }
    if (preg_match('#^([a-z][a-z0-9+.-]*):#i', $raw, $m) === 1) {
        return in_array(strtolower($m[1]), ['http', 'https'], true) ? $raw : null;
    }
    if (str_starts_with($raw, '//')) {
        return 'https:' . $raw;
    }
    return BASE_URL . '/' . ltrim($raw, '/');
}

function toAtom(string $category, array $results, array $articleContentByUrl): string {
    $nowTs = time();
    $now = date('c', $nowTs);
    $feedUrl = BASE_URL . '/news/news-kategorieseiten/' . $category;
    // Human-readable feed title from the slug: bezirk_hamborn -> "Bezirk Hamborn".
    $label = ucwords(str_replace('_', ' ', $category));
    $feedUrlXml = htmlspecialchars($feedUrl, ENT_XML1 | ENT_SUBSTITUTE);

    $entries = '';
    foreach ($results as $r) {
        $t = $r['teaser'] ?? null;
        if (!$t || empty($t['headline'])) continue;

        $url = teaserUrl($t) ?? $feedUrl;

        // strtotime() returns false for a date it cannot parse, and feeding
        // that to date() dated the entry 1970 — readers sort that to the
        // bottom or hide it. An unknown date is better served as "now".
        $dateTs = $nowTs;
        if (isset($t['date'])) {
            $parsed = strtotime((string) $t['date']);
            if ($parsed !== false) {
                $dateTs = $parsed;
            }
        }
        $date = date('c', $dateTs);
        $title = cleanText((string) $t['headline']);
        $urlXml = htmlspecialchars(stripInvalidXmlChars($url), ENT_XML1 | ENT_SUBSTITUTE);

        $summary = $articleContentByUrl[$url] ?? '';
        if ($summary === '') {
            $summary = cleanText((string) ($t['text'] ?? ''));
        }

        $entries .= "  <entry>\n"
            . "    <id>{$urlXml}</id>\n"
            . "    <title>{$title}</title>\n"
            . "    <link href=\"{$urlXml}\"/>\n"
            . "    <published>{$date}</published>\n"
            . "    <updated>{$date}</updated>\n"
            . "    <content type=\"xhtml\"><div xmlns=\"http://www.w3.org/1999/xhtml\">{$summary}</div></content>\n"
            . "  </entry>\n";
    }

    return <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<feed xmlns="http://www.w3.org/2005/Atom">
  <id>{$feedUrlXml}</id>
  <title>Duisburg – {$label}</title>
  <link href="{$feedUrlXml}"/>
  <updated>{$now}</updated>
  {$entries}</feed>
XML;
}

function sendFeed(string $atom, int $mtime): void {
    $etag = '"' . sha1($atom) . '"';
    $lastModified = gmdate('D, d M Y H:i:s', $mtime) . ' GMT';

    header('Content-Type: application/atom+xml; charset=utf-8');
    header('Cache-Control: public, max-age=' . CACHE_TTL_FEED);
    header('Last-Modified: ' . $lastModified);
    header('ETag: ' . $etag);

    // Honor conditional GETs so a poller that already has the current feed
    // gets a cheap 304 instead of the full body. If-None-Match wins when both
    // headers are present (RFC 9110 §13.1.3); a client that only sends
    // If-Modified-Since must still get a 304, otherwise it re-downloads the
    // whole feed on every cycle.
    $ifNoneMatch = trim($_SERVER['HTTP_IF_NONE_MATCH'] ?? '');
    $ifModifiedSince = $_SERVER['HTTP_IF_MODIFIED_SINCE'] ?? '';

    $notModified = false;
    if ($ifNoneMatch !== '') {
        // RFC 9110 §13.1.2: the header may hold a comma-separated list, each
        // entry optionally weak (W/"..."), and "*" matches any current
        // representation. A strict === against the strong etag alone made
        // weak validators re-download the whole feed on every cycle.
        if (trim($ifNoneMatch) === '*') {
            $notModified = true;
        } else {
            foreach (explode(',', $ifNoneMatch) as $candidate) {
                $candidate = trim($candidate);
                if (str_starts_with($candidate, 'W/')) {
                    $candidate = substr($candidate, 2);
                }
                if ($candidate === $etag) {
                    $notModified = true;
                    break;
                }
            }
        }
    } elseif ($ifModifiedSince !== '') {
        $since = strtotime($ifModifiedSince);
        $notModified = $since !== false && $mtime <= $since;
    }

    if ($notModified) {
        http_response_code(304);
        return;
    }

    echo $atom;
}

// --- Main ---

// A test harness defines ADAPTER_INCLUDE_ONLY before including this file to
// get the functions and constants without running the request handling below.
// The web server (php -S with this file as router, or mod_php) never defines
// it, so production behavior is unchanged.
if (defined('ADAPTER_INCLUDE_ONLY')) {
    return;
}

// Never let raw PHP errors/warnings leak into what's supposed to be the XML
// body — that's what turns into "could not parse document" with an empty
// or truncated feed in the reader. Buffer output so we can discard anything
// accidentally printed before we've decided what the real response is.
ini_set('display_errors', '0');
ob_start();

function sendPlainTextError(int $status, string $message): void {
    // Discard anything already buffered (stray warnings, partial output, etc.)
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    http_response_code($status);
    header('Content-Type: text/plain; charset=utf-8');
    echo $message;
}

// Catch fatal errors (out-of-memory, uncaught TypeError, etc.) that bypass
// normal exception handling entirely.
register_shutdown_function(function () {
    $error = error_get_last();
    if ($error !== null && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        logEvent('ERROR', 'fatal: ' . $error['message'] . ' in ' . $error['file'] . ':' . $error['line']);
        sendPlainTextError(500, 'Internal error: ' . $error['message']);
    }
});

$category = strtolower($_GET['category'] ?? '');

// Fallback to 'alle_news' if no category is provided
if (!$category) {
    $category = 'alle_news';
}

// Check if the category is valid
if (!isset(CATEGORY_CONFIG[$category])) {
    $available = implode(', ', array_keys(CATEGORY_CONFIG));
    sendPlainTextError(400, "Unknown category. Available: {$available}");
    exit;
}

// The feed cache key includes the entry limit: ?max-entries=5 must never be
// served the cached 25-entry feed of the same category (and vice versa).
$feedKey = cacheKey('feed', $category . '|' . $maxEntries);

// Fast path: the whole assembled feed is already cached and fresh —
// skip the GraphQL call, every article fetch, and XML assembly.
if (!$noCache) {
    $feedCached = cacheGetWithAge($feedKey, CACHE_TTL_FEED);
    if ($feedCached !== null && (!isset($feedCached['value']['atom']) || !is_string($feedCached['value']['atom']))) {
        // The entry is trusted without re-parsing (it was validated at write
        // time), but a malformed shape must not TypeError into a 500 — treat
        // it as a miss and rebuild.
        logEvent('WARN', 'cache: malformed feed entry for category=' . $category . ', rebuilding');
        $feedCached = null;
    }
    if ($feedCached !== null) {
        ob_end_clean();
        sendFeed($feedCached['value']['atom'], $feedCached['mtime']);
        exit;
    }
}

// Serialize rebuilds per category (see "Rebuild locking" above). The first
// request to miss the feed cache takes the lock and rebuilds; concurrent
// requests for the same category serve the cached feed — even an expired one
// — instead of duplicating the whole fetch phase. no-cache=1 is a debugging
// request and rebuilds without locking.
$lock = false;
if (!$noCache) {
    $lock = acquireRebuildLock($category, true);
    if ($lock === null) {
        // Another process is rebuilding this category right now.
        $held = cacheGetWithAge($feedKey, PHP_INT_MAX);
        if ($held !== null && isset($held['value']['atom']) && is_string($held['value']['atom'])) {
            logEvent('INFO', sprintf(
                'rebuild of category=%s already in progress, served cached feed (%d minutes old)',
                $category,
                (int) ((time() - $held['mtime']) / 60)
            ));
            ob_end_clean();
            sendFeed($held['value']['atom'], $held['mtime']);
            exit;
        }
        // Cold start: no cached feed at all. Wait (bounded) for the in-flight
        // rebuild to publish one, then serve it. false means the lock file
        // could not be opened — proceed without locking rather than failing.
        $waitUntil = microtime(true) + ARTICLE_FETCH_BUDGET + 20;
        while ($lock === null && microtime(true) < $waitUntil) {
            usleep(500000);
            $fresh = cacheGetWithAge($feedKey, CACHE_TTL_FEED);
            if ($fresh !== null) {
                ob_end_clean();
                sendFeed($fresh['value']['atom'], $fresh['mtime']);
                exit;
            }
            $lock = acquireRebuildLock($category, true);
        }
        if ($lock === null) {
            sendPlainTextError(503, 'Feed is being rebuilt right now and no cached copy exists yet; retry in a minute.');
            exit;
        }
    }
}

$buildStart = microtime(true);

try {
    $results = fetchGraphQL(CATEGORY_CONFIG[$category], $noCache, $maxEntries);

    // Collect article URLs up front so they can all be fetched concurrently
    // instead of one request at a time inside the loop.
    $urls = [];
    foreach ($results as $r) {
        $t = $r['teaser'] ?? null;
        if (!is_array($t) || empty($t['headline'])) continue;
        $url = teaserUrl($t);
        if ($url !== null) {
            $urls[] = $url;
        }
    }

    $articleContentByUrl = fetchArticlesContent($urls, $noCache);

    $atom = toAtom($category, $results, $articleContentByUrl);
    $entryCount = substr_count($atom, '<entry>');

    // A zero-entry feed is indistinguishable from "the city published nothing"
    // to a reader, and it would pass the XML check below and be cached for the
    // full TTL. Treat an empty build as a failure: the previous feed stays in
    // place and the catch block serves it.
    if ($entryCount === 0) {
        throw new RuntimeException(sprintf(
            'feed build produced no entries (search results: %d)',
            count($results)
        ));
    }

    // Sanity-check the XML we just built before caching/serving it, so a
    // parsing bug surfaces as a clear 500 instead of a broken feed download.
    $checkDom = new DOMDocument();
    libxml_use_internal_errors(true);
    $isValid = $checkDom->loadXML($atom);
    $xmlErrors = libxml_get_errors();
    libxml_clear_errors();

    if (!$isValid) {
        $firstError = $xmlErrors[0]->message ?? 'unknown XML error';
        throw new RuntimeException('Generated feed is not valid XML: ' . trim($firstError));
    }

    // Well-formed is not the same as correct: a document that parses but has
    // the wrong root element is not a feed a reader can use.
    if ($checkDom->documentElement->nodeName !== 'feed') {
        throw new RuntimeException(sprintf(
            'Generated feed has root element <%s>, expected <feed>',
            $checkDom->documentElement->nodeName
        ));
    }

    cacheSet($feedKey, ['atom' => $atom]);

    // One line per successful rebuild, so the log also answers "is content
    // flowing?" and how long a rebuild takes without having to inspect the
    // feed body.
    logEvent('INFO', sprintf(
        'feed rebuilt: category=%s entries=%d urls=%d bodies=%d in %.1fs',
        $category,
        $entryCount,
        count($urls),
        count(array_filter($articleContentByUrl)),
        microtime(true) - $buildStart
    ));

    cacheCleanup(max(CACHE_TTL_FEED, CACHE_TTL_SEARCH, CACHE_TTL_ARTICLE) * 3);

    ob_end_clean();
    sendFeed($atom, time());
} catch (Throwable $e) {
    logEvent('ERROR', sprintf(
        'request failed for category=%s: %s: %s',
        $category,
        get_class($e),
        $e->getMessage()
    ));

    // finally does not run on exit, so release explicitly on the exit path
    // below (the kernel would release the lock at request shutdown anyway).
    releaseRebuildLock($lock);

    // A failed rebuild says nothing about the feed already on disk. Serve that
    // instead of a 500: an expired feed is still a feed, and the alternative
    // shows readers an error where content used to be. `no-cache=1` is a
    // debugging request and still gets the error.
    $stale = $noCache ? null : cacheGetWithAge($feedKey, PHP_INT_MAX);
    if ($stale !== null && isset($stale['value']['atom']) && is_string($stale['value']['atom'])) {
        logEvent('WARN', sprintf(
            'served expired feed for category=%s (%d minutes old)',
            $category,
            (int) ((time() - $stale['mtime']) / 60)
        ));
        ob_end_clean();
        sendFeed($stale['value']['atom'], $stale['mtime']);
        exit;
    }

    sendPlainTextError(500, 'Error: ' . $e->getMessage());
} finally {
    releaseRebuildLock($lock);
}