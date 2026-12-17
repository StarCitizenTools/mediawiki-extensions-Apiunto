<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\Apiunto;

use MediaWiki\Extension\Scribunto\Engines\LuaCommon\LuaError;
use Psr\Log\LoggerInterface;

class LuaArguments {

	/**
	 * @return array{source: string, identifier: string, query: string[]}
	 * @throws LuaError
	 */
	public static function parse(
		array $args,
		LoggerInterface $logger,
		string $module = ApiuntoLuaLibrary::NO_MODULE
	): array {
		if ( !isset( $args[0] ) || !is_string( $args[0] ) || $args[0] === '' ) {
			throw new LuaError( 'Apiunto: Call to getRaw() requires a non-empty string source as the first argument.' );
		}
		$source = $args[0];

		if ( !isset( $args[1] ) || !is_string( $args[1] ) ) {
			throw new LuaError( 'Apiunto: Call to getRaw() requires a string identifier as the second argument.' );
		}
		$identifier = $args[1];

		$inputOptions = [];
		if ( isset( $args[2] ) ) {
			if ( is_array( $args[2] ) ) {
				$inputOptions = $args[2];
			} else {
				$logger->warning(
					'[{module}] Call to getRaw() for identifier "{identifier}" expected an array for options ' .
						'(third argument), got {type}. Proceeding with empty options.',
					[ 'identifier' => $identifier, 'type' => gettype( $args[2] ), 'module' => $module ]
				);
			}
		}

		return [
			'source' => $source,
			'identifier' => $identifier,
			'query' => self::normalizeQuery( $inputOptions ),
		];
	}

	/**
	 * @return string[]
	 */
	private static function normalizeQuery( array $arguments ): array {
		$query = [];
		foreach ( $arguments as $key => $value ) {
			$key = strval( $key );
			if ( is_array( $value ) ) {
				$query[$key] = implode( ',', array_map( 'strval', $value ) );
			} else {
				$query[$key] = strval( $value );
			}
		}

		return array_filter( $query, static function ( $value ) {
			return $value !== '';
		} );
	}
}
