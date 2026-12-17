<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\Apiunto\Tests\Integration;

use MediaWiki\Extension\Apiunto\ApiuntoLuaLibrary;
use MediaWiki\Extension\Apiunto\Tests\RequiresLuaTrait;
use MediaWiki\MainConfigNames;
use MediaWiki\Parser\Parser;
use MediaWiki\Parser\ParserOptions;
use MediaWiki\Parser\ParserOutput;
use MediaWiki\Title\Title;
use MediaWikiIntegrationTestCase;
use MockHttpTrait;
use Wikimedia\ObjectCache\HashBagOStuff;
use Wikimedia\ObjectCache\WANObjectCache;
use Wikimedia\TestingAccessWrapper;

/**
 * mw.ext.Apiunto.fetch() counts against $wgExpensiveParserFunctionLimit once per
 * distinct request URL per parse, under both the legacy parser and Parsoid.
 *
 * Needs a working Lua engine; skipped when Scribunto has none (for example, on arm64
 * without LuaSandbox, where the bundled standalone binary cannot run).
 *
 * @group Apiunto
 * @group Database
 * @covers \MediaWiki\Extension\Apiunto\ApiuntoLuaLibrary
 */
class ApiuntoExpensiveFetchTest extends MediaWikiIntegrationTestCase {
	use MockHttpTrait;
	use RequiresLuaTrait;

	private const string BASE_URL = 'https://api.example.test/';

	/**
	 * fetch() makes every call it is given; tryFetch() wraps each in pcall() and
	 * reports "error: <message>" for a call that failed, so one #invoke shows what
	 * happened to all of them. Each takes the URIs as positional arguments and an
	 * optional source= (default "testsource").
	 */
	private const string MODULE = <<<'LUA'
		local p = {}

		local function run( frame, protected )
			local source = frame.args.source or 'testsource'
			local results = {}
			for _, uri in ipairs( frame.args ) do
				if protected then
					local ok, result = pcall( mw.ext.Apiunto.fetch, source, uri )
					results[#results + 1] = ok and result or ( 'error: ' .. tostring( result ) )
				else
					results[#results + 1] = mw.ext.Apiunto.fetch( source, uri )
				end
			end
			return table.concat( results, ', ' )
		end

		function p.fetch( frame )
			return run( frame, false )
		end

		function p.tryFetch( frame )
			return run( frame, true )
		end

		return p
		LUA;

	/** @var string[] URLs requested over HTTP, in order. */
	private array $requestedUrls = [];

	private ?Parser $legacyParser = null;

	#[\Override]
	public function addDBDataOnce(): void {
		$this->editPage( 'Module:ApiuntoFetch', self::MODULE );
	}

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		$this->overrideConfigValue( 'ApiuntoSources', [
			'testsource' => [ 'baseUrl' => self::BASE_URL ],
		] );
		$this->requestedUrls = [];
		$this->installMockHttp( function ( string $url ) {
			$this->requestedUrls[] = $url;
			return $this->makeFakeHttpRequest( 'fetched ' . basename( $url ) );
		} );
		self::clearRequestCache();
		$this->skipUnlessLuaIsAvailable();
	}

	#[\Override]
	protected function tearDown(): void {
		// The request cache is static, so it would otherwise leak into later tests.
		self::clearRequestCache();
		parent::tearDown();
	}

	public static function provideParsers(): array {
		return [
			'legacy parser' => [ false ],
			'Parsoid' => [ true ],
		];
	}

	/**
	 * @dataProvider provideParsers
	 */
	public function testCountsEachDistinctRequestOncePerPage( bool $useParsoid ): void {
		// Separate #invokes, which Parsoid expands one at a time.
		$output = $this->parse(
			"{{#invoke:ApiuntoFetch|fetch|v1/a|v1/b|v1/a}}\n\n{{#invoke:ApiuntoFetch|fetch|v1/b|v1/a}}",
			$useParsoid
		);

		$this->assertSame( 2, $this->getExpensiveCount( $output ) );
		$this->assertSame( [ self::BASE_URL . 'v1/a', self::BASE_URL . 'v1/b' ], $this->requestedUrls );
		$this->assertStringContainsString( 'fetched a, fetched b, fetched a', $output->getContentHolderText() );
	}

	/**
	 * Whether a page renders must not depend on cache state, or on what else the
	 * process parsed before it.
	 *
	 * @dataProvider provideParsers
	 */
	public function testCountsCachedResponses( bool $useParsoid ): void {
		$this->setService( 'MainWANObjectCache', new WANObjectCache( [ 'cache' => new HashBagOStuff() ] ) );
		$wikitext = '{{#invoke:ApiuntoFetch|fetch|v1/a}}';

		$first = $this->parse( $wikitext, $useParsoid );
		$this->assertSame( 1, $this->getExpensiveCount( $first ) );

		// A later parse in the same process: served from the static request cache.
		$second = $this->parse( $wikitext, $useParsoid );
		$this->assertSame( 1, $this->getExpensiveCount( $second ) );

		// A later process: served from WANObjectCache.
		self::clearRequestCache();
		$third = $this->parse( $wikitext, $useParsoid );
		$this->assertSame( 1, $this->getExpensiveCount( $third ) );

		$this->assertSame( [ self::BASE_URL . 'v1/a' ], $this->requestedUrls, 'Only the first parse hit the network' );
		$this->assertStringContainsString( 'fetched a', $third->getContentHolderText() );
	}

	/**
	 * @dataProvider provideParsers
	 */
	public function testExceedingLimitRaisesLuaError( bool $useParsoid ): void {
		$this->overrideConfigValue( MainConfigNames::ExpensiveParserFunctionLimit, 2 );

		$output = $this->parse(
			"{{#invoke:ApiuntoFetch|fetch|v1/a}}\n\n{{#invoke:ApiuntoFetch|fetch|v1/b|v1/a}}\n\n" .
				'{{#invoke:ApiuntoFetch|fetch|v1/c}}',
			$useParsoid
		);

		$this->assertStringContainsString( 'too many expensive function calls', $output->getContentHolderText() );
		$this->assertSame(
			[ self::BASE_URL . 'v1/a', self::BASE_URL . 'v1/b' ],
			$this->requestedUrls,
			'The call over the limit made no request'
		);
	}

	/**
	 * @dataProvider provideParsers
	 */
	public function testRetryingRefusedCallIsStillRefused( bool $useParsoid ): void {
		$this->overrideConfigValue( MainConfigNames::ExpensiveParserFunctionLimit, 1 );

		$output = $this->parse( '{{#invoke:ApiuntoFetch|tryFetch|v1/a|v1/b|v1/b}}', $useParsoid );

		$this->assertStringContainsString(
			'fetched a, error: too many expensive function calls, error: too many expensive function calls',
			$output->getContentHolderText()
		);
		$this->assertSame( [ self::BASE_URL . 'v1/a' ], $this->requestedUrls );
	}

	/**
	 * @dataProvider provideParsers
	 */
	public function testInvalidCallIsNotCounted( bool $useParsoid ): void {
		$this->overrideConfigValue( MainConfigNames::ExpensiveParserFunctionLimit, 0 );

		$output = $this->parse( '{{#invoke:ApiuntoFetch|tryFetch|source=nosuchsource|v1/a}}', $useParsoid );

		$this->assertSame( 0, $this->getExpensiveCount( $output ) );
		$this->assertStringContainsString(
			"Source 'nosuchsource' not found in configuration",
			$output->getContentHolderText()
		);
		$this->assertSame( [], $this->requestedUrls );
	}

	/**
	 * @dataProvider provideParsers
	 */
	public function testDisallowedHostIsNotCounted( bool $useParsoid ): void {
		$this->overrideConfigValues( [
			MainConfigNames::ExpensiveParserFunctionLimit => 0,
			'ApiuntoAllowedDomains' => [ 'other.example.test' ],
		] );

		$output = $this->parse( '{{#invoke:ApiuntoFetch|tryFetch|v1/a}}', $useParsoid );

		$this->assertSame( 0, $this->getExpensiveCount( $output ) );
		$this->assertStringContainsString(
			"Source 'testsource' points at host 'api.example.test', which is not allowed by configuration",
			$output->getContentHolderText()
		);
		$this->assertSame( [], $this->requestedUrls );
	}

	private function parse( string $wikitext, bool $useParsoid ): ParserOutput {
		$options = ParserOptions::newFromAnon();
		if ( $useParsoid ) {
			$options->setUseParsoid();
			return $this->getServiceContainer()->getParsoidParserFactory()->create()
				->parse( $wikitext, $this->getTitle(), $options );
		}

		// Reused across parses, as a job runner reuses its parser across pages.
		$this->legacyParser ??= $this->getServiceContainer()->getParserFactory()->create();
		return $this->legacyParser->parse( $wikitext, $this->getTitle(), $options );
	}

	private function getExpensiveCount( ParserOutput $output ): int {
		$data = $output->getLimitReportData()['limitreport-expensivefunctioncount'] ?? null;
		$this->assertIsArray( $data, 'The limit report has an expensive function count' );
		return $data[0];
	}

	private function getTitle(): Title {
		return Title::makeTitle( NS_MAIN, 'ApiuntoExpensiveFetchTest' );
	}

	private static function clearRequestCache(): void {
		TestingAccessWrapper::newFromClass( ApiuntoLuaLibrary::class )->requestCache = [];
	}
}
