<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Definition;

/**
 * A place for products that the shopper chooses.
 */
final readonly class SlotNode extends ProductNode {
	/**
	 * @param non-empty-list<ProductRef> $products
	 * @param Range                      $select   How many different products.
	 * @param UnitRule                   $units    Units of each chosen product.
	 * @param list<Node>                 $children Questions about the chosen product.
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
		public Range $select,
		public UnitRule $units,
		public ?HostIncentive $incentive,
		public array $children,
	) {
		parent::__construct( $id, 'slot', $label, $help, $required, $visible, $products, $price, $link, $fulfillment );
	}

	public function is_multiple(): bool {
		return $this->select->max > 1;
	}

	public function children(): array {
		return $this->children;
	}
}
