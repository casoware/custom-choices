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

			return $work();
		} finally {
			self::enter( ...$before );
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
