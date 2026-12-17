<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\Apiunto\Tests;

use MediaWiki\Extension\Scribunto\Engines\LuaCommon\LuaEngine;
use MediaWiki\Extension\Scribunto\Engines\LuaCommon\LuaInterpreterBadVersionError;
use MediaWiki\Extension\Scribunto\Engines\LuaCommon\LuaInterpreterNotExecutableError;
use MediaWiki\Extension\Scribunto\Engines\LuaCommon\LuaInterpreterNotFoundError;
use MediaWiki\Extension\Scribunto\ScribuntoException;
use MediaWiki\Parser\Parser;
use MediaWiki\Parser\ParserOptions;
use MediaWiki\Title\Title;

/**
 * For MediaWikiIntegrationTestCase classes whose tests run Lua.
 *
 * Lua needs LuaSandbox, or the standalone binary Scribunto ships, which is x86-64 only.
 * So on arm64 without LuaSandbox, as on CI, Scribunto has no engine that can run, and
 * these tests skip, as Scribunto's own Lua tests do.
 */
trait RequiresLuaTrait {

	/**
	 * Skips the test unless Scribunto's engine can start a Lua interpreter.
	 */
	protected function skipUnlessLuaIsAvailable(): void {
		$services = $this->getServiceContainer();
		$title = Title::makeTitle( NS_MAIN, 'ApiuntoLuaCheck' );
		// Spares starting the engine a database lookup of the page's content model, so
		// tests outside the Database group can use this too.
		$title->setContentModel( CONTENT_MODEL_WIKITEXT );
		$parser = $services->getParserFactory()->create();
		$parser->startExternalParse( $title, ParserOptions::newFromAnon(), Parser::OT_HTML );
		try {
			$engine = $services->get( 'Scribunto.EngineFactory' )->getEngineForParser( $parser );
			if ( $engine instanceof LuaEngine ) {
				$engine->getInterpreter();
			}
		} catch (
			LuaInterpreterNotFoundError | LuaInterpreterNotExecutableError | LuaInterpreterBadVersionError |
			ScribuntoException $e
		) {
			$this->markTestSkipped( 'Scribunto has no usable Lua engine: ' . $e->getMessage() );
		}
	}
}
