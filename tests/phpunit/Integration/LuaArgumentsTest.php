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

namespace MediaWiki\Extension\Apiunto\Tests\Integration;

use MediaWiki\Extension\Apiunto\LuaArguments;
use MediaWiki\Extension\Scribunto\Engines\LuaCommon\LuaError;
use MediaWikiIntegrationTestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * @group Apiunto
 * @covers \MediaWiki\Extension\Apiunto\LuaArguments
 */
class LuaArgumentsTest extends MediaWikiIntegrationTestCase {

	public function testParsesValidArgs(): void {
		$result = LuaArguments::parse( [ 'ships', 'Aurora', [ 'a' => '1', 'b' => '2' ] ], new NullLogger() );
		$this->assertSame( 'ships', $result['source'] );
		$this->assertSame( 'Aurora', $result['identifier'] );
		$this->assertSame( [ 'a' => '1', 'b' => '2' ], $result['query'] );
	}

	public function testEmptyOrMissingSourceThrows(): void {
		$this->expectException( LuaError::class );
		LuaArguments::parse( [ '', 'Aurora' ], new NullLogger() );
	}

	public function testMissingSourceThrows(): void {
		$this->expectException( LuaError::class );
		LuaArguments::parse( [], new NullLogger() );
	}

	public function testNonStringSourceThrows(): void {
		$this->expectException( LuaError::class );
		LuaArguments::parse( [ 123, 'Aurora' ], new NullLogger() );
	}

	public function testMissingIdentifierThrows(): void {
		$this->expectException( LuaError::class );
		LuaArguments::parse( [ 'ships' ], new NullLogger() );
	}

	public function testNonStringIdentifierThrows(): void {
		$this->expectException( LuaError::class );
		LuaArguments::parse( [ 'ships', [] ], new NullLogger() );
	}

	public function testNonArrayOptionsYieldsEmptyQuery(): void {
		$logger = $this->createMock( LoggerInterface::class );
		$logger->expects( $this->once() )->method( 'warning' )->with(
			$this->stringStartsWith( '[{module}] ' ),
			$this->callback( static fn ( array $context ) => $context['module'] === 'Module:Ships' )
		);
		$result = LuaArguments::parse( [ 'ships', 'Aurora', 'not-an-array' ], $logger, 'Module:Ships' );
		$this->assertSame( [], $result['query'] );
	}

	public function testQueryNormalization(): void {
		$result = LuaArguments::parse( [ 'ships', 'Aurora', [
			'list' => [ 'a', 'b', 3 ],
			'num' => 5,
			'empty' => '',
			7 => 'x',
		] ], new NullLogger() );
		$this->assertSame(
			[ 'list' => 'a,b,3', 'num' => '5', '7' => 'x' ],
			$result['query'],
			'arrays comma-joined + stringified, empties dropped, keys stringified'
		);
	}
}
