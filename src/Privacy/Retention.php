<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Privacy;

use Casoware\CustomChoices\Clock;
use Casoware\CustomChoices\Order\SnapshotRepository;
use Casoware\CustomChoices\Settings;
use WC_Order;

/** Takes private answers out of finished orders after as many days as the settings say. */
final readonly class Retention {
	/** Statuses after which nobody makes or ships anything any more. */
	private const FINISHED = array( 'completed', 'refunded', 'cancelled', 'failed' );

	/** Orders of one query, and queries of one day. What is left is for the next day. */
	private const BATCH   = 50;
	private const BATCHES = 20;

	public function __construct( private SnapshotRepository $snapshots ) {}

	public function run(): void {
		$days = Settings::load()->keep_private_days;

		for ( $batch = 0; null !== $days && $batch < self::BATCHES; $batch++ ) {
			$orders = $this->due( Clock::now()->getTimestamp() - $days * DAY_IN_SECONDS );

			foreach ( $orders as $order ) {
				if ( ! $this->snapshots->forget_private( $order ) ) {
					wc_get_logger()->error( "The private answers in the order {$order->get_id()} could not be removed, because its choices cannot be read.", array( 'source' => 'casoware-custom-choices' ) );
					// Once is enough, and the next batch goes on after it.
					$order->update_meta_data( SnapshotRepository::HAS_PRIVATE, 'unreadable' );
				}

				$order->save();
			}

			if ( count( $orders ) < self::BATCH ) {
				break;
			}
		}
	}

	/**
	 * @return list<WC_Order>
	 */
	private function due( int $before ): array {
		$orders = wc_get_orders(
			array(
				'type'         => 'shop_order',
				'status'       => self::FINISHED,
				'date_created' => "<$before",
				'limit'        => self::BATCH,
				'orderby'      => 'ID',
				'order'        => 'ASC',
				'meta_key'     => SnapshotRepository::HAS_PRIVATE, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Once a day, and only orders with private answers have it.
				'meta_value'   => 'yes', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- As above.
			)
		);

		return is_array( $orders ) ? array_values( $orders ) : array();
	}
}
