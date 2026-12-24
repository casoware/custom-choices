<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Refund;

use Casoware\CustomChoices\Engine\Json;
use Casoware\CustomChoices\Order\Snapshot;
use Casoware\CustomChoices\Order\SnapshotRepository;
use WC_Order;

/**
 * The schedules of an order, one for each group. They are written with the snapshots, in both checkouts, and stay as
 * they are when a later version of the plugin divides amounts in another way.
 */
final readonly class ScheduleRepository {
	public const KEY = '_cwchoice_refunds';

	/** Of the format. A new key does not raise it; a changed or removed one does. */
	private const SCHEMA = 1;

	public function __construct( private SnapshotRepository $snapshots ) {}

	/** To be called after Order\Recorder::register(), which uses the same place. */
	public function register(): void {
		add_action( 'woocommerce_checkout_create_order', array( $this, 'record' ), PHP_INT_MAX );
		add_action( 'woocommerce_store_api_checkout_update_order_meta', array( $this, 'record' ), PHP_INT_MAX );
	}

	/** WooCommerce creates the items of an unpaid order again, so this replaces what an earlier attempt wrote. */
	public function record( WC_Order $order ): void {
		$groups = array();

		foreach ( array_keys( $this->snapshots->items( $order ) ) as $group ) {
			$snapshot = $this->snapshots->read( $order, $group );
			$schedule = null === $snapshot ? null : Schedule::of( $snapshot );

			if ( null !== $schedule ) {
				$groups[ $group ] = $schedule->to_array();
			}
		}

		if ( array() === $groups ) {
			$order->delete_meta_data( self::KEY );
			return;
		}

		$order->update_meta_data(
			self::KEY,
			Json::canonical(
				array(
					'schema' => self::SCHEMA,
					'groups' => $groups,
				)
			)
		);
	}

	/**
	 * The schedule of a group. An order from before there were schedules gets the one it would have been given.
	 *
	 * @return Schedule|null Null when the amounts of the group are not known exactly.
	 */
	public function read( WC_Order $order, Snapshot $snapshot ): ?Schedule {
		$json = $order->get_meta( self::KEY );
		$data = is_string( $json ) ? json_decode( $json, true ) : null;

		if ( ! is_array( $data ) ) {
			return Schedule::of( $snapshot );
		}

		$is_known = ( $data['schema'] ?? null ) === self::SCHEMA && is_array( $data['groups'] ?? null );

		return $is_known ? Schedule::from( $snapshot->group_id(), $data['groups'][ $snapshot->group_id() ] ?? null ) : null;
	}
}
