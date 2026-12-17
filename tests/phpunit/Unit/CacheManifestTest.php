<?php
/**
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 2 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License along
 * with this program; if not, write to the Free Software Foundation, Inc.,
 * 51 Franklin Street, Fifth Floor, Boston, MA 02110-1301 USA.
 *
 * @file
 */

declare( strict_types=1 );

namespace MediaWiki\Extension\Apiunto\Tests\Unit;

use MediaWiki\Extension\Apiunto\CacheManifest;
use MediaWiki\Parser\ParserOutput;
use MediaWikiUnitTestCase;

/**
 * @group Apiunto
 * @covers \MediaWiki\Extension\Apiunto\CacheManifest
 */
class CacheManifestTest extends MediaWikiUnitTestCase {

	public function testDecodeReturnsEmptyForNonStringOrMalformed(): void {
		$this->assertSame( [], CacheManifest::decode( null ) );
		$this->assertSame( [], CacheManifest::decode( '' ) );
		$this->assertSame( [], CacheManifest::decode( 123 ) );
		$this->assertSame( [], CacheManifest::decode( 'not json' ) );
		$this->assertSame( [], CacheManifest::decode( '"a string"' ) );
	}

	public function testEncodeDecodeRoundTrip(): void {
		$entries = [ [ 'source' => 's', 'key' => 'k', 'url' => 'u', 'count' => 2 ] ];
		$this->assertSame( $entries, CacheManifest::decode( CacheManifest::encode( $entries ) ) );
	}

	public function testRecordCountsRepeatedFetchesInOneParserOutput(): void {
		// The legacy parser parses the whole page into one ParserOutput.
		$output = new ParserOutput();
		CacheManifest::record( $output, 'src', 'key1', 'http://one' );
		CacheManifest::record( $output, 'src', 'key2', 'http://two' );
		CacheManifest::record( $output, 'src', 'key1', 'http://one' );

		$this->assertSame(
			[
				[ 'source' => 'src', 'key' => 'key1', 'url' => 'http://one', 'count' => 2 ],
				[ 'source' => 'src', 'key' => 'key2', 'url' => 'http://two', 'count' => 1 ],
			],
			CacheManifest::fromParserOutput( $output )
		);
	}

	public function testRecordedEntriesSurviveMergingEachInvokesParserOutput(): void {
		// Parsoid parses each #invoke into a fresh ParserOutput and merges it into the page's
		// with collectMetadata(), which keeps only the last value of a page property.
		$page = new ParserOutput();
		foreach ( [ [ 'key1', 'http://one' ], [ 'key2', 'http://two' ], [ 'key1', 'http://one' ] ] as [ $key, $url ] ) {
			$invoke = new ParserOutput();
			CacheManifest::record( $invoke, 'src', $key, $url );
			$invoke->collectMetadata( $page );
		}

		$this->assertSame(
			[
				[ 'source' => 'src', 'key' => 'key1', 'url' => 'http://one', 'count' => 2 ],
				[ 'source' => 'src', 'key' => 'key2', 'url' => 'http://two', 'count' => 1 ],
			],
			CacheManifest::fromParserOutput( $page )
		);
	}

	public function testFromParserOutputKeepsTheFirstSourceOfASharedKey(): void {
		$output = new ParserOutput();
		CacheManifest::record( $output, 'first', 'key1', 'http://one' );
		CacheManifest::record( $output, 'second', 'key1', 'http://one' );

		$this->assertSame(
			[ [ 'source' => 'first', 'key' => 'key1', 'url' => 'http://one', 'count' => 2 ] ],
			CacheManifest::fromParserOutput( $output )
		);
	}

	public function testRecordKeepsTheKeyOfAUrlWithInvalidUtf8(): void {
		$output = new ParserOutput();
		CacheManifest::record( $output, 'src', 'key1', "http://one/\xff" );

		$entries = CacheManifest::fromParserOutput( $output );
		$this->assertSame( [ 'key1' ], array_column( $entries, 'key' ) );
	}

	public function testFromParserOutputIsEmptyWhenNothingWasRecorded(): void {
		$this->assertSame( [], CacheManifest::fromParserOutput( new ParserOutput() ) );
	}
}
