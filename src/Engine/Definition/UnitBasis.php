<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Definition;

/**
 * What a number of units is counted for.
 */
enum UnitBasis: string {
	case Host   = 'host';
	case Group  = 'group';
	case Answer = 'answer';
}
