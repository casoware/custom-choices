<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Order;

use Casoware\CustomChoices\Cart\EarlierBuild;
use Casoware\CustomChoices\Cart\EarlierBuilds;

/** What a customer chose in an order of their own, from its snapshots. */
final readonly class ReorderSource implements EarlierBuilds {
	public function __construct( private SnapshotRepository $snapshots ) {}

	/**
	 * {@inheritDoc}
	 *
	 * Staff may see every order, and can still only repeat their own.
	 */
	public function find( int $order_id, string $group_id ): ?EarlierBuild {
		$is_own   = is_user_logged_in() && current_user_can( 'order_again', $order_id ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Of WooCommerce.
		$snapshot = $is_own ? self::complete( $this->snapshots->for_user( $order_id, $group_id ) ) : null;
		$order    = null === $snapshot ? false : wc_get_order( $order_id );

		return null === $snapshot || false === $order ? null : new EarlierBuild(
			$order->get_order_number(),
			$snapshot->selection(),
			$snapshot->data['currency'],
			$snapshot->data['decimals'],
			$snapshot->data['taxIncluded'],
			array_values( $snapshot->lines() ),
			$snapshot->answers()
		);
	}

	/** The parts of a record that only another purchase needs. Without one of them it counts as unreadable. */
	private static function complete( ?Snapshot $snapshot ): ?Snapshot {
		if ( null === $snapshot || ! is_array( $snapshot->data['selection'] ?? null ) || ! is_bool( $snapshot->data['taxIncluded'] ?? null ) ) {
			return null;
		}

		foreach ( $snapshot->lines() as $line ) {
			if ( ! is_string( $line['node'] ?? null ) || ! is_int( $line['amount'] ?? null ) || ! is_array( $line['product']['attributes'] ?? null ) ) {
				return null;
			}
		}

		return $snapshot;
	}
}
