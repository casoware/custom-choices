<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Refund;

use WC_Meta_Data;
use WC_Order;

/**
 * The attempts of an order that nobody has settled. Each has a metadata row of its own, so that no write can undo
 * another one. Pass an order that was just read: only its rows are written, and nothing else of it.
 */
final class Attempts {
	public const KEY = '_cwchoice_refund_attempt';

	/** Order metadata: ID of the last attempt that became a refund. It stays when somebody deletes that refund. */
	public const LAST = '_cwchoice_refund_last';

	/**
	 * @return list<Attempt> Oldest first.
	 */
	public static function of( WC_Order $order ): array {
		return array_values( array_filter( array_map( static fn( WC_Meta_Data $row ): ?Attempt => Attempt::from( $row->get_data()['value'] ), self::rows( $order ) ) ) );
	}

	/** Add an attempt, or replace what is stored of it. */
	public static function write( WC_Order $order, Attempt $attempt ): void {
		$row = self::row( $order, $attempt->id );

		// Without the ID of a row, update_meta_data() would delete every other attempt.
		if ( 0 === $row ) {
			$order->add_meta_data( self::KEY, $attempt->to_json() );
		} else {
			$order->update_meta_data( self::KEY, $attempt->to_json(), $row );
		}

		$order->save_meta_data();
	}

	public static function remove( WC_Order $order, string $id ): void {
		$row = self::row( $order, $id );

		if ( 0 !== $row ) {
			$order->delete_meta_data_by_mid( $row );
			$order->save_meta_data();
		}
	}

	/** Its refund is complete. Whoever confirms a preview from before does not get another one. */
	public static function complete( WC_Order $order, string $id ): void {
		$order->update_meta_data( self::LAST, $id );
		$order->save_meta_data();
		self::remove( $order, $id );
	}

	/** ID of the metadata row of an attempt; 0 without one. */
	private static function row( WC_Order $order, string $id ): int {
		foreach ( self::rows( $order ) as $row ) {
			if ( Attempt::from( $row->get_data()['value'] )?->id === $id ) {
				return (int) $row->get_data()['id'];
			}
		}

		return 0;
	}

	/**
	 * @return list<WC_Meta_Data>
	 */
	private static function rows( WC_Order $order ): array {
		return array_values( array_filter( $order->get_meta_data(), static fn( WC_Meta_Data $row ): bool => self::KEY === $row->get_data()['key'] ) );
	}
}
