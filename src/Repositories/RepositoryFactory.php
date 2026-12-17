<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\Apiunto\Repositories;

use MediaWiki\Config\Config;
use MediaWiki\Extension\Apiunto\Services\DomainAllowlist;
use MediaWiki\Http\HttpRequestFactory;
use Psr\Log\LoggerInterface;
use Wikimedia\ObjectCache\WANObjectCache;

/**
 * Builds repository instances with their service dependencies injected.
 */
class RepositoryFactory {

	public function __construct(
		private readonly HttpRequestFactory $requestFactory,
		private readonly Config $config,
		private readonly WANObjectCache $cache,
		private readonly LoggerInterface $logger,
		private readonly DomainAllowlist $domainAllowlist,
		private readonly string $extensionVersion
	) {
	}

	/**
	 * Build a RawRepository for one API source.
	 *
	 * @param string $sourceName Configured source name (a key of $wgApiuntoSources).
	 * @param array $sourceConfig Source config (e.g. baseUrl, token, timeout, cacheDuration,
	 *   followRedirects).
	 * @param array $options Request options: ApiuntoLuaLibrary::IDENTIFIER and
	 *   ApiuntoLuaLibrary::QUERY_PARAMS, appended to the request URL, and
	 *   ApiuntoLuaLibrary::MODULE, the module that made the call, named in log messages.
	 */
	public function newRawRepository(
		string $sourceName,
		array $sourceConfig,
		array $options = []
	): RawRepository {
		return new RawRepository(
			$this->requestFactory,
			$this->config,
			$this->cache,
			$this->logger,
			$this->domainAllowlist,
			$this->extensionVersion,
			$sourceName,
			$sourceConfig,
			$options
		);
	}
}
