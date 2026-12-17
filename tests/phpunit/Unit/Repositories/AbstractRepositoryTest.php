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

	/** The module that makes the call in the tests of log messages. */
	private const string MODULE = 'Module:Ships';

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
	 * ApiuntoLuaLibrary refuses such a source before it builds a repository. This is
	 * the repository's own check, so a URL that gets past that is still not requested.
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
	 * A repository with caching on, backed by a real cache on a mock clock so a test
	 * can move past a response's cacheDuration.
	 *
	 * @param HttpRequestFactory $factory
	 * @param float &$mockTime Set to the clock's starting time; advance it to move the clock.
	 * @param LoggerInterface|null $logger
	 * @param int $maxResponseSize
	 * @param array $options Added to the request options, such as ApiuntoLuaLibrary::MODULE.
	 */
	private function newStaleRepo(
		HttpRequestFactory $factory,
		float &$mockTime,
		?LoggerInterface $logger = null,
		int $maxResponseSize = 0,
		array $options = []
	): RawRepository {
		$mockTime = microtime( true );
		$cache = $this->newRealCache();
		$cache->setMockTime( $mockTime );

		return $this->newRepo(
			[ 'baseUrl' => 'https://api.example', 'cacheDuration' => self::STALE_TEST_TTL ],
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

	/**
	 * A request that streams its body to the callback given to setCallback(), one
	 * chunk at a time, the way GuzzleHttpRequest's sink does. Without a callback the
	 * body is read from getContent(); with one, getContent() is empty, as it is for
	 * a real request whose body went to a callback.
	 *
	 * @param array $response [ 'code' => int, 'location' => string, 'chunks' => string[] ]
	 * @param string $transport What the transport does with a chunk the callback handles
	 *   short: 'curl' stops and reports a failure; 'stream' stops but reports success, as
	 *   Guzzle's StreamHandler does; 'ignore' reads on to the end and reports success.
	 * @param int &$chunksSent Incremented for each chunk handed to the callback.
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
	 * A factory that answers successive create() calls with streaming requests (see
	 * newStreamingRequest()), recording the URL of each.
	 *
	 * @param array[] $responses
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
	 * An oversized body must stop downloading, not be downloaded in full and then
	 * thrown away, and must fail the fetch whether or not the transport reports the
	 * abort.
	 *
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

	/**
	 * Each hop is its own request, so the limit applies to each body, not to the sum
	 * of a redirect page and the payload it leads to.
	 */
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

	/**
	 * A failed fetch is never cached, so each render retries the upstream rather
	 * than caching the error.
	 */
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

	/**
	 * An oversized refresh takes the same fallback as any other failure: the expired
	 * response is served, and not written back, so the next request retries.
	 */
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

	/**
	 * The default of 0 leaves the request exactly as before: core's own read
	 * callback buffers the body.
	 */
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
	 * Asserts that every record names $module, in its context for structured logging
	 * and in its message for MediaWiki's default logger, which writes only the message.
	 *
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

	/**
	 * Every message a failed fetch logs, warnings and debug alike, names the module that
	 * made the call, so an admin can find the module behind the failure.
	 */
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

	/**
	 * A repository built without a module, as in a test or a maintenance script, logs
	 * a placeholder for it rather than failing.
	 */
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

	/**
	 * The module is for log messages only. Were it part of the cache key, modules that
	 * fetch the same URL would each cache their own copy of the response.
	 */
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
