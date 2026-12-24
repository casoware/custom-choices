<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Definition;

/**
 * The catalog price that a price rule starts from.
 */
enum PriceBasis: string {
	case Active  = 'active';
	case Regular = 'regular';
}
