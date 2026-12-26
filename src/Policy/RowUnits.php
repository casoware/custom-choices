<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Policy;

use WC_Cart;

/**
 * Asks PurchaseGuard for the units that a row without a group gets, wherever they come from: an add, one more add of
 * what is there, or another number in the cart.
 *
 * Fewer units are always accepted, whatever a rule says about them: a shopper must be able to go back, and both checkouts
 * ask again.
 */
final class RowUnits {
	/** @var array{int, int, int|float}|null What is being added: product, variation or 0, and units. */
	private ?array $adding = null;

	/** @var array{string, float}|null Cart key and units that were accepted a moment ago, for the next step of the same change. */
	private ?array $accepted = null;

	public function __construct( private readonly PurchaseGuard $guard ) {}

	public function register(): void {
		// Right after PurchaseGuard. The cart then asks for the key of the row, and that names the one that the units join.
		add_filter( 'woocommerce_add_cart_item_data', array( $this, 'start_add' ), 1001, 4 );
		add_filter( 'woocommerce_cart_id', array( $this, 'check_add' ), PHP_INT_MAX, 3 );
		add_filter( 'woocommerce_add_cart_item', array( $this, 'check_new' ), PHP_INT_MAX, 2 );

		add_filter( 'woocommerce_update_cart_validation', array( $this, 'validate' ), 10, 4 );
		add_action( 'woocommerce_after_cart_item_quantity_update', array( $this, 'check_change' ), 10, 4 );
	}

	/** Without a word about units it is one, as everywhere in WooCommerce. */
	public function start_add( mixed $data, mixed $product_id, mixed $variation_id = 0, mixed $quantity = 1 ): mixed {
		$this->adding = is_array( $data ) && array_key_exists( 'cwchoice', $data ) ? null : array( (int) $product_id, (int) $variation_id, is_numeric( $quantity ) ? (float) $quantity : 1 );

		return $data;
	}

	/**
	 * @param mixed $key Of the row that the product gets, or has.
	 * @throws Denial When the row may not have so many units.
	 */
	public function check_add( mixed $key, mixed $product_id, mixed $variation_id = 0 ): mixed {
		$adding       = $this->adding;
		$this->adding = null;

		if ( null !== $adding && is_string( $key ) && array( (int) $product_id, (int) $variation_id ) === array( $adding[0], $adding[1] ) ) {
			$units   = $adding[2] + ( WC()->cart->cart_contents[ $key ]['quantity'] ?? 0 );
			$refusal = $this->guard->refuse_units( $adding[0], $adding[1], $units );

			if ( null !== $refusal ) {
				throw $refusal;
			}

			$this->accepted = array( $key, (float) $units );
		}

		return $key;
	}

	/**
	 * WooCommerce can have made another number of it, such as the smallest one that it sells.
	 *
	 * @param mixed $row About to go into the cart.
	 * @throws Denial When it may not have so many units.
	 */
	public function check_new( mixed $row, mixed $key ): mixed {
		if ( ! is_array( $row ) || array_key_exists( 'cwchoice', $row ) || $this->is_accepted( (string) $key, $row['quantity'] ?? 1 ) ) {
			return $row;
		}

		$refusal = $this->guard->refuse_units( (int) ( $row['product_id'] ?? 0 ), (int) ( $row['variation_id'] ?? 0 ), $row['quantity'] ?? 1 );

		return null === $refusal ? $row : throw $refusal;
	}

	/**
	 * The form of the classic cart. A row for which this is false keeps its number.
	 *
	 * @param mixed $row Of the cart.
	 */
	public function validate( mixed $passed, mixed $key, mixed $row, mixed $quantity ): mixed {
		if ( ! $passed || ! is_array( $row ) || ! is_numeric( $quantity ) || ! self::is_more( $row, (float) $quantity, (float) $row['quantity'] ) ) {
			return $passed;
		}

		$refusal = $this->guard->refuse_units( (int) $row['product_id'], (int) $row['variation_id'], (float) $quantity );

		if ( null === $refusal ) {
			$this->accepted = array( (string) $key, (float) $quantity );

			return $passed;
		}

		wc_add_notice( self::named( $row, $refusal ), 'error' );

		return false;
	}

	/**
	 * Every other way to another number. The row gets its old one back.
	 *
	 * @throws Denial In the Store API.
	 */
	public function check_change( string $key, int|float $quantity, int|float $old_quantity, WC_Cart $cart ): void {
		$row = $cart->cart_contents[ $key ];

		if ( ! self::is_more( $row, $quantity, $old_quantity ) || $this->is_accepted( $key, $quantity ) ) {
			return;
		}

		$refusal = $this->guard->refuse_units( (int) $row['product_id'], (int) $row['variation_id'], $quantity );

		if ( null === $refusal ) {
			return;
		}

		$cart->cart_contents[ $key ]['quantity'] = $old_quantity;

		if ( 'store-api' === $cart->cart_context ) {
			throw $refusal;
		}

		wc_add_notice( self::named( $row, $refusal ), 'error' );
	}

	/** WooCommerce passes two of these places for one change. The first one asks, and the second one uses the answer up. */
	private function is_accepted( string $key, int|float $units ): bool {
		$accepted       = $this->accepted;
		$this->accepted = null;

		return array( $key, (float) $units ) === $accepted;
	}

	/**
	 * Whether a row without a group gets more units.
	 *
	 * @param array<string, mixed> $row
	 */
	private static function is_more( array $row, int|float $quantity, int|float $old_quantity ): bool {
		return ! array_key_exists( 'cwchoice', $row ) && $quantity > $old_quantity;
	}

	/**
	 * @param array<string, mixed> $row
	 */
	private static function named( array $row, Denial $refusal ): string {
		/* translators: 1: name of a product, 2: what is wrong with it. */
		return esc_html( sprintf( __( '"%1$s": %2$s', 'casoware-custom-choices' ), $row['data']->get_name(), $refusal->getMessage() ) );
	}
}
