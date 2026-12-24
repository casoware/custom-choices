<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Definition;

/**
 * A container that the shopper fills with a number of units.
 */
final readonly class BoxNode extends ProductNode {
	/**
	 * @param non-empty-list<ProductRef> $products
	 * @param Range                      $fill Sum of the units of all chosen products for one container.
	 */
	public function __construct(
		string $id,
		string $label,
		string $help,
		bool $required,
		bool $visible,
		array $products,
		PriceRule $price,
		LinkMode $link,
		Fulfillment $fulfillment,
		public Range $fill,
	) {
		parent::__construct( $id, 'box', $label, $help, $required, $visible, $products, $price, $link, $fulfillment );
	}

	public function is_multiple(): bool {
		return true;
	}
}
