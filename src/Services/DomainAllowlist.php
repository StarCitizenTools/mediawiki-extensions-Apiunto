<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\Apiunto\Services;

use MediaWiki\Utils\UrlUtils;

/**
 * Decides which URLs sources may request, from $wgApiuntoAllowedDomains.
 *
 * Entries use the syntax of core's $wgCopyUploadsDomains and match the way
 * UploadFromUrl::isAllowedHost() matches them: the entry and the host are split on
 * dots, must have the same number of labels, and each label of the entry must equal
 * the host's or be "*". So "*.example.org" allows "api.example.org" but neither
 * "example.org" nor "a.b.example.org". The port is not checked. As in core, an
 * empty list allows every URL.
 *
 * A non-empty list differs from core in three ways: hosts compare case-insensitively,
 * only http and https URLs pass, and a URL with no host is refused.
 *
 * Only host names are checked, not the addresses they resolve to, so this does not stop
 * an allowed name that resolves to an internal address. Requests go through core's
 * HttpRequestFactory, so $wgHTTPProxy applies, and an egress proxy is what stops that.
 */
class DomainAllowlist {

	private const array ALLOWED_SCHEMES = [ 'http', 'https' ];

	/** @var string[][] Each allowed domain, lower-cased and split into labels. */
	private readonly array $allowedDomains;

	/**
	 * @param UrlUtils $urlUtils
	 * @param string[] $allowedDomains Empty for no restriction.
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

	/**
	 * Whether a source may request the URL.
	 */
	public function isAllowedUrl( string $url ): bool {
		if ( !$this->allowedDomains ) {
			return true;
		}

		// UrlUtils is what core parses the URL with, MWHttpRequest included.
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
