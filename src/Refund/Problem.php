<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Refund;

/** Why nothing was refunded. */
enum Problem: string {
	/** The order, the group or the way is not there to be refunded. */
	case Unavailable = 'unavailable';

	/** Neither units nor money. */
	case Nothing = 'nothing';

	/** More units of a line than are left. */
	case Units = 'units';

	/** No amount, too many decimals, or more than is left. */
	case Amount = 'amount';

	/** Not what the preview showed. */
	case Changed = 'changed';

	/** Somebody else is refunding this order right now. */
	case Busy = 'busy';

	/** The payment method cannot return money. */
	case NoGateway = 'no_gateway';

	/** WooCommerce or the payment provider refused. */
	case Failed = 'failed';
}
