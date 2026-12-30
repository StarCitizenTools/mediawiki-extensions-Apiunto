<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\Apiunto;

/**
 * How responses are stored in the cache: compressed where that is worth it, with a prefix
 * that says which.
 */
class CacheEncoding {
	/** Increase both when the format changes. */
	private const int VERSION_PLAIN_ONLY = 1;
	private const int VERSION_COMPRESSED = 2;

	private const string COMPRESSED = 'gz:';
	private const string PLAIN = 'raw:';
	/** Smaller responses hardly shrink. */
	private const int MIN_BYTES = 1024;
	/** Higher levels take about three times as long for a slightly smaller result. */
	private const int LEVEL = 1;

	/**
	 * For WANObjectCache's "version" option, which keeps a server from reading values it can't
	 * decode: one without zlib, or one running a version of Apiunto from before compression.
	 */
	public static function version(): int {
		return self::canCompress() ? self::VERSION_COMPRESSED : self::VERSION_PLAIN_ONLY;
	}

	public static function encode( string $response ): string {
		if ( strlen( $response ) >= self::MIN_BYTES && self::canCompress() ) {
			$compressed = gzcompress( $response, self::LEVEL );
			if ( $compressed !== false ) {
				return self::COMPRESSED . $compressed;
			}
		}

		return self::PLAIN . $response;
	}

	/** @return string|false False if the value is damaged. */
	public static function decode( string $stored ): string|false {
		return str_starts_with( $stored, self::COMPRESSED )
			? gzuncompress( substr( $stored, strlen( self::COMPRESSED ) ) )
			: substr( $stored, strlen( self::PLAIN ) );
	}

	/** zlib is optional in MediaWiki. */
	private static function canCompress(): bool {
		return function_exists( 'gzcompress' );
	}
}
