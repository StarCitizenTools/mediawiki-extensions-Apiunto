<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\Apiunto\Tests;

use Wikimedia\ObjectCache\WANObjectCache;

trait PurgeAssertionsTrait {

	/** Caches a response under each key, a moment before now. */
	private function seedResponses( WANObjectCache $cache, array $keys ): void {
		$mockTime = microtime( true );
		$cache->setMockTime( $mockTime );
		foreach ( $keys as $key ) {
			// Reading a check key that doesn't exist creates it, which counts as a purge.
			$cache->getCheckKeyTime( $key );
			$cache->set( $key, 'cached-response', 3600 );
		}
		// Check keys hold whole seconds, so a purge must come at least one later to count.
		$mockTime += 1;
	}

	/** A purged response is kept, because it is the fallback if the source is down. */
	private function assertPurgedButKept( WANObjectCache $cache, string $key ): void {
		$this->assertSame( 'cached-response', $cache->get( $key, $curTTL, [ $key ] ), "$key is kept" );
		$this->assertLessThan( 0, $curTTL, "$key is purged" );
	}

	private function assertNotPurged( WANObjectCache $cache, string $key ): void {
		$this->assertSame( 'cached-response', $cache->get( $key, $curTTL, [ $key ] ), "$key is kept" );
		$this->assertGreaterThan( 0, $curTTL, "$key is not purged" );
	}
}
