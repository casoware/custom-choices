<?php
/**
 * Two checkouts at the same moment. Both hooks work in the classic checkout and in the Store API, right before
 * WooCommerce holds the stock of an order, when both have already found the stock sufficient.
 *
 * "meet" makes every checkout wait there until that many have arrived, so that they certainly overlap. Log channel
 * "meet": one entry per checkout with the time of its arrival and of its departure. "no_hold" switches the hold off.
 */

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Doubles;

use WC_Order;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/store.php';

add_filter(
	'woocommerce_order_hold_stock_minutes',
	static function ( int $minutes, WC_Order $order ): int {
		$parties = (int) option( 'meet' );

		if ( $parties > 1 ) {
			meet( $parties, $order->get_id() );
		}

		return '' === option( 'no_hold' ) ? $minutes : 0;
	},
	PHP_INT_MAX,
	2
);

/** Wait for the others. A checkout that waits in vain goes on and says so, and the test fails. */
function meet( int $parties, int $order_id ): void {
	$arrived = microtime( true );
	touch( Log::FOLDER . "/meet-$order_id.log" );
	$there = static fn(): int => count( (array) glob( Log::FOLDER . '/meet-*.log' ) );

	while ( $there() < $parties && microtime( true ) - $arrived < 30 ) {
		usleep( 1000 );
	}

	Log::add(
		'meet',
		array(
			'order'   => $order_id,
			'arrived' => $arrived,
			'left'    => microtime( true ),
			'met'     => $there() >= $parties,
		)
	);
}
