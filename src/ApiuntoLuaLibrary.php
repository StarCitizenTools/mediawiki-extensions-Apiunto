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

/**
 * Methods callable by LUA
 */
class ApiuntoLuaLibrary extends LibraryBase {

	/** Page identifier like a ship name or comm-link id. */
	public const string IDENTIFIER = 'identifier';

	public const string QUERY_PARAMS = 'query';

	/**
	 * The module that made the call. Only log messages use it: it is not part of the
	 * request URL or the cache key.
	 */
	public const string MODULE = 'module';

	/** Stands in for the module in log messages when Scribunto reports none. */
	public const string NO_MODULE = 'no module';

	private static array $requestCache = [];

	/**
	 * Request URLs already counted as expensive function calls in this parse.
	 *
	 * Scribunto keeps one engine, and so one instance of this library, per Parser and
	 * destroys it when the parser's state is cleared (ParserClearState), which is also
	 * when the parser resets its expensive function count. Under Parsoid, which expands
	 * each #invoke separately, core's DataAccess reuses one Parser for all of a page's
	 * #invokes and clears its state only when the page changes. Either way this lives
	 * exactly as long as the count it guards. self::$requestCache lives for the whole
	 * process, so in a job runner it would let a page fetch for free what an earlier
	 * page fetched.
	 *
	 * Entries are only added once a count succeeds, so this holds at most
	 * $wgExpensiveParserFunctionLimit URLs.
	 *
	 * @var array<string,true>
	 */
	private array $countedRequests = [];

	/**
	 * Registers the callable lua methods.
	 */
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
	 * Raw request.
	 * Identifier is the complete uri excluding 'api'.
	 *
	 * @throws LuaError If arguments are invalid.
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

		// Validated with the source, before the call is counted or its cache key made, so
		// a disallowed call neither uses up the expensive function limit nor is served
		// from the request cache or WANObjectCache.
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

		// Only after the arguments and source are validated: a call that throws above
		// makes no request, so it is not counted.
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
	 * Counts a request against $wgExpensiveParserFunctionLimit the first time this parse
	 * makes it. Each fetch can wait on the network for up to the source's timeout, which
	 * Scribunto's CPU limit does not count.
	 *
	 * The count does not depend on whether the response is cached, so whether a page
	 * renders does not depend on cache state. The URL is recorded only after the count
	 * succeeds: a call refused at the limit and caught with pcall() is counted again when
	 * retried, so the retry is refused too rather than getting through for free.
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
	 * The module to name in log messages, so an admin can find the module behind a
	 * fetch: the one whose #invoke is running. Scribunto tracks only that module, so a
	 * fetch made in a module it requires is logged under it too. Outside #invoke, as in
	 * the debug console, Scribunto reports none.
	 */
	private function getCallingModule(): string {
		return $this->getEngine()->getCurrentModuleName() ?? self::NO_MODULE;
	}

	/**
	 * Loads a config value for a given key from the main config.
	 * Returns the default (or null) if a ConfigException was thrown.
	 */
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
	 * The library is constructed by Scribunto, which passes only the engine, so the
	 * logger is looked up rather than injected.
	 */
	private function getLogger(): LoggerInterface {
		return MediaWikiServices::getInstance()->get( 'Apiunto.Logger' );
	}

	/**
	 * Records the cache key so the cached response can be purged. The request URL is recorded
	 * alongside it for display on action=info. Once the page is parsed, ParserOutputHooks
	 * stores what every fetch recorded in the page properties.
	 */
	private function writeCachePropertyKey( string $sourceName, string $cacheKey, string $url ): void {
		CacheManifest::record( $this->getParser()->getOutput(), $sourceName, $cacheKey, $url );
	}
}
