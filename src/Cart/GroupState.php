<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Cart;

/** Whether a group in the cart can be paid for. */
enum GroupState: string {
	case Ok = 'ok';

	/** It would cost more now. The shopper has to accept that. */
	case Changed = 'changed';

	/** It cannot be bought like this. The shopper has to configure it again or remove it. */
	case Blocked = 'blocked';
}
