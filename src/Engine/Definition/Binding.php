<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Definition;

/**
 * A product line that an answer adds.
 */
final readonly class Binding {
	/**
	 * @param string $role Occurrence path of the line below its parent.
	 */
	public function __construct(
		public string $role,
		public ProductRef $product,
		public UnitBasis $per,
		public int $count,
		public PriceRule $price,
		public Fulfillment $fulfillment,
	) {}
}
