<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Refund;

/** What keeps a group from being refunded in every way. */
enum Cause: string {
	/** The order does not say exactly what was paid for each line. */
	case NotRecorded = 'not_recorded';

	/** Somebody changed or removed items after the purchase. */
	case ItemsChanged = 'items_changed';

	/** The order is in another currency than when it was paid. */
	case CurrencyChanged = 'currency_changed';

	/** A refund returned money without saying for what. */
	case Unassigned = 'unassigned';

	/** Refunds gave back more of a line than was paid for it. */
	case Overpaid = 'overpaid';

	/** A refund returned other amounts than the units had cost. */
	case OffSchedule = 'off_schedule';

	/** The order has an item below zero, which nobody can assign to products. */
	case Deduction = 'deduction';

	/** Less money is left in the order than in the group. */
	case Exhausted = 'exhausted';
}
