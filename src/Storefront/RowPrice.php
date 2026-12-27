<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Storefront;

use WC_Product;

/**
 * What a row costs together with the choices that it shows, as the cart shows its prices. It is only for showing: every
 * row keeps its own price and totals, and those are charged.
 *
 * The price of one unit has what every unit costs. A choice that is there once for all units, such as a setup, is in the
 * total and not in the price, unless there is only one unit.
 */
final readonly class RowPrice {
	/** The totals of a cart row that are added up. */
	public const TOTALS = array( 'line_subtotal', 'line_subtotal_tax', 'line_total', 'line_tax' );

	/**
	 * @param float                $unit    Of one unit.
	 * @param float                $regular The same without the sale of the main product.
	 * @param array<string, float> $totals  See TOTALS.
	 * @param array<string, float> $once    What each choice costs that is there once for all units, by path. Empty for one unit.
	 */
	private function __construct(
		public float $unit,
		public float $regular,
		public array $totals,
		public array $once,
	) {}

	/**
	 * @return self|null Null for a row that shows no choices with a product.
	 */
	public static function of( GroupRow $about ): ?self {
		$choices = $about->choices();
		$own     = WC()->cart->get_cart_item( (string) array_search( $about->path, $about->group->paths, true ) );

		if ( array() === $choices || array() === $own ) {
			return null;
		}

		$rows     = array( $own, ...array_map( static fn( string $key ): array => WC()->cart->get_cart_item( $key ), array_keys( $choices ) ) );
		$totals   = array_map( static fn( string $name ): float => array_sum( array_map( static fn( array $row ): float => self::rounded( $row[ $name ] ?? 0 ), $rows ) ), array_combine( self::TOTALS, self::TOTALS ) );
		$quantity = max( 1, (int) $own['quantity'] );
		$once     = array();

		foreach ( $quantity > 1 ? $choices : array() as $key => $path ) {
			$cost = self::displayed( WC()->cart->get_cart_item( $key ) );

			if ( false === $about->group->assessment?->offer?->plan?->line( $path )?->per_host && $cost > 0 ) {
				$once[ $path ] = $cost;
			}
		}

		$unit = ( self::displayed( $totals ) - array_sum( $once ) ) / $quantity;

		return new self( $unit, $unit + self::saved( $own['data'] ), $totals, $once );
	}

	/** The total of all units before coupons, with or without tax as the cart shows it. */
	public function subtotal(): float {
		return self::displayed( $this->totals );
	}

	/**
	 * @param array<string, mixed> $row Of the cart, or totals like it.
	 */
	private static function displayed( array $row ): float {
		return self::rounded( $row['line_subtotal'] ?? 0 ) + ( WC()->cart->display_prices_including_tax() ? self::rounded( $row['line_subtotal_tax'] ?? 0 ) : 0 );
	}

	/** What one unit of the main product costs less than usual. */
	private static function saved( WC_Product $product ): float {
		$price = static fn( mixed $amount ): float => (float) wc_get_price_to_display(
			$product,
			array(
				'price'           => (string) $amount,
				'display_context' => 'cart',
			)
		);

		return '' === $product->get_regular_price() ? 0 : max( 0, $price( $product->get_regular_price() ) - $price( $product->get_price() ) );
	}

	/** Each amount as WooCommerce shows it for the row alone, so that the sum of the shown rows stays the sum of all rows. */
	private static function rounded( mixed $amount ): float {
		return round( (float) $amount, wc_get_price_decimals() );
	}
}
