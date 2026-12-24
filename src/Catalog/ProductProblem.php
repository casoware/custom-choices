<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Catalog;

use Casoware\CustomChoices\Engine\Issue;

/** Why a product in the store does not fit its place in a definition. */
final readonly class ProductProblem {
	/**
	 * @param int  $product_id The product or variation that has to be corrected, or that suffers.
	 * @param bool $is_unclear Another published definition is damaged or contradicts, and stops this host.
	 * @param bool $has_choices The product has required choices, so it cannot be an item of its own where it is offered.
	 */
	public function __construct(
		public Issue $issue,
		public int $product_id,
		public bool $is_unclear = false,
		public bool $has_choices = false,
	) {}
}
