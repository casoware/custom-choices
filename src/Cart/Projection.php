<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Cart;

use Automattic\WooCommerce\Enums\ProductTaxStatus;
use Automattic\WooCommerce\Utilities\NumberUtil;
use Casoware\CustomChoices\Quote\CartRows;
use WC_Cart;
use WC_Product;
use WC_Tax;

/**
 * What WooCommerce has to calculate for the rows of a group, and what it did.
 *
 * Only the amount before coupons can be told in advance. A coupon belongs to WooCommerce: it changes what is paid for a
 * row, never the plan or the price that the shopper accepted.
 */
final class Projection {
	/**
	 * Compare a row with the amount of its plan.
	 *
	 * WooCommerce keeps, and writes into an order, a few more decimals than the currency has. Two amounts that are the
	 * same there are the same amount; there is no other tolerance.
	 *
	 * @param array<string, mixed> $row   Of a group in the cart.
	 * @param array<mixed>|null    $rates See subtotal().
	 */
	public static function difference( WC_Cart $cart, array $row, ?array $rates ): ?ProjectionDifference {
		$facts = is_array( $row[ CartRows::KEY ] ) ? $row[ CartRows::KEY ] : array();

		// Broken in another way, which GroupGraph reports.
		if ( ! is_int( $facts['amount'] ?? null ) || (float) ( $facts['units'] ?? 0 ) !== (float) $row['quantity'] ) {
			return null;
		}

		$scale    = 10 ** wc_get_price_decimals();
		$expected = $facts['amount'] / $scale;
		$found    = (float) $row['data']->get_price() * $row['quantity'];
		$is_off   = abs( $found - $expected ) * $scale >= 0.5;

		if ( ! $is_off && isset( $row['line_subtotal'] ) ) {
			$expected = self::subtotal( $cart, $row['data'], $facts['amount'], $rates ) / $scale;
			$found    = (float) $row['line_subtotal'];
			$is_off   = abs( $found - $expected ) * 10 ** wc_get_rounding_precision() >= 0.5;
		}

		return $is_off ? new ProjectionDifference( (string) ( $facts['path'] ?? '' ), $row['data']->get_id(), self::text( $expected ), self::text( $found ) ) : null;
	}

	private static function text( float $amount ): string {
		return wc_format_decimal( NumberUtil::round( $amount, wc_get_rounding_precision() ), false, true );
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
