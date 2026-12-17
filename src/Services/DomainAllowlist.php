<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\Apiunto\Services;

use MediaWiki\Utils\UrlUtils;

/**
 * Matches hosts as core's UploadFromUrl::isAllowedHost() matches $wgCopyUploadsDomains:
 * "*" stands for exactly one label, the port is not checked, and an empty list allows any
 * URL. Unlike core, a non-empty list compares hosts case-insensitively, allows only http
 * and https, and refuses a URL with no host.
 *
 * Only host names are checked, not resolved addresses, so an egress proxy ($wgHTTPProxy)
 * has to stop an allowed name that resolves to an internal address.
 */
class DomainAllowlist {

	private const array ALLOWED_SCHEMES = [ 'http', 'https' ];

	/** @var string[][] */
	private readonly array $allowedDomains;

	/**
	 * @param UrlUtils $urlUtils
	 * @param string[] $allowedDomains
	 */
	public function __construct(
		private readonly UrlUtils $urlUtils,
		array $allowedDomains
	) {
		$this->allowedDomains = array_map(
			static fn ( string $domain ): array => explode( '.', strtolower( $domain ) ),
			array_values( $allowedDomains )
		);
	}

	public function isAllowedUrl( string $url ): bool {
		if ( !$this->allowedDomains ) {
			return true;
		}

		// Parsed as MWHttpRequest parses it, so the check and the request agree on the host.
		$parts = $this->urlUtils->parse( $url );
		if ( $parts === null || $parts['host'] === '' ||
			!in_array( $parts['scheme'], self::ALLOWED_SCHEMES, true )
		) {
			return false;
		}

		$hostLabels = explode( '.', strtolower( $parts['host'] ) );
		foreach ( $this->allowedDomains as $domainLabels ) {
			if ( self::matches( $domainLabels, $hostLabels ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param string[] $domainLabels
	 * @param string[] $hostLabels
	 */
	private static function matches( array $domainLabels, array $hostLabels ): bool {
		if ( count( $domainLabels ) !== count( $hostLabels ) ) {
			return false;
		}
		foreach ( $domainLabels as $i => $label ) {
			if ( $label !== '*' && $label !== $hostLabels[$i] ) {
				return false;
			}
		}

		return true;
	}
}
