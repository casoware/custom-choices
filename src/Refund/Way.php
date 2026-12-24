<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Refund;

/** How staff say what goes back. */
enum Way: string {
	/** Units of the lines, each with its share of the money. */
	case Units = 'units';

	/** Everything that is left of the group. */
	case Whole = 'whole';

	/** Money without any product, such as for a scratch. */
	case Amount = 'amount';
}
