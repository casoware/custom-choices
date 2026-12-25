<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Cart;

use Casoware\CustomChoices\Quote\CartRows;
use WC_Cart;
use WC_Data;
use WC_Product;
use WeakMap;

/**
 * Gives every row of a group the price of its stored plan.
 *
 * The price is on a copy of the product that only this row has, and it is set from the stored amount each time and
 * never from an earlier price. The product that the rest of the shop shares stays as it is.
 */
final class RowPrices {
	/** Session value: the differences that are in the log, by group. */
	private const LOGGED = 'cwchoice_differences';

	/** @var WeakMap<WC_Product, float> Price of each copy. */
	private WeakMap $prices;

	/** @var array<string, array<mixed>> Tax rates of the last calculation, by key of the row. */
	private array $rates = array();

	/** @var array<string, non-empty-list<ProjectionDifference>> Groups whose row totals are not those of the plan. */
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
			$row['data'] = self::copy( $product );
			$product     = $row['data'];
		}

		$product->set_price( wc_format_decimal( $price ) );
		$this->prices[ $product ] = (float) $price;

		return $row;
	}

	/** The usual copy is for a new product, and reads the metadata from the database first. This one is only shown and sold. */
	private static function copy( WC_Product $product ): WC_Product {
		$mode = $product->get_clone_mode();
		$product->set_clone_mode( WC_Data::CLONE_MODE_CACHE );

		$copy = clone $product;

		$product->set_clone_mode( $mode );
		$copy->set_clone_mode( $mode );

		return $copy;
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
	 * @return array<string, non-empty-list<ProjectionDifference>> By group.
	 */
	private function differing( WC_Cart $cart ): array {
		$off = array();

		foreach ( $cart->cart_contents as $key => $row ) {
			$group      = CartRows::group_of( $row );
			$difference = null === $group ? null : Projection::difference( $cart, $row, $this->rates[ $key ] ?? null );

			if ( null !== $difference ) {
				$off[ $group ][] = $difference;
			}
		}

		return $off;
	}

	/**
	 * @param array<string, non-empty-list<ProjectionDifference>> $off
	 */
	private function keep( array $off ): void {
		$this->off = $off;

		if ( array() === $off ) {
			return;
		}

		// A waiting cart is compared with every page. The same difference is worth one entry.
		$logged = (array) WC()->session->get( self::LOGGED, array() );
		$texts  = array_map( static fn( array $differences ): string => implode( '; ', array_map( static fn( ProjectionDifference $difference ): string => $difference->text(), $differences ) ), $off );

		foreach ( array_diff_assoc( $texts, $logged ) as $group => $text ) {
			wc_get_logger()->error( "The cart calculates another amount for the group $group than its plan. It cannot be ordered like this. Another extension changes the rows. Without coupons, $text.", array( 'source' => 'casoware-custom-choices' ) );
		}

		if ( $texts !== $logged ) {
			WC()->session->set( self::LOGGED, $texts );
		}
	}
}
