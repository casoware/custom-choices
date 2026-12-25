<?php
/**
 * The function for other plugins. It is there from `plugins_loaded` at priority 20 on, when the shop meets the
 * requirements of the plugin.
 */

declare( strict_types=1 );

use Casoware\CustomChoices\Fulfillment\PickList;
use Casoware\CustomChoices\Fulfillment\PickOrders;
use Casoware\CustomChoices\Fulfillment\WorkOrder;
use Casoware\CustomChoices\Fulfillment\WorkOrders;
use Casoware\CustomChoices\Order\SnapshotRepository;
use Casoware\CustomChoices\Storage\Leases;

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'cwchoice_get_work_order' ) ) {
	/**
	 * What to pick and to build for an order, the same as `GET orders/{id}/builds` of the REST API answers.
	 *
	 * In a request, the user has to be staff who may edit the order. A scheduled action needs no user.
	 *
	 * @param int $order_id From the event `cwchoice_work_order_v1`, or any other order.
	 * @return array<string, mixed>|null See the documentation. Null when there is none, when the status of the order is
	 *                                   none of those for pick lists, or when it is not for this user.
	 */
	function cwchoice_get_work_order( int $order_id ): ?array {
		if ( ! WorkOrder::is_allowed( $order_id ) ) {
			return null;
		}

		$work_order = ( new WorkOrder( new PickOrders( new WorkOrders( new PickList( new SnapshotRepository() ), new Leases() ) ) ) )->get( $order_id );

		return is_array( $work_order ) ? $work_order : null;
	}
}
