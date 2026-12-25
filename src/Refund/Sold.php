<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Refund;

/** What a line was when the customer bought it. The item of the order can name something else later. */
final readonly class Sold {
	/**
	 * @param int      $variation_id 0 without one.
	 * @param int|null $owner_id     Product or variation that counted the units. Null when they were not counted then, or when
	 *                               the record does not say it.
	 */
	public function __construct(
		public int $product_id,
		public int $variation_id,
		public ?int $owner_id,
		public string $name,
		public string $sku,
	) {}

	/** @param array<string, mixed> $line Of a snapshot. */
	public static function of( array $line ): self {
		$product = $line['product'];
		$owner   = $product['stockOwnerId'] ?? null;

		return new self( $product['productId'], $product['variationId'] ?? 0, is_int( $owner ) ? $owner : null, $line['name'], $product['effectiveSku'] );
	}
}
