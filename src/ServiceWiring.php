<?php

declare( strict_types=1 );

use MediaWiki\Extension\Apiunto\Repositories\RepositoryFactory;
use MediaWiki\Extension\Apiunto\Services\CacheInfoResolver;
use MediaWiki\Extension\Apiunto\Services\CachePurger;
use MediaWiki\Extension\Apiunto\Services\DomainAllowlist;
use MediaWiki\Logger\LoggerFactory;
use MediaWiki\MediaWikiServices;
use Psr\Log\LoggerInterface;

return [
	'Apiunto.CachePurger' => static function ( MediaWikiServices $services ): CachePurger {
		return new CachePurger(
			$services->getConnectionProvider(),
			$services->getWANObjectCache(),
			$services->getTitleFactory()
		);
	},

	'Apiunto.CacheInfoResolver' => static function ( MediaWikiServices $services ): CacheInfoResolver {
		return new CacheInfoResolver(
			$services->getWANObjectCache(),
			$services->getMainConfig()
		);
	},

	'Apiunto.DomainAllowlist' => static function ( MediaWikiServices $services ): DomainAllowlist {
		return new DomainAllowlist(
			$services->getUrlUtils(),
			$services->getMainConfig()->get( 'ApiuntoAllowedDomains' )
		);
	},

	'Apiunto.Logger' => static function (): LoggerInterface {
		return LoggerFactory::getInstance( 'Apiunto' );
	},

	'Apiunto.RepositoryFactory' => static function ( MediaWikiServices $services ): RepositoryFactory {
		return new RepositoryFactory(
			$services->getHttpRequestFactory(),
			$services->getMainConfig(),
			$services->getWANObjectCache(),
			$services->get( 'Apiunto.Logger' ),
			$services->get( 'Apiunto.DomainAllowlist' ),
			$services->getExtensionRegistry()->getAllThings()['Apiunto']['version'] ?? ''
		);
	},
];
