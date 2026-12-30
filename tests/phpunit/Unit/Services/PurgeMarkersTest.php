<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\Apiunto\Tests\Unit\Services;

use MediaWiki\Extension\Apiunto\Services\PurgeMarkers;
use MediaWikiUnitTestCase;
use Wikimedia\ObjectCache\HashBagOStuff;
use Wikimedia\ObjectCache\WANObjectCache;

/**
 * @group Apiunto
 * @group Services
 * @covers \MediaWiki\Extension\Apiunto\Services\PurgeMarkers
 */
class PurgeMarkersTest extends MediaWikiUnitTestCase {

	private const string KEY = 'wiki:ext:apiuntocache:abc';

	private function newCache( float &$mockTime ): WANObjectCache {
		$mockTime = microtime( true );
		$bag = new HashBagOStuff();
		$bag->setMockTime( $mockTime );
		$cache = new WANObjectCache( [ 'cache' => $bag ] );
		$cache->setMockTime( $mockTime );
		return $cache;
	}

	public function testMarkOutlastsTheFreshResponseThenExpires(): void {
		$mockTime = 0.0;
		$cache = $this->newCache( $mockTime );
		$markers = new PurgeMarkers( $cache );
		$cache->set( self::KEY, 'response', 100, [ 'staleTTL' => 1000 ] );

		$mockTime += 50;
		$purgedAt = $mockTime;
		$markers->mark( self::KEY );

		$mockTime += 51;
		$this->assertEqualsWithDelta( $purgedAt, $markers->getPurgeTime( self::KEY ), 0.01 );
		$mockTime += 50;
		$this->assertNull( $markers->getPurgeTime( self::KEY ) );
	}

	public function testMarkForAResponseThatNeverExpires(): void {
		$mockTime = 0.0;
		$cache = $this->newCache( $mockTime );
		$markers = new PurgeMarkers( $cache );
		$cache->set( self::KEY, 'response', WANObjectCache::TTL_INDEFINITE );

		$markers->mark( self::KEY );
		$mockTime += WANObjectCache::TTL_YEAR;

		$this->assertNotNull( $markers->getPurgeTime( self::KEY ) );
	}

	public function testNothingIsStoredWithoutAFreshResponse(): void {
		$mockTime = 0.0;
		$cache = $this->newCache( $mockTime );
		$markers = new PurgeMarkers( $cache );

		$markers->mark( self::KEY );
		$this->assertNull( $markers->getPurgeTime( self::KEY ), 'nothing cached' );

		$cache->set( self::KEY, 'response', 10, [ 'staleTTL' => 1000 ] );
		$mockTime += 20;
		$markers->mark( self::KEY );
		$this->assertNull( $markers->getPurgeTime( self::KEY ), 'already expired' );
	}
}
