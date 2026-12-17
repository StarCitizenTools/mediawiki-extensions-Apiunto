<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\Apiunto\Tests\Unit\Services;

use MediaWiki\Extension\Apiunto\Services\DomainAllowlist;
use MediaWiki\Utils\UrlUtils;
use MediaWikiUnitTestCase;

/**
 * @group Apiunto
 * @covers \MediaWiki\Extension\Apiunto\Services\DomainAllowlist
 */
class DomainAllowlistTest extends MediaWikiUnitTestCase {

	private function newAllowlist( array $allowedDomains ): DomainAllowlist {
		return new DomainAllowlist( new UrlUtils(), $allowedDomains );
	}

	/**
	 * An empty list, the default, allows everything, as core's $wgCopyUploadsDomains
	 * does. It must leave every install as it was, so none of the checks a non-empty
	 * list adds apply: not the scheme, and not the host.
	 */
	public function testEmptyListAllowsEveryUrl(): void {
		$allowlist = $this->newAllowlist( [] );

		$this->assertTrue( $allowlist->isAllowedUrl( 'https://api.example.org/v1' ) );
		$this->assertTrue( $allowlist->isAllowedUrl( 'http://169.254.169.254/latest/meta-data' ) );
		$this->assertTrue( $allowlist->isAllowedUrl( 'ftp://files.example.org/' ) );
		$this->assertTrue( $allowlist->isAllowedUrl( 'http:/v1' ) );
	}

	/**
	 * @dataProvider provideUrls
	 */
	public function testIsAllowedUrl( array $allowedDomains, string $url, bool $expected ): void {
		$this->assertSame( $expected, $this->newAllowlist( $allowedDomains )->isAllowedUrl( $url ) );
	}

	public static function provideUrls(): iterable {
		$exact = [ 'api.example.org' ];
		yield 'exact host' => [ $exact, 'https://api.example.org/v1/ships', true ];
		yield 'exact host over http' => [ $exact, 'http://api.example.org/', true ];
		yield 'exact host on another port' => [ $exact, 'https://api.example.org:8443/v1', true ];
		yield 'subdomain of an exact host' => [ $exact, 'https://www.api.example.org/', false ];
		yield 'parent of an exact host' => [ $exact, 'https://example.org/', false ];
		yield 'host that only ends with the entry' => [ $exact, 'https://notapi.example.org/', false ];
		yield 'other host' => [ $exact, 'https://internal.example/', false ];
		yield 'entry as userinfo' => [ $exact, 'https://api.example.org@internal.example/', false ];
		yield 'second entry' => [ [ 'other.example', 'api.example.org' ], 'https://api.example.org/', true ];

		$wildcard = [ '*.example.org' ];
		yield 'wildcard label' => [ $wildcard, 'https://api.example.org/', true ];
		yield 'wildcard needs a label' => [ $wildcard, 'https://example.org/', false ];
		yield 'wildcard is one label' => [ $wildcard, 'https://a.b.example.org/', false ];
		$middle = [ 'upload.*.gov.uk' ];
		yield 'wildcard in the middle' => [ $middle, 'https://upload.example.gov.uk/', true ];
		yield 'wildcard in the middle, other label differs' => [ $middle, 'https://www.example.gov.uk/', false ];

		yield 'host case' => [ $exact, 'https://API.Example.ORG/', true ];
		yield 'entry case' => [ [ 'API.Example.ORG' ], 'https://api.example.org/', true ];
		yield 'wildcard entry case' => [ [ '*.EXAMPLE.org' ], 'https://Api.example.ORG/', true ];
		yield 'scheme case' => [ $exact, 'HTTPS://api.example.org/', true ];

		yield 'ftp' => [ $exact, 'ftp://api.example.org/', false ];
		yield 'gopher' => [ $exact, 'gopher://api.example.org/', false ];
		yield 'file' => [ [ '*' ], 'file:///etc/passwd', false ];
		yield 'protocol-relative' => [ $exact, '//api.example.org/', false ];
		yield 'no scheme' => [ $exact, 'api.example.org/v1', false ];
		yield 'empty URL' => [ $exact, '', false ];
		yield 'no host, even for a bare wildcard' => [ [ '*' ], 'http:/v1', false ];
	}
}
