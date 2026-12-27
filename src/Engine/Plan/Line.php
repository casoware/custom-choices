<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Plan;

use Casoware\CustomChoices\Engine\Catalog\ProductIdentity;
use Casoware\CustomChoices\Engine\Definition\Fulfillment;
use Casoware\CustomChoices\Engine\Definition\PriceMode;

/**
 * One product of the group with its units and its extended amount: one native cart row and order item.
 */
final readonly class Line {
	/**
	 * @param string               $path           Unique in the group.
	 * @param string               $parent         Path of the line that it belongs to; empty for the host.
	 * @param string               $node           ID of the question or slot; empty for the host.
	 * @param string               $label          What the shopper calls it; empty for the host.
	 * @param string               $name           Of the product.
	 * @param int                  $amount         Minor units for all units together, rounded once.
	 * @param array<string, int>   $charges        What the amount consists of: `merchandise` and, on the host, `hostDeal`.
	 * @param int                  $catalog_amount The same units at the catalog price of this moment.
	 * @param Fulfillment|null     $fulfillment    Null for the host.
	 * @param bool                 $independent    An ordinary retail row without a tie to the host.
	 * @param bool                 $removable      Whether the shopper can drop this line alone; that is an edit of the group.
	 * @param bool                 $backordered    Whether the shopper has to be told that some units are on backorder.
	 * @param bool                 $on_sale        Of the catalog product. An offer price does not count.
	 * @param PriceMode            $price_mode     The rule that gave the amount. A price of zero is `included` or not.
	 * @param bool                 $per_host       Whether every unit of the host has its share of the line. Otherwise
	 *                                             it is there once for the group, such as a setup.
	 * @param bool                 $optional       Whether the shopper could leave out the choice that it was made in, such as a
	 *                                             whole box. A product of it need not be removable alone.
	 * @param bool                 $as_item        Whether shoppers see it as an item of its own although an answer adds it.
	 *                                             Nothing else depends on it, so it is not in the meaning.
	 */
	public function __construct(
		public string $path,
		public string $parent,
		public string $node,
		public string $label,
		public string $name,
		public ProductIdentity $product,
		public int $units,
		public int $amount,
		public array $charges,
		public int $catalog_amount,
		public ?Fulfillment $fulfillment,
		public bool $independent,
		public bool $removable,
		public bool $backordered,
		public bool $on_sale,
		public PriceMode $price_mode,
		public bool $per_host,
		public bool $optional = false,
		public bool $as_item = false,
	) {}

	/**
	 * What the line means, without any price.
	 *
	 * @return array<string, mixed>
	 */
	public function meaning(): array {
		return array(
			'path'        => $this->path,
			'productId'   => $this->product->product_id,
			'variationId' => $this->product->variation_id,
			'attributes'  => (object) $this->product->attributes,
			'units'       => $this->units,
			'fulfillment' => $this->fulfillment?->value,
			'independent' => $this->independent,
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	public function public_data(): array {
		$variation = null === $this->product->variation_id ? array() : array( 'variationId' => $this->product->variation_id );

		return array(
			'path'      => $this->path,
			'productId' => $this->product->product_id,
		) + $variation + array(
			'units'  => $this->units,
			'amount' => $this->amount,
		);
	}

	/**
	 * Everything, for staff and the order.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		return array(
			'path'          => $this->path,
			'parent'        => $this->parent,
			'node'          => $this->node,
			'label'         => $this->label,
			'name'          => $this->name,
			'product'       => $this->product->to_array(),
			'units'         => $this->units,
			'amount'        => $this->amount,
			'charges'       => $this->charges,
			'catalogAmount' => $this->catalog_amount,
			'fulfillment'   => $this->fulfillment?->value,
			'independent'   => $this->independent,
			'removable'     => $this->removable,
			'backordered'   => $this->backordered,
			'onSale'        => $this->on_sale,
			'priceMode'     => $this->price_mode->value,
			'perHost'       => $this->per_host,
		) + ( $this->optional && ! $this->removable ? array( 'optional' => true ) : array() ) + ( $this->as_item ? array( 'asItem' => true ) : array() );
	}
}
