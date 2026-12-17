<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\Apiunto\Tests\Integration;

use MediaWiki\Context\RequestContext;
use MediaWiki\Extension\Apiunto\CacheManifest;
use MediaWiki\Extension\Apiunto\Hooks\ActionHooks;
use MediaWiki\Extension\Apiunto\Repositories\AbstractRepository;
use MediaWiki\Extension\Scribunto\Engines\LuaCommon\LuaInterpreterBadVersionError;
use MediaWiki\Extension\Scribunto\Engines\LuaCommon\LuaInterpreterNotExecutableError;
use MediaWiki\Extension\Scribunto\Engines\LuaCommon\LuaInterpreterNotFoundError;
use MediaWiki\Extension\Scribunto\ScribuntoException;
use MediaWiki\MainConfigNames;
use MediaWiki\Page\WikiPage;
use MediaWiki\Parser\Parser;
use MediaWiki\Parser\ParserOptions;
use MediaWiki\Parser\ParserOutputFlags;
use MediaWiki\Title\Title;
use MediaWikiIntegrationTestCase;
use MockHttpTrait;
use Wikimedia\ObjectCache\HashBagOStuff;
use Wikimedia\ObjectCache\WANObjectCache;

/**
 * A page with several #invokes must record every one's cache key where purging
 * (CachePurger, for action=purge and purgeCache.php) and action=info (ActionHooks) read it:
 * the apiuntocache row in page_props. Parsoid gives each #invoke its own ParserOutput and
 * merges them, so this runs under both Parsoid and the legacy parser.
 *
 * @group Apiunto
 * @group Database
 * @covers \MediaWiki\Extension\Apiunto\Hooks\ParserOutputHooks
 * @covers \MediaWiki\Extension\Apiunto\CacheManifest
 */
class MultipleInvokeIntegrationTest extends MediaWikiIntegrationTestCase {
	use MockHttpTrait;

	private const string BASE_URL = 'https://api.example.test/';

	private const string MODULE = <<<'LUA'
		local p = {}

		function p.fetch( frame )
			mw.ext.Apiunto.fetch( 'testsource', frame.args[1] )
			return ''
		end

		return p
		LUA;

	/** The first endpoint is fetched twice, so its entry counts 2. */
	private const string PAGE = <<<'WIKITEXT'
		{{#invoke:ApiuntoTest|fetch|v1/first}}
		{{#invoke:ApiuntoTest|fetch|v1/second}}
		{{#invoke:ApiuntoTest|fetch|v1/first}}
		WIKITEXT;

	protected function setUp(): void {
		parent::setUp();

		$this->overrideConfigValues( [
			'ApiuntoSources' => [ 'testsource' => [ 'baseUrl' => self::BASE_URL ] ],
			'ApiuntoEnableCache' => true,
		] );
		$this->setService( 'MainWANObjectCache', new WANObjectCache( [ 'cache' => new HashBagOStuff() ] ) );
		$this->installMockHttp( fn () => $this->makeFakeHttpRequest( '{"ok":true}' ) );
	}

	public static function provideParsers(): iterable {
		yield 'Parsoid' => [ true ];
		yield 'legacy parser' => [ false ];
	}

	/**
	 * @dataProvider provideParsers
	 */
	public function testEveryInvokeIsRecordedInPageProps( bool $useParsoid ): void {
		$page = $this->editPageWithInvokes( $useParsoid );
		[ $first, $second ] = $this->expectedKeys();

		$entries = $this->readManifest( $page );

		$this->assertSame(
			[ $first => 2, $second => 1 ],
			array_column( $entries, 'count', 'key' ),
			'both keys are recorded, each with the number of times the page fetches it'
		);
		$this->assertSame(
			[ self::BASE_URL . 'v1/first', self::BASE_URL . 'v1/second' ],
			array_column( $entries, 'url' )
		);
		$this->assertSame( [ 'testsource', 'testsource' ], array_column( $entries, 'source' ) );
	}

	/**
	 * @dataProvider provideParsers
	 */
	public function testInfoActionListsEveryInvoke( bool $useParsoid ): void {
		$page = $this->editPageWithInvokes( $useParsoid );
		[ $first, $second ] = $this->expectedKeys();

		$context = new RequestContext();
		$context->setTitle( $page->getTitle() );
		$context->setLanguage( 'qqx' );
		$pageInfo = [];
		$services = $this->getServiceContainer();
		( new ActionHooks( $services->getPageProps(), $services->get( 'Apiunto.CacheInfoResolver' ) ) )
			->onInfoAction( $context, $pageInfo );

		$rows = $pageInfo['header-apiunto'] ?? [];
		$this->assertCount( 2, $rows );
		$this->assertStringContainsString( $first, $rows[0][1] );
		$this->assertStringContainsString( '(apiunto-request-count-info-label)', $rows[0][1] );
		$this->assertStringContainsString( $second, $rows[1][1] );
	}

	/**
	 * @dataProvider provideParsers
	 */
	public function testArticlePurgeClearsEveryInvoke( bool $useParsoid ): void {
		$page = $this->editPageWithInvokes( $useParsoid );
		$keys = $this->expectedKeys();
		$cache = $this->getServiceContainer()->getMainWANObjectCache();
		foreach ( $keys as $key ) {
			$cache->set( $key, 'cached-response', 3600 );
		}

		$page->doPurge();

		foreach ( $keys as $key ) {
			$this->assertFalse( $cache->get( $key ), "$key is purged" );
		}
	}

	/**
	 * @dataProvider provideParsers
	 */
	public function testPurgeAllClearsEveryInvoke( bool $useParsoid ): void {
		$this->editPageWithInvokes( $useParsoid );
		$keys = $this->expectedKeys();
		$cache = $this->getServiceContainer()->getMainWANObjectCache();
		foreach ( $keys as $key ) {
			$cache->set( $key, 'cached-response', 3600 );
		}

		$this->getServiceContainer()->get( 'Apiunto.CachePurger' )->purgeAll( static function () {
		} );

		foreach ( $keys as $key ) {
			$this->assertFalse( $cache->get( $key ), "$key is purged" );
		}
	}

	/**
	 * Saves the page under the chosen parser, which also drives its links update, so the
	 * page properties it writes to page_props come from that parser.
	 */
	private function editPageWithInvokes( bool $useParsoid ): WikiPage {
		$this->skipUnlessLuaIsAvailable();
		$this->overrideConfigValues( [
			MainConfigNames::UseParsoidParser => $useParsoid,
			MainConfigNames::UseParsoidLinksUpdate => $useParsoid,
		] );
		$this->editPage( Title::makeTitle( NS_MODULE, 'ApiuntoTest' ), self::MODULE );
		$this->editPage( 'ApiuntoMultipleInvokes', self::PAGE );
		$this->runDeferredUpdates();

		$page = $this->getServiceContainer()->getWikiPageFactory()
			->newFromTitle( Title::makeTitle( NS_MAIN, 'ApiuntoMultipleInvokes' ) );
		$this->assertSame(
			$useParsoid,
			$page->getContentHandler()->getParserOutputForIndexing( $page )
				->getOutputFlag( ParserOutputFlags::USE_PARSOID ),
			'precondition: the links update parses with the chosen parser'
		);

		return $page;
	}

	/**
	 * @return string[] The cache keys of v1/first and v1/second
	 */
	private function expectedKeys(): array {
		$cache = $this->getServiceContainer()->getMainWANObjectCache();
		return [
			$cache->makeKey( 'ext', AbstractRepository::PROP_KEY, sha1( self::BASE_URL . 'v1/first' ) ),
			$cache->makeKey( 'ext', AbstractRepository::PROP_KEY, sha1( self::BASE_URL . 'v1/second' ) ),
		];
	}

	private function readManifest( WikiPage $page ): array {
		return CacheManifest::decode(
			$this->getDb()->newSelectQueryBuilder()
				->select( 'pp_value' )
				->from( 'page_props' )
				->where( [ 'pp_page' => $page->getId(), 'pp_propname' => AbstractRepository::PROP_KEY ] )
				->caller( __METHOD__ )
				->fetchField()
		);
	}

	/**
	 * Lua needs LuaSandbox, or the standalone binary Scribunto ships, which is x86-64 only.
	 */
	private function skipUnlessLuaIsAvailable(): void {
		$services = $this->getServiceContainer();
		$parser = $services->getParserFactory()->create();
		$parser->startExternalParse(
			Title::makeTitle( NS_MAIN, 'ApiuntoMultipleInvokes' ),
			ParserOptions::newFromAnon(),
			Parser::OT_HTML
		);
		try {
			$services->get( 'Scribunto.EngineFactory' )->getEngineForParser( $parser )->getInterpreter();
		} catch (
			LuaInterpreterNotFoundError | LuaInterpreterNotExecutableError | LuaInterpreterBadVersionError |
			ScribuntoException $e
		) {
			$this->markTestSkipped( 'No usable Lua engine: ' . $e->getMessage() );
		}
	}
}
