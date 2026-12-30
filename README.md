# Apiunto

Apiunto lets a wiki's Lua modules fetch data from REST APIs. Configure an API source once in `LocalSettings.php`, then call it from Lua with `mw.ext.Apiunto.fetch()`. Responses are cached, so repeated lookups don't hit the API again.

[![CI](https://github.com/StarCitizenTools/mediawiki-extensions-Apiunto/actions/workflows/ci.yml/badge.svg)](https://github.com/StarCitizenTools/mediawiki-extensions-Apiunto/actions/workflows/ci.yml)

## Requirements

- MediaWiki 1.47 or later
- PHP 8.3 or later
- [Scribunto](https://www.mediawiki.org/wiki/Extension:Scribunto)

## Installation

Clone or download this repository into `extensions/Apiunto`, then load it and add a source in `LocalSettings.php`:

```php
wfLoadExtension( 'Apiunto' );

$wgApiuntoSources = [
    'StarCitizenWikiAPI' => [
        'baseUrl' => 'https://api.star-citizen.wiki/api/',
        'cacheDuration' => 3600,
    ],
];
```

## Configuration

| Variable | Default | Description |
| --- | --- | --- |
| `$wgApiuntoSources` | `[]` | Named API sources. See [Source options](#source-options). |
| `$wgApiuntoAllowedDomains` | `[]` | Hosts that sources may request, in the syntax of [`$wgCopyUploadsDomains`](https://www.mediawiki.org/wiki/Manual:$wgCopyUploadsDomains). An empty list allows any host. Fetching from a source on any other host raises a Lua error. |
| `$wgApiuntoEnableCache` | `true` | Whether to cache API responses. |
| `$wgApiuntoMaxResponseSize` | `0` | Largest response body to accept, in bytes. A larger response fails the fetch. `0` means no limit. Measured before the response is compressed for the cache. A response that is still over your cache's item size limit once compressed (1 MB for memcached by default) can't be cached, so it is fetched again every time. |

### Source options

| Key | Default | Description |
| --- | --- | --- |
| `baseUrl` | required | URL that `fetch()` paths are appended to. |
| `token` | none | API token, sent as `Authorization: Bearer <token>` unless `tokenHeader` is set. |
| `tokenHeader` | none | Header to send `token` in, without the `Bearer` prefix, for APIs that take a key in a header of their own, such as `X-Goog-Api-Key`. |
| `timeout` | `5` | Request timeout, in seconds. |
| `cacheDuration` | `86400` | How long to cache each response, in seconds. `0` means no expiry. |
| `staleDuration` | `86400` | How long after `cacheDuration` ends to keep a response, in seconds, to show if the source fails. After that the cache deletes it. If `cacheDuration` is `0`, this counts from the last purge instead. |
| `followRedirects` | `false` | Follow up to 3 redirects, only to the same scheme, host and port as `baseUrl`. Otherwise a redirect fails the fetch. |

Editors can request any path on a source's host with its `token` attached, so
only configure a token whose access every editor may have.

## Usage

`fetch( source, uri, args )` takes:

- **`source`**: a source name from `$wgApiuntoSources`
- **`uri`**: the endpoint path, relative to the source's `baseUrl`
- **`args`** *(optional)*: a table of query parameters. Array values are joined with commas; empty values are dropped.

It returns the response body as a string, which you can decode with [`mw.text.jsonDecode()`](https://www.mediawiki.org/wiki/Extension:Scribunto/Lua_reference_manual#mw.text.jsonDecode) if the API returns JSON.

```lua
local api = mw.ext.Apiunto

-- Fetches https://api.star-citizen.wiki/api/v2/vehicles/ROC
-- API docs: https://docs.star-citizen.wiki/v2
local roc = api.fetch( 'StarCitizenWikiAPI', 'v2/vehicles/ROC' )

-- Fetches https://api.star-citizen.wiki/api/v2/vehicles?limit=10&manufacturer=AEGS
local ships = api.fetch( 'StarCitizenWikiAPI', 'v2/vehicles', {
    manufacturer = 'AEGS',
    limit = 10,
} )
```

- When a request fails and there is no cached copy to fall back on, `fetch()` does not raise an error. It returns `Could not retrieve API Data`, or an empty string when caching is off, so check the result before you decode it.
- An unknown source, or a host `$wgApiuntoAllowedDomains` doesn't allow, raises a Lua error.
- Each distinct request on a page counts once against [`$wgExpensiveParserFunctionLimit`](https://www.mediawiki.org/wiki/Manual:$wgExpensiveParserFunctionLimit), cached or not, and past the limit `fetch()` raises an error. Repeating a request on the same page is free.

## Caching

- Each response is cached for its source's `cacheDuration`. Failed requests are not cached.
- Responses of 1 KB or more are compressed in the cache if PHP has the zlib extension.
- If a source fails, the last cached response is shown instead, until its `staleDuration` ends. Any failed request counts, including a 404, so a record deleted from the source stays visible until then.
- Purging a page (`action=purge`) fetches its responses again. If that fails, the old ones are still shown, for no longer than they would have been without the purge.
- Keep `staleDuration` longer than [`$wgParserCacheExpireTime`](https://www.mediawiki.org/wiki/Manual:$wgParserCacheExpireTime). Otherwise a page that is next rendered when its parser cache expires may have nothing to fall back on. A cache that is short of memory can also drop responses early.
- A page's information page (`action=info`) lists each request's URL, cache status and expiry.

To purge the cached responses of every page from the command line:

```sh
php maintenance/run.php Apiunto:purgeCache
```

Add `--dry-run` to list the pages without purging anything.
