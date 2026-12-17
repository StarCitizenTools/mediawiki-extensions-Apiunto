<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\Apiunto\Hooks;

use MediaWiki\Extension\Apiunto\Services\CachePurger;
use MediaWiki\Page\Hook\ArticlePurgeHook;
use Psr\Log\LoggerInterface;

class PurgeHooks implements ArticlePurgeHook {

	public function __construct(
		private readonly CachePurger $cachePurger,
		private readonly LoggerInterface $logger
	) {
	}

	/**
	 * @inheritDoc
	 */
	#[\Override]
	public function onArticlePurge( $wikiPage ): void {
		$this->logger->debug( 'Running Purge Hook' );

		$this->cachePurger->purgeByPageId( $wikiPage->getId() );
	}
}
