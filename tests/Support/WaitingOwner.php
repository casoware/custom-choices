<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Support;

use Casoware\CustomChoices\Catalog\OtherOwners;
use Casoware\CustomChoices\Import\ActiveOwner;

/**
 * The real answer about the other plugin, without asking whether its class exists: a class cannot be taken away again
 * from the process of the suite "integration". The suite "http" has the class.
 */
final class WaitingOwner implements OtherOwners {
	public function charging_for( array $product_ids ): array {
		return ( new ActiveOwner( DefinitionStore::database() ) )->having_options( $product_ids );
	}
}
