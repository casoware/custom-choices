<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Catalog;

use Closure;
use WC_Customer;
use WP_User;

/**
 * Looks at the shop with the eyes of somebody else: a visitor who is not logged in, or who has some role.
 *
 * Prices and taxes depend on the current user, the customer and the cart, also in extensions. All of them are replaced
 * while the work runs, and put back whatever happens. The visitor has the role for the price lists only, none of its
 * capabilities, so nobody gets to see or do more this way.
 */
final class Shopper {
	/** The transients of WooCommerce for one product that depend on who asks. */
	private const PER_PRODUCT = '/^wc_(var_prices|product_children)_\d+$/D';

	/** The feature of WooCommerce that hands out one object per product and request. */
	private const SHARED_OBJECTS = 'pre_option_woocommerce_feature_product_instance_caching_enabled';

	/**
	 * @template T
	 * @param string       $role Name of a role; empty for a guest.
	 * @param Closure(): T $work It must not write anything.
	 * @return T
	 */
	public static function with_role( string $role, Closure $work ): mixed {
		$shop   = WC();
		$before = array( $GLOBALS['current_user'] ?? null, $shop->customer, $shop->cart, $shop->session );

		$visitor        = new WP_User( 0 );
		$visitor->roles = '' === $role ? array() : array( $role );

		try {
			self::enter( $visitor, null, null, null );

			$customer = new WC_Customer();
			$location = wc_get_customer_default_location();
			$customer->set_billing_location( $location['country'], $location['state'] );
			$customer->set_shipping_location( $location['country'], $location['state'] );
			$shop->customer = $customer;

			return self::apart( $work );
		} finally {
			self::enter( ...$before );
		}
	}

	/**
	 * Keep what the work finds out about products away from everybody else.
	 *
	 * WooCommerce stores the price range of a variable product, and which of its variations are visible, for all
	 * visitors. It tells roles apart only when the extension that changes the prices thinks of it. Here the range gets a
	 * key that nobody else has, so it is neither found by others nor taken from them, and what was stored is deleted
	 * for just these products. Product objects are not shared either.
	 *
	 * @template T
	 * @param Closure(): T $work
	 * @return T
	 */
	private static function apart( Closure $work ): mixed {
		$visit  = wp_generate_uuid4();
		$stored = array();
		$mark   = static fn( mixed $hash ): array => array( $hash, $visit );
		$own    = static fn(): string => 'no';
		$note   = static function ( string $name ) use ( &$stored ): void {
			if ( 1 === preg_match( self::PER_PRODUCT, $name ) ) {
				$stored[ $name ] = $name;
			}
		};

		add_filter( 'woocommerce_get_variation_prices_hash', $mark, PHP_INT_MAX );
		add_filter( self::SHARED_OBJECTS, $own, PHP_INT_MAX );
		add_action( 'set_transient', $note );

		try {
			return $work();
		} finally {
			remove_filter( 'woocommerce_get_variation_prices_hash', $mark, PHP_INT_MAX );
			remove_filter( self::SHARED_OBJECTS, $own, PHP_INT_MAX );
			remove_action( 'set_transient', $note );
			array_map( delete_transient( ... ), $stored );
		}
	}

	private static function enter( ?WP_User $user, ?WC_Customer $customer, ?\WC_Cart $cart, ?\WC_Session $session ): void {
		// wp_set_current_user() would tell every extension that somebody logged in.
		$GLOBALS['current_user'] = $user; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Only for the work, see above.

		$shop           = WC();
		$shop->customer = $customer;
		$shop->cart     = $cart;
		$shop->session  = $session;
	}
}
