<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Fulfillment;

use Generator;
use WC_Order;

/** Finds the orders to pick. Refunds and other records that WooCommerce keeps like orders are none. */
final readonly class PickOrders {
	/** Orders that one page shows. */
	public const PAGE = 100;

	public const TYPE = 'shop_order';

	/** After so many orders the cache of the request is emptied, so that a long file needs no more memory than a short one. */
	private const CHUNK = 50;

	public function __construct( private WorkOrders $work_orders ) {}

	/**
	 * The orders that wait, the oldest first.
	 *
	 * @param list<string> $statuses Without `wc-`; those that the shop did not choose are ignored.
	 * @return list<int>
	 */
	public function waiting( array $statuses ): array {
		return array_map( intval( ... ), (array) wc_get_orders( self::query( $statuses ) + array( 'limit' => -1 ) ) );
	}

	/**
	 * One page of waiting().
	 *
	 * @param list<string> $statuses
	 * @param int          $page     From 1.
	 * @return array{ids: list<int>, total: int}
	 */
	public function page( array $statuses, int $page ): array {
		$found = wc_get_orders(
			self::query( $statuses ) + array(
				'limit'    => self::PAGE,
				'paged'    => $page,
				'paginate' => true,
			)
		);

		return array(
			'ids'   => array_map( intval( ... ), $found->orders ),
			'total' => (int) $found->total,
		);
	}

	/**
	 * What to pick for each of these orders. One that cannot be listed says why.
	 *
	 * @param list<int> $ids
	 * @return Generator<int, OrderSheet|Unlisted>
	 */
	public function sheets( array $ids ): Generator {
		$allowed = OrderStatuses::chosen();

		foreach ( $ids as $position => $id ) {
			$order = wc_get_order( $id );

			if ( ! $order instanceof WC_Order || self::TYPE !== $order->get_type() ) {
				yield new Unlisted( (string) $id, '' );
			} elseif ( ! in_array( $order->get_status(), $allowed, true ) ) {
				yield new Unlisted( (string) $order->get_order_number(), $order->get_status() );
			} else {
				yield $this->work_orders->sheet( $order );
			}

			if ( 0 === ( $position + 1 ) % self::CHUNK && wp_cache_supports( 'flush_runtime' ) ) {
				wp_cache_flush_runtime();
			}
		}
	}

	/**
	 * @param list<string> $statuses
	 * @return array<string, mixed>
	 */
	private static function query( array $statuses ): array {
		$chosen = OrderStatuses::chosen();
		$wanted = array_values( array_intersect( $chosen, $statuses ) );

		return array(
			'type'    => self::TYPE,
			// Without a status WooCommerce would find every order.
			'status'  => array_map( static fn( string $status ): string => "wc-$status", array() === $wanted ? $chosen : $wanted ),
			'orderby' => 'ID',
			'order'   => 'ASC',
			'return'  => 'ids',
		);
	}
}
