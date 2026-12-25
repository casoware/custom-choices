<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Fulfillment;

use Casoware\CustomChoices\ErrorText;
use Casoware\CustomChoices\Storage\Leases;
use Closure;
use Throwable;
use WC_Order;

/**
 * What to pick and to build for an order, with the number of its revision.
 *
 * The number goes up when the content is not the one that was stored with it, whoever notices that first: the end of
 * the request that changed the order, or somebody who prints it. So no two sheets with the same number differ. Under
 * the lease the order is read again, which makes one revision of a change that two requests see.
 */
final readonly class WorkOrders {
	private const LEASE_SECONDS = 30;
	private const WAIT_SECONDS  = 10;

	public function __construct(
		private PickList $list,
		private Leases $leases,
	) {}

	/**
	 * For an order with a status that the shop chose.
	 *
	 * @return OrderSheet Without a revision when it could not be stored, or when the order has another status by now.
	 */
	public function sheet( WC_Order $order ): OrderSheet {
		$sheet  = $this->list->of( $order );
		$stored = WorkOrderRevision::of( $order );

		if ( null !== $stored && $stored->covers( $sheet ) ) {
			return $sheet->at( $stored );
		}

		try {
			return $this->settle( $order->get_id() ) ?? $sheet;
		} catch ( Throwable $error ) {
			wc_get_logger()->error( "The revision of order {$order->get_id()} could not be stored: " . ErrorText::of( $error ), array( 'source' => 'casoware-custom-choices' ) );

			return $sheet;
		}
	}

	/**
	 * Tell others of every revision that they do not know, when the order has a status that the shop chose.
	 *
	 * An order of ordinary products costs nothing but this look at it: it gets its number from who prints it first.
	 *
	 * @param Closure(int): bool $tell Gets the number of the revision. False when it could not.
	 */
	public function announce( int $order_id, Closure $tell ): void {
		$order = wc_get_order( $order_id );

		if ( ! self::is_listed( $order ) || ! $this->list->has_builds( $order ) ) {
			return;
		}

		$stored = WorkOrderRevision::of( $order );

		if ( null === $stored || $stored->announced < $stored->number || ! $stored->covers( $this->list->of( $order ) ) ) {
			$this->settle( $order_id, $tell );
		}
	}

	/**
	 * @param (Closure(int): bool)|null $tell
	 */
	private function settle( int $order_id, ?Closure $tell = null ): ?OrderSheet {
		return $this->leases->hold(
			"work-order:$order_id",
			self::LEASE_SECONDS,
			self::WAIT_SECONDS,
			function () use ( $order_id, $tell ): ?OrderSheet {
				// Another request can have changed the order since this one read it.
				if ( wp_cache_supports( 'flush_runtime' ) ) {
					wp_cache_flush_runtime();
				}

				$order = wc_get_order( $order_id );

				if ( ! self::is_listed( $order ) ) {
					return null;
				}

				$sheet    = $this->list->of( $order );
				$stored   = WorkOrderRevision::of( $order );
				$revision = match ( true ) {
					null === $stored           => WorkOrderRevision::first( $sheet ),
					$stored->covers( $sheet )  => $stored,
					default                    => $stored->next( $sheet ),
				};

				// Before it is stored: twice is better than never.
				if ( null !== $tell && $revision->announced < $revision->number && array() === array_filter( range( $revision->announced + 1, $revision->number ), static fn( int $number ): bool => ! $tell( $number ) ) ) {
					$revision = $revision->told();
				}

				if ( $revision !== $stored ) {
					$revision->write( $order );
					$order->save_meta_data();
				}

				return $sheet->at( $revision );
			}
		);
	}

	/**
	 * @phpstan-assert-if-true WC_Order $order
	 */
	private static function is_listed( mixed $order ): bool {
		return $order instanceof WC_Order && PickOrders::TYPE === $order->get_type() && in_array( $order->get_status(), OrderStatuses::chosen(), true );
	}
}
