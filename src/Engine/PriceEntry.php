<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine;

/** What a host costs with one product that can be chosen for it. */
final readonly class PriceEntry {
	/**
	 * @param string   $path   Where it is chosen: the node, then the option and the role of the binding if it has them.
	 *                         For what the host itself costs with an offer it ends with `host`.
	 * @param int|null $amount Of one unit in minor units. Null when a price is missing, or the shopper names it.
	 */
	public function __construct(
		public string $path,
		public int $product_id,
		public ?int $variation_id,
		public ?int $amount,
	) {}
}
