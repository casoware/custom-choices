<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Definition;

/**
 * Where a rule reads a value.
 */
enum OperandSource: string {
	case Field     = 'field';
	case Slot      = 'slot';
	case Count     = 'count';
	case Attribute = 'attribute';
	case Host      = 'host';
	case Customer  = 'customer';
}
