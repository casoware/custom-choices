<?php
/**
 * Two listeners of the recorded-group event. Log channel "recorded-group": every delivery, with "duplicate"
 * when the consumer had already taken the event. The consumer comes first, so that a failing listener makes
 * Action Scheduler deliver an event that the consumer already has.
 */

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Doubles;

use RuntimeException;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/store.php';

add_action(
	'cwchoice_group_recorded_v1',
	static function ( array $event ): void {
		if ( '' !== option( 'consumer' ) ) {
			$taken = in_array( $event['event_id'], array_column( Log::read( 'recorded-group' ), 'event_id' ), true );
			Log::add( 'recorded-group', array_merge( $event, array( 'duplicate' => $taken ) ) );
		}
	},
	10
);

add_action(
	'cwchoice_group_recorded_v1',
	static function (): void {
		if ( 'throws' === option( 'listener' ) ) {
			throw new RuntimeException( 'The test listener failed.' );
		}
	},
	20
);
