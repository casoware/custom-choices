<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Cart;

use Automattic\WooCommerce\Enums\ProductTaxStatus;
use Automattic\WooCommerce\Utilities\NumberUtil;
use Casoware\CustomChoices\Quote\CartRows;
use WC_Cart;
use WC_Product;
use WC_Tax;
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

	/** @var array<string, array<mixed>> Tax rates of the last calculation, by key of the row. */
	private array $rates = array();

	/** @var array<string, true> Groups whose row totals are not those of the plan. */
	private array $off = array();

	public function __construct() {
		$this->prices = new WeakMap();
	}

	public function register(): void {
		add_filter( 'woocommerce_get_cart_item_from_session', array( $this, 'price' ), PHP_INT_MAX );
		add_action( 'woocommerce_before_calculate_totals', array( $this, 'price_all' ), PHP_INT_MAX );
		add_action( 'woocommerce_after_calculate_totals', array( $this, 'verify_calculated' ), 1 );

		// The only place that tells the rates of a calculation, with those of extensions. The address that counts for the
		// tax can be another one a moment later: WooCommerce chooses the way of shipping after the rows are done.
		add_filter( 'woocommerce_cart_totals_get_item_tax_rates', array( $this, 'note_rates' ), PHP_INT_MAX, 2 );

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

	/** The item is the internal one of WC_Cart_Totals. */
	public function note_rates( mixed $rates, mixed $item ): mixed {
		if ( is_array( $rates ) && is_object( $item ) && is_string( $item->key ?? null ) ) {
			$this->rates[ $item->key ] = $rates;
		}

		return $rates;
	}

	/** Compare what WooCommerce just calculated with the plans. */
	public function verify_calculated( WC_Cart $cart ): void {
		$this->keep( $this->differing( $cart ) );
	}

	/**
	 * Compare the totals of the cart with the plans, whether this request calculated them or an earlier one did.
	 *
	 * The tax in a price depends on rates, address and customer, which may have changed since. Only a difference that
	 * is still there after another calculation comes from an extension.
	 */
	public function verify_all( WC_Cart $cart ): void {
		$off = $this->differing( $cart );

		if ( array() !== array_diff_key( $off, $this->off ) ) {
			$cart->calculate_totals();
			$off = $this->differing( $cart );
		}

		$this->keep( $off );
	}

	/** Whether the last calculation gave the rows of the group the amounts of its plan. */
	public function is_verified( string $group_id ): bool {
		return ! isset( $this->off[ $group_id ] );
	}

	/**
	 * @return array<string, true> Groups with a row whose amounts are not those of the plan.
	 */
	private function differing( WC_Cart $cart ): array {
		$off = array();

		foreach ( $cart->cart_contents as $key => $row ) {
			$group = CartRows::group_of( $row );

			if ( null !== $group && ! $this->is_exact( $cart, $row, $this->rates[ $key ] ?? null ) ) {
				$off[ $group ] = true;
			}
		}

		return $off;
	}

	/**
	 * @param array<string, true> $off
	 */
	private function keep( array $off ): void {
		foreach ( array_keys( array_diff_key( $off, $this->off ) ) as $group ) {
			wc_get_logger()->error( "The cart calculates another amount for the group $group than its plan. Another extension changes the rows.", array( 'source' => 'casoware-custom-choices' ) );
		}

		$this->off = $off;
	}

	/**
	 * @param array<string, mixed> $row
	 * @param array<mixed>|null    $rates See subtotal().
	 */
	private function is_exact( WC_Cart $cart, array $row, ?array $rates ): bool {
		$facts = is_array( $row[ CartRows::KEY ] ) ? $row[ CartRows::KEY ] : array();
		$scale = 10 ** wc_get_price_decimals();

		// Broken in another way, which GroupGraph reports.
		if ( ! is_int( $facts['amount'] ?? null ) || (float) ( $facts['units'] ?? 0 ) !== (float) $row['quantity'] ) {
			return true;
		}

		if ( abs( (float) $row['data']->get_price() * $row['quantity'] * $scale - $facts['amount'] ) >= 0.5 ) {
			return false;
		}

		// WooCommerce keeps, and writes into an order, this many decimals of a subtotal. Two amounts that are the same
		// there are the same amount.
		return ! isset( $row['line_subtotal'] )
			|| abs( (float) $row['line_subtotal'] - self::subtotal( $cart, $row['data'], $facts['amount'], $rates ) / $scale ) * 10 ** wc_get_rounding_precision() < 0.5;
	}

	/**
	 * What WooCommerce makes of the amount of a row: its subtotal without tax, in minor units, with a fraction.
	 *
	 * With prices that contain tax, this takes the steps of WC_Cart_Totals::calculate_item_subtotals() in the same order,
	 * so that the results do not differ in rounding either:
	 *
	 * | Customer                                    | Tax that is taken out                                       |
	 * |---------------------------------------------|-------------------------------------------------------------|
	 * | with the tax rates of the shop              | this tax                                                    |
	 * | with other rates                            | the tax of the shop; theirs is added, and taken out again   |
	 * | with other rates, one price for all places  | theirs                                                      |
	 * | exempt                                      | the tax of the shop, or theirs when one price is for all    |
	 * |                                             | places; then rounded to minor units                         |
	 *
	 * @param array<mixed>|null $rates Tax rates that the row was calculated with. Null when an earlier request did that:
	 *                                 then the ones that WooCommerce would take now.
	 */
	private static function subtotal( WC_Cart $cart, WC_Product $product, int $amount, ?array $rates ): float {
		$price = (float) $amount;

		if ( ! wc_prices_include_tax() || ProductTaxStatus::TAXABLE !== $product->get_tax_status() ) {
			return $price;
		}

		$rates   ??= WC_Tax::get_rates( $product->get_tax_class(), $cart->get_customer() );
		$is_exempt = $cart->get_customer()->get_is_vat_exempt();

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- As WooCommerce asks.
		$has_shop_tax = apply_filters( 'woocommerce_adjust_non_base_location_prices', true );
		$shop_rates   = $has_shop_tax ? WC_Tax::get_base_tax_rates( $product->get_tax_class( 'unfiltered' ) ) : $rates;

		if ( $is_exempt ) {
			return NumberUtil::round( $price - array_sum( WC_Tax::calc_tax( $price, $shop_rates, true ) ) );
		}

		if ( $rates !== $shop_rates ) {
			$tax    = array_sum( WC_Tax::calc_tax( $price, $shop_rates, true ) );
			$price += array_sum( WC_Tax::calc_tax( $price - $tax, $rates, false ) ) - $tax;
		}

		return $product->is_taxable() ? $price - array_sum( WC_Tax::calc_tax( $price, $rates, true ) ) : $price;
	}
}
