<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Fulfillment;

use Automattic\WooCommerce\Enums\OrderStatus;

/**
 * The statuses in which an order is ready to be picked and built, by the setting of the shop. Everybody who lists
 * orders for that asks here.
 */
final class OrderStatuses {
	/** Key in the option `cwchoice_settings`: a list of statuses without `wc-`. */
	public const SETTING = 'fulfillment_statuses';

	private const OPTION = 'cwchoice_settings';

	private const DEFAULT = array( OrderStatus::PROCESSING, OrderStatus::COMPLETED );

	/**
	 * Statuses that the shop does not know any more do not count. When none is left, the default applies, so that a
	 * removed extension does not hide every order.
	 *
	 * @return non-empty-list<string> Without `wc-`.
	 */
	public static function chosen(): array {
		$settings = get_option( self::OPTION );
		$chosen   = is_array( $settings ) ? $settings[ self::SETTING ] ?? null : null;
		$known    = array_map( static fn( string $status ): string => (string) preg_replace( '/^wc-/', '', $status ), array_keys( wc_get_order_statuses() ) );
		$chosen   = is_array( $chosen ) ? array_values( array_intersect( $known, $chosen ) ) : array();

		return array() === $chosen ? self::DEFAULT : $chosen;
	}

	/**
	 * Names of the chosen statuses.
	 *
	 * @return non-empty-array<string, string> By status.
	 */
	public static function names(): array {
		$names = array();

		foreach ( self::chosen() as $status ) {
			$names[ $status ] = wc_get_order_status_name( $status );
		}

		return $names;
	}
}
