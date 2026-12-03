<?php
// Duisburg Pressemeldungen Kategorien - RSS Feed Adapter
// Usage: GET /server.php?category=stadtentwicklung
// Optional: ?no-cache=1 to bypass all caches for this request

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
//   - FEED:    the fully-assembled Atom XML for a category. A hit here
//              skips the GraphQL call, every article fetch, and XML
//              assembly entirely — this is the fast path.
//   - SEARCH:  the raw GraphQL search results (used to rebuild the feed
//              when the feed cache is stale but articles might still be
//              cached individually).
//   - ARTICLE: individual article bodies, which change far less often
//              than the list of headlines.
define('CACHE_DIR', sys_get_temp_dir() . '/duisburg_pressemeldungen_kategorien_cache');
const CACHE_TTL_FEED    = 3300;    // 55 minutes
const CACHE_TTL_SEARCH  = 3300;    // 55 minutes
const CACHE_TTL_ARTICLE = 86400;  // 24 hours

// Article bodies are fetched over a bounded queue so one rebuild never opens
// a connection per hit: 25 GraphQL results used to mean 25 simultaneous
// connections to duisburg.de, times every category a poller refreshes.
const ARTICLE_FETCH_CONCURRENCY = 8;
const ARTICLE_FETCH_BUDGET      = 45; // seconds for the whole article phase

$noCache = isset($_GET['no-cache']) && $_GET['no-cache'] == '1';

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

function cleanText(string $text): string {
    // Fix common encoding issues (fallback for UTF-8 misinterpretation).
    // strtr() prefers the longest matching key, so `Ã¤` is replaced as a whole
    // and the single `Ã` rule cannot eat the first byte of a longer sequence —
    // with str_replace() the order of the map decided the result.
    static $map = null;
    if ($map === null) {
        $map = [
            'lÃ¤' => 'lä', 'lÃ¶' => 'lö', 'lÃ¼' => 'lü',
            'LÃ¤' => 'Lä', 'LÃ¶' => 'Lö', 'LÃ¼' => 'Lü',
            'Ã¤'  => 'ä',  'Ã¶'  => 'ö',  'Ã¼'  => 'ü',
            'Ã©'  => 'é',  'Ã¨'  => 'è',  'Ã'   => 'À',
        ];
    }
    $text = strtr($text, $map);

    // ENT_SUBSTITUTE: without it htmlspecialchars() returns '' for a string
    // that is not valid UTF-8, silently deleting the value instead of
    // replacing only the broken bytes.
    $escaped = htmlspecialchars($text, ENT_XML1 | ENT_SUBSTITUTE, 'UTF-8');

    return stripInvalidXmlChars($escaped);
}

function cleanHref(string $href): string {
    // The obfuscated marks are percent-encoded in the page markup, so they
    // have to be mapped before urldecode() turns them into plain UTF-8 bytes —
    // afterwards those keys can never match.
    $href = strtr($href, [
        '%E2%9A%B9' => '@',
        '%E2%97%A6' => '.',
    ]);
    return urldecode($href);
}

function processParagraph(DOMXPath $xpath, DOMNode $p): string {
    $result = '';
    $hasContent = false;

    // Extract ALL text nodes and links within this paragraph (recursively)
    $nodes = $xpath->query('.//text()[normalize-space()] | .//a', $p);
    foreach ($nodes as $node) {
        if ($node->nodeType === XML_TEXT_NODE) {
            $text = trim($node->nodeValue);
            if ($text !== '') {
                $result .= cleanText($text) . ' ';
                $hasContent = true;
            }
        } elseif ($node->nodeName === 'a') {
            $href = $node->getAttribute('href');
            $text = trim($node->nodeValue);
            if ($text !== '') {
                $result .= sprintf(
                    '<a href="%s">%s</a> ',
                    htmlspecialchars(cleanHref($href), ENT_XML1 | ENT_SUBSTITUTE),
                    cleanText($text)
                );
                $hasContent = true;
            }
        }
    }

    return $hasContent ? "<p>" . trim($result) . "</p>" : '';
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

function fetchGraphQL(array $config, bool $noCache): array {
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
                'limit'     => 25,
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
    curl_close($ch);

    if ($error) {
        // Fall back to a stale cache entry (if any) rather than failing outright
        $stale = cacheGet($key, PHP_INT_MAX);
        logEvent('WARN', 'graphql: cURL error: ' . $error . ($stale !== null ? ' (served stale search results)' : ''));
        if ($stale !== null) {
            return $stale;
        }
        throw new RuntimeException('cURL error: ' . $error);
    }

    $data = json_decode($response, true);
    if (!$data) {
        $stale = cacheGet($key, PHP_INT_MAX);
        logEvent('WARN', 'graphql: response is not valid JSON' . ($stale !== null ? ' (served stale search results)' : ''));
        if ($stale !== null) {
            return $stale;
        }
        throw new RuntimeException('JSON parse error');
    }

    if (!empty($data['errors'])) {
        logEvent('WARN', 'graphql: ' . json_encode($data['errors']));
    }

    $results = $data['data']['search']['results'] ?? [];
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
        } else {
            $converted = @iconv($charset, 'UTF-8//TRANSLIT', $html);
            if ($converted === false) {
                // Windows-1252 leaves 0x81/0x8D/0x8F/0x90/0x9D undefined, which
                // makes iconv bail out entirely. Dropping those bytes still
                // beats handing invalid UTF-8 to the XML assembly.
                $converted = @iconv($charset, 'UTF-8//IGNORE', $html);
            }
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
 * Extract article body HTML from a fetched HTML document.
 */
function extractArticleContent(string $html): string {
    $html = toUtf8($html);

    $dom = new DOMDocument();
    // The encoding declaration pins libxml to UTF-8. Without it loadHTML()
    // re-decodes the string according to the document's own <meta charset>,
    // which undoes exactly the conversion toUtf8() just made.
    @$dom->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
    $xpath = new DOMXPath($dom);

    $content = '';

    $paragraphs = $xpath->query('//div[contains(@class, "SP-Content__body")]//p | //article[contains(@class, "SP-Content")]//p');
    foreach ($paragraphs as $p) {
        // Skip paragraphs that only contain dates (e.g., "21. Januar 2026")
        $text = trim($p->nodeValue);
        if (preg_match('/^\d{1,2}\.\s\w+\s\d{4}$/u', $text)) {
            continue;
        }
        $content .= processParagraph($xpath, $p);
    }

    $linkItems = $xpath->query('//div[contains(@class, "SP-LinkList__item")]');
    foreach ($linkItems as $item) {
        $link = $item->getElementsByTagName('a')->item(0);
        if ($link) {
            $href = cleanHref($link->getAttribute('href'));
            $textNode = $xpath->query('.//span[contains(@class, "SP-Link__text")]', $item)->item(0);
            $text = $textNode ? trim($textNode->nodeValue) : 'Link';
            $content .= sprintf(
                '<p><a href="%s">%s</a></p>',
                htmlspecialchars($href, ENT_XML1 | ENT_SUBSTITUTE),
                cleanText($text)
            );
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

function toAtom(string $category, array $results, array $articleContentByUrl): string {
    $nowTs = time();
    $now = date('c', $nowTs);
    $feedUrl = BASE_URL . '/news/news-kategorieseiten/' . $category;
    $label = ucfirst($category);
    $feedUrlXml = htmlspecialchars($feedUrl, ENT_XML1 | ENT_SUBSTITUTE);

    $entries = '';
    foreach ($results as $r) {
        $t = $r['teaser'] ?? null;
        if (!$t || empty($t['headline'])) continue;

        $url = isset($t['link']['url'])
            ? (str_starts_with($t['link']['url'], 'http')
                ? $t['link']['url']
                : BASE_URL . $t['link']['url'])
            : $feedUrl;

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
        $notModified = $ifNoneMatch === $etag;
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

try {
    $feedKey = cacheKey('feed', $category);

    // Fast path: the whole assembled feed is already cached and fresh —
    // skip the GraphQL call, every article fetch, and XML assembly.
    if (!$noCache) {
        $feedCached = cacheGetWithAge($feedKey, CACHE_TTL_FEED);
        if ($feedCached !== null) {
            ob_end_clean();
            sendFeed($feedCached['value']['atom'], $feedCached['mtime']);
            exit;
        }
    }

    $results = fetchGraphQL(CATEGORY_CONFIG[$category], $noCache);

    // Collect article URLs up front so they can all be fetched concurrently
    // instead of one request at a time inside the loop.
    $urls = [];
    foreach ($results as $r) {
        $t = $r['teaser'] ?? null;
        if (!$t || empty($t['headline'])) continue;
        $url = isset($t['link']['url'])
            ? (str_starts_with($t['link']['url'], 'http')
                ? $t['link']['url']
                : BASE_URL . $t['link']['url'])
            : null;
        if ($url) {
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
    // flowing?" without having to inspect the feed body.
    logEvent('INFO', sprintf(
        'feed rebuilt: category=%s entries=%d urls=%d bodies=%d',
        $category,
        $entryCount,
        count($urls),
        count(array_filter($articleContentByUrl))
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

    // A failed rebuild says nothing about the feed already on disk. Serve that
    // instead of a 500: an expired feed is still a feed, and the alternative
    // shows readers an error where content used to be. `no-cache=1` is a
    // debugging request and still gets the error.
    $stale = $noCache ? null : cacheGetWithAge($feedKey, PHP_INT_MAX);
    if ($stale !== null && isset($stale['value']['atom'])) {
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
}