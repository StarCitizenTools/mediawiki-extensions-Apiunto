<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\Apiunto\Tests\Unit\Repositories;

use MediaWiki\Config\HashConfig;
use MediaWiki\Extension\Apiunto\ApiuntoLuaLibrary;
use MediaWiki\Extension\Apiunto\Repositories\AbstractRepository;
use MediaWiki\Extension\Apiunto\Repositories\RawRepository;
use MediaWiki\Http\HttpRequestFactory;
use MediaWiki\Http\MWHttpRequest;
use MediaWikiUnitTestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Wikimedia\ObjectCache\HashBagOStuff;
use Wikimedia\ObjectCache\WANObjectCache;

/**
 * @group Apiunto
 * @group Repositories
 * @covers \MediaWiki\Extension\Apiunto\Repositories\AbstractRepository
 */
class AbstractRepositoryTest extends MediaWikiUnitTestCase {

	/** cacheDuration, in seconds, of the source used by the stale-content tests. */
	private const STALE_TEST_TTL = 10;

	/** What core's HttpRequestFactory::getUserAgent() returns by default on 1.47. */
	private const string CORE_USER_AGENT = 'MediaWiki/1.47.0 (https://wiki.example)';

	private function newCache(): WANObjectCache {
		$cache = $this->createMock( WANObjectCache::class );
		$cache->method( 'makeKey' )->willReturnCallback(
			static fn ( ...$args ) => implode( ':', $args )
		);
		return $cache;
	}

	/**
	 * A real WANObjectCache backed by an in-memory store, so the final
	 * getWithSetCallback() runs the production callback for real.
	 */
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
	 * A factory that answers successive create() calls from a queue of canned
	 * responses, recording the URL and request headers of each hop.
	 *
	 * @param array[] $responses Each: [ 'code' => int, 'location' => string, 'content' => string ]
	 * @param string[] &$urls Receives the URL of each hop, in order.
	 * @param array[] &$headers Receives the headers set on each hop, in order.
	 * @param string $userAgent What the factory's getUserAgent() returns.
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
		?LoggerInterface $logger = null
	): RawRepository {
		return new RawRepository(
			$factory ?? $this->createMock( HttpRequestFactory::class ),
			new HashConfig( [ 'ApiuntoEnableCache' => $cacheEnabled ] ),
			$cache ?? $this->newCache(),
			$logger ?? new NullLogger(),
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
	 * Caching is left enabled with a real backing store so a failed fetch surfaces
	 * as the production error string rather than the cache-disabled empty string.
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

	/**
	 * The redirect page's body must not survive into the result. MediaWiki's own
	 * followRedirects option concatenates it in front of the payload, which is why
	 * the hops are issued separately.
	 */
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
	 * A redirect is followed only when it stays on the source's origin. Following
	 * anything else would let the upstream, or an open redirect on it, point the
	 * wiki at hosts the admin never configured, including internal ones, and hand
	 * the response to Lua.
	 *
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
	 * The origin check must not be stricter than URL syntax: an explicit default
	 * port and a differently-cased host name the same origin.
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

	/**
	 * Core's User-Agent is sent whole, because its comment holds
	 * $wgHTTPUserAgentContact, which names the wiki, and Apiunto adds its own product
	 * token after it.
	 *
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
			new HashConfig( [ 'ApiuntoEnableCache' => false ] ),
			$this->newCache(),
			new NullLogger(),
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
	 * A repository with caching on, backed by a real cache on a mock clock so a test
	 * can move past a response's cacheDuration.
	 *
	 * @param HttpRequestFactory $factory
	 * @param float &$mockTime Set to the clock's starting time; advance it to move the clock.
	 * @param LoggerInterface|null $logger
	 */
	private function newStaleRepo(
		HttpRequestFactory $factory,
		float &$mockTime,
		?LoggerInterface $logger = null
	): RawRepository {
		$mockTime = microtime( true );
		$cache = $this->newRealCache();
		$cache->setMockTime( $mockTime );

		return $this->newRepo(
			[ 'baseUrl' => 'https://api.example', 'cacheDuration' => self::STALE_TEST_TTL ],
			[
				ApiuntoLuaLibrary::IDENTIFIER => 'Aurora',
				ApiuntoLuaLibrary::QUERY_PARAMS => [],
			],
			$factory,
			$cache,
			true,
			$logger
		);
	}

	/**
	 * Caches a response through request() itself, then moves the clock past its
	 * cacheDuration.
	 *
	 * Seeding through request() rather than a direct set() is the point. The fallback
	 * only works if request() keeps a response stored after it expires; a set() with
	 * retention of its own would pass even when request() let every response vanish
	 * at expiry, which it did.
	 */
	private function seedAndExpire( RawRepository $repo, float &$mockTime ): void {
		$this->assertSame( 'stale-but-served', $repo->getRaw(), 'the seeding fetch succeeds' );
		$mockTime += self::STALE_TEST_TTL * 2;
	}

	/**
	 * The regression this guards. MWHttpRequest reports a 429, 5xx or timeout as a
	 * non-OK Status rather than throwing, so a fallback guarded on catch alone never
	 * ran for the very failures it exists to cover.
	 */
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

	/**
	 * Stale content must not be written back. Re-storing it under a fresh TTL would
	 * stop the upstream being retried for another full cacheDuration, so a brief
	 * outage would become a long stale window.
	 */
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

	/**
	 * Stale content stands in for a day past cacheDuration, not forever: after that
	 * the response has left the cache and a failed fetch is reported as one.
	 */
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
}
