<?php
/**
 * The function for other plugins. It is there from `plugins_loaded` at priority 20 on, when the shop meets the
 * requirements of the plugin.
 */

declare( strict_types=1 );

use Casoware\CustomChoices\Order\RecordedGroup;
use Casoware\CustomChoices\Order\SnapshotRepository;

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'cwchoice_get_recorded_group' ) ) {
	/**
	 * A configured product in an order: its products with their units, and the public answers.
	 *
	 * In a request, the user has to be the customer of the order or staff who may edit orders. A scheduled action needs
	 * no user.
	 *
	 * @param int    $order_id From the event `cwchoice_group_recorded_v1`, or any other order.
	 * @param string $group_id The same.
	 * @return array<string, mixed>|null See the documentation. Null when there is none, or none for this user.
	 */
	function cwchoice_get_recorded_group( int $order_id, string $group_id ): ?array {
		return ( new RecordedGroup( new SnapshotRepository() ) )->get( $order_id, $group_id );
	}
}
