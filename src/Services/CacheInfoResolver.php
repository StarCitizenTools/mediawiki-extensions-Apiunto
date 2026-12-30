<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\Apiunto\Services;

use MediaWiki\Config\Config;
use Wikimedia\ObjectCache\WANObjectCache;

class CacheInfoResolver {

	public const string STATUS_CACHED = 'cached';
	public const string STATUS_NOT_CACHED = 'not-cached';
	public const string STATUS_DISABLED = 'caching-disabled';

	private const int DEFAULT_CACHE_DURATION = 86400;

	private readonly PurgeMarkers $purgeMarkers;

	public function __construct(
		private readonly WANObjectCache $cache,
		private readonly Config $config
	) {
		$this->purgeMarkers = new PurgeMarkers( $cache );
	}

	/**
	 * @param array[] $entries CacheManifest entries
	 * @return array[]
	 */
	public function resolve( array $entries ): array {
		$enabled = $this->config->get( 'ApiuntoEnableCache' ) === true;
		$sources = $this->config->get( 'ApiuntoSources' );
		if ( !is_array( $sources ) ) {
			$sources = [];
		}

		$liveByKey = $enabled ? $this->fetchLiveState( $entries ) : [];

		$rows = [];
		foreach ( $entries as $entry ) {
			$source = (string)( $entry['source'] ?? '' );
			$key = isset( $entry['key'] ) ? (string)$entry['key'] : null;

			$row = [
				'source' => $source,
				'url' => isset( $entry['url'] ) ? (string)$entry['url'] : null,
				'key' => $key,
				'count' => (int)( $entry['count'] ?? 1 ),
				'cacheDuration' => (int)( $sources[$source]['cacheDuration'] ?? self::DEFAULT_CACHE_DURATION ),
				'status' => self::STATUS_NOT_CACHED,
				'cachedOn' => null,
				'expiresOn' => null,
			];

			if ( !$enabled ) {
				$row['status'] = self::STATUS_DISABLED;
			} elseif ( $key !== null && isset( $liveByKey[$key] ) ) {
				$row['status'] = self::STATUS_CACHED;
				$row['cachedOn'] = $liveByKey[$key]['cachedOn'];
				$row['expiresOn'] = $liveByKey[$key]['expiresOn'];
			}

			$rows[] = $row;
		}

		return $rows;
	}

	/**
	 * @return array[] Keyed by cache key, for keys that are cached, unexpired and not purged
	 */
	private function fetchLiveState( array $entries ): array {
		$keys = [];
		foreach ( $entries as $entry ) {
			if ( isset( $entry['key'] ) ) {
				$keys[] = (string)$entry['key'];
			}
		}
		if ( !$keys ) {
			return [];
		}

		$curTTLs = [];
		// PASS_BY_REF opts into the per-key metadata format.
		$info = WANObjectCache::PASS_BY_REF;
		$this->cache->getMulti( $keys, $curTTLs, [], $info );

		$live = [];
		foreach ( $keys as $key ) {
			$asOf = $info[$key][WANObjectCache::KEY_AS_OF] ?? null;
			$ttl = $info[$key][WANObjectCache::KEY_TTL] ?? null;
			$curTTL = $curTTLs[$key] ?? null;
			// WANObjectCache clamps curTTL to 0 once a value is stale.
			if ( $asOf !== null && $ttl !== null && $curTTL !== null && $curTTL > 0
				&& ( $this->purgeMarkers->getPurgeTime( $key ) ?? 0 ) < $asOf
			) {
				$live[$key] = [
					'cachedOn' => (int)$asOf,
					'expiresOn' => (int)( $asOf + $ttl ),
				];
			}
		}

		return $live;
	}
}
