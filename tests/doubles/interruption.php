<?php
/**
 * Failures in the middle of an operation: a product that cannot be added, and a process that dies.
 */

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Doubles;

use Exception;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/store.php';

add_filter(
	'woocommerce_add_cart_item_data',
	static function ( array $data, int $product_id, int $variation_id ): array {
		if ( in_array( (int) option( 'fail_add' ), array_filter( array( $product_id, $variation_id ) ), true ) ) {
			throw new Exception( 'The test store refuses this product.' );
		}

		return $data;
	},
	PHP_INT_MAX,
	3
);

// The web server starts a new process afterwards. The process that runs the tests is never the one to die.
if ( 'cli' !== PHP_SAPI && '' !== option( 'kill_on' ) ) {
	add_filter(
		option( 'kill_on' ),
		static function ( mixed $value = null ): mixed {
			posix_kill( (int) getmypid(), 9 ); // SIGKILL: no shutdown function runs.
			return $value;
		},
		PHP_INT_MIN
	);
}
