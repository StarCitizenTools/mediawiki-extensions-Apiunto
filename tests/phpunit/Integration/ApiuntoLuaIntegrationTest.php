<?php
/**
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 2 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License along
 * with this program; if not, write to the Free Software Foundation, Inc.,
 * 51 Franklin Street, Fifth Floor, Boston, MA 02110-1301 USA.
 *
 * @file
 */

declare( strict_types=1 );

namespace MediaWiki\Extension\Apiunto\Tests\Integration;

use MediaWiki\Content\Content;
use MediaWiki\Extension\Apiunto\ApiuntoLuaLibrary;
use MediaWiki\Extension\Apiunto\CacheManifest;
use MediaWiki\Extension\Apiunto\Hooks\ParserOutputHooks;
use MediaWiki\Extension\Apiunto\Hooks\ScribuntoHooks;
use MediaWiki\Extension\Apiunto\Repositories\AbstractRepository;
use MediaWiki\Extension\Apiunto\Tests\RequiresLuaTrait;
use MediaWiki\Extension\Scribunto\ScribuntoException;
use MediaWiki\Http\HttpRequestFactory;
use MediaWiki\Http\MWHttpRequest;
use MediaWiki\Parser\Parser;
use MediaWiki\Parser\ParserOptions;
use MediaWiki\Parser\ParserOutput;
use MediaWiki\Title\Title;
use MediaWikiIntegrationTestCase;
use StatusValue;
use TestLogger;
use Wikimedia\ObjectCache\HashBagOStuff;
use Wikimedia\ObjectCache\WANObjectCache;

/**
 * Integration coverage that needs no database: the ScribuntoExternalLibraries hook
 * registers the Apiunto Lua library, the apiuntocache page property round-trips
 * through a real ParserOutput (the store the production write path uses), and
 * fetch() in a real Lua engine honours $wgApiuntoAllowedDomains. The Lua tests skip
 * when Scribunto has no usable Lua engine.
 *
 * @group Apiunto
 * @coversNothing
 */
class ApiuntoLuaIntegrationTest extends MediaWikiIntegrationTestCase {
	use RequiresLuaTrait;

	public function testHookRegistersApiuntoLuaLibrary(): void {
		$extraLibraries = [];
		( new ScribuntoHooks() )->onScribuntoExternalLibraries( 'lua', $extraLibraries );

		$this->assertArrayHasKey( 'mw.ext.Apiunto', $extraLibraries );
		$this->assertSame( ApiuntoLuaLibrary::class, $extraLibraries['mw.ext.Apiunto'] );
	}

	public function testHookIgnoresNonLuaEngine(): void {
		$extraLibraries = [];
		( new ScribuntoHooks() )->onScribuntoExternalLibraries( 'other', $extraLibraries );

		$this->assertSame( [], $extraLibraries );
	}

	public function testCacheManifestRoundTripsThroughParserOutput(): void {
		$parserOutput = new ParserOutput();
		CacheManifest::record( $parserOutput, 'testsource', 'ext:apiuntocache:abc', 'https://api.example/v1/thing' );
		( new ParserOutputHooks() )->onContentAlterParserOutput(
			$this->createMock( Content::class ),
			$this->createMock( Title::class ),
			$parserOutput
		);

		$decoded = CacheManifest::decode( $parserOutput->getPageProperty( AbstractRepository::PROP_KEY ) );

		$this->assertCount( 1, $decoded );
		$this->assertSame( 'testsource', $decoded[0]['source'] );
		$this->assertSame( 'ext:apiuntocache:abc', $decoded[0]['key'] );
	}

	/**
	 * Runs mw.ext.Apiunto.fetch() in the default Lua engine and returns its result.
	 */
	private function runFetch( string $sourceName, string $uri ): string {
		$this->skipUnlessLuaIsAvailable();
		$services = $this->getServiceContainer();
		$title = Title::makeTitle( NS_MAIN, 'ApiuntoLuaIntegrationTest' );
		// Saves runConsole() a database lookup of the page's content model.
		$title->setContentModel( CONTENT_MODEL_WIKITEXT );
		$parser = $services->getParserFactory()->create();
		$parser->startExternalParse( $title, ParserOptions::newFromAnon(), Parser::OT_HTML );
		$engine = $services->getService( 'Scribunto.EngineFactory' )->getDefaultEngine( [
			'parser' => $parser,
			'title' => $title,
		] );

		$result = $engine->runConsole( [
			'title' => $title,
			'content' => '',
			'prevQuestions' => [],
			'question' => "=mw.ext.Apiunto.fetch( '$sourceName', '$uri' )",
		] );

		return $result['return'];
	}

	/**
	 * Swaps in the services a fetch touches: HTTP answers with $body, or fails the
	 * test if $body is null, and the given cache stands in for WANObjectCache.
	 */
	private function setFetchServices( ?string $body, WANObjectCache $cache ): void {
		$requestFactory = $this->createMock( HttpRequestFactory::class );
		if ( $body === null ) {
			$requestFactory->expects( $this->never() )->method( 'create' );
		} else {
			$request = $this->createMock( MWHttpRequest::class );
			$request->method( 'execute' )->willReturn( StatusValue::newGood() );
			$request->method( 'getStatus' )->willReturn( 200 );
			$request->method( 'getContent' )->willReturn( $body );
			$requestFactory->method( 'create' )->willReturn( $request );
		}
		$this->setService( 'HttpRequestFactory', $requestFactory );
		$this->setService( 'MainWANObjectCache', $cache );
	}

	/**
	 * The response is fetched and cached while the host is allowed, then the farm's
	 * allowlist drops it. The fetch must then fail, rather than be served from the
	 * request cache or WANObjectCache.
	 */
	public function testFetchFromDisallowedHostRaisesLuaError(): void {
		$sources = [ 'metadata' => [ 'baseUrl' => 'http://169.254.169.254/' ] ];
		$uri = 'latest/meta-data/' . __FUNCTION__;
		$cache = new WANObjectCache( [ 'cache' => new HashBagOStuff() ] );

		$this->overrideConfigValues( [
			'ApiuntoSources' => $sources,
			'ApiuntoEnableCache' => true,
			'ApiuntoAllowedDomains' => [],
		] );
		$this->setFetchServices( 'instance-id', $cache );
		$this->assertSame( 'instance-id', $this->runFetch( 'metadata', $uri ) );

		$this->overrideConfigValue( 'ApiuntoAllowedDomains', [ 'api.example.org' ] );
		$this->setFetchServices( null, $cache );

		$this->expectException( ScribuntoException::class );
		$this->expectExceptionMessage(
			"Apiunto: Source 'metadata' points at host '169.254.169.254', which is not allowed by configuration."
		);
		$this->runFetch( 'metadata', $uri );
	}

	public function testFetchFromAllowedHostSucceeds(): void {
		$this->overrideConfigValues( [
			'ApiuntoSources' => [ 'ships' => [ 'baseUrl' => 'https://API.example.org/v1/' ] ],
			'ApiuntoEnableCache' => false,
			'ApiuntoAllowedDomains' => [ '*.example.org' ],
		] );
		$this->setFetchServices( '{"name":"Aurora"}', new WANObjectCache( [ 'cache' => new HashBagOStuff() ] ) );

		$this->assertSame( '{"name":"Aurora"}', $this->runFetch( 'ships', 'ships/' . __FUNCTION__ ) );
	}

	/**
	 * The debug console runs no module, so a fetch made there logs a placeholder for it
	 * rather than failing.
	 */
	public function testConsoleFetchLogsNoModule(): void {
		$this->overrideConfigValues( [
			'ApiuntoSources' => [ 'ships' => [ 'baseUrl' => 'https://api.example.org/v1/' ] ],
			'ApiuntoEnableCache' => false,
			'ApiuntoAllowedDomains' => [],
		] );
		$this->setFetchServices( '{"name":"Aurora"}', new WANObjectCache( [ 'cache' => new HashBagOStuff() ] ) );
		$logger = new TestLogger( true, null, true );
		$this->setService( 'Apiunto.Logger', $logger );

		$this->assertSame( '{"name":"Aurora"}', $this->runFetch( 'ships', 'ships/' . __FUNCTION__ ) );

		$records = $logger->getBuffer();
		$this->assertNotEmpty( $records );
		foreach ( $records as [ , $message, $context ] ) {
			$this->assertSame( ApiuntoLuaLibrary::NO_MODULE, $context['module'] ?? null, $message );
		}
	}
}
