<?php
/**
 * Two refunds of one order at the same moment. Between reading the order and storing the refund, the first one waits
 * until a second process has come as far, or has found the order taken: it tried twice to get the lock of the order.
 *
 * Log channel "race": one entry per refund that was about to be stored, and whether the other process was there.
 */

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Doubles;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/store.php';

if ( 'cli' !== PHP_SAPI && '' !== option( 'refund_race' ) ) {
	add_filter(
		'query',
		static function ( string $query ): string {
			static $tries = 0;

			if ( str_contains( $query, 'cwchoice_locks' ) && str_contains( $query, 'INSERT' ) && str_contains( $query, 'refund:' ) && 2 === ++$tries ) {
				touch( Log::FOLDER . '/race-' . getmypid() . '.log' );
			}

			return $query;
		}
	);

	add_action(
		'woocommerce_create_refund',
		static function (): void {
			touch( Log::FOLDER . '/race-' . getmypid() . '.log' );
			$start = microtime( true );
			$met   = static fn(): bool => count( (array) glob( Log::FOLDER . '/race-*.log' ) ) > 1;

			while ( ! $met() && microtime( true ) - $start < 30 ) {
				usleep( 1000 );
			}

			Log::add( 'race', array( 'met' => $met() ) );
		},
		PHP_INT_MIN
	);
}
