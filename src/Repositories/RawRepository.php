<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\Apiunto\Repositories;

class RawRepository extends AbstractRepository {

	public function getRaw(): string {
		return $this->request();
	}
}
