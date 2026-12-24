<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Cart;

use Casoware\CustomChoices\Quote\CartRows;
use WC_Cart;
use WC_Product;
use WeakMap;

/**
 * Gives every row of a group the price of its stored plan.
 *
 * The price is on a copy of the product that only this row has, and it is set from the stored amount each time and
 * never from an earlier price. The product that the rest of the shop shares stays as it is.
 */
final class RowPrices {
	/** @var WeakMap<WC_Product, float> Price of each copy. */
	private WeakMap $prices;

	/** @var array<string, true> Groups whose row totals are not those of the plan. */
	private array $off = array();

	public function __construct() {
		$this->prices = new WeakMap();
	}

	public function register(): void {
		add_filter( 'woocommerce_get_cart_item_from_session', array( $this, 'price' ), PHP_INT_MAX );
		add_action( 'woocommerce_before_calculate_totals', array( $this, 'price_all' ), PHP_INT_MAX );
		add_action( 'woocommerce_after_calculate_totals', array( $this, 'verify_all' ), 1 );

		// A stored amount already contains what other extensions make of the catalog price, so their filters must not
		// count twice. WooCommerce also rounds a price that it stores in a product to six decimals.
		add_filter( 'woocommerce_product_get_price', array( $this, 'exact_price' ), PHP_INT_MAX, 2 );
		add_filter( 'woocommerce_product_variation_get_price', array( $this, 'exact_price' ), PHP_INT_MAX, 2 );
	}

	/**
	 * @param array<string, mixed> $row Of the cart, with its product.
	 * @return array<string, mixed>
	 */
	public function price( array $row ): array {
		$facts   = $row[ CartRows::KEY ] ?? null;
		$product = $row['data'] ?? null;

		// Without a readable amount the group is broken and cannot be paid for; the row then shows the catalog price.
		if ( ! $product instanceof WC_Product || ! is_array( $facts ) || ! is_int( $facts['amount'] ?? null ) || ! is_int( $facts['units'] ?? null ) || ! is_int( $facts['decimals'] ?? null ) || $facts['units'] < 1 ) {
			return $row;
		}

		// WooCommerce multiplies by the units again, and the result is the exact amount.
		$price = $facts['amount'] / 10 ** $facts['decimals'] / $facts['units'];

		if ( ! isset( $this->prices[ $product ] ) ) {
			$product     = clone $product;
			$row['data'] = $product;
		}

		$product->set_price( wc_format_decimal( $price ) );
		$this->prices[ $product ] = (float) $price;

		return $row;
	}

	public function price_all( WC_Cart $cart ): void {
		$cart->set_cart_contents( array_map( $this->price( ... ), $cart->cart_contents ) );
	}

	public function exact_price( mixed $price, mixed $product ): mixed {
		return $product instanceof WC_Product ? $this->prices[ $product ] ?? $price : $price;
	}

	/** Compare what WooCommerce calculated, in this request or before it stored the cart, with the plans. */
	public function verify_all( WC_Cart $cart ): void {
		$off = array();

		foreach ( $cart->cart_contents as $row ) {
			$group = CartRows::group_of( $row );

			if ( null !== $group && ! $this->is_exact( $row ) ) {
				$off[ $group ] = true;
			}
		}

		foreach ( array_keys( array_diff_key( $off, $this->off ) ) as $group ) {
			wc_get_logger()->error( "The cart calculates another amount for the group $group than its plan. Another extension changes the rows.", array( 'source' => 'casoware-custom-choices' ) );
		}

		$this->off = $off;
	}

	/** Whether the last calculation gave the rows of the group the amounts of its plan. */
	public function is_verified( string $group_id ): bool {
		return ! isset( $this->off[ $group_id ] );
	}

	/**
	 * @param array<string, mixed> $row
	 */
	private function is_exact( array $row ): bool {
		$facts = is_array( $row[ CartRows::KEY ] ) ? $row[ CartRows::KEY ] : array();
		$scale = 10 ** wc_get_price_decimals();

		// Broken in another way, which GroupGraph reports.
		if ( ! is_int( $facts['amount'] ?? null ) || (float) ( $facts['units'] ?? 0 ) !== (float) $row['quantity'] ) {
			return true;
		}

		// With prices that include tax, the totals of a row depend on where the customer lives.
		$totals = wc_prices_include_tax() || ! isset( $row['line_subtotal'] ) ? array() : array( (float) $row['line_subtotal'] );
		$totals = array( ...$totals, (float) $row['data']->get_price() * $row['quantity'] );

		foreach ( $totals as $total ) {
			if ( abs( $total * $scale - $facts['amount'] ) >= 0.5 ) {
				return false;
			}
		}

		return true;
	}
}
