<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\Apiunto\Services;

use MediaWiki\Extension\Apiunto\CacheManifest;
use MediaWiki\Extension\Apiunto\Repositories\AbstractRepository;
use MediaWiki\Title\TitleFactory;
use MediaWiki\Utils\BatchRowIterator;
use Wikimedia\ObjectCache\WANObjectCache;
use Wikimedia\Rdbms\IConnectionProvider;

class CachePurger {

	public function __construct(
		private readonly IConnectionProvider $dbProvider,
		private readonly WANObjectCache $cache,
		private readonly TitleFactory $titleFactory
	) {
	}

	public function purgeAll( callable $logger, bool $dryRun = false, int $batchSize = 150 ): void {
		$dbr = $this->dbProvider->getReplicaDatabase();
		$iterator = new BatchRowIterator(
			$dbr,
			$dbr->newSelectQueryBuilder()
				->from( 'page_props' )
				->where( [ 'pp_propname' => AbstractRepository::PROP_KEY ] )
				->caller( __METHOD__ ),
			[ 'pp_page', 'pp_value' ],
			$batchSize
		);

		foreach ( $iterator as $batch ) {
			foreach ( $batch as $row ) {
				$title = $this->titleFactory->newFromID( $row->pp_page );
				if ( !$title ) {
					continue;
				}

				$logMessage = sprintf( 'Purging Apiunto cache for title %s', $title->getText() );
				if ( $dryRun ) {
					$logger( '(Not) ' . $logMessage );
				} else {
					$logger( $logMessage );
				}

				if ( !$dryRun ) {
					$this->purgeByPageId( (int)$row->pp_page, $row->pp_value );
				}
			}
		}
	}

	public function purgeByPageId( int $pageId, ?string $propertyValue = null ): void {
		if ( $propertyValue === null ) {
			$propertyValue = $this->dbProvider->getReplicaDatabase()->newSelectQueryBuilder()
				->select( 'pp_value' )
				->from( 'page_props' )
				->where( [ 'pp_page' => $pageId, 'pp_propname' => AbstractRepository::PROP_KEY ] )
				->caller( __METHOD__ )
				->fetchField();
		}

		if ( !$propertyValue ) {
			return;
		}

		$caches = CacheManifest::decode( $propertyValue );

		foreach ( $caches as $cacheInfo ) {
			if ( isset( $cacheInfo['key'] ) ) {
				// HOLDOFF_TTL_NONE: cached responses come from an external API, not a
				// DB replica, so there is no replica-lag window to guard against. Use a
				// non-volatile purge so the next fetch can repopulate the cache immediately.
				$this->cache->delete( $cacheInfo['key'], WANObjectCache::HOLDOFF_TTL_NONE );
			}
		}

		// The apiuntocache page property is parser-derived metadata owned by the
		// parse/LinksUpdate lifecycle. It is deliberately left untouched here: it records
		// which cache keys the page populates (used for purging and shown on action=info),
		// is rewritten on every reparse, and a plain purge does not trigger a LinksUpdate to
		// restore it. Deleting it would make the keys un-purgeable and hide the info section
		// until the next edit.
	}
}
