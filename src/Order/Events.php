<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Order;

use Casoware\CustomChoices\ErrorText;
use Throwable;
use WC_Order;

/**
 * Tells other plugins that a configured product was recorded with an order: `cwchoice_group_recorded_v1`, once for
 * each group and revision.
 *
 * The checkout only schedules an action, so nothing that a listener does can disturb the purchase. The order notes what
 * was scheduled, which keeps a second attempt to pay from telling it again. When a listener fails, the event is
 * sent again later, to all of them: a consumer has to look at `event_id`, which is always the same for one event.
 */
final readonly class Events {
	/** The hook for other plugins. */
	public const RECORDED = 'cwchoice_group_recorded_v1';

	/** Action of Action Scheduler: order, group, revision, number of the attempt. */
	public const DELIVER = 'cwchoice_deliver_recorded';

	/** Order metadata: the revision that was scheduled, by group. */
	private const NOTED = '_cwchoice_recorded';

	public function __construct( private SnapshotRepository $snapshots ) {}

	public function register(): void {
		// The order is stored, and is no draft any more. The payment comes next, and can be repeated.
		add_action( 'woocommerce_checkout_order_processed', array( $this, 'schedule' ), 10, 1 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'schedule' ), 10, 1 );

		add_action( self::DELIVER, array( $this, 'deliver' ), 10, 4 );
	}

	/** An order must not fail because of this. */
	public function schedule( mixed $order ): void {
		try {
			$order = $order instanceof WC_Order ? $order : wc_get_order( $order );

			if ( ! $order instanceof WC_Order ) {
				return;
			}

			$noted = $order->get_meta( self::NOTED );
			$noted = is_array( $noted ) ? $noted : array();
			$now   = array();

			foreach ( array_keys( $this->snapshots->items( $order ) ) as $group ) {
				$snapshot = $this->snapshots->read( $order, (string) $group );

				// Twice is better than never, so the note comes last.
				if ( null !== $snapshot && $snapshot->group_revision() !== ( $noted[ $group ] ?? null ) && 0 !== as_enqueue_async_action( self::DELIVER, array( $order->get_id(), (string) $group, $snapshot->group_revision(), 1 ), Delivery::GROUP ) ) {
					$now[ $group ] = $snapshot->group_revision();
				}
			}

			if ( array() !== $now ) {
				$order->update_meta_data( self::NOTED, $now + $noted );
				$order->save_meta_data();
			}
		} catch ( Throwable $error ) {
			wc_get_logger()->error( 'The recorded products of an order could not be announced: ' . ErrorText::of( $error ), array( 'source' => Delivery::GROUP ) );
		}
	}

	/**
	 * @throws Throwable When a listener does.
	 */
	public function deliver( int $order_id, string $group_id, int $revision, int $attempt ): void {
		$order    = wc_get_order( $order_id );
		$snapshot = $order instanceof WC_Order ? $this->snapshots->read( $order, $group_id ) : null;

		// The order or this revision is gone. There is nothing left to tell.
		if ( ! $order instanceof WC_Order || $snapshot?->group_revision() !== $revision ) {
			return;
		}

		Delivery::attempt(
			self::DELIVER,
			array( $order_id, $group_id, $revision ),
			$attempt,
			fn() => do_action(
				self::RECORDED, // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- It has the prefix.
				array(
					'event_id'       => Delivery::id( self::RECORDED, $order_id, $group_id, $revision ),
					'site_id'        => get_current_blog_id(),
					'order_id'       => $order_id,
					'group_id'       => $group_id,
					'group_revision' => $revision,
					'item_ids'       => array_values( array_map( static fn( $item ): int => $item->get_id(), $this->snapshots->items( $order )[ $group_id ] ?? array() ) ),
				)
			)
		);
	}
}
