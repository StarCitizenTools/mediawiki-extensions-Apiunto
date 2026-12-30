<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\Apiunto\Tests\Unit\Repositories;

use MediaWiki\Config\HashConfig;
use MediaWiki\Extension\Apiunto\ApiuntoLuaLibrary;
use MediaWiki\Extension\Apiunto\Repositories\AbstractRepository;
use MediaWiki\Extension\Apiunto\Repositories\RawRepository;
use MediaWiki\Extension\Apiunto\Services\DomainAllowlist;
use MediaWiki\Http\HttpRequestFactory;
use MediaWiki\Http\MWHttpRequest;
use MediaWiki\Utils\UrlUtils;
use MediaWikiUnitTestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Psr\Log\NullLogger;
use TestLogger;
use Wikimedia\ObjectCache\HashBagOStuff;
use Wikimedia\ObjectCache\WANObjectCache;
use Wikimedia\Timestamp\ConvertibleTimestamp;

/**
 * @group Apiunto
 * @group Repositories
 * @covers \MediaWiki\Extension\Apiunto\Repositories\AbstractRepository
 */
class AbstractRepositoryTest extends MediaWikiUnitTestCase {

	private const STALE_TEST_TTL = 10;

	/** What core's HttpRequestFactory::getUserAgent() returns by default on 1.47. */
	private const string CORE_USER_AGENT = 'MediaWiki/1.47.0 (https://wiki.example)';

	private const string MODULE = 'Module:Ships';

	private function newCache(): WANObjectCache {
		$cache = $this->createMock( WANObjectCache::class );
		$cache->method( 'makeKey' )->willReturnCallback(
			static fn ( ...$args ) => implode( ':', $args )
		);
		return $cache;
	}

	private function newRealCache(): WANObjectCache {
		return new WANObjectCache( [ 'cache' => new HashBagOStuff() ] );
	}

	private function newRequestFactory( bool $ok, string $content ): HttpRequestFactory {
		$status = $this->createMock( \StatusValue::class );
		$status->method( 'isOK' )->willReturn( $ok );

		$req = $this->createMock( MWHttpRequest::class );
		$req->method( 'execute' )->willReturn( $status );
		$req->method( 'getContent' )->willReturn( $content );

		$factory = $this->createMock( HttpRequestFactory::class );
		$factory->method( 'create' )->willReturn( $req );
		$factory->method( 'getUserAgent' )->willReturn( self::CORE_USER_AGENT );
		return $factory;
	}

	/**
	 * @param array[] $responses Each: [ 'code' => int, 'location' => string, 'content' => string ]
	 * @param string[] &$urls Receives each hop's URL.
	 * @param array[] &$headers Receives each hop's headers.
	 */
	private function newHopRequestFactory(
		array $responses,
		array &$urls,
		array &$headers,
		string $userAgent = self::CORE_USER_AGENT
	): HttpRequestFactory {
		$reqs = [];
		foreach ( $responses as $i => $response ) {
			$code = $response['code'];
			$status = $this->createMock( \StatusValue::class );
			$status->method( 'isOK' )->willReturn( $code < 400 );

			$req = $this->createMock( MWHttpRequest::class );
			$req->method( 'execute' )->willReturn( $status );
			$req->method( 'getStatus' )->willReturn( $code );
			$req->method( 'getFinalUrl' )->willReturn( $response['location'] ?? '' );
			$req->method( 'getContent' )->willReturn( $response['content'] ?? '' );
			$req->method( 'setHeader' )->willReturnCallback(
				static function ( $name, $value ) use ( &$headers, $i ) {
					$headers[$i][$name] = $value;
				}
			);
			$reqs[] = $req;
		}

		$hop = 0;
		$factory = $this->createMock( HttpRequestFactory::class );
		$factory->method( 'create' )->willReturnCallback(
			static function ( string $url, array $options = [], string $caller = '' ) use ( &$urls, &$hop, $reqs ) {
				$urls[] = $url;
				return $reqs[$hop++];
			}
		);
		$factory->method( 'getUserAgent' )->willReturn( $userAgent );
		return $factory;
	}

	private function newRepo(
		array $sourceConfig,
		array $options,
		?HttpRequestFactory $factory = null,
		?WANObjectCache $cache = null,
		bool $cacheEnabled = false,
		?LoggerInterface $logger = null,
		int $maxResponseSize = 0,
		?DomainAllowlist $domainAllowlist = null
	): RawRepository {
		return new RawRepository(
			$factory ?? $this->createMock( HttpRequestFactory::class ),
			new HashConfig( [
				'ApiuntoEnableCache' => $cacheEnabled,
				'ApiuntoMaxResponseSize' => $maxResponseSize,
			] ),
			$cache ?? $this->newCache(),
			$logger ?? new NullLogger(),
			$domainAllowlist ?? new DomainAllowlist( new UrlUtils(), [] ),
			'3.0.1',
			'ships',
			$sourceConfig,
			$options
		);
	}

	public function testPropKeyConstant(): void {
		$this->assertSame( 'apiuntocache', AbstractRepository::PROP_KEY );
	}

	public function testRequestUrlTrimsSlashesAndSortsQuery(): void {
		$repo = $this->newRepo(
			[ 'baseUrl' => 'https://api.example/' ],
			[
				ApiuntoLuaLibrary::IDENTIFIER => '/Aurora',
				ApiuntoLuaLibrary::QUERY_PARAMS => [ 'b' => '2', 'a' => '1' ],
			]
		);

		$this->assertSame( 'https://api.example/Aurora?a=1&b=2', $repo->getRequestUrl() );
	}

	public function testMakeCacheKeyIsStableAndHashesUrl(): void {
		$repo = $this->newRepo(
			[ 'baseUrl' => 'https://api.example' ],
			[
				ApiuntoLuaLibrary::IDENTIFIER => 'Aurora',
				ApiuntoLuaLibrary::QUERY_PARAMS => [],
			]
		);

		$expected = 'ext:apiuntocache:' . sha1( 'https://api.example/Aurora' );
		$this->assertSame( $expected, $repo->makeCacheKey() );
		$this->assertSame( $repo->makeCacheKey(), $repo->makeCacheKey(), 'memoized' );
	}

	/**
	 * Caching stays on so a failed fetch returns the error string, not the empty string it
	 * returns with caching off.
	 */
	private function newRedirectRepo(
		array $sourceConfig,
		array $responses,
		array &$urls,
		array &$headers
	): RawRepository {
		return $this->newRepo(
			$sourceConfig,
			[
				ApiuntoLuaLibrary::IDENTIFIER => 'search/Aurora',
				ApiuntoLuaLibrary::QUERY_PARAMS => [],
			],
			$this->newHopRequestFactory( $responses, $urls, $headers ),
			$this->newRealCache(),
			true
		);
	}

	public function testDoesNotFollowRedirectByDefault(): void {
		$urls = [];
		$headers = [];
		$repo = $this->newRedirectRepo(
			[ 'baseUrl' => 'https://api.example' ],
			[ [ 'code' => 302, 'location' => 'https://api.example/ships/aurora', 'content' => '<html>go</html>' ] ],
			$urls,
			$headers
		);

		$this->assertSame( 'Could not retrieve API Data', $repo->getRaw() );
		$this->assertCount( 1, $urls, 'the redirect must not be followed' );
	}

	public function testFollowsRedirectAndReturnsOnlyFinalBody(): void {
		$urls = [];
		$headers = [];
		$repo = $this->newRedirectRepo(
			[ 'baseUrl' => 'https://api.example', 'followRedirects' => true ],
			[
				[ 'code' => 302, 'location' => 'https://api.example/ships/aurora', 'content' => '<html>go</html>' ],
				[ 'code' => 200, 'content' => '{"data":{"name":"Aurora"}}' ],
			],
			$urls,
			$headers
		);

		$this->assertSame( '{"data":{"name":"Aurora"}}', $repo->getRaw() );
		$this->assertSame(
			[ 'https://api.example/search/Aurora', 'https://api.example/ships/aurora' ],
			$urls
		);
	}

	public function testGivesUpAfterMaxRedirects(): void {
		$urls = [];
		$headers = [];
		$hop = static fn ( int $n ) => [
			'code' => 302,
			'location' => 'https://api.example/hop' . $n,
			'content' => '',
		];
		$repo = $this->newRedirectRepo(
			[ 'baseUrl' => 'https://api.example', 'followRedirects' => true ],
			[ $hop( 1 ), $hop( 2 ), $hop( 3 ), $hop( 4 ), $hop( 5 ) ],
			$urls,
			$headers
		);

		$this->assertSame( 'Could not retrieve API Data', $repo->getRaw() );
		$this->assertCount( 4, $urls, 'the original request plus MAX_REDIRECTS hops' );
	}

	/**
	 * @dataProvider provideCrossOriginRedirects
	 */
	public function testDoesNotFollowCrossOriginRedirect( string $location ): void {
		$urls = [];
		$headers = [];
		$repo = $this->newRedirectRepo(
			[ 'baseUrl' => 'https://api.example', 'followRedirects' => true, 'token' => 'secret' ],
			[
				[ 'code' => 302, 'location' => $location, 'content' => '' ],
				[ 'code' => 200, 'content' => '{"internal":true}' ],
			],
			$urls,
			$headers
		);

		$this->assertSame( 'Could not retrieve API Data', $repo->getRaw() );
		$this->assertSame(
			[ 'https://api.example/search/Aurora' ],
			$urls,
			'nothing outside the configured origin is ever requested'
		);
	}

	public static function provideCrossOriginRedirects(): array {
		return [
			'other host' => [ 'http://169.254.169.254/latest/meta-data/' ],
			'same host, scheme downgraded' => [ 'http://api.example/ships/aurora' ],
			'same host, other port' => [ 'https://api.example:8443/ships/aurora' ],
			'no location' => [ '' ],
		];
	}

	/**
	 * An explicit default port or a differently-cased host is still the same origin.
	 *
	 * @dataProvider provideSameOriginRedirects
	 */
	public function testFollowsRedirectWithinOrigin( string $baseUrl, string $location ): void {
		$urls = [];
		$headers = [];
		$repo = $this->newRedirectRepo(
			[ 'baseUrl' => $baseUrl, 'followRedirects' => true ],
			[
				[ 'code' => 302, 'location' => $location, 'content' => '' ],
				[ 'code' => 200, 'content' => '{"ok":true}' ],
			],
			$urls,
			$headers
		);

		$this->assertSame( '{"ok":true}', $repo->getRaw() );
		$this->assertCount( 2, $urls );
	}

	public static function provideSameOriginRedirects(): array {
		return [
			'explicit default port in baseUrl' => [ 'https://api.example:443', 'https://api.example/ships/aurora' ],
			'explicit default port in redirect' => [ 'https://api.example', 'https://api.example:443/ships/aurora' ],
			'host case differs' => [ 'https://api.example', 'https://API.EXAMPLE/ships/aurora' ],
		];
	}

	public function testKeepsTokenOnSameHostRedirect(): void {
		$urls = [];
		$headers = [];
		$repo = $this->newRedirectRepo(
			[ 'baseUrl' => 'https://api.example', 'followRedirects' => true, 'token' => 'secret' ],
			[
				[ 'code' => 302, 'location' => 'https://api.example/ships/aurora', 'content' => '' ],
				[ 'code' => 200, 'content' => '{}' ],
			],
			$urls,
			$headers
		);

		$repo->getRaw();

		$this->assertSame( 'Bearer secret', $headers[1]['Authorization'] ?? null );
	}

	public function testSendsTokenAsIsInTokenHeader(): void {
		$urls = [];
		$headers = [];
		$repo = $this->newRedirectRepo(
			[ 'baseUrl' => 'https://api.example', 'token' => 'secret', 'tokenHeader' => 'X-Api-Key' ],
			[ [ 'code' => 200, 'content' => '{}' ] ],
			$urls,
			$headers
		);

		$repo->getRaw();

		$this->assertSame( 'secret', $headers[0]['X-Api-Key'] ?? null );
		$this->assertArrayNotHasKey( 'Authorization', $headers[0] );
	}

	/**
	 * @dataProvider provideUserAgents
	 */
	public function testSendsCoreUserAgentWithApiuntoToken(
		string $coreUserAgent,
		string $version,
		string $expected
	): void {
		$urls = [];
		$headers = [];
		$repo = new RawRepository(
			$this->newHopRequestFactory( [ [ 'code' => 200, 'content' => '{}' ] ], $urls, $headers, $coreUserAgent ),
			new HashConfig( [ 'ApiuntoEnableCache' => false, 'ApiuntoMaxResponseSize' => 0 ] ),
			$this->newCache(),
			new NullLogger(),
			new DomainAllowlist( new UrlUtils(), [] ),
			$version,
			'ships',
			[ 'baseUrl' => 'https://api.example' ],
			[
				ApiuntoLuaLibrary::IDENTIFIER => 'Aurora',
				ApiuntoLuaLibrary::QUERY_PARAMS => [],
			]
		);

		$repo->getRaw();

		$this->assertSame( $expected, $headers[0]['User-Agent'] ?? null );
	}

	public static function provideUserAgents(): array {
		return [
			'contact left at its default, the server' => [
				self::CORE_USER_AGENT,
				'3.0.1',
				'MediaWiki/1.47.0 (https://wiki.example) Apiunto/3.0.1',
			],
			'custom contact' => [
				'MediaWiki/1.47.0 (https://farm.example/contact; noc@farm.example)',
				'3.0.1',
				'MediaWiki/1.47.0 (https://farm.example/contact; noc@farm.example) Apiunto/3.0.1',
			],
			'no version leaves out the token' => [
				self::CORE_USER_AGENT,
				'',
				self::CORE_USER_AGENT,
			],
		];
	}

	/**
	 * Defence in depth: ApiuntoLuaLibrary normally refuses such a source first.
	 */
	public function testDoesNotRequestHostOutsideAllowedDomains(): void {
		$factory = $this->createMock( HttpRequestFactory::class );
		$factory->expects( $this->never() )->method( 'create' );

		$repo = $this->newRepo(
			[ 'baseUrl' => 'https://internal.example' ],
			[
				ApiuntoLuaLibrary::IDENTIFIER => 'Aurora',
				ApiuntoLuaLibrary::QUERY_PARAMS => [],
			],
			$factory,
			$this->newRealCache(),
			true,
			null,
			0,
			new DomainAllowlist( new UrlUtils(), [ 'api.example' ] )
		);

		$this->assertSame( 'Could not retrieve API Data', $repo->getRaw() );
	}

	/**
	 * @param HttpRequestFactory $factory
	 * @param float &$mockTime Set to the clock's start; advance it to move the clock.
	 */
	private function newStaleRepo(
		HttpRequestFactory $factory,
		float &$mockTime,
		?LoggerInterface $logger = null,
		int $maxResponseSize = 0,
		array $options = [],
		array $sourceConfig = [],
		?WANObjectCache &$cache = null
	): RawRepository {
		$mockTime = microtime( true );
		$cache = $this->newRealCache();
		$cache->setMockTime( $mockTime );
		ConvertibleTimestamp::setFakeTime( static function () use ( &$mockTime ) {
			return (int)$mockTime;
		} );

		return $this->newRepo(
			$sourceConfig + [ 'baseUrl' => 'https://api.example', 'cacheDuration' => self::STALE_TEST_TTL ],
			$options + [
				ApiuntoLuaLibrary::IDENTIFIER => 'Aurora',
				ApiuntoLuaLibrary::QUERY_PARAMS => [],
			],
			$factory,
			$cache,
			true,
			$logger,
			$maxResponseSize
		);
	}

	/**
	 * Seeds through request(), not a direct set(): the fallback relies on request() keeping
	 * a response past expiry, which a set() with its own retention would not test.
	 */
	private function seedAndExpire( RawRepository $repo, float &$mockTime ): void {
		$this->assertSame( 'stale-but-served', $repo->getRaw(), 'the seeding fetch succeeds' );
		$mockTime += self::STALE_TEST_TTL * 2;
	}

	public function testServesStaleWhenHttpFailsWithoutThrowing(): void {
		$urls = [];
		$headers = [];
		$mockTime = 0.0;
		$logger = $this->createMock( LoggerInterface::class );
		$logger->expects( $this->atLeastOnce() )->method( 'warning' );
		$repo = $this->newStaleRepo(
			$this->newHopRequestFactory(
				[ [ 'code' => 200, 'content' => 'stale-but-served' ], [ 'code' => 503 ] ],
				$urls,
				$headers
			),
			$mockTime,
			$logger
		);

		$this->seedAndExpire( $repo, $mockTime );

		$this->assertSame( 'stale-but-served', $repo->getRaw() );
		$this->assertCount( 2, $urls, 'the expired response is refetched before falling back' );
	}

	public function testStaleContentIsNotWrittenBackToCache(): void {
		$urls = [];
		$headers = [];
		$mockTime = 0.0;
		$logger = $this->createMock( LoggerInterface::class );
		$logger->expects( $this->atLeast( 2 ) )->method( 'warning' );
		$repo = $this->newStaleRepo(
			$this->newHopRequestFactory(
				[
					[ 'code' => 200, 'content' => 'stale-but-served' ],
					[ 'code' => 503 ],
					[ 'code' => 503 ],
				],
				$urls,
				$headers
			),
			$mockTime,
			$logger
		);

		$this->seedAndExpire( $repo, $mockTime );

		$results = [];
		foreach ( [ 0, 1 ] as $_ ) {
			$results[] = $repo->getRaw();
		}

		$this->assertSame( [ 'stale-but-served', 'stale-but-served' ], $results );
		// Both failed requests must reach the network. Had the stale value been
		// re-stored, the second would be a cache hit and never request anything.
		$this->assertCount( 3, $urls );
	}

	/**
	 * A thrown failure takes the same fallback as a non-OK Status.
	 */
	public function testReturnsStaleCachedValueWhenHttpFails(): void {
		$ok = $this->createMock( \StatusValue::class );
		$ok->method( 'isOK' )->willReturn( true );
		$seed = $this->createMock( MWHttpRequest::class );
		$seed->method( 'execute' )->willReturn( $ok );
		$seed->method( 'getStatus' )->willReturn( 200 );
		$seed->method( 'getContent' )->willReturn( 'stale-but-served' );

		$broken = $this->createMock( MWHttpRequest::class );
		$broken->method( 'execute' )->willThrowException( new \RuntimeException( 'network down' ) );

		$factory = $this->createMock( HttpRequestFactory::class );
		// The second create() is only reached from inside the regeneration callback, so
		// requiring it proves the expired response was refetched, not served as fresh.
		$factory->expects( $this->exactly( 2 ) )->method( 'create' )
			->willReturnOnConsecutiveCalls( $seed, $broken );
		$factory->method( 'getUserAgent' )->willReturn( self::CORE_USER_AGENT );

		// Both the catch block and the stale-serve path log a warning.
		$logger = $this->createMock( LoggerInterface::class );
		$logger->expects( $this->atLeastOnce() )->method( 'warning' );

		$mockTime = 0.0;
		$repo = $this->newStaleRepo( $factory, $mockTime, $logger );

		$this->seedAndExpire( $repo, $mockTime );

		$this->assertSame( 'stale-but-served', $repo->getRaw() );
	}

	public function testDoesNotServeStaleOnceRetentionEnds(): void {
		$urls = [];
		$headers = [];
		$mockTime = 0.0;
		$repo = $this->newStaleRepo(
			$this->newHopRequestFactory(
				[ [ 'code' => 200, 'content' => 'stale-but-served' ], [ 'code' => 503 ] ],
				$urls,
				$headers
			),
			$mockTime
		);

		$this->assertSame( 'stale-but-served', $repo->getRaw() );
		$mockTime += self::STALE_TEST_TTL + WANObjectCache::TTL_DAY + 1;

		$this->assertSame( 'Could not retrieve API Data', $repo->getRaw() );
	}

	/**
	 * @dataProvider provideStaleDurations
	 */
	public function testStaleDurationSetsHowLongTheFallbackLasts(
		int $staleDuration,
		int $age,
		string $expected
	): void {
		$urls = [];
		$headers = [];
		$mockTime = 0.0;
		$repo = $this->newStaleRepo(
			$this->newHopRequestFactory(
				[ [ 'code' => 200, 'content' => 'stale-but-served' ], [ 'code' => 404 ] ],
				$urls,
				$headers
			),
			$mockTime,
			sourceConfig: [ 'staleDuration' => $staleDuration ]
		);

		$this->assertSame( 'stale-but-served', $repo->getRaw() );
		$mockTime += self::STALE_TEST_TTL + $age;

		$this->assertSame( $expected, $repo->getRaw() );
	}

	public static function provideStaleDurations(): iterable {
		$week = WANObjectCache::TTL_WEEK;
		yield 'within a longer duration' => [ $week, $week - 1, 'stale-but-served' ];
		yield 'past a longer duration' => [ $week, $week + 1, 'Could not retrieve API Data' ];
		yield 'no fallback' => [ 0, 1, 'Could not retrieve API Data' ];
	}

	public function testPurgedResponseIsRefetched(): void {
		$urls = [];
		$headers = [];
		$mockTime = 0.0;
		$cache = null;
		$repo = $this->newStaleRepo(
			$this->newHopRequestFactory(
				[ [ 'code' => 200, 'content' => 'old' ], [ 'code' => 200, 'content' => 'new' ] ],
				$urls,
				$headers
			),
			$mockTime,
			cache: $cache
		);

		$this->assertSame( 'old', $repo->getRaw() );
		$mockTime += 1;
		$cache->touchCheckKey( $repo->makeCacheKey(), WANObjectCache::HOLDOFF_TTL_NONE );
		$mockTime += 1;

		$this->assertSame( 'new', $repo->getRaw() );
		$mockTime += 1;
		$this->assertSame( 'new', $repo->getRaw() );
		$this->assertCount( 2, $urls, 'the refetched response is cached despite the earlier purge' );
	}

	public function testPurgedResponseIsServedWhenRefetchFails(): void {
		$urls = [];
		$headers = [];
		$mockTime = 0.0;
		$cache = null;
		$repo = $this->newStaleRepo(
			$this->newHopRequestFactory(
				[
					[ 'code' => 200, 'content' => 'stale-but-served' ],
					[ 'code' => 404 ],
					[ 'code' => 404 ],
				],
				$urls,
				$headers
			),
			$mockTime,
			cache: $cache
		);

		$this->assertSame( 'stale-but-served', $repo->getRaw() );
		$mockTime += 1;
		$cache->touchCheckKey( $repo->makeCacheKey(), WANObjectCache::HOLDOFF_TTL_NONE );
		$mockTime += 1;

		$this->assertSame( 'stale-but-served', $repo->getRaw() );
		$this->assertCount( 2, $urls, 'the purge makes the source be asked first' );

		// Counted from the fetch, not the purge.
		$mockTime += self::STALE_TEST_TTL + WANObjectCache::TTL_DAY - 1;
		$this->assertSame( 'Could not retrieve API Data', $repo->getRaw() );
	}

	/**
	 * @dataProvider provideLockCases
	 */
	public function testOnlyAnUnpurgedResponseIsServedWhileAnotherRequestRefetches(
		bool $purge,
		string $expected
	): void {
		$urls = [];
		$headers = [];
		$mockTime = 0.0;
		$cache = null;
		$repo = null;
		$duringRefetch = null;
		$req = $this->newHopRequestFactory(
			[
				[ 'code' => 200, 'content' => 'old' ],
				[ 'code' => 200, 'content' => 'new' ],
				[ 'code' => 200, 'content' => 'new' ],
			],
			$urls,
			$headers
		);
		$fetches = 0;
		$factory = $this->createMock( HttpRequestFactory::class );
		$factory->method( 'getUserAgent' )->willReturn( self::CORE_USER_AGENT );
		$factory->method( 'create' )->willReturnCallback(
			static function ( ...$args ) use ( $req, &$fetches, &$repo, &$duringRefetch ) {
				// Another request for the same response arrives during the refetch.
				if ( ++$fetches === 2 ) {
					$duringRefetch = $repo->getRaw();
				}
				return $req->create( ...$args );
			}
		);
		$repo = $this->newStaleRepo( $factory, $mockTime, cache: $cache );
		$this->assertSame( 'old', $repo->getRaw() );
		if ( $purge ) {
			$mockTime += 1;
			$cache->touchCheckKey( $repo->makeCacheKey(), WANObjectCache::HOLDOFF_TTL_NONE );
			$mockTime += 5;
		} else {
			$mockTime += self::STALE_TEST_TTL + 1;
		}

		$this->assertSame( 'new', $repo->getRaw() );
		$this->assertSame( $expected, $duringRefetch );
	}

	public static function provideLockCases(): iterable {
		yield 'expired' => [ false, 'old' ];
		yield 'purged' => [ true, 'new' ];
	}

	public function testResponseWithoutExpiryStopsBeingAFallbackAfterAPurge(): void {
		$urls = [];
		$headers = [];
		$mockTime = 0.0;
		$cache = null;
		$repo = $this->newStaleRepo(
			$this->newHopRequestFactory(
				[ [ 'code' => 200, 'content' => 'kept' ], [ 'code' => 404 ], [ 'code' => 404 ] ],
				$urls,
				$headers
			),
			$mockTime,
			sourceConfig: [ 'cacheDuration' => 0, 'staleDuration' => 100 ],
			cache: $cache
		);

		$this->assertSame( 'kept', $repo->getRaw() );
		$mockTime += WANObjectCache::TTL_WEEK;
		$cache->touchCheckKey( $repo->makeCacheKey(), WANObjectCache::HOLDOFF_TTL_NONE );
		$mockTime += 90;
		$this->assertSame( 'kept', $repo->getRaw() );
		$mockTime += 20;
		$this->assertSame( 'Could not retrieve API Data', $repo->getRaw() );
	}

	public function testLargeResponseIsCachedCompressed(): void {
		$body = '{"data":"' . str_repeat( 'Aurora MR ', 1000 ) . '"}';
		$urls = [];
		$headers = [];
		$mockTime = 0.0;
		$cache = null;
		$repo = $this->newStaleRepo(
			$this->newHopRequestFactory( [ [ 'code' => 200, 'content' => $body ] ], $urls, $headers ),
			$mockTime,
			cache: $cache
		);

		$this->assertSame( $body, $repo->getRaw(), 'fetched' );
		$stored = $cache->get( $repo->makeCacheKey() );
		$this->assertLessThan( strlen( $body ) / 5, strlen( $stored ) );
		$this->assertSame( $body, $repo->getRaw(), 'read back from the cache' );
		$this->assertCount( 1, $urls );
	}

	/**
	 * Versions before compression pass no version to WANObjectCache.
	 */
	public function testNothingIsSharedWithVersionsBeforeCompression(): void {
		$urls = [];
		$headers = [];
		$mockTime = 0.0;
		$cache = null;
		$repo = $this->newStaleRepo(
			$this->newHopRequestFactory( array_fill( 0, 2, [ 'code' => 200, 'content' => 'new' ] ), $urls, $headers ),
			$mockTime,
			cache: $cache
		);
		$readAsOldVersion = static fn () => $cache->getWithSetCallback(
			$repo->makeCacheKey(), 3600, static fn () => 'plain'
		);

		$this->assertSame( 'new', $repo->getRaw() );
		$this->assertSame( 'plain', $readAsOldVersion(), 'encoded value is not read' );

		$cache->delete( $repo->makeCacheKey(), WANObjectCache::HOLDOFF_TTL_NONE );
		$mockTime += 1;
		$this->assertSame( 'plain', $readAsOldVersion() );
		$this->assertSame( 'new', $repo->getRaw(), 'plain value is not read' );
	}

	/**
	 * Version 4.1.0 creates no check key, so its responses count as purged. If they didn't, new
	 * responses would go to a variant key, which isn't read for a fallback.
	 */
	public function testResponseFetchedAfterUpgradeIsAFallback(): void {
		$urls = [];
		$headers = [];
		$mockTime = 0.0;
		$cache = null;
		$repo = $this->newStaleRepo(
			$this->newHopRequestFactory(
				[ [ 'code' => 200, 'content' => 'new' ], [ 'code' => 503 ] ], $urls, $headers
			),
			$mockTime,
			cache: $cache
		);
		$cache->set( $repo->makeCacheKey(), 'from 4.1.0', 3600 );
		$mockTime += 5;
		$this->assertSame( 'new', $repo->getRaw() );

		$mockTime += 5;
		$cache->touchCheckKey( $repo->makeCacheKey(), WANObjectCache::HOLDOFF_TTL_NONE );
		$mockTime += 1;
		$this->assertSame( 'new', $repo->getRaw() );
		$this->assertCount( 2, $urls, 'the purge makes the source be asked first' );
	}

	public function testRequestWithCacheDisabledHitsApiDirectly(): void {
		$repo = $this->newRepo(
			[ 'baseUrl' => 'https://api.example' ],
			[
				ApiuntoLuaLibrary::IDENTIFIER => 'Aurora',
				ApiuntoLuaLibrary::QUERY_PARAMS => [],
			],
			$this->newRequestFactory( true, '{"ok":true}' ),
			null,
			false
		);

		$this->assertSame( '{"ok":true}', $repo->getRaw() );
	}

	public function testRequestUsesCacheCallbackWhenEnabled(): void {
		$repo = $this->newRepo(
			[ 'baseUrl' => 'https://api.example' ],
			[
				ApiuntoLuaLibrary::IDENTIFIER => 'Aurora',
				ApiuntoLuaLibrary::QUERY_PARAMS => [],
			],
			$this->newRequestFactory( true, '{"cached":true}' ),
			$this->newRealCache(),
			true
		);

		$this->assertSame( '{"cached":true}', $repo->getRaw() );
	}

	public function testRequestReturnsErrorStringWhenCacheValueFalse(): void {
		$repo = $this->newRepo(
			[ 'baseUrl' => 'https://api.example' ],
			[
				ApiuntoLuaLibrary::IDENTIFIER => 'Aurora',
				ApiuntoLuaLibrary::QUERY_PARAMS => [],
			],
			$this->newRequestFactory( false, '' ),
			$this->newRealCache(),
			true
		);

		$this->assertSame( 'Could not retrieve API Data', $repo->getRaw() );
	}

	/**
	 * Streams the body to the setCallback() callback a chunk at a time, as
	 * GuzzleHttpRequest's sink does, so getContent() is empty when there is a callback.
	 *
	 * @param array $response [ 'code' => int, 'location' => string, 'chunks' => string[] ]
	 * @param string $transport What happens when the callback takes a chunk short: 'curl'
	 *   stops and fails, 'stream' stops but succeeds, as Guzzle's StreamHandler does, and
	 *   'ignore' reads on to the end and succeeds.
	 * @param int &$chunksSent Counts the chunks handed to the callback.
	 */
	private function newStreamingRequest( array $response, string $transport, int &$chunksSent ): MWHttpRequest {
		$code = $response['code'];
		$chunks = $response['chunks'] ?? [];
		$callback = null;
		$aborted = false;

		$status = $this->createMock( \StatusValue::class );
		$status->method( 'isOK' )->willReturnCallback(
			static function () use ( &$aborted, $code ) {
				return !$aborted && $code < 400;
			}
		);

		$req = $this->createMock( MWHttpRequest::class );
		$req->method( 'setCallback' )->willReturnCallback(
			static function ( $cb ) use ( &$callback ) {
				$callback = $cb;
			}
		);
		$req->method( 'execute' )->willReturnCallback(
			static function () use ( &$callback, &$aborted, &$chunksSent, $chunks, $transport, $status ) {
				if ( $callback === null ) {
					return $status;
				}
				foreach ( $chunks as $chunk ) {
					$chunksSent++;
					if ( $callback( null, $chunk ) < strlen( $chunk ) && $transport !== 'ignore' ) {
						$aborted = $transport === 'curl';
						break;
					}
				}
				return $status;
			}
		);
		$req->method( 'getStatus' )->willReturnCallback(
			static function () use ( &$aborted, $code ) {
				return $aborted ? 0 : $code;
			}
		);
		$req->method( 'getFinalUrl' )->willReturn( $response['location'] ?? '' );
		$req->method( 'getContent' )->willReturnCallback(
			static function () use ( &$callback, $chunks ) {
				return $callback === null ? implode( '', $chunks ) : '';
			}
		);
		return $req;
	}

	/**
	 * @param array[] $responses As for newStreamingRequest().
	 * @param string $transport
	 * @param int &$chunksSent
	 * @param string[] &$urls
	 */
	private function newStreamingRequestFactory(
		array $responses,
		string $transport,
		int &$chunksSent,
		array &$urls
	): HttpRequestFactory {
		$reqs = [];
		foreach ( $responses as $response ) {
			$reqs[] = $this->newStreamingRequest( $response, $transport, $chunksSent );
		}

		$hop = 0;
		$factory = $this->createMock( HttpRequestFactory::class );
		$factory->method( 'create' )->willReturnCallback(
			static function ( string $url ) use ( &$urls, &$hop, $reqs ) {
				$urls[] = $url;
				return $reqs[$hop++];
			}
		);
		return $factory;
	}

	private function newSizeLimitedRepo(
		int $maxResponseSize,
		HttpRequestFactory $factory,
		array $sourceConfig = [],
		?LoggerInterface $logger = null
	): RawRepository {
		return $this->newRepo(
			$sourceConfig + [ 'baseUrl' => 'https://api.example' ],
			[
				ApiuntoLuaLibrary::IDENTIFIER => 'Aurora',
				ApiuntoLuaLibrary::QUERY_PARAMS => [],
			],
			$factory,
			$this->newRealCache(),
			true,
			$logger,
			$maxResponseSize
		);
	}

	/**
	 * @dataProvider provideTransports
	 */
	public function testOversizedResponseStopsDownloadingAndFails( string $transport, int $expectedChunks ): void {
		$chunksSent = 0;
		$urls = [];
		$logger = $this->createMock( LoggerInterface::class );
		$logger->expects( $this->once() )->method( 'warning' )->with(
			$this->stringContains( 'maximum size' ),
			[ 'url' => 'https://api.example/Aurora', 'limit' => 10, 'module' => ApiuntoLuaLibrary::NO_MODULE ]
		);
		$repo = $this->newSizeLimitedRepo(
			10,
			$this->newStreamingRequestFactory(
				[ [ 'code' => 200, 'chunks' => [ '12345', '67890', 'abcde', 'fghij' ] ] ],
				$transport,
				$chunksSent,
				$urls
			),
			[],
			$logger
		);

		$this->assertSame( 'Could not retrieve API Data', $repo->getRaw() );
		$this->assertSame( $expectedChunks, $chunksSent );
	}

	public static function provideTransports(): array {
		return [
			// The callback refuses the third chunk, which takes the body past 10 bytes.
			'stops and reports a failure (curl)' => [ 'curl', 3 ],
			'stops but reports success (StreamHandler)' => [ 'stream', 3 ],
			'reads on and reports success' => [ 'ignore', 4 ],
		];
	}

	public function testResponseAtLimitIsReturned(): void {
		$chunksSent = 0;
		$urls = [];
		$repo = $this->newSizeLimitedRepo(
			10,
			$this->newStreamingRequestFactory(
				[ [ 'code' => 200, 'chunks' => [ '12345', '67890' ] ] ],
				'curl',
				$chunksSent,
				$urls
			)
		);

		$this->assertSame( '1234567890', $repo->getRaw() );
	}

	public function testLimitAppliesToEachRedirectHop(): void {
		$chunksSent = 0;
		$urls = [];
		$repo = $this->newSizeLimitedRepo(
			12,
			$this->newStreamingRequestFactory(
				[
					[ 'code' => 302, 'location' => 'https://api.example/ships/aurora', 'chunks' => [ '<a>moved</a>' ] ],
					[ 'code' => 200, 'chunks' => [ '{"name":', '"A"}' ] ],
				],
				'curl',
				$chunksSent,
				$urls
			),
			[ 'followRedirects' => true ]
		);

		$this->assertSame( '{"name":"A"}', $repo->getRaw() );
		$this->assertCount( 2, $urls );
	}

	public function testOversizedResponseIsNotCached(): void {
		$chunksSent = 0;
		$urls = [];
		$tooBig = [ 'code' => 200, 'chunks' => [ str_repeat( 'x', 11 ) ] ];
		$repo = $this->newSizeLimitedRepo(
			10,
			$this->newStreamingRequestFactory( [ $tooBig, $tooBig ], 'curl', $chunksSent, $urls )
		);

		$this->assertSame( 'Could not retrieve API Data', $repo->getRaw() );
		$this->assertSame( 'Could not retrieve API Data', $repo->getRaw() );
		$this->assertCount( 2, $urls, 'both fetches reach the network' );
	}

	public function testOversizedRefreshServesStale(): void {
		$chunksSent = 0;
		$urls = [];
		$tooBig = [ 'code' => 200, 'chunks' => [ 'stale-but-', 'served', 'and then some' ] ];
		$mockTime = 0.0;
		$repo = $this->newStaleRepo(
			$this->newStreamingRequestFactory(
				[ [ 'code' => 200, 'chunks' => [ 'stale-but-served' ] ], $tooBig, $tooBig ],
				'curl',
				$chunksSent,
				$urls
			),
			$mockTime,
			null,
			20
		);

		$this->seedAndExpire( $repo, $mockTime );

		$this->assertSame( 'stale-but-served', $repo->getRaw() );
		$this->assertSame( 'stale-but-served', $repo->getRaw() );
		$this->assertCount( 3, $urls, 'each expired read refetches before falling back' );
	}

	public function testNoLimitLeavesReadCallbackAlone(): void {
		$status = $this->createMock( \StatusValue::class );
		$status->method( 'isOK' )->willReturn( true );
		$req = $this->createMock( MWHttpRequest::class );
		$req->expects( $this->never() )->method( 'setCallback' );
		$req->method( 'execute' )->willReturn( $status );
		$req->method( 'getStatus' )->willReturn( 200 );
		$req->method( 'getContent' )->willReturn( str_repeat( 'x', 100 ) );
		$factory = $this->createMock( HttpRequestFactory::class );
		$factory->method( 'create' )->willReturn( $req );

		$this->assertSame( str_repeat( 'x', 100 ), $this->newSizeLimitedRepo( 0, $factory )->getRaw() );
	}

	/**
	 * @return string[] The messages of the warnings among the records
	 */
	private function assertLogsNameModule( TestLogger $logger, string $module ): array {
		$records = $logger->getBuffer();
		$this->assertNotEmpty( $records );

		$warnings = [];
		foreach ( $records as [ $level, $message, $context ] ) {
			$this->assertStringStartsWith( '[{module}] ', $message );
			$this->assertSame( $module, $context['module'] ?? null, $message );
			if ( $level === LogLevel::WARNING ) {
				$warnings[] = $message;
			}
		}

		return $warnings;
	}

	public function testFailedRefreshLogsNameModule(): void {
		$chunksSent = 0;
		$urls = [];
		$mockTime = 0.0;
		$logger = new TestLogger( true, null, true );
		$repo = $this->newStaleRepo(
			$this->newStreamingRequestFactory(
				[
					[ 'code' => 200, 'chunks' => [ 'stale-but-served' ] ],
					[ 'code' => 200, 'chunks' => [ 'stale-but-', 'served', 'and then some' ] ],
				],
				'curl',
				$chunksSent,
				$urls
			),
			$mockTime,
			$logger,
			20,
			[ ApiuntoLuaLibrary::MODULE => self::MODULE ]
		);
		$this->seedAndExpire( $repo, $mockTime );

		$this->assertSame( 'stale-but-served', $repo->getRaw() );

		$this->assertSame(
			[
				'[{module}] Response from {url} exceeds the maximum size of {limit} bytes',
				'[{module}] Returning stale content for key {key}',
			],
			$this->assertLogsNameModule( $logger, self::MODULE )
		);
	}

	public function testErrorRetrievingDataNamesModule(): void {
		$request = $this->createMock( MWHttpRequest::class );
		$request->method( 'execute' )->willThrowException( new \RuntimeException( 'network down' ) );
		$factory = $this->createMock( HttpRequestFactory::class );
		$factory->method( 'create' )->willReturn( $request );
		$logger = new TestLogger( true, null, true );
		$repo = $this->newRepo(
			[ 'baseUrl' => 'https://api.example' ],
			[
				ApiuntoLuaLibrary::IDENTIFIER => 'Aurora',
				ApiuntoLuaLibrary::QUERY_PARAMS => [],
				ApiuntoLuaLibrary::MODULE => self::MODULE,
			],
			$factory,
			null,
			false,
			$logger
		);

		$repo->getRaw();

		$this->assertSame(
			[ '[{module}] Error retrieving API data: {message}' ],
			$this->assertLogsNameModule( $logger, self::MODULE )
		);
	}

	public function testLogsWithoutModuleUsePlaceholder(): void {
		$logger = new TestLogger( true, null, true );
		$repo = $this->newRepo(
			[ 'baseUrl' => 'https://internal.example' ],
			[
				ApiuntoLuaLibrary::IDENTIFIER => 'Aurora',
				ApiuntoLuaLibrary::QUERY_PARAMS => [],
			],
			null,
			$this->newRealCache(),
			true,
			$logger,
			0,
			new DomainAllowlist( new UrlUtils(), [ 'api.example' ] )
		);

		$this->assertSame( 'Could not retrieve API Data', $repo->getRaw() );

		$this->assertSame(
			[ '[{module}] Refused request to {url}: host not in $wgApiuntoAllowedDomains' ],
			$this->assertLogsNameModule( $logger, ApiuntoLuaLibrary::NO_MODULE )
		);
	}

	public function testModuleIsNotPartOfRequestUrlOrCacheKey(): void {
		$options = [
			ApiuntoLuaLibrary::IDENTIFIER => 'Aurora',
			ApiuntoLuaLibrary::QUERY_PARAMS => [],
		];
		$withoutModule = $this->newRepo( [ 'baseUrl' => 'https://api.example' ], $options );
		$withModule = $this->newRepo(
			[ 'baseUrl' => 'https://api.example' ],
			$options + [ ApiuntoLuaLibrary::MODULE => self::MODULE ]
		);

		$this->assertSame( $withoutModule->getRequestUrl(), $withModule->getRequestUrl() );
		$this->assertSame( $withoutModule->makeCacheKey(), $withModule->makeCacheKey() );
	}
}
