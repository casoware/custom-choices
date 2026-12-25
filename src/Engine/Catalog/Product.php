<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Catalog;

/**
 * One product or variation as the shop has it now, without any price or right that this plugin gave it.
 */
final readonly class Product {
	/**
	 * @param string                                   $own_sku        As stored on this record, not the inherited one. Empty when it has none.
	 * @param bool                                     $published      Published, and enabled if it is a variation.
	 * @param bool                                     $purchasable    False when the shop refuses the sale for a reason other than a missing price.
	 * @param SalesMode|null                           $sales_mode     Null without a policy. A variation without one follows its parent.
	 * @param int|null                                 $active_price   Minor units, a valid sale included. Null when the price is empty.
	 * @param int|null                                 $regular_price  Minor units. Null counts as the active price.
	 * @param int|null                                 $stock_owner_id Product that counts the units: this one or its parent. Null when quantities are not tracked.
	 * @param StockStatus                              $stock_status   Decides alone when quantities are not tracked.
	 * @param array<string, list<string>>              $axes           Of a variable product: the attributes that its variations use, with the values that the product allows.
	 * @param array<string, string|null>               $attributes     Of a variation: its value on every axis, null for "any".
	 * @param array<int, array<string, string|null>>   $variations     Of a variable product: attributes of its enabled variations by ID, in the
	 *                                                                 order in which the shop looks for a match. Empty when that order is not known.
	 * @param int|null                                 $grams          Weight, null when it has none.
	 * @param bool                                     $is_sku_unique  False when another product has the same own SKU, which then names neither.
	 * @param int|null                                 $shop_price     Minor units: what the shop charges when the product is bought alone. Null when that is the
	 *                                                                 active price, which only a named customer price can replace.
	 */
	public function __construct(
		public int $id,
		public ProductType $type,
		public string $name = '',
		public ?int $parent_id = null,
		public string $own_sku = '',
		public bool $published = true,
		public bool $purchasable = true,
		public ?SalesMode $sales_mode = null,
		public ?int $active_price = null,
		public ?int $regular_price = null,
		public bool $on_sale = false,
		public ?int $stock_owner_id = null,
		public StockStatus $stock_status = StockStatus::InStock,
		public bool $sold_individually = false,
		public array $axes = array(),
		public array $attributes = array(),
		public array $variations = array(),
		public bool $virtual = false,
		public ?int $grams = null,
		public string $tax_class = '',
		public ?int $image_id = null,
		public bool $is_sku_unique = true,
		public ?int $shop_price = null,
	) {}

	/** The product as an ordinary row of the cart has it. */
	public function alone(): self {
		return null === $this->shop_price ? $this : new self( ...array( 'active_price' => $this->shop_price ) + get_object_vars( $this ) );
	}

	/** The product as if there was always enough of it. */
	public function untracked(): self {
		return new self(
			...array(
				'stock_owner_id' => null,
				'stock_status'   => StockStatus::InStock,
			) + get_object_vars( $this )
		);
	}

	public function quantity_mode(): QuantityMode {
		return match ( $this->stock_owner_id ) {
			null      => QuantityMode::Untracked,
			$this->id => QuantityMode::Own,
			default   => QuantityMode::Parent,
		};
	}
}
