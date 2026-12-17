<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\Apiunto\Hooks;

use MediaWiki\Content\Hook\ContentAlterParserOutputHook;
use MediaWiki\Extension\Apiunto\CacheManifest;
use MediaWiki\Extension\Apiunto\Repositories\AbstractRepository;

/**
 * Stores the cache entries each fetch recorded while the page was parsed
 * (CacheManifest::record()) in the apiuntocache page property, where purging and
 * action=info read them.
 *
 * The hook runs on the page's complete ParserOutput, under Parsoid and the legacy parser
 * alike, before it is cached and before LinksUpdate writes its page properties to page_props.
 */
class ParserOutputHooks implements ContentAlterParserOutputHook {

	/**
	 * @inheritDoc
	 */
	#[\Override]
	public function onContentAlterParserOutput( $content, $title, $parserOutput ): void {
		$entries = CacheManifest::fromParserOutput( $parserOutput );
		if ( $entries === [] ) {
			return;
		}

		$parserOutput->setPageProperty( AbstractRepository::PROP_KEY, CacheManifest::encode( $entries ) );
	}
}
