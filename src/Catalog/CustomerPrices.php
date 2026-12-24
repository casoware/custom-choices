<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Catalog;

use Casoware\CustomChoices\Engine\PriceContext;
use WC_Customer;

/**
 * Who asks, in which currency, and the price list that an extension may have for this customer.
 */
final readonly class CustomerPrices {
	private const MAX_NAME = 100;

	/**
	 * @param array<int, int> $amounts Minor units by product, for products that the price list names.
	 */
	private function __construct(
		public PriceContext $context,
		public array $amounts,
	) {}

	/**
	 * For the customer of the session, or the current user when there is no session.
	 *
	 * @param list<int> $product_ids Products and variations whose prices are needed.
	 */
	public static function read( array $product_ids ): self {
		/** @var WC_Customer|null $customer Null on the command line and in the administration. */
		$customer = WC()->customer;
		$user_id  = null === $customer ? get_current_user_id() : $customer->get_id();
		// A preview gives a visitor who is not logged in the role of a price list. Everybody else without an account has none.
		$visitor = wp_get_current_user();
		$user    = $user_id > 0 ? get_userdata( $user_id ) : ( $visitor->exists() ? false : $visitor );
		$roles   = false === $user ? array() : array_values( array_map( strval( ... ), $user->roles ) );
		sort( $roles, SORT_STRING );

		$currency = get_woocommerce_currency();
		$decimals = wc_get_price_decimals();
		$included = wc_prices_include_tax();
		$exempt   = true === $customer?->get_is_vat_exempt();

		/**
		 * Gives the customer the prices of a named price list instead of the catalog prices.
		 *
		 * A price replaces the active price of a product that has a catalog price; the regular price, stock and sales
		 * policy stay. An answer that breaks a rule below is ignored as a whole and logged.
		 *
		 * @since 0.1.0
		 *
		 * @param array{name: string, prices: array<int, string>} $price_list The name says which list applies, up to 100
		 *        characters. Shoppers have to accept a cart again when it changes. `prices` holds unit prices by product
		 *        or variation ID, as decimal text such as "18.00", in the currency below, with or without tax as the
		 *        shop enters its prices. Prices need a name.
		 * @param array{product_ids: list<int>, user_id: int, roles: list<string>, currency: string, decimals: int, tax_included: bool, tax_exempt: bool} $request
		 */
		$price_list = apply_filters(
			'cwchoice_price_context',
			array(
				'name'   => '',
				'prices' => array(),
			),
			array(
				'product_ids'  => $product_ids,
				'user_id'      => $user_id,
				'roles'        => $roles,
				'currency'     => $currency,
				'decimals'     => $decimals,
				'tax_included' => $included,
				'tax_exempt'   => $exempt,
			)
		);

		$amounts = self::amounts( $price_list, $decimals );

		if ( null === $amounts ) {
			wc_get_logger()->error( 'The filter cwchoice_price_context returned something that is not a price list. The catalog prices are used.', array( 'source' => 'casoware-custom-choices' ) );
		}

		return new self(
			new PriceContext( $currency, $decimals, $included, $roles, null === $amounts ? '' : $price_list['name'], $exempt ),
			array_intersect_key( $amounts ?? array(), array_flip( $product_ids ) )
		);
	}

	/**
	 * The prices in minor units, or null when the answer of the filter cannot be used.
	 *
	 * @return array<int, int>|null
	 */
	private static function amounts( mixed $price_list, int $decimals ): ?array {
		if ( ! is_array( $price_list ) || array() !== array_diff_key( $price_list, array_flip( array( 'name', 'prices' ) ) ) ) {
			return null;
		}

		$name    = $price_list['name'] ?? null;
		$prices  = $price_list['prices'] ?? null;
		$amounts = array();

		if ( ! is_string( $name ) || 1 !== preg_match( '/^[^\p{C}]*$/Du', $name ) || mb_strlen( $name ) > self::MAX_NAME || ! is_array( $prices ) || ( '' === $name && array() !== $prices ) ) {
			return null;
		}

		foreach ( $prices as $id => $price ) {
			$amount = is_string( $price ) ? ShopNumber::amount( $price, $decimals ) : null;

			if ( ! is_int( $id ) || null === $amount ) {
				return null;
			}

			$amounts[ $id ] = $amount;
		}

		return $amounts;
	}
}
