<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\Apiunto\Services;

use Wikimedia\ObjectCache\WANObjectCache;

/**
 * Records when a cached response was purged. The response itself is kept, so that it can
 * still stand in if fetching a new one fails.
 */
class PurgeMarkers {

	public function __construct(
		private readonly WANObjectCache $cache
	) {
	}

	public function mark( string $cacheKey ): void {
		$curTTL = null;
		// PASS_BY_REF opts into the metadata format.
		$info = WANObjectCache::PASS_BY_REF;
		$value = $this->cache->get( $cacheKey, $curTTL, [], $info );
		if ( $value === false || $curTTL <= 0 ) {
			// Nothing cached, or already expired: the next fetch asks the source anyway.
			return;
		}

		// Must last as long as the response would have stayed fresh, or the purge would wear off.
		$this->cache->set( $this->markerKey( $cacheKey ), 1, (int)$info[WANObjectCache::KEY_TTL] );
	}

	/** UNIX timestamp of the last purge, or null if none is on record. */
	public function getPurgeTime( string $cacheKey ): ?float {
		$curTTL = null;
		$info = WANObjectCache::PASS_BY_REF;
		$marker = $this->cache->get( $this->markerKey( $cacheKey ), $curTTL, [], $info );

		return $marker === false ? null : (float)$info[WANObjectCache::KEY_AS_OF];
	}

	private function markerKey( string $cacheKey ): string {
		return $cacheKey . ':purged';
	}
}
