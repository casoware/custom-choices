<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Import;

/**
 * What a reviewer says that an option of a dropdown is. It names the label that the reviewer saw, so that a decision
 * never moves to another option when the source changes.
 */
final readonly class Decision {
	/** Only an answer: nothing is supplied. */
	public const ANSWER = 'answer';

	/** Part of the product itself, such as a supplied bracket. The packer reads it. */
	public const BASE = 'base';

	/** A product of its own, with SKU and stock. */
	public const PART = 'part';

	public const FULFILLMENTS = array( 'loose', 'installed', 'virtual' );

	/**
	 * @param string|null $fulfillment One of FULFILLMENTS for a part.
	 * @param string|null $price       What a part costs as this option when the reviewer has changed it, as decimal text such as "4.50".
	 *                                 Null for the amount of the old option.
	 * @param list<int>   $variations  Variations of the product among which the shopper chooses. Empty when it is one product.
	 */
	private function __construct(
		public string $label,
		public string $use,
		public ?int $product_id = null,
		public ?int $variation_id = null,
		public ?string $fulfillment = null,
		public ?string $price = null,
		public array $variations = array(),
	) {}

	public static function answer( string $label ): self {
		return new self( $label, self::ANSWER );
	}

	public static function base( string $label ): self {
		return new self( $label, self::BASE );
	}

	public static function part( string $label, int $product_id, ?int $variation_id, string $fulfillment, ?string $price = null ): self {
		return new self( $label, self::PART, $product_id, $variation_id, in_array( $fulfillment, self::FULFILLMENTS, true ) ? $fulfillment : self::FULFILLMENTS[0], $price );
	}

	/**
	 * A product with variations, of which the shopper chooses one. When there is only one, nobody is asked.
	 *
	 * @param non-empty-list<int> $variations
	 */
	public static function one_of( string $label, int $product_id, array $variations, string $fulfillment, ?string $price = null ): self {
		if ( 1 === count( $variations ) ) {
			return self::part( $label, $product_id, $variations[0], $fulfillment, $price );
		}

		return new self( $label, self::PART, $product_id, null, self::part( $label, $product_id, null, $fulfillment )->fulfillment, $price, $variations );
	}

	/** What the reviewer entered: a product, a variation, or a product with variations. */
	public function part_id(): ?int {
		return $this->variation_id ?? $this->product_id;
	}

	/**
	 * The products and variations that can be sold.
	 *
	 * @return list<int>
	 */
	public function part_ids(): array {
		return array() === $this->variations ? ( null === $this->product_id ? array() : array( $this->variation_id ?? $this->product_id ) ) : $this->variations;
	}

	/**
	 * @return array<string, int|string|list<int>>
	 */
	public function to_array(): array {
		return array_filter(
			array(
				'label'       => $this->label,
				'use'         => $this->use,
				'productId'   => $this->product_id,
				'variationId' => $this->variation_id,
				'variations'  => array() === $this->variations ? null : $this->variations,
				'fulfillment' => $this->fulfillment,
				'price'       => $this->price,
			),
			static fn( int|string|array|null $value ): bool => null !== $value
		);
	}

	/** Null when the data is not a decision. */
	public static function from_array( mixed $data ): ?self {
		$label = is_array( $data ) ? $data['label'] ?? null : null;

		if ( ! is_array( $data ) || ! is_string( $label ) ) {
			return null;
		}

		return match ( $data['use'] ?? null ) {
			self::ANSWER => self::answer( $label ),
			self::BASE   => self::base( $label ),
			self::PART   => self::part_from_array( $label, $data ),
			default      => null,
		};
	}

	/**
	 * @param array<array-key, mixed> $data
	 */
	private static function part_from_array( string $label, array $data ): ?self {
		$product    = $data['productId'] ?? null;
		$variation  = $data['variationId'] ?? null;
		$price      = $data['price'] ?? null;
		$variations = $data['variations'] ?? array();
		$supplied   = (string) ( $data['fulfillment'] ?? '' );

		if ( ! is_int( $product ) || ! ( null === $variation || is_int( $variation ) ) || ! self::is_price( $price ) || ! is_array( $variations ) || array() !== array_filter( $variations, static fn( mixed $id ): bool => ! is_int( $id ) ) ) {
			return null;
		}

		return array() === $variations ? self::part( $label, $product, $variation, $supplied, $price ) : self::one_of( $label, $product, array_values( $variations ), $supplied, $price );
	}

	/**
	 * Whether a stored price can be used. Decisions without one are as good.
	 *
	 * @phpstan-assert-if-true string|null $price
	 */
	private static function is_price( mixed $price ): bool {
		return null === $price || ( is_string( $price ) && 1 === preg_match( '/^[0-9]+(?:\.[0-9]+)?$/D', $price ) );
	}
}
