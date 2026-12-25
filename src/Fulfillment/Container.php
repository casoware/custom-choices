<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Fulfillment;

use WP_Term;

/** What the main product with its installed parts was to be packed in, as the order recorded it. Refunds do not change it. */
final readonly class Container {
	/**
	 * @param int                       $units          One for each main product that was bought.
	 * @param int|null                  $grams          Of all of them, with what is in them. Null when no weight was known.
	 * @param array{int, int, int}|null $size           Length, width and height of one in millimeters. Null for those of the
	 *                                                  main product.
	 * @param int|null                  $shipping_class Term ID. Null for that of the main product.
	 */
	private function __construct(
		public int $units,
		public ?int $grams,
		public ?array $size,
		public ?int $shipping_class,
	) {}

	/**
	 * @param mixed $package As Engine\Plan\Package was recorded.
	 * @return self|null Null when the order does not say that there was a container.
	 */
	public static function of( mixed $package ): ?self {
		if ( ! is_array( $package ) || true !== ( $package['container'] ?? null ) ) {
			return null;
		}

		$number = static fn( string $key ): ?int => is_int( $package[ $key ] ?? null ) && $package[ $key ] > 0 ? $package[ $key ] : null;
		$size   = array( $number( 'lengthMm' ), $number( 'widthMm' ), $number( 'heightMm' ) );
		$units  = $number( 'containers' );

		return null === $units ? null : new self( $units, $number( 'grams' ), in_array( null, $size, true ) ? null : $size, $number( 'shippingClass' ) );
	}

	/** Name that the shipping class has now. Empty without one, or when it was deleted. */
	public function shipping_class_name(): string {
		$term = null === $this->shipping_class ? null : get_term( $this->shipping_class, 'product_shipping_class' );

		return $term instanceof WP_Term ? html_entity_decode( $term->name, ENT_QUOTES, 'UTF-8' ) : '';
	}
}
