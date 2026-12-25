<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Fulfillment;

use Automattic\WooCommerce\Enums\OrderStatus;
use Casoware\CustomChoices\Settings;

/**
 * The statuses in which an order is ready to be picked and built, by the setting of the shop. Everybody who lists
 * orders for that asks here.
 */
final class OrderStatuses {
	private const DEFAULT = array( OrderStatus::PROCESSING, OrderStatus::COMPLETED );

	/**
	 * Statuses that the shop does not know any more do not count. When none is left, the default applies, so that a
	 * removed extension does not hide every order.
	 *
	 * @return non-empty-list<string> Without `wc-`.
	 */
	public static function chosen(): array {
		$chosen = array_values( array_intersect( array_keys( self::all() ), Settings::load()->fulfillment_statuses ) );

		return array() === $chosen ? self::DEFAULT : $chosen;
	}

	/**
	 * What the shop can choose from.
	 *
	 * @return array<string, string> Names by status without `wc-`.
	 */
	public static function all(): array {
		$names = array();

		foreach ( wc_get_order_statuses() as $status => $name ) {
			$names[ (string) preg_replace( '/^wc-/', '', $status ) ] = $name;
		}

		return $names;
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
