<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\Apiunto\Hooks;

use MediaWiki\Content\Hook\ContentAlterParserOutputHook;
use MediaWiki\Extension\Apiunto\CacheManifest;
use MediaWiki\Extension\Apiunto\Repositories\AbstractRepository;

/**
 * This hook sees the page's complete ParserOutput under both Parsoid and the legacy
 * parser, before LinksUpdate saves its page properties.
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
