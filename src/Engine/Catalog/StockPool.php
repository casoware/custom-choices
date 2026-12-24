<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Catalog;

/**
 * The units that one stock owner has for all products that draw from it.
 */
final readonly class StockPool {
	/**
	 * @param int $owner_id Product or variation that manages the stock.
	 * @param int $quantity Units that can be promised now: the balance without what unpaid orders hold. It can be negative.
	 */
	public function __construct(
		public int $owner_id,
		public int $quantity,
		public Backorders $backorders = Backorders::No,
	) {}
}
