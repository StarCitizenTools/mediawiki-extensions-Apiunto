<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\Apiunto\Repositories;

use MediaWiki\Config\Config;
use MediaWiki\Extension\Apiunto\Services\DomainAllowlist;
use MediaWiki\Http\HttpRequestFactory;
use Psr\Log\LoggerInterface;
use Wikimedia\ObjectCache\WANObjectCache;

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
	 * @param string $sourceName
	 * @param array $sourceConfig
	 * @param array $options Keyed by ApiuntoLuaLibrary::IDENTIFIER, ::QUERY_PARAMS and ::MODULE.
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
