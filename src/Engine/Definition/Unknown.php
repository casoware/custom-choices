<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Definition;

/**
 * Stands for an operand whose value is not known yet, as opposed to null for one that has no value.
 */
enum Unknown {
	case Value;
}
