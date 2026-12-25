<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Cart;

/** What the cart needs to know about orders. The orders themselves are the business of another module. */
interface EarlierBuilds {
	/**
	 * One configured product of an order of the shopper.
	 *
	 * @return EarlierBuild|null Null when the order belongs to somebody else, or when the record cannot be read.
	 */
	public function find( int $order_id, string $group_id ): ?EarlierBuild;
}
