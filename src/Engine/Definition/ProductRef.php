<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Definition;

/**
 * A simple product or one variation, with its attributes.
 */
final readonly class ProductRef {
	/**
	 * @param array<string, string> $attributes Values that the merchant fixed, by axis.
	 * @param list<string>          $ask        Axes that the shopper has to answer.
	 */
	public function __construct(
		public int $product_id,
		public ?int $variation_id,
		public array $attributes,
		public array $ask,
	) {}

	/**
	 * The product or variation that is sold.
	 */
	public function concrete_id(): int {
		return $this->variation_id ?? $this->product_id;
	}
}
