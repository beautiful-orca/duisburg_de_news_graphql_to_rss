# Duisburg.de Pressemeldungen Kategorien - RSS Feed Adapter

> **Convert Duisburg City News GraphQL API to Atom RSS Feeds for FreshRSS and other feed readers.**

---

## ✨ Features

- **GraphQL to RSS**: Fetches news articles from [duisburg.de GraphQL API](https://www.duisburg.de/api/graphql/) and converts them into **Atom RSS feeds**.
- **Category Support**: Pre-configured for sub-categories like `stadtentwicklung`, `stadtverwaltung`, `verkehr`, and `umwelt`.
- **Caching**: Multi-tier caching (feed, search, and article) to minimize API calls and improve performance.
- **Concurrent Fetching**: Uses `curl_multi` to fetch article bodies in parallel, at most 8 at a time (`ARTICLE_FETCH_CONCURRENCY`) and with a hard time budget per rebuild, so one rebuild never opens a connection per hit.
- **FreshRSS Compatible**: Designed to work seamlessly with [FreshRSS](https://freshrss.org/) or any other RSS reader.
- **Never Serves an Empty Feed**: An empty search result is not cached and a zero-entry build is treated as a failure — an API hiccup keeps the last good feed in place instead of looking like "no news".
- **Error Handling**: Graceful fallbacks to stale cache (search results, article bodies and the whole feed), one retry on transient failures (transport errors, WAF/rate-limit responses, 5xx) before falling back, plus HTTP 304 for `If-None-Match` and `If-Modified-Since`.

---

## 📌 Use Cases

- Subscribe to **Duisburg city news** in your favorite RSS reader.
- Get **category-specific feeds** (e.g., urban development, administration, traffic, environment).
- Self-hosted, lightweight, and **Docker-friendly**.

---

## 🚀 Quick Start

### 1. **Prerequisites**

- PHP 8.0+
- `curl` and `DOM` PHP extensions enabled
- A web server (e.g., Apache, Nginx)

### 2. **Installation**

1. Clone or download this repository.
2. Place the files in your web server's document root (e.g., `/var/www/html`).
3. Ensure the `server.php` file is accessible via HTTP.

### 3. **Usage**

- Access the feed for a specific category:
  ```
  https://your-domain.com/server.php?category=stadtentwicklung
  ```
- **Available categories**: `stadtentwicklung`, `stadtverwaltung`, `verkehr`, `umwelt` (plus all others in `CATEGORY_CONFIG`).
- **Limit entries** (optional): `?max-entries=10` returns at most 10 entries. Default is 25, the value is clamped to a maximum of 100, because every entry triggers an article fetch:
  ```
  https://your-domain.com/server.php?category=stadtentwicklung&max-entries=10
  ```
- **Bypass cache** (for debugging):
  ```
  https://your-domain.com/server.php?category=stadtentwicklung&no-cache=1
  ```

---

## 🔧 Configuration

### Category Configuration

Categories are defined in `server.php` under `CATEGORY_CONFIG`. Each category maps to a `groups` and `categories` array for the GraphQL query.

**Default Configuration:**

```php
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
```

---

### Caching

The project uses a **file-based cache** in the system temp directory (`/tmp/duisburg_pressemeldungen_kategorien_cache`) by default; set the `ADAPTER_CACHE_DIR` environment variable to override the location (the bundled `compose.yaml` points it at a Docker volume so the cache survives container recreates).


| Cache Type | TTL        | Purpose                       |
| ---------- | ---------- | ----------------------------- |
| Feed       | 55 minutes | Fully assembled Atom XML feed |
| Search     | 55 minutes | Raw GraphQL search results    |
| Article    | 24 hours   | Individual article bodies     |


- **Bypass Cache**: Add `?no-cache=1` to the URL. This also disables the expired-feed fallback, so a broken rebuild reports the real error instead of a stale feed.

Entries are only written when they are complete: an empty GraphQL result is not
cached at all, and a build that ends up with zero entries is rejected before it
can be stored.

---

### Logging

Problems and feed rebuilds are logged to `logs/adapter.log` inside the cache
directory (e.g. `/tmp/duisburg_pressemeldungen_kategorien_cache/logs/adapter.log`).
A cache hit writes nothing, so the file only grows when a feed is rebuilt or
something goes wrong.

One line per rebuild gives a health check at a glance:

```
[2026-12-03T08:29:21+00:00] INFO feed rebuilt: category=stadtentwicklung entries=8 urls=8 bodies=8 in 2.1s
```

A `WARN graphql: transient failure (HTTP 500), retrying once` line means the
single retry kicked in and the rebuild still succeeded.

Warnings name the URL and the reason — `article unavailable` with a transport
error, `CMS error page (HTTP 404)` when the article is gone (the CMS renders 404s
as full pages, whose error text would otherwise become the article body), or
`no article body extracted` (with HTTP status and byte size, the signal that the
source markup changed). The log rotates itself at 1 MiB per file and keeps three
rotations (`adapter.log.1` … `adapter.log.3`); the oldest is dropped. Tune with
`LOG_MAX_BYTES` / `LOG_KEEP`.

Three lines matter when the feed stops updating:

```
WARN served expired feed for category=stadtentwicklung (317 minutes old)
WARN graphql: empty result set, not cached
WARN article fetch: 45 second budget exhausted with 6 transfer(s) in flight
```

The first says a rebuild failed and readers are getting the last good feed; the
second and third name the cause. `cache: short write …` and `cache: … is not
JSON-encodable` mean the cache refused to overwrite a good entry.

---

## 🛠️ How It Works

1. **GraphQL Query**: Fetches articles from the Duisburg API using a predefined query.
2. **Article Fetching**: Fetches full article content for each URL, eight at a time through a bounded `curl_multi` queue.
3. **XML Assembly**: Converts the data into a valid **Atom RSS feed**.
4. **Caching**: Stores results at multiple levels to reduce API load and improve speed.
5. **Output**: Serves the feed with proper HTTP headers (ETag, Last-Modified, Cache-Control).

---

## 📡 API Details

- **GraphQL Endpoint**: `https://www.duisburg.de/api/graphql/`
- **Base URL**: `https://www.duisburg.de`
- **Query Parameters**:
  - `category`: Optional (defaults to `alle_news`). One of the pre-configured categories.
  - `max-entries`: Optional. Number of entries in the feed, default 25, clamped to 100 max.
  - `no-cache`: Optional. Set to `1` to bypass all caches.

---

## 🐳 Docker (Optional)

An example `compose.yaml` is provided for Docker deployment. Update it to include:

- PHP image with `curl` and `DOM` extensions.
- Volume mounts for the project files.
- Port mapping for web access.

---

## 🔍 Troubleshooting


| Issue                  | Solution                                                            |
| ---------------------- | ------------------------------------------------------------------- |
| **Feed not updating**  | Bypass cache with `?no-cache=1` or check cache TTL in `server.php`. |
| **Missing categories** | Add the category to `CATEGORY_CONFIG` in `server.php`.              |
| **XML parsing errors** | Ensure `cleanText()` and `cleanHref()` handle all edge cases.       |
| **cURL errors**        | Check PHP error logs and network connectivity to `duisburg.de`.     |
| **500 "feed build produced no entries"** | The GraphQL API returned nothing. Readers keep getting the last cached feed while this lasts; check the log and retry. |
| **Feed shows only old entries** | Look for `served expired feed` in the log: rebuilds are failing, and the expired feed is being served on purpose. |