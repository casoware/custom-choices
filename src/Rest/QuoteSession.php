<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Rest;

use WC_Session_Handler;

/**
 * The WooCommerce session of whoever calls a route of this plugin. WooCommerce loads none for them.
 */
final class QuoteSession {
	/**
	 * Load the session and the cart, if the caller has any, to read them. This request will not store them: a quote
	 * that ends after a purchase must not put the older cart back.
	 */
	public static function open(): void {
		/** @var \WC_Session|null $session The stubs leave out that it can be missing. */
		$session = WC()->session;

		if ( null !== $session || ! self::is_safe() ) {
			return;
		}

		wc_load_cart();
		remove_action( 'shutdown', array( WC()->session, 'save_data' ), 20 );
	}

	/**
	 * Whether the session belongs to the current user. Without the REST nonce WordPress takes a customer for a guest,
	 * and WooCommerce deletes the session and the cart of a customer when a guest comes with their cookie.
	 */
	private static function is_safe(): bool {
		$cookie   = ( new WC_Session_Handler() )->get_session_cookie();
		$owner    = is_array( $cookie ) ? (string) $cookie[0] : '';
		$is_guest = str_starts_with( $owner, 't_' );

		return is_user_logged_in() ? $is_guest || '' === $owner || (string) get_current_user_id() === $owner : $is_guest;
	}
}
