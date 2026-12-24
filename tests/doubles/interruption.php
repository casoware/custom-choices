<?php
/**
 * Failures in the middle of a request: a product that cannot be added, a process that dies, a database connection that
 * is lost, and a request that waits until a test lets it go on.
 *
 * The points are hooks, or statements that contain a text. A test that needs an order of events waits for the log
 * channels "paused" (the request is at its point) and "lease" (one entry per attempt to get the cart of a session),
 * and never for a time.
 */

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Doubles;

use Exception;
use mysqli;
use RuntimeException;
use wpdb;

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

/** Once in this process, right before the first statement that contains the text. Nothing without a text. */
function before_statement( string $text, callable $work ): void {
	if ( '' === $text ) {
		return;
	}

	add_filter(
		'query',
		static function ( string $query ) use ( $text, $work, &$is_over ): string {
			if ( ! $is_over && str_contains( $query, $text ) ) {
				$is_over = true;
				$work();
			}

			return $query;
		},
		PHP_INT_MAX
	);
}

/** Only the first request that comes here waits. One that waits in vain goes on and says so, and the test fails. */
function pause(): void {
	$arrived = @fopen( Log::FOLDER . '/paused.log', 'x' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- It exists for every other request.

	if ( false === $arrived ) {
		return;
	}

	$start = microtime( true );
	Log::add( 'paused', array( 'event' => 'arrived' ) );

	while ( ! is_file( Log::FOLDER . '/go.log' ) && microtime( true ) - $start < 30 ) {
		usleep( 1000 );
		clearstatcache();
	}

	Log::add( 'paused', array( 'event' => is_file( Log::FOLDER . '/go.log' ) ? 'left' : 'in vain' ) );
}

/** The server ends the connection of WordPress, as in a restart. */
function drop_connection(): void {
	$own   = $GLOBALS['wpdb']->__get( 'dbh' );
	$other = new wpdb( constant( 'DB_USER' ), constant( 'DB_PASSWORD' ), constant( 'DB_NAME' ), constant( 'DB_HOST' ) );

	if ( ! $own instanceof mysqli || false === $other->query( 'KILL ' . mysqli_thread_id( $own ) ) ) { // phpcs:ignore WordPress.DB -- WordPress does not tell the number.
		throw new RuntimeException( 'The connection was not ended.' );
	}

	Log::add( 'dropped', array( 'event' => 'dropped' ) );
}

// The web server starts a new process afterwards. The process that runs the tests is never the one to die.
if ( 'cli' !== PHP_SAPI ) {
	$die = static function ( mixed $value = null ): mixed {
		Log::add( 'killed', array( 'process' => getmypid() ) );
		posix_kill( (int) getmypid(), 9 ); // SIGKILL: no shutdown function runs.
		return $value;
	};

	if ( '' !== option( 'kill_on' ) ) {
		add_filter( option( 'kill_on' ), $die, PHP_INT_MIN );
	}

	if ( '' !== option( 'pause_on' ) ) {
		add_filter(
			option( 'pause_on' ),
			static function ( mixed $value = null ): mixed {
				pause();
				return $value;
			},
			PHP_INT_MIN
		);
	}

	before_statement( option( 'kill_before' ), $die );
	before_statement( option( 'pause_before' ), pause( ... ) );
	before_statement( option( 'drop_before' ), drop_connection( ... ) );

	add_filter(
		'query',
		static function ( string $query ): string {
			if ( str_starts_with( $query, 'INSERT INTO' ) && str_contains( $query, 'cwchoice_locks' ) && str_contains( $query, "'session:" ) ) {
				Log::add( 'lease', array( 'process' => getmypid() ) );
			}

			return $query;
		}
	);
}
