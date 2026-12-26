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

	/** The attempt could not be stored, so the payment provider was not asked. */
	case NotStored = 'not_stored';

	/** The payment provider was asked, and the refund was not completed. The money may have been returned. */
	case Lost = 'lost';

	/** The same, and the order was deleted for good meanwhile. Nobody can settle the attempt any more. */
	case Gone = 'gone';

	/** That happened earlier, and nobody has said yet whether the money was returned. */
	case Unsettled = 'unsettled';

	/** Somebody has settled the attempt already, or it is another question now. */
	case Settled = 'settled';

	/** The order has no room any more for what the attempt returned. */
	case NoRoom = 'no_room';
}
