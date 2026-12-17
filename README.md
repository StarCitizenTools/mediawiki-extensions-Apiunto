# Apiunto

Apiunto lets MediaWiki templates pull live data from REST APIs. Configure an API source once in `LocalSettings.php`, then fetch from it in Lua with `mw.ext.Apiunto.fetch()`. Responses are cached automatically, so repeated lookups don't re-hit the upstream API.

[![CI](https://github.com/StarCitizenTools/mediawiki-extensions-Apiunto/actions/workflows/ci.yml/badge.svg)](https://github.com/StarCitizenTools/mediawiki-extensions-Apiunto/actions/workflows/ci.yml)

## Requirements

- MediaWiki 1.47 or later
- PHP 8.3 or later
- [Scribunto](https://www.mediawiki.org/wiki/Extension:Scribunto) (hard dependency)

## Installation

Clone or download this repository into your `extensions/` directory, then load it in `LocalSettings.php`:

```php
wfLoadExtension( 'Apiunto' );

$wgApiuntoSources = [
    'StarCitizenWikiAPI' => [
        'baseUrl' => 'https://api.star-citizen.wiki/api/',
        'token' => '', // optional
        'timeout' => 5, // optional, default 5
        'cacheDuration' => 3600, // optional, default 86400
        'followRedirects' => false, // optional, default false
    ],
];
```

## Usage

### Lua

```lua
local api = mw.ext.Apiunto

-- Request data for the Greycat Industrial ROC
-- Docs: https://docs.star-citizen.wiki/v2
-- Output: https://api.star-citizen.wiki/api/v2/vehicles/ROC
local roc = api.fetch( 'StarCitizenWikiAPI', 'v2/vehicles/ROC' )
```

`fetch( source, uri, args )` takes:

- **`source`** — a source name from `$wgApiuntoSources`
- **`uri`** — the endpoint path to request
- **`args`** *(optional)* — a table of query parameters to append. Array values are joined with commas; empty values are dropped.

```lua
-- Resolves to v2/vehicles?manufacturer=AEGS&limit=10
local ships = api.fetch( 'StarCitizenWikiAPI', 'v2/vehicles', {
    manufacturer = 'AEGS',
    limit = 10,
} )
```

Each distinct request a page makes counts as one expensive function call against
[`$wgExpensiveParserFunctionLimit`](https://www.mediawiki.org/wiki/Manual:$wgExpensiveParserFunctionLimit),
whether or not its response is cached. Repeating the same request on the same page
is free. Past the limit, `fetch()` raises Scribunto's "too many expensive function
calls" error. A call rejected for invalid arguments, an unknown source or a host
`$wgApiuntoAllowedDomains` does not allow does not count.

## Configurations

| Variable | Default | Description |
| --- | --- | --- |
| `$wgApiuntoSources` | `[]` | An array of API sources. Each source accepts `baseUrl`, and optional `token`, `timeout` (seconds, default `5`), `cacheDuration` (seconds, default `86400`), and `followRedirects` (default `false`). |
| `$wgApiuntoAllowedDomains` | `[]` | Hosts that sources may request, in the syntax of core's [`$wgCopyUploadsDomains`](https://www.mediawiki.org/wiki/Manual:$wgCopyUploadsDomains). As there, an empty list allows any host. A non-empty list allows only `http` and `https` URLs on the hosts it lists. See [Running on a wiki farm](#running-on-a-wiki-farm). |
| `$wgApiuntoEnableCache` | `true` | Whether to cache API responses. |
| `$wgApiuntoMaxResponseSize` | `0` | Maximum size of an API response body, in bytes. `0` means no limit. Keep it at or below your cache backend's item size limit (1 MB for memcached by default); a larger response cannot be cached, so it is fetched again on every render. |

Editors can request any path on a source's host with its `token` attached, so
only configure a token whose access every editor may have.

### Following redirects

By default a `3xx` is not followed and the fetch fails, so Lua gets the usual
error string rather than a redirect page masquerading as data. Set
`followRedirects => true` on a source whose API exposes a resolver endpoint —
one that answers `/search/{id}` with a `302` to the canonical record URL — so
`fetch()` returns the resolved record in a single call.

Each hop is issued as its own request, capped at 3. MediaWiki's built-in
`followRedirects` option is deliberately **not** used: `GuzzleHttpRequest`
streams every hop into one `MWCallbackStream` sink and Guzzle's redirect
middleware reuses that sink for the follow-up request, so `getContent()` would
return the intermediate redirect page concatenated in front of the real payload.

Redirects are only followed to the same scheme, host and port as the source's
`baseUrl`; anything else fails the fetch. Responses are cached under the
*requested* URL, not the resolved one.

### Limiting response size

With `$wgApiuntoMaxResponseSize` set, a response body is counted as it downloads
and the transfer is stopped as soon as it passes the limit, so an oversized
response is never held in memory in full or handed to Lua. The limit applies to
the body after any compression is decoded, and to each redirect hop separately.
The `Content-Length` header is not relied on, since it can be missing or wrong.

An oversized response is a failed fetch: it is not cached, a stale copy is served
if there is one (see [Caching](#caching)), and otherwise Lua gets the usual error
string. Each one is logged as a warning on the `Apiunto` channel with the URL and
the limit.

## Running on a wiki farm

The farm sets `$wgApiuntoAllowedDomains` and lets wiki admins write
`$wgApiuntoSources`. A source on a host the list does not allow fails with a Lua
error, before anything is fetched or served from the cache.

```php
// Farm-wide, where wiki admins cannot change it
$wgApiuntoAllowedDomains = [ 'api.star-citizen.wiki', '*.example.org' ];
```

As in `$wgCopyUploadsDomains`, a `*` stands for exactly one label: `*.example.org`
allows `api.example.org` but neither `example.org` nor `a.b.example.org`, and an
empty list, the default, allows any host. Once the list has entries, only `http`
and `https` URLs pass, hosts compare case-insensitively, and the port is not
checked.

Requests go through core's `HttpRequestFactory`, so `$wgHTTPProxy` applies with no
Apiunto-specific setting (hosts in `$wgLocalVirtualHosts` use `$wgLocalHTTPProxy`
instead). The allowlist checks host names, not resolved IP addresses, so the egress
proxy is what stops an allowed name that resolves to an internal address.

## Caching

Each response is cached for its source's `cacheDuration`. Purging a page (`action=purge`) clears the Apiunto responses cached for it, and a page's information page (`action=info`) shows the current cache status, URL, and time remaining.

A failed fetch is never cached, so an upstream blip costs one request rather than a
`cacheDuration` of errors. Responses stay in the cache for a day past their
`cacheDuration`, so when a refresh fails in that time the expired response is served
instead of an error. It is deliberately not written back, so the next request retries
upstream rather than extending the stale window by another full `cacheDuration`.
While one request refreshes an expired response, concurrent requests get the expired
copy rather than all hitting the upstream.

To purge the entire cache from the command line:

```sh
php maintenance/run.php Apiunto:purgeCache
```

Add `--dry-run` to preview what would be purged without deleting anything.

## User-Agent

Apiunto appends an `Apiunto/<version>` product token to MediaWiki's own
User-Agent, for example:

```text
MediaWiki/1.47.0 (https://wiki.example) Apiunto/3.0.1
```
