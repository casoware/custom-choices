<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Privacy;

use WC_Order;
use WP_User;

/** The orders of whoever uses an email address, as the export and the erasure of WooCommerce find them. */
final class CustomerOrders {
	/** Orders of one step of an export or an erasure. */
	public const PAGE = 10;

	/**
	 * @param int $page From 1.
	 * @return list<WC_Order>
	 */
	public static function page( string $email, int $page ): array {
		$user   = get_user_by( 'email', $email );
		$orders = wc_get_orders(
			array(
				'type'     => 'shop_order',
				'limit'    => self::PAGE,
				'page'     => $page,
				'customer' => $user instanceof WP_User ? array( $email, $user->ID ) : array( $email ),
			)
		);

		return is_array( $orders ) ? array_values( $orders ) : array();
	}
}
