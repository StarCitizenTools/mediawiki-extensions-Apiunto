<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\Apiunto;

use MediaWiki\Parser\ParserOutput;
use Wikimedia\Parsoid\Core\MergeStrategy;

/**
 * The cache keys and request URLs a page fetches, stored as JSON in the apiuntocache page
 * property, where purging and action=info read them.
 */
class CacheManifest {

	private const string ENTRIES_DATA_KEY = 'apiunto-cache-entries';

	private const string COUNT_DATA_KEY_PREFIX = 'apiunto-cache-count:';

	/**
	 * @return array[]
	 */
	public static function decode( mixed $raw ): array {
		if ( !is_string( $raw ) || $raw === '' ) {
			return [];
		}
		$decoded = json_decode( $raw, true );
		return is_array( $decoded ) ? $decoded : [];
	}

	/**
	 * @param array[] $entries
	 */
	public static function encode( array $entries ): string {
		return (string)json_encode( $entries );
	}

	/**
	 * Not a page property: Parsoid parses each #invoke into its own ParserOutput and merges
	 * them into the page's, where a page property keeps only the last #invoke's value.
	 * Extension data with a merge strategy adds up instead: entries as a union, counts as a sum.
	 */
	public static function record( ParserOutput $output, string $source, string $key, string $url ): void {
		// Otherwise invalid UTF-8 in the URL makes json_encode() fail and the key is lost.
		$entry = (string)json_encode(
			[ 'source' => $source, 'key' => $key, 'url' => $url ],
			JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
		);
		$output->appendExtensionData( self::ENTRIES_DATA_KEY, $entry, MergeStrategy::UNION );
		$output->appendExtensionData( self::COUNT_DATA_KEY_PREFIX . $key, 1, MergeStrategy::SUM );
	}

	/**
	 * @return array[]
	 */
	public static function fromParserOutput( ParserOutput $output ): array {
		$recorded = $output->getExtensionData( self::ENTRIES_DATA_KEY );
		if ( !is_array( $recorded ) ) {
			return [];
		}

		$entries = [];
		foreach ( array_keys( $recorded ) as $json ) {
			$entry = self::decode( (string)$json );
			$key = $entry['key'] ?? null;
			// Sources sharing a base URL share keys, as the key hashes only the URL.
			if ( !is_string( $key ) || isset( $entries[$key] ) ) {
				continue;
			}
			$count = $output->getExtensionData( self::COUNT_DATA_KEY_PREFIX . $key );
			$entries[$key] = [
				'source' => $entry['source'] ?? '',
				'key' => $key,
				'url' => $entry['url'] ?? '',
				'count' => is_int( $count ) ? $count : 1,
			];
		}

		return array_values( $entries );
	}
}
