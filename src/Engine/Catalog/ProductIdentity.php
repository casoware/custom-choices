<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Catalog;

/**
 * What exactly is sold: the record, the chosen attributes, the part number and who counts the units.
 */
final readonly class ProductIdentity {
	/**
	 * @param array<string, string> $attributes Value on every axis of the parent, sorted by axis.
	 * @param string                $family_sku SKU of the parent; empty without one.
	 * @param string                $sku_source `own` or `family`. Different selections can share a family SKU.
	 */
	public function __construct(
		public int $product_id,
		public ?int $variation_id,
		public array $attributes,
		public string $family_sku,
		public string $own_sku,
		public string $sku_source,
		public string $effective_sku,
		public ?int $stock_owner_id,
		public QuantityMode $quantity_mode,
	) {}

	/**
	 * The product or variation that is sold.
	 */
	public function concrete_id(): int {
		return $this->variation_id ?? $this->product_id;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		return array(
			'productId'    => $this->product_id,
			'variationId'  => $this->variation_id,
			'attributes'   => (object) $this->attributes,
			'familySku'    => $this->family_sku,
			'ownSku'       => $this->own_sku,
			'skuSource'    => $this->sku_source,
			'effectiveSku' => $this->effective_sku,
			'stockOwnerId' => $this->stock_owner_id,
			'quantityMode' => $this->quantity_mode->value,
		);
	}
}
