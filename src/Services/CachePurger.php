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
				// Not delete(): the response is the only fallback if the source is down.
				// No hold-off: the data comes from an external API, not a lagging replica, so the
				// next fetch may cache it again at once.
				$this->cache->touchCheckKey( $cacheInfo['key'], WANObjectCache::HOLDOFF_TTL_NONE );
			}
		}

		// The page property is left alone: a purge doesn't run LinksUpdate to restore it, so
		// deleting it would leave the keys unpurgeable and hide action=info until the next edit.
	}
}
