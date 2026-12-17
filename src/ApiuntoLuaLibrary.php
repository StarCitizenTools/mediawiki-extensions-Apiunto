<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\Apiunto;

use MediaWiki\Config\ConfigException;
use MediaWiki\Extension\Apiunto\Repositories\RepositoryFactory;
use MediaWiki\Extension\Apiunto\Services\DomainAllowlist;
use MediaWiki\Extension\Scribunto\Engines\LuaCommon\LibraryBase;
use MediaWiki\Extension\Scribunto\Engines\LuaCommon\LuaError;
use MediaWiki\MediaWikiServices;
use Psr\Log\LoggerInterface;

class ApiuntoLuaLibrary extends LibraryBase {

	/** The endpoint path: fetch()'s uri argument. */
	public const string IDENTIFIER = 'identifier';

	public const string QUERY_PARAMS = 'query';

	/** Only log messages use it: it is not part of the request URL or cache key. */
	public const string MODULE = 'module';

	public const string NO_MODULE = 'no module';

	private static array $requestCache = [];

	/**
	 * Request URLs already counted as expensive calls. An instance property, unlike
	 * self::$requestCache: Scribunto discards the instance when the parser resets its
	 * expensive count, under Parsoid too, while a static would carry over to later pages
	 * in a job runner and let them fetch for free.
	 *
	 * @var array<string,true>
	 */
	private array $countedRequests = [];

	#[\Override]
	public function register(): array {
		$lib = [
			'fetch' => [ $this, 'getRaw' ],
		];

		return $this->getEngine()->registerInterface(
			sprintf(
				'%s%s%s',
				__DIR__,
				DIRECTORY_SEPARATOR,
				'mw.ext.Apiunto.lua'
			),
			$lib
		);
	}

	/**
	 * @throws LuaError
	 */
	public function getRaw(): array {
		$logger = $this->getLogger();
		$module = $this->getCallingModule();
		[ 'source' => $sourceName, 'identifier' => $identifier, 'query' => $queryParams ] =
			LuaArguments::parse( func_get_args(), $logger, $module );

		$sources = $this->getConfigValue( 'ApiuntoSources' );
		if ( !isset( $sources[$sourceName] ) ) {
			throw new LuaError( "Apiunto: Source '{$sourceName}' not found in configuration." );
		}
		$sourceConfig = $sources[$sourceName];

		// Checked before the call is counted or looked up in a cache, so a disallowed source
		// neither uses up the expensive function limit nor is served a cached response.
		/** @var DomainAllowlist $allowlist */
		$allowlist = MediaWikiServices::getInstance()->get( 'Apiunto.DomainAllowlist' );
		$baseUrl = (string)( $sourceConfig['baseUrl'] ?? '' );
		if ( !$allowlist->isAllowedUrl( $baseUrl ) ) {
			$host = (string)parse_url( $baseUrl, PHP_URL_HOST );
			throw new LuaError(
				"Apiunto: Source '{$sourceName}' points at host '{$host}', which is not allowed by configuration."
			);
		}

		/** @var RepositoryFactory $factory */
		$factory = MediaWikiServices::getInstance()->get( 'Apiunto.RepositoryFactory' );
		$repository = $factory->newRawRepository(
			$sourceName,
			$sourceConfig,
			[
				self::IDENTIFIER => $identifier,
				self::QUERY_PARAMS => $queryParams,
				self::MODULE => $module,
			]
		);

		$cacheKey = $repository->makeCacheKey();

		$this->countExpensiveRequest( $repository->getRequestUrl() );

		if ( isset( self::$requestCache[$cacheKey] ) ) {
			$response = self::$requestCache[$cacheKey];
			$logger->debug( '[{module}] Request cache HIT: {key}', [ 'key' => $cacheKey, 'module' => $module ] );
		} else {
			$response = $repository->getRaw();
			self::$requestCache[$cacheKey] = $response;
			$logger->debug( '[{module}] Request cache MISS: {key}', [ 'key' => $cacheKey, 'module' => $module ] );
		}

		$this->writeCachePropertyKey( $sourceName, $cacheKey, $repository->getRequestUrl() );

		return [ $response ];
	}

	/**
	 * Fetches are expensive because one can wait on the network for its whole timeout, which
	 * Scribunto's CPU limit does not count. A fetch counts whether or not its response is
	 * cached, so whether a page renders does not depend on cache state. The URL is recorded
	 * only once the count succeeds, so a refused call retried under pcall() is refused again.
	 *
	 * @throws LuaError "too many expensive function calls" once the limit is exceeded.
	 */
	private function countExpensiveRequest( string $url ): void {
		if ( isset( $this->countedRequests[$url] ) ) {
			return;
		}

		$this->incrementExpensiveFunctionCount();
		$this->countedRequests[$url] = true;
	}

	/**
	 * Scribunto tracks only the #invoked module, so a fetch made in a module it requires
	 * is logged under that one. The debug console runs no module.
	 */
	private function getCallingModule(): string {
		return $this->getEngine()->getCurrentModuleName() ?? self::NO_MODULE;
	}

	private function getConfigValue( string $key, mixed $default = null ): mixed {
		try {
			$value = MediaWikiServices::getInstance()->getMainConfig()->get( $key );
		} catch ( ConfigException $e ) {
			if ( $default === null ) {
				$this->getLogger()->warning( 'Could not get config for "$wg{key}". {message}', [
					'key' => $key,
					'message' => $e->getMessage(),
					'exception' => $e,
				] );
				$value = null;
			} else {
				$value = $default;
			}
		}

		return $value;
	}

	/**
	 * Scribunto constructs the library with only the engine, so the logger can't be injected.
	 */
	private function getLogger(): LoggerInterface {
		return MediaWikiServices::getInstance()->get( 'Apiunto.Logger' );
	}

	private function writeCachePropertyKey( string $sourceName, string $cacheKey, string $url ): void {
		CacheManifest::record( $this->getParser()->getOutput(), $sourceName, $cacheKey, $url );
	}
}
