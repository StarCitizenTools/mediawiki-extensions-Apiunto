<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\Apiunto\Tests\Unit\Services;

use MediaWiki\Extension\Apiunto\Services\CachePurger;
use MediaWiki\Title\TitleFactory;
use MediaWikiUnitTestCase;
use Wikimedia\ObjectCache\HashBagOStuff;
use Wikimedia\ObjectCache\WANObjectCache;
use Wikimedia\Rdbms\IConnectionProvider;
use Wikimedia\Rdbms\IReadableDatabase;
use Wikimedia\Rdbms\SelectQueryBuilder;

/**
 * @group Apiunto
 * @group Services
 * @covers \MediaWiki\Extension\Apiunto\Services\CachePurger
 */
class CachePurgerTest extends MediaWikiUnitTestCase {

	private function assertPurgedButKept( WANObjectCache $wanCache, string $key ): void {
		$curTTL = null;
		$value = $wanCache->get( $key, $curTTL, [ $key ] );
		$this->assertLessThan( 0, $curTTL, 'the response is purged' );
		$this->assertSame( 'cached-response', $value, 'the response is kept as a fallback' );
	}

	public function testPurgeByPageIdExpiresTheResponseAndKeepsIt(): void {
		$mockTime = microtime( true );
		$wanCache = new WANObjectCache( [ 'cache' => new HashBagOStuff() ] );
		$wanCache->setMockTime( $mockTime );
		$key = $wanCache->makeKey( 'ext', 'apiuntocache', 'https://example.test/v1/golem' );
		$wanCache->getCheckKeyTime( $key );
		$wanCache->set( $key, 'cached-response', 3600 );
		$this->assertSame( 'cached-response', $wanCache->get( $key ), 'precondition: value is cached' );
		// Check keys hold whole seconds, so a purge must come at least one later to count.
		$mockTime += 1;

		$dbProvider = $this->createMock( IConnectionProvider::class );
		// Purging must not write the page property, so the primary database is never needed.
		$dbProvider->expects( $this->never() )->method( 'getPrimaryDatabase' );

		$propertyValue = json_encode( [
			[ 'source' => 'test', 'key' => $key, 'count' => 1 ],
		] );

		$purger = new CachePurger( $dbProvider, $wanCache, $this->createMock( TitleFactory::class ) );
		$purger->purgeByPageId( 123, $propertyValue );

		$this->assertPurgedButKept( $wanCache, $key );
	}

	public function testPurgeByPageIdReadsPagePropsWhenPropertyValueOmitted(): void {
		$mockTime = microtime( true );
		$wanCache = new WANObjectCache( [ 'cache' => new HashBagOStuff() ] );
		$wanCache->setMockTime( $mockTime );
		$key = $wanCache->makeKey( 'ext', 'apiuntocache', 'https://example.test/v1/golem' );
		$wanCache->getCheckKeyTime( $key );
		$wanCache->set( $key, 'cached-response', 3600 );
		$this->assertSame( 'cached-response', $wanCache->get( $key ), 'precondition: value is cached' );
		// Check keys hold whole seconds, so a purge must come at least one later to count.
		$mockTime += 1;

		$replica = $this->createMock( IReadableDatabase::class );
		$replica->method( 'newSelectQueryBuilder' )->willReturnCallback(
			static fn () => new SelectQueryBuilder( $replica )
		);
		$replica->expects( $this->once() )
			->method( 'selectField' )
			->willReturn( json_encode( [
				[ 'source' => 'test', 'key' => $key, 'count' => 1 ],
			] ) );

		$dbProvider = $this->createMock( IConnectionProvider::class );
		$dbProvider->method( 'getReplicaDatabase' )->willReturn( $replica );
		// Purging must not write the page property, so the primary database is never needed.
		$dbProvider->expects( $this->never() )->method( 'getPrimaryDatabase' );

		$purger = new CachePurger( $dbProvider, $wanCache, $this->createMock( TitleFactory::class ) );
		$purger->purgeByPageId( 123 );

		$this->assertPurgedButKept( $wanCache, $key );
	}

	public function testPurgeByPageIdIgnoresMalformedPropertyValue(): void {
		$mockTime = microtime( true );
		$wanCache = new WANObjectCache( [ 'cache' => new HashBagOStuff() ] );
		$wanCache->setMockTime( $mockTime );
		$key = $wanCache->makeKey( 'ext', 'apiuntocache', 'https://example.test/v1/golem' );
		$wanCache->getCheckKeyTime( $key );
		$wanCache->set( $key, 'cached-response', 3600 );
		// Check keys hold whole seconds, so a purge must come at least one later to count.
		$mockTime += 1;

		$dbProvider = $this->createMock( IConnectionProvider::class );
		$dbProvider->expects( $this->never() )->method( 'getPrimaryDatabase' );

		$purger = new CachePurger( $dbProvider, $wanCache, $this->createMock( TitleFactory::class ) );
		$purger->purgeByPageId( 123, 'not valid json' );

		$curTTL = null;
		$wanCache->get( $key, $curTTL, [ $key ] );
		$this->assertGreaterThan( 0, $curTTL, 'nothing should be purged' );
	}

	public function testPurgeByPageIdSkipsEntriesMissingAKey(): void {
		$mockTime = microtime( true );
		$wanCache = new WANObjectCache( [ 'cache' => new HashBagOStuff() ] );
		$wanCache->setMockTime( $mockTime );
		$key = $wanCache->makeKey( 'ext', 'apiuntocache', 'https://example.test/v1/golem' );
		$wanCache->getCheckKeyTime( $key );
		$wanCache->set( $key, 'cached-response', 3600 );
		// Check keys hold whole seconds, so a purge must come at least one later to count.
		$mockTime += 1;

		$dbProvider = $this->createMock( IConnectionProvider::class );
		$dbProvider->expects( $this->never() )->method( 'getPrimaryDatabase' );

		$propertyValue = json_encode( [
			[ 'source' => 'broken' ],
			[ 'source' => 'test', 'key' => $key, 'count' => 1 ],
		] );

		$purger = new CachePurger( $dbProvider, $wanCache, $this->createMock( TitleFactory::class ) );
		$purger->purgeByPageId( 123, $propertyValue );

		$this->assertPurgedButKept( $wanCache, $key );
	}
}
