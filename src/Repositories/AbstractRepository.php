<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\Apiunto\Repositories;

use Exception;
use MediaWiki\Config\Config;
use MediaWiki\Extension\Apiunto\ApiuntoLuaLibrary;
use MediaWiki\Extension\Apiunto\CacheEncoding;
use MediaWiki\Extension\Apiunto\Services\DomainAllowlist;
use MediaWiki\Http\HttpRequestFactory;
use Psr\Log\LoggerInterface;
use Wikimedia\ObjectCache\WANObjectCache;
use Wikimedia\Timestamp\ConvertibleTimestamp;

abstract class AbstractRepository {
	public const string PROP_KEY = 'apiuntocache';
	private const int DEFAULT_CACHE_DURATION = 86400;
	/** How long past cacheDuration a response is kept, for serveStale(). */
	private const int DEFAULT_STALE_DURATION = 86400;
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

	/** The response body, or an error string if the fetch failed. */
	protected function request(): string {
		if ( $this->config->get( 'ApiuntoEnableCache' ) !== true ) {
			$this->logger->debug( '[{module}] Object cache is disabled', $this->logContext() );
			return (string)$this->tryFetch();
		}

		$key = $this->makeCacheKey();
		$cacheDuration = $this->sourceConfig['cacheDuration'] ?? self::DEFAULT_CACHE_DURATION;
		$staleDuration = (int)( $this->sourceConfig['staleDuration'] ?? self::DEFAULT_STALE_DURATION );
		$purgeTime = $this->cache->getCheckKeyTime( $key );
		$cacheMiss = false;
		$value = $this->cache->getWithSetCallback(
			$key,
			$cacheDuration,
			function ( $oldValue, &$ttl, &$setOpts, $oldAsOf )
				use ( &$cacheMiss, $cacheDuration, $staleDuration, $purgeTime )
			{
				$cacheMiss = true;
				$content = $this->tryFetch();
				if ( $content !== false ) {
					return CacheEncoding::encode( $content );
				}

				// The cache never deletes a response without an expiry, so its time as a fallback
				// is counted from the purge.
				if ( $cacheDuration <= 0 && $oldAsOf < $purgeTime
					&& ConvertibleTimestamp::time() >= $purgeTime + $staleDuration
				) {
					return false;
				}

				return $this->serveStale( $oldValue, $ttl );
			},
			[
				'version' => CacheEncoding::version(),
				// While one request refetches an expired response, the others use the old one, so a
				// source that hangs doesn't hold them all up. This also keeps the response for
				// serveStale() once it has expired.
				'lockTSE' => $staleDuration,
				// A purged response is only for serveStale(). Others using it during a refetch would
				// save the old data to the parser cache.
				'minAsOf' => $purgeTime,
			]
		);

		$this->logger->debug(
			$cacheMiss ? '[{module}] Object cache MISS: {key}' : '[{module}] Object cache HIT: {key}',
			$this->logContext( [ 'key' => $key ] )
		);

		$response = $value === false ? false : CacheEncoding::decode( (string)$value );
		return $response === false ? 'Could not retrieve API Data' : $response;
	}

	private function tryFetch(): string|false {
		$this->logger->debug( '[{module}] Retrieving Data from API', $this->logContext() );

		try {
			return $this->fetch( __METHOD__ );
		} catch ( Exception $e ) {
			$this->logger->warning( '[{module}] Error retrieving API data: {message}', $this->logContext( [
				'message' => $e->getMessage(),
				'exception' => $e,
			] ) );
			return false;
		}
	}

	/**
	 * @param string|false $oldValue The expired or purged value WANObjectCache is regenerating.
	 * @param int|float &$ttl
	 * @return string|false
	 */
	private function serveStale( $oldValue, &$ttl ) {
		if ( $oldValue === false ) {
			return false;
		}

		// Not written back: a fresh TTL would stop the upstream being retried for a whole
		// cacheDuration, turning a brief outage into a long stale window.
		$ttl = WANObjectCache::TTL_UNCACHEABLE;

		$this->logger->warning(
			'[{module}] Returning stale content for key {key}',
			$this->logContext( [ 'key' => $this->makeCacheKey() ] )
		);

		return $oldValue;
	}

	/**
	 * Follows redirects one request per hop. Core's followRedirects option can't be used:
	 * Guzzle reuses one sink for every hop, so the payload would come prefixed with the
	 * redirect page.
	 *
	 * @return string|false
	 */
	private function fetch( string $caller ) {
		$url = $this->getFullUrl();
		$maxHops = ( $this->sourceConfig['followRedirects'] ?? false ) ? self::MAX_REDIRECTS : 0;
		$maxBytes = (int)$this->config->get( 'ApiuntoMaxResponseSize' );

		for ( $hop = 0; ; $hop++ ) {
			// Defence in depth: ApiuntoLuaLibrary has already checked the baseUrl.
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
			// Every hop stays on the baseUrl's origin, so the token goes nowhere else.
			if ( !empty( $this->sourceConfig['token'] ) ) {
				$token = (string)$this->sourceConfig['token'];
				if ( !empty( $this->sourceConfig['tokenHeader'] ) ) {
					$req->setHeader( $this->sourceConfig['tokenHeader'], $token );
				} else {
					$req->setHeader( 'Authorization', 'Bearer ' . $token );
				}
			}

			// Accepting fewer bytes than given aborts the transfer. $oversized, not the Status,
			// marks the failure: Guzzle's StreamHandler stops reading but still reports OK.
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

			// Before isOK(), which a 3xx passes: the redirect page must not become the payload.
			if ( $code >= 300 && $code < 400 ) {
				$next = $req->getFinalUrl();
				if ( $hop >= $maxHops || $next === $url || !$this->isSameOrigin( $next ) ) {
					// Debug, not warning: a source may meet redirects routinely.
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
	 * The module is named in the message as well because LegacyLogger writes only the message.
	 */
	private function logContext( array $context = [] ): array {
		return $context + [
			'module' => $this->options[ApiuntoLuaLibrary::MODULE] ?? ApiuntoLuaLibrary::NO_MODULE,
		];
	}

	/**
	 * Keeps core's User-Agent whole: its comment names the wiki, which is how an API
	 * operator tells which wiki the traffic comes from.
	 */
	private function getUserAgent(): string {
		$userAgent = $this->requestFactory->getUserAgent();
		if ( $this->extensionVersion !== '' ) {
			$userAgent .= ' Apiunto/' . $this->extensionVersion;
		}

		return $userAgent;
	}

	/**
	 * Whether a redirect stays on the baseUrl's scheme, host and port. Otherwise an open
	 * redirect could point the wiki at internal hosts, and an HTTPS to HTTP downgrade would
	 * drop the certificate check that stops a rebound hostname reaching an internal service.
	 */
	private function isSameOrigin( string $url ): bool {
		$origin = self::origin( $url );
		return $origin !== null && $origin === self::origin( $this->sourceConfig['baseUrl'] ?? '' );
	}

	private static function origin( string $url ): ?string {
		$parts = parse_url( $url );
		if ( $parts === false || !isset( $parts['scheme'] ) || !isset( $parts['host'] ) ) {
			return null;
		}
		$scheme = strtolower( $parts['scheme'] );
		$port = $parts['port'] ?? ( self::DEFAULT_PORTS[$scheme] ?? 0 );

		return sprintf( '%s://%s:%d', $scheme, strtolower( $parts['host'] ), $port );
	}

	public function makeCacheKey(): string {
		if ( $this->cacheKey !== null ) {
			return $this->cacheKey;
		}

		$this->cacheKey = $this->cache->makeKey(
			'ext',
			self::PROP_KEY,
			sha1( $this->getRequestUrl() )
		);

		return $this->cacheKey;
	}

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
