<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Refund;

/** What staff found out about an attempt at the payment provider. */
enum Verdict: string {
	/** The money was returned: record the refund without asking the provider again. */
	case Paid = 'paid';

	/** It was not: remove what is left of the refund. */
	case NotPaid = 'not_paid';

	/** It was, and the order has a refund for it already, so that this one cannot be recorded. */
	case Noted = 'noted';
}
