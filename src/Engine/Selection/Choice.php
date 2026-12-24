<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Selection;

/**
 * A product that the shopper chose for a slot or box.
 */
final readonly class Choice {
	/**
	 * @param string                                 $path        ID of the node, with an instance ID when several products may be chosen.
	 * @param array<string, string>                  $attributes  By axis.
	 * @param bool|null                              $independent Null when the shopper did not say.
	 * @param array<string, string|bool|list<string>> $answers    By ID of the child node.
	 */
	public function __construct(
		public string $path,
		public int $product_id,
		public ?int $variation_id,
		public array $attributes,
		public int $units,
		public ?bool $independent,
		public array $answers,
	) {}

	/**
	 * The product or variation that is sold.
	 */
	public function concrete_id(): int {
		return $this->variation_id ?? $this->product_id;
	}

	/**
	 * As it is written in a selection.
	 */
	public function to_data(): object {
		return (object) array_filter(
			array(
				'path'        => $this->path,
				'productId'   => $this->product_id,
				'variationId' => $this->variation_id,
				'attributes'  => array() === $this->attributes ? null : (object) $this->attributes,
				'units'       => $this->units,
				'independent' => $this->independent,
				'answers'     => array() === $this->answers ? null : (object) $this->answers,
			),
			static fn( mixed $value ): bool => null !== $value
		);
	}
}
