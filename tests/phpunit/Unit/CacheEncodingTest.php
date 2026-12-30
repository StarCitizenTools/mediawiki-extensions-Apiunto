<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\Apiunto\Tests\Unit;

use MediaWiki\Extension\Apiunto\CacheEncoding;
use MediaWikiUnitTestCase;

/**
 * @group Apiunto
 * @covers \MediaWiki\Extension\Apiunto\CacheEncoding
 */
class CacheEncodingTest extends MediaWikiUnitTestCase {

	/**
	 * @dataProvider provideResponses
	 */
	public function testRoundTrip( string $response, bool $compressed ): void {
		$stored = CacheEncoding::encode( $response );

		$this->assertSame( $compressed, strlen( $stored ) < strlen( $response ) );
		$this->assertSame( $response, CacheEncoding::decode( $stored ) );
	}

	public static function provideResponses(): iterable {
		yield 'empty' => [ '', false ];
		yield 'just too small' => [ str_repeat( 'a', 1023 ), false ];
		yield 'just large enough' => [ str_repeat( 'a', 1024 ), true ];
		yield 'multibyte' => [ str_repeat( "Xi'an › Th.us'ūng ", 200 ), true ];
		yield 'looks encoded' => [ 'gz:not really', false ];
		yield 'gzip file' => [ gzencode( 'a file' ), false ];
	}
}
