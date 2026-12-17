<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\Apiunto\Tests\Integration;

use MediaWiki\Extension\Apiunto\ApiuntoLuaLibrary;
use MediaWiki\Extension\Apiunto\Tests\RequiresLuaTrait;
use MediaWiki\Parser\ParserOptions;
use MediaWiki\Title\Title;
use MediaWikiIntegrationTestCase;
use MockHttpTrait;
use Psr\Log\LogLevel;
use TestLogger;
use Wikimedia\TestingAccessWrapper;

/**
 * The messages a fetch logs name the module whose #invoke made it, which the library
 * gets from Scribunto, under both the legacy parser and Parsoid.
 *
 * Needs a working Lua engine; skipped when Scribunto has none.
 *
 * @group Apiunto
 * @group Database
 * @covers \MediaWiki\Extension\Apiunto\ApiuntoLuaLibrary
 */
class FetchLoggingIntegrationTest extends MediaWikiIntegrationTestCase {
	use MockHttpTrait;
	use RequiresLuaTrait;

	private const string MODULE = <<<'LUA'
		local p = {}

		function p.fetch( frame )
			return mw.ext.Apiunto.fetch( 'testsource', frame.args[1] )
		end

		return p
		LUA;

	#[\Override]
	public function addDBDataOnce(): void {
		$this->editPage( 'Module:ApiuntoLog', self::MODULE );
	}

	#[\Override]
	protected function setUp(): void {
		parent::setUp();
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
	public function testFailedFetchLogsNameInvokedModule( bool $useParsoid ): void {
		$this->overrideConfigValues( [
			'ApiuntoSources' => [ 'testsource' => [ 'baseUrl' => 'https://api.example.test/' ] ],
			'ApiuntoMaxResponseSize' => 4,
		] );
		$this->installMockHttp( $this->makeFakeHttpRequest( 'longer than the limit' ) );
		$logger = new TestLogger( true, null, true );
		$this->setService( 'Apiunto.Logger', $logger );

		$this->parse( '{{#invoke:ApiuntoLog|fetch|v1/ships}}', $useParsoid );

		$records = $logger->getBuffer();
		$this->assertNotEmpty( $records );
		foreach ( $records as [ , $message, $context ] ) {
			$this->assertSame( 'Module:ApiuntoLog', $context['module'] ?? null, $message );
		}
		$warnings = array_filter( $records, static fn ( array $record ) => $record[0] === LogLevel::WARNING );
		$this->assertSame(
			[ '[{module}] Response from {url} exceeds the maximum size of {limit} bytes' ],
			array_column( $warnings, 1 )
		);
	}

	private function parse( string $wikitext, bool $useParsoid ): void {
		$title = Title::makeTitle( NS_MAIN, 'ApiuntoFetchLogging' );
		$options = ParserOptions::newFromAnon();
		if ( $useParsoid ) {
			$options->setUseParsoid();
			$this->getServiceContainer()->getParsoidParserFactory()->create()
				->parse( $wikitext, $title, $options );
			return;
		}

		$this->getServiceContainer()->getParserFactory()->create()->parse( $wikitext, $title, $options );
	}

	private static function clearRequestCache(): void {
		TestingAccessWrapper::newFromClass( ApiuntoLuaLibrary::class )->requestCache = [];
	}
}
