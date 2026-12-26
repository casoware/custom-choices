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
	 */
	private function __construct(
		public string $label,
		public string $use,
		public ?int $product_id = null,
		public ?int $variation_id = null,
		public ?string $fulfillment = null,
		public ?string $price = null,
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

	/** The product or variation that is sold. */
	public function part_id(): ?int {
		return $this->variation_id ?? $this->product_id;
	}

	/**
	 * @return array<string, int|string>
	 */
	public function to_array(): array {
		return array_filter(
			array(
				'label'       => $this->label,
				'use'         => $this->use,
				'productId'   => $this->product_id,
				'variationId' => $this->variation_id,
				'fulfillment' => $this->fulfillment,
				'price'       => $this->price,
			),
			static fn( int|string|null $value ): bool => null !== $value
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
			self::PART   => is_int( $data['productId'] ?? null ) && is_int( $data['variationId'] ?? 0 ) && self::is_price( $data['price'] ?? null ) ? self::part( $label, $data['productId'], $data['variationId'] ?? null, (string) ( $data['fulfillment'] ?? '' ), $data['price'] ?? null ) : null,
			default      => null,
		};
	}

	/** Whether a stored price can be used. Decisions without one are as good. */
	private static function is_price( mixed $price ): bool {
		return null === $price || ( is_string( $price ) && 1 === preg_match( '/^[0-9]+(?:\.[0-9]+)?$/D', $price ) );
	}
}
