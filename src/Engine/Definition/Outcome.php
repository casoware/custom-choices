<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Definition;

/**
 * What choosing an option leads to: nothing, an instruction for the base product, or product lines.
 */
enum Outcome: string {
	case None     = 'none';
	case Base     = 'base';
	case Bindings = 'bindings';
}
