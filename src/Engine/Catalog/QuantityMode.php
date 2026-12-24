<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Catalog;

/**
 * Who counts the units of a product.
 */
enum QuantityMode: string {
	case Own       = 'own';
	case Parent    = 'parent';
	case Untracked = 'untracked';
}
