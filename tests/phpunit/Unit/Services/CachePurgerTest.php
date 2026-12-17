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

	/**
	 * The fetch path stores responses through WANObjectCache, which keeps the value under a
	 * sister key rather than the bare key. Purging must therefore go through the same
	 * WANObjectCache instance; deleting the bare key from a raw BagOStuff is a silent no-op
	 * and leaves the response cached.
	 */
	public function testPurgeByPageIdEvictsWanCachedValue(): void {
		$wanCache = new WANObjectCache( [ 'cache' => new HashBagOStuff() ] );
		$key = $wanCache->makeKey( 'ext', 'apiuntocache', 'https://example.test/v1/golem' );
		$wanCache->set( $key, 'cached-response', 3600 );
		$this->assertSame( 'cached-response', $wanCache->get( $key ), 'precondition: value is cached' );

		$dbProvider = $this->createMock( IConnectionProvider::class );
		// The apiuntocache page property is parser-owned metadata; purging must not write to it,
		// so the primary database must never be requested.
		$dbProvider->expects( $this->never() )->method( 'getPrimaryDatabase' );

		$propertyValue = json_encode( [
			[ 'source' => 'test', 'key' => $key, 'count' => 1 ],
		] );

		$purger = new CachePurger( $dbProvider, $wanCache, $this->createMock( TitleFactory::class ) );
		$purger->purgeByPageId( 123, $propertyValue );

		$this->assertFalse( $wanCache->get( $key ), 'value must be gone after purge' );
	}

	/**
	 * The ArticlePurge hook calls purgeByPageId() without a property value, so the keys must be
	 * read from page_props on the replica before purging.
	 */
	public function testPurgeByPageIdReadsPagePropsWhenPropertyValueOmitted(): void {
		$wanCache = new WANObjectCache( [ 'cache' => new HashBagOStuff() ] );
		$key = $wanCache->makeKey( 'ext', 'apiuntocache', 'https://example.test/v1/golem' );
		$wanCache->set( $key, 'cached-response', 3600 );
		$this->assertSame( 'cached-response', $wanCache->get( $key ), 'precondition: value is cached' );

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
		// Purging must not delete the page property, so the primary database is never used.
		$dbProvider->expects( $this->never() )->method( 'getPrimaryDatabase' );

		$purger = new CachePurger( $dbProvider, $wanCache, $this->createMock( TitleFactory::class ) );
		$purger->purgeByPageId( 123 );

		$this->assertFalse( $wanCache->get( $key ), 'value must be gone after purge via page_props lookup' );
	}

	/**
	 * A property value that is not valid JSON (or does not decode to an array) must be ignored
	 * without error and without purging anything.
	 */
	public function testPurgeByPageIdIgnoresMalformedPropertyValue(): void {
		$wanCache = new WANObjectCache( [ 'cache' => new HashBagOStuff() ] );
		$key = $wanCache->makeKey( 'ext', 'apiuntocache', 'https://example.test/v1/golem' );
		$wanCache->set( $key, 'cached-response', 3600 );

		$dbProvider = $this->createMock( IConnectionProvider::class );
		$dbProvider->expects( $this->never() )->method( 'getPrimaryDatabase' );

		$purger = new CachePurger( $dbProvider, $wanCache, $this->createMock( TitleFactory::class ) );
		$purger->purgeByPageId( 123, 'not valid json' );

		$this->assertSame( 'cached-response', $wanCache->get( $key ), 'nothing should be purged' );
	}

	/**
	 * Entries without a 'key' are skipped; valid sibling entries are still purged.
	 */
	public function testPurgeByPageIdSkipsEntriesMissingAKey(): void {
		$wanCache = new WANObjectCache( [ 'cache' => new HashBagOStuff() ] );
		$key = $wanCache->makeKey( 'ext', 'apiuntocache', 'https://example.test/v1/golem' );
		$wanCache->set( $key, 'cached-response', 3600 );

		$dbProvider = $this->createMock( IConnectionProvider::class );
		$dbProvider->expects( $this->never() )->method( 'getPrimaryDatabase' );

		$propertyValue = json_encode( [
			[ 'source' => 'broken' ],
			[ 'source' => 'test', 'key' => $key, 'count' => 1 ],
		] );

		$purger = new CachePurger( $dbProvider, $wanCache, $this->createMock( TitleFactory::class ) );
		$purger->purgeByPageId( 123, $propertyValue );

		$this->assertFalse( $wanCache->get( $key ), 'the valid entry must still be purged' );
	}
}
