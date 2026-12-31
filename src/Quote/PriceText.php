<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Quote;

use WC_Product;

/**
 * Amounts as the shop shows them on its product pages: with or without tax, in its currency and format.
 *
 * The amounts of a plan are in the basis in which the shop enters its prices. They decide what is paid; this is only
 * how they are written.
 */
final readonly class PriceText {
	/**
	 * @param string $place `shop` or `cart`. A shop can show its prices with tax in one and without in the other.
	 */
	public function __construct(
		private int $decimals,
		private string $place = 'shop',
	) {}

	/**
	 * Minor units as they are displayed for a product, which decides the tax rate.
	 *
	 * @param int $amount Of a plan.
	 */
	public function displayed( int $amount, int $product_id ): int {
		$product = wc_get_product( $product_id );

		if ( ! $product instanceof WC_Product || 0 === $amount ) {
			return $amount;
		}

		$price = wc_get_price_to_display(
			$product,
			array(
				'price'           => (string) ( abs( $amount ) / 10 ** $this->decimals ),
				'qty'             => 1,
				'display_context' => $this->place,
			)
		);

		return ( $amount < 0 ? -1 : 1 ) * (int) round( (float) $price * 10 ** $this->decimals );
	}

	/**
	 * @param int $amount Minor units, already as displayed.
	 */
	public function write( int $amount ): string {
		return trim( html_entity_decode( wp_strip_all_tags( wc_price( $amount / 10 ** $this->decimals, array( 'decimals' => $this->decimals ) ) ), ENT_QUOTES, 'UTF-8' ) );
	}

	/**
	 * An extra charge, such as "+ $9.00".
	 *
	 * @param int $amount As it is displayed.
	 */
	public function extra( int $amount ): string {
		return 0 === $amount ? __( 'included', 'casoware-custom-choices' ) : $this->plus( $amount );
	}

	/**
	 * The same beside other amounts, where nothing is an amount as well, and one relative to another can be less: "- $3.00".
	 *
	 * @param int $amount As it is displayed.
	 */
	public function plus( int $amount ): string {
		if ( $amount < 0 ) {
			/* translators: %s: how much less a choice costs than the one that the prices are relative to. */
			return sprintf( __( '- %s', 'casoware-custom-choices' ), $this->write( -$amount ) );
		}

		/* translators: %s: price of a choice, added to the price of the product. */
		return sprintf( __( '+ %s', 'casoware-custom-choices' ), $this->write( $amount ) );
	}

	/**
	 * How the price of a choice has changed, where shoppers know it only relative to another one: that one may have changed,
	 * too, and what it was is not stored.
	 *
	 * @param string $choice What costs something else now.
	 * @param int    $more   As it is displayed, not zero.
	 */
	public function changed( string $choice, int $more ): string {
		return $more < 0
			/* translators: 1: a choice, such as "Length: Long", 2: amount of money. */
			? sprintf( __( '%1$s: %2$s less than before', 'casoware-custom-choices' ), $choice, $this->write( -$more ) )
			/* translators: 1: a choice, such as "Length: Long", 2: amount of money. */
			: sprintf( __( '%1$s: %2$s more than before', 'casoware-custom-choices' ), $choice, $this->write( $more ) );
	}
}
