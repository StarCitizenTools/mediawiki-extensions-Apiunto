<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\Apiunto\Repositories;

use Exception;
use MediaWiki\Config\Config;
use MediaWiki\Extension\Apiunto\ApiuntoLuaLibrary;
use MediaWiki\Extension\Apiunto\Services\DomainAllowlist;
use MediaWiki\Http\HttpRequestFactory;
use Psr\Log\LoggerInterface;
use Wikimedia\ObjectCache\WANObjectCache;

abstract class AbstractRepository {
	public const string PROP_KEY = 'apiuntocache';
	private const int DEFAULT_CACHE_DURATION = 86400;
	/**
	 * Seconds a response stays stored after its cacheDuration ends, so a failed
	 * refresh can still fall back to it (see serveStale()).
	 */
	private const int STALE_RETENTION = WANObjectCache::TTL_DAY;
	private const int MAX_REDIRECTS = 3;
	private const array DEFAULT_PORTS = [ 'http' => 80, 'https' => 443 ];

	private ?string $cacheKey = null;

	public function __construct(
		protected readonly HttpRequestFactory $requestFactory,
		private readonly Config $config,
		private readonly WANObjectCache $cache,
		private readonly LoggerInterface $logger,
		private readonly DomainAllowlist $domainAllowlist,
		private readonly string $extensionVersion,
		protected readonly string $sourceName,
		protected readonly array $sourceConfig,
		protected array $options = []
	) {
	}

	/**
	 * Perform the request, returning the response body (or an error string).
	 */
	protected function request(): string {
		$cacheMiss = false;
		$caller = __METHOD__;
		$callback = function ( $oldValue, &$ttl ) use ( &$cacheMiss, $caller ) {
			$cacheMiss = true;
			$this->logger->debug( '[{module}] Retrieving Data from API', $this->logContext() );

			try {
				$content = $this->fetch( $caller );
			} catch ( Exception $e ) {
				$this->logger->warning( '[{module}] Error retrieving API data: {message}', $this->logContext( [
					'message' => $e->getMessage(),
					'exception' => $e,
				] ) );
				$content = false;
			}

			if ( $content !== false ) {
				return $content;
			}

			return $this->serveStale( $oldValue, $ttl );
		};

		if ( $this->config->get( 'ApiuntoEnableCache' ) !== true ) {
			$this->logger->debug( '[{module}] Object cache is disabled', $this->logContext() );
			$discardedTtl = 0;
			return (string)$callback( false, $discardedTtl );
		}

		$key = $this->makeCacheKey();
		$ttl = $this->sourceConfig['cacheDuration'] ?? self::DEFAULT_CACHE_DURATION;
		$value = $this->cache->getWithSetCallback(
			$key,
			$ttl,
			$callback,
			// WANObjectCache otherwise stores a response for exactly $ttl, so it is gone by
			// the time a refresh fails and serveStale() has nothing to serve. "lockTSE"
			// keeps it stored for STALE_RETENTION past $ttl, and lets one request refresh
			// an expired response while concurrent ones get the stale copy instead of all
			// hitting the upstream. Skipped for a TTL of 0 (indefinite): such a response
			// never expires, so there is nothing to keep past expiry.
			$ttl > 0 ? [ 'lockTSE' => self::STALE_RETENTION ] : []
		);

		$this->logger->debug(
			$cacheMiss ? '[{module}] Object cache MISS: {key}' : '[{module}] Object cache HIT: {key}',
			$this->logContext( [ 'key' => $key ] )
		);

		if ( $value === false ) {
			return 'Could not retrieve API Data';
		}

		return (string)$value;
	}

	/**
	 * Last resort when a fetch fails: hand back the response cached from a previous
	 * run, if WANObjectCache still has one. request() keeps responses stored for
	 * STALE_RETENTION past their TTL so that it usually does.
	 *
	 * This runs for *any* failure, not just a thrown one. MWHttpRequest reports a
	 * timeout, connection refusal, DNS failure, 429 or 5xx as a non-OK Status rather
	 * than an exception (GuzzleHttpRequest::execute() catches every GuzzleException
	 * and calls Status::fatal), so guarding the fallback on catch alone left it
	 * unreachable for the very cases it exists to cover.
	 *
	 * @param string|false $oldValue Value WANObjectCache is regenerating over.
	 * @param int|float &$ttl Set to TTL_UNCACHEABLE when stale content is served.
	 * @return string|false
	 */
	private function serveStale( $oldValue, &$ttl ) {
		if ( $oldValue === false ) {
			return false;
		}

		// Do not write the stale value back. Re-storing it under a fresh TTL would
		// stop the upstream being retried for another full cacheDuration, turning a
		// brief outage into a long stale window. Leaving the entry untouched means
		// the next request tries again.
		$ttl = WANObjectCache::TTL_UNCACHEABLE;

		$this->logger->warning(
			'[{module}] Returning stale content for key {key}',
			$this->logContext( [ 'key' => $this->makeCacheKey() ] )
		);

		return $oldValue;
	}

	/**
	 * Issues the HTTP request, following redirects within the source's origin when
	 * it opts in, and returns the final response body (or false on failure).
	 *
	 * MediaWiki's own `followRedirects` option cannot be used for this.
	 * GuzzleHttpRequest streams every hop into a single MWCallbackStream sink, and
	 * Guzzle's redirect middleware reuses that same sink for the follow-up request,
	 * so getContent() returns the intermediate redirect page concatenated in front
	 * of the real payload. Issuing each hop as its own request keeps the bodies
	 * apart.
	 *
	 * @return string|false
	 */
	private function fetch( string $caller ) {
		$url = $this->getFullUrl();
		$maxHops = ( $this->sourceConfig['followRedirects'] ?? false ) ? self::MAX_REDIRECTS : 0;
		$maxBytes = (int)$this->config->get( 'ApiuntoMaxResponseSize' );

		for ( $hop = 0; ; $hop++ ) {
			// Defence in depth: ApiuntoLuaLibrary already refuses a source whose baseUrl
			// is not allowed, and redirects stay on the baseUrl's origin.
			if ( !$this->domainAllowlist->isAllowedUrl( $url ) ) {
				$this->logger->warning(
					'[{module}] Refused request to {url}: host not in $wgApiuntoAllowedDomains',
					$this->logContext( [ 'url' => $url ] )
				);
				return false;
			}

			$req = $this->requestFactory->create( $url, [
				'timeout' => $this->sourceConfig['timeout'] ?? 5,
			], $caller );
			$req->setHeader( 'User-Agent', $this->getUserAgent() );
			// Every hop is on the configured origin (see isSameOrigin), so the token
			// never travels anywhere but the host it was issued for.
			if ( !empty( $this->sourceConfig['token'] ) ) {
				$req->setHeader( 'Authorization', 'Bearer ' . $this->sourceConfig['token'] );
			}

			// With a limit, the body is counted as it streams in, per hop, and the
			// transfer is stopped once it passes the limit rather than downloaded in full
			// and then discarded. Handling fewer bytes than given is how a read callback
			// aborts a fetch (see MWHttpRequest::setCallback(); curl stops with a write
			// error). $oversized, not the Status, is what marks the failure: not every
			// transport reports the abort, as Guzzle's StreamHandler (used without curl)
			// stops reading but returns OK.
			$body = null;
			$oversized = false;
			if ( $maxBytes > 0 ) {
				$body = '';
				$req->setCallback(
					static function ( $fh, string $chunk ) use ( &$body, &$oversized, $maxBytes ): int {
						if ( $oversized || strlen( $body ) + strlen( $chunk ) > $maxBytes ) {
							$oversized = true;
							return 0;
						}
						$body .= $chunk;
						return strlen( $chunk );
					}
				);
			}

			$status = $req->execute();
			$code = $req->getStatus();

			if ( $oversized ) {
				$this->logger->warning(
					'[{module}] Response from {url} exceeds the maximum size of {limit} bytes',
					$this->logContext( [ 'url' => $url, 'limit' => $maxBytes ] )
				);
				return false;
			}

			// A 3xx passes isOK() (only >= 400 is fatal), so it must be handled before
			// the success branch or the redirect page would be returned as the payload.
			if ( $code >= 300 && $code < 400 ) {
				$next = $req->getFinalUrl();
				if ( $hop >= $maxHops || $next === $url || !$this->isSameOrigin( $next ) ) {
					// A response condition, not an exception: request() turns the false
					// into the caller-visible error string. Debug-level so a source that
					// legitimately meets redirects doesn't flood the log with warnings.
					$this->logger->debug(
						'[{module}] Unfollowed redirect ({code}) from {from} to {to}',
						$this->logContext( [ 'code' => $code, 'from' => $url, 'to' => $next ] )
					);
					return false;
				}
				$url = $next;
				continue;
			}

			if ( !$status->isOK() ) {
				return false;
			}

			return $body ?? $req->getContent();
		}
	}

	/**
	 * Adds the module that made the call to a log message's context, for the
	 * "[{module}]" the message starts with. It is named in the message as well as the
	 * context because MediaWiki's default logger writes only the message.
	 */
	private function logContext( array $context = [] ): array {
		return $context + [
			'module' => $this->options[ApiuntoLuaLibrary::MODULE] ?? ApiuntoLuaLibrary::NO_MODULE,
		];
	}

	/**
	 * The User-Agent sent upstream: core's own, then an Apiunto product token, for
	 * example "MediaWiki/1.47.0 (https://wiki.example) Apiunto/3.0.1".
	 *
	 * Core's comment holds $wgHTTPUserAgentContact, which defaults to the wiki's
	 * canonical server. It is what lets an API operator tell which wiki the traffic
	 * comes from, so core's header is kept whole.
	 */
	private function getUserAgent(): string {
		$userAgent = $this->requestFactory->getUserAgent();
		if ( $this->extensionVersion !== '' ) {
			$userAgent .= ' Apiunto/' . $this->extensionVersion;
		}

		return $userAgent;
	}

	/**
	 * Whether a redirect target stays on the source's origin: the scheme, host and
	 * port of its baseUrl.
	 *
	 * Anything else is refused. The upstream, or an open redirect on it, could
	 * otherwise point the wiki at hosts the admin never configured, including
	 * internal ones, and the body would be handed to Lua and cached. The scheme is
	 * part of the check because an HTTPS to HTTP downgrade on the same name would
	 * drop the certificate verification that stops a rebound hostname reaching an
	 * internal service.
	 */
	private function isSameOrigin( string $url ): bool {
		$origin = self::origin( $url );
		return $origin !== null && $origin === self::origin( $this->sourceConfig['baseUrl'] ?? '' );
	}

	/**
	 * Normalizes a URL to "scheme://host:port", lower-cased and with the scheme's
	 * default port filled in, so equal origins compare equal however they are spelt.
	 *
	 * @return string|null Null when the URL has no scheme or host.
	 */
	private static function origin( string $url ): ?string {
		$parts = parse_url( $url );
		if ( $parts === false || !isset( $parts['scheme'] ) || !isset( $parts['host'] ) ) {
			return null;
		}
		$scheme = strtolower( $parts['scheme'] );
		$port = $parts['port'] ?? ( self::DEFAULT_PORTS[$scheme] ?? 0 );

		return sprintf( '%s://%s:%d', $scheme, strtolower( $parts['host'] ), $port );
	}

	/**
	 * Creates a key for caching.
	 */
	public function makeCacheKey(): string {
		if ( $this->cacheKey !== null ) {
			return $this->cacheKey;
		}

		// Hash the request URL so the key stays short and bounded. The readable URL is
		// recorded separately in the page property for display on action=info.
		$this->cacheKey = $this->cache->makeKey(
			'ext',
			self::PROP_KEY,
			sha1( $this->getRequestUrl() )
		);

		return $this->cacheKey;
	}

	/**
	 * The full request URL (base URL + identifier + query string).
	 */
	public function getRequestUrl(): string {
		return $this->getFullUrl();
	}

	private function getFullUrl(): string {
		$queryString = $this->buildQueryString();

		$baseUrl = rtrim( $this->sourceConfig['baseUrl'], '/' );
		$identifier = ltrim( $this->options[ApiuntoLuaLibrary::IDENTIFIER], '/' );
		$fullUrl = $baseUrl . '/' . $identifier;
		if ( $queryString ) {
			$fullUrl .= '?' . $queryString;
		}

		return $fullUrl;
	}

	private function buildQueryString(): string {
		$queryParams = $this->options[ ApiuntoLuaLibrary::QUERY_PARAMS ];
		ksort( $queryParams );
		return http_build_query( $queryParams );
	}

}
