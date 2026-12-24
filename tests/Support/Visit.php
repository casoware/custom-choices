<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Support;

use WC_Cart;
use WC_Cart_Fees;
use WC_Cart_Session;
use WC_Customer;
use WC_Session;
use WP_Hook;

/** What WooCommerce keeps in memory about the shopper of one request. */
final class Visit {
	/** Start as this user, with the stored cart. Nothing of the visitor before is stored. */
	public static function start( string $login ): void {
		self::end();
		wp_set_current_user( (int) username_exists( $login ) );
		wc_load_cart();
		WC()->cart->get_cart_from_session();
	}

	/** Drop cart, session and customer together with the hooks that they registered. */
	public static function end(): void {
		foreach ( array( 'session', 'customer', 'cart' ) as $part ) {
			WC()->$part = null; // @phpstan-ignore assign.propertyType, assign.propertyType, assign.propertyType (it starts as null, the stubs leave that out)
		}

		foreach ( $GLOBALS['wp_filter'] as $name => $hook ) {
			if ( ! $hook instanceof WP_Hook ) {
				continue;
			}

			foreach ( $hook->callbacks as $priority => $callbacks ) {
				foreach ( $callbacks as $callback ) {
					$owner = is_array( $callback['function'] ) ? $callback['function'][0] : null;

					if ( $owner instanceof WC_Cart || $owner instanceof WC_Cart_Session || $owner instanceof WC_Cart_Fees || $owner instanceof WC_Session || $owner instanceof WC_Customer ) {
						remove_filter( $name, $callback['function'], $priority );
					}
				}
			}
		}
	}
}
