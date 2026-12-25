<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Fulfillment;

/**
 * One item of an order for the people who pick, build and pack.
 */
final readonly class PickLine {
	/**
	 * @param string       $build       ID of the configured product that it belongs to. Empty for an ordinary item.
	 * @param string       $path        Its place in the build, `host` for the main product. Empty for an ordinary item.
	 * @param string       $role        What it is in the build, such as `clip`.
	 * @param string       $label       What the shopper calls it. Empty for the main product.
	 * @param string       $host        Name of the main product that it is for. Empty for that product and an ordinary item.
	 * @param string|null  $fulfillment `installed`, `loose` or `virtual`. Null for the main product, an ordinary item and
	 *                                  a part whose record cannot be read.
	 * @param string       $sku         When it was ordered; of an ordinary item, the one it has now.
	 * @param list<string> $details     What tells it from others with the same SKU, such as `Color: Blue`.
	 * @param int|float    $units       What the customer still gets, after refunds.
	 * @param int|float    $returned    What was refunded.
	 * @param bool         $has_money   Whether a refund returned money for it without a unit.
	 * @param bool         $is_goods    Whether somebody has to take it off a shelf.
	 * @param string       $size        The dimensions that the product has now, with their unit. Empty when not known.
	 * @param string       $mark        Changes with everything that the order says about the item, except the units. What
	 *                                  the catalog says about its product today does not count.
	 * @param array{length: string, width: string, height: string}|null $dimensions As `$size`, in the unit of the shop.
	 * @param string|null    $package   `assembly` with the main product, `separate` beside it, empty for what is not shipped.
	 *                                  Null for an ordinary item and when the record does not say it.
	 * @param Container|null $container What the main product is packed in. Null for everything else, and when the choices do not
	 *                                  ask for a container.
	 * @param bool           $lacks_parts Whether nobody has chosen the parts that it needs. See Order\Completeness.
	 */
	public function __construct(
		public string $build,
		public string $path,
		public string $role,
		public string $label,
		public string $host,
		public ?string $fulfillment,
		public int $product_id,
		public int $variation_id,
		public string $sku,
		public string $name,
		public array $details,
		public int|float $units,
		public int|float $returned,
		public bool $has_money,
		public bool $is_goods,
		public string $size,
		public string $mark = '',
		public ?array $dimensions = null,
		public ?string $package = null,
		public ?Container $container = null,
		public bool $lacks_parts = false,
	) {}

	/**
	 * The same for everything that lies in the same place. When in doubt it is another one: two rows for one product
	 * cost a second look, and one row for two products a wrong parcel.
	 */
	public function identity(): string {
		return (string) wp_json_encode( array( $this->product_id, $this->variation_id, $this->sku, $this->details, 0 === $this->product_id ? $this->name : '' ) );
	}
}
