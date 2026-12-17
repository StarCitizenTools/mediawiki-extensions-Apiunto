<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\Apiunto;

use MediaWiki\Parser\ParserOutput;
use Wikimedia\Parsoid\Core\MergeStrategy;

/**
 * The per-page index of which cache keys (and their request URLs) a page populates, used for
 * purging and action=info.
 *
 * Each fetch records its entry in the ParserOutput being parsed (record()). Once the page is
 * parsed, fromParserOutput() collects the entries, and they are stored as JSON in the
 * `apiuntocache` page property (encode() and decode()).
 */
class CacheManifest {

	/** Extension data holding the set of entries, each a JSON object of source, key and url. */
	private const string ENTRIES_DATA_KEY = 'apiunto-cache-entries';

	/** Prefix of the extension data counting how many times the page fetches one cache key. */
	private const string COUNT_DATA_KEY_PREFIX = 'apiunto-cache-count:';

	/**
	 * Decode a stored page-property value into the entries array.
	 *
	 * @param mixed $raw The raw page-property value (string, or anything for robustness).
	 * @return array[] Decoded entries, or [] for empty/non-string/malformed/non-array input.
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
	 * Record one fetch of a cache key in the ParserOutput being parsed.
	 *
	 * This cannot write the page property directly. Parsoid parses each #invoke into a fresh
	 * ParserOutput and merges it into the page's, where a page property is a single value
	 * that the next #invoke replaces. Extension data appended with a merge strategy is merged
	 * instead: the entries as a union, and each key's count as a sum. The legacy parser
	 * parses the whole page into one ParserOutput, where the same data adds up the same way.
	 */
	public static function record( ParserOutput $output, string $source, string $key, string $url ): void {
		// Substitute invalid UTF-8 so a URL with it still records its key, which is ASCII.
		$entry = (string)json_encode(
			[ 'source' => $source, 'key' => $key, 'url' => $url ],
			JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
		);
		$output->appendExtensionData( self::ENTRIES_DATA_KEY, $entry, MergeStrategy::UNION );
		$output->appendExtensionData( self::COUNT_DATA_KEY_PREFIX . $key, 1, MergeStrategy::SUM );
	}

	/**
	 * The entries record() added to a ParserOutput, one per cache key.
	 *
	 * @return array[] Entries with source, key, url, and count: how many times the page
	 *   fetches the key.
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
			// The key hashes only the URL, so two sources with the same base URL share it.
			// Like the page property always has, keep one entry per key, from the first source.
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
