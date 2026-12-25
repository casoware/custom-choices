<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Storefront;

use Casoware\CustomChoices\Quote\PriceText;

/**
 * What a shopper has to know about an accessory before adding it: what it costs without this offer, whether it
 * belongs to the main product, and how many there will be.
 */
final readonly class OffersText {
	public function __construct( private PriceText $prices ) {}

	/**
	 * The price that the shop asks for the same product alone, when the offer is lower. Without such a price there is
	 * nothing to compare with.
	 *
	 * @param array<string, mixed> $product Of a slot.
	 */
	public function instead( array $product ): string {
		$alone = $product['aloneAmount'];

		return null === $alone || null === $product['unitAmount'] || $product['unitAmount'] >= $alone
			? ''
			: sprintf(
				/* translators: %s: price of one unit when the product is bought alone. */
				__( 'instead of %s', 'casoware-custom-choices' ),
				$this->alone( $product )
			);
	}

	/**
	 * What it means that a product becomes an item of its own.
	 *
	 * @param list<array<string, mixed>> $products That the text is about.
	 * @return string Empty when none of them can be bought alone.
	 */
	public function own( array $products ): string {
		$prices = array_unique( array_map( $this->alone( ... ), array_filter( $products, static fn( array $product ): bool => null !== $product['aloneAmount'] ) ) );

		return match ( count( $prices ) ) {
			0       => '',
			/* translators: %s: price of one unit. */
			1       => sprintf( __( 'At the usual price of %s each and without a discount. It stays in the cart when you remove the main product.', 'casoware-custom-choices' ), current( $prices ) ),
			default => __( 'At its usual price and without a discount. It stays in the cart when you remove the main product.', 'casoware-custom-choices' ),
		};
	}

	/**
	 * What the number is that the shopper enters.
	 *
	 * @param array{per: string} $units
	 */
	public static function counted( array $units ): string {
		return 'host' === $units['per'] ? __( 'Quantity for each main product', 'casoware-custom-choices' ) : __( 'Quantity in total', 'casoware-custom-choices' );
	}

	/**
	 * How many units there are when the shopper has no say in it. One for each main product goes without saying.
	 *
	 * @param array{per: string, min: int, max: int} $units
	 */
	public static function fixed( array $units ): string {
		return match ( true ) {
			$units['min'] < $units['max'] => '',
			'group' === $units['per'] => sprintf(
				/* translators: %s: number of units. */
				_n( '%s in total, however many main products you buy', '%s in total, however many main products you buy', $units['min'], 'casoware-custom-choices' ),
				number_format_i18n( $units['min'] )
			),
			$units['min'] > 1 => sprintf(
				/* translators: %s: number of units. */
				_n( '%s for each main product', '%s for each main product', $units['min'], 'casoware-custom-choices' ),
				number_format_i18n( $units['min'] )
			),
			default => '',
		};
	}

	/**
	 * @param array<string, mixed> $product
	 */
	private function alone( array $product ): string {
		return $this->prices->write( $this->prices->displayed( $product['aloneAmount'], $product['variationId'] ?? $product['productId'] ) );
	}
}
