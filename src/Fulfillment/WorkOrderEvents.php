<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Fulfillment;

use Casoware\CustomChoices\Clock;
use Casoware\CustomChoices\ErrorText;
use Casoware\CustomChoices\Order\Delivery;
use Casoware\CustomChoices\Storage\Maintenance;
use Generator;
use RuntimeException;
use Throwable;
use WC_Order;
use WC_Order_Refund;

/**
 * Tells other plugins what to pick and to build, and every correction of it: `cwchoice_work_order_v1`, once for each
 * revision of an order with a configured product. The plugin itself sends nothing to anybody.
 *
 * Whatever changes an order is noticed when it is stored, and looked at when the request ends. By then the order is
 * complete, and a payment that was repeated or a new status has changed nothing. A request that ends before that tells
 * nobody, so the daily job looks once more at every order that was changed lately.
 */
final class WorkOrderEvents {
	/** The hook for other plugins. */
	public const EVENT = 'cwchoice_work_order_v1';

	/** Action of Action Scheduler: order, revision, number of the attempt. */
	public const DELIVER = 'cwchoice_deliver_work_order';

	/** The daily job can be late. */
	private const LATELY = 2 * DAY_IN_SECONDS;

	/** After so many orders the cache of the request is emptied. */
	private const CHUNK = 50;

	/** @var array<int, true> IDs of the orders that were stored in this request. */
	private array $changed = array();

	public function __construct( private readonly WorkOrders $work_orders ) {}

	public function register(): void {
		add_action( 'woocommerce_after_order_object_save', array( $this, 'see_order' ) );
		add_action( 'woocommerce_after_order_refund_object_save', array( $this, 'see_order' ) );
		add_action( 'woocommerce_order_refund_deleted', array( $this, 'see' ) );

		// Items can be stored without their order.
		add_action( 'woocommerce_new_order_item', array( $this, 'see_item' ), 10, 3 );
		add_action( 'woocommerce_update_order_item', array( $this, 'see_item' ), 10, 3 );
		add_action( 'woocommerce_before_delete_order_item', array( $this, 'see_item' ) );

		// Before Action Scheduler looks for work.
		add_action( 'shutdown', array( $this, 'check' ), 5 );

		add_action( self::DELIVER, array( $this, 'deliver' ), 10, 3 );

		// Behind everything else, because it can take a while.
		add_action( Maintenance::CLEANUP, array( $this, 'catch_up' ), 20 );
	}

	/** Look at this order at the end of the request. */
	public function see( mixed $order_id ): void {
		$this->changed[ (int) $order_id ] = true;
	}

	/** An order, or a refund, which belongs to one. */
	public function see_order( mixed $order ): void {
		if ( $order instanceof WC_Order ) {
			$this->see( $order->get_id() );
		} elseif ( $order instanceof WC_Order_Refund ) {
			$this->see( $order->get_parent_id() );
		}
	}

	public function see_item( mixed $item_id, mixed $item = null, mixed $order_id = null ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClassBeforeLastUsed, Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- The order is given.
		$this->see( $order_id ?? wc_get_order_id_by_order_item_id( (int) $item_id ) );
	}

	/** The order itself is stored. Whatever goes wrong here is found when somebody prints it. */
	public function check(): void {
		$ids           = array_keys( $this->changed );
		$this->changed = array();

		$this->announce( $ids );
	}

	/** What a request that was interrupted has left untold. Whatever was told already stays as it is. */
	public function catch_up(): void {
		wc_set_time_limit();
		$this->announce( self::changed_lately() );
	}

	/**
	 * Orders that were changed lately, or that have such a refund. Each refund is read on its own, because all of them
	 * together can need a lot of memory.
	 *
	 * @return Generator<int, int> IDs. An order can come twice.
	 */
	private static function changed_lately(): Generator {
		$query = array(
			'date_modified' => '>' . ( Clock::now()->getTimestamp() - self::LATELY ),
			'limit'         => -1,
			'return'        => 'ids',
		);

		foreach ( (array) wc_get_orders( $query + array( 'type' => PickOrders::TYPE ) ) as $id ) {
			yield (int) $id;
		}

		foreach ( (array) wc_get_orders( $query + array( 'type' => 'shop_order_refund' ) ) as $id ) {
			$refund = wc_get_order( $id );

			if ( $refund instanceof WC_Order_Refund ) {
				yield $refund->get_parent_id();
			}
		}
	}

	/**
	 * @param iterable<int, int> $ids Of orders, counted from 0.
	 */
	private function announce( iterable $ids ): void {
		foreach ( $ids as $position => $id ) {
			if ( 0 === ( $position + 1 ) % self::CHUNK && wp_cache_supports( 'flush_runtime' ) ) {
				wp_cache_flush_runtime();
			}

			try {
				$this->work_orders->announce( $id, static fn( int $revision ): bool => 0 !== as_enqueue_async_action( self::DELIVER, array( $id, $revision, 1 ), Delivery::GROUP ) );
			} catch ( Throwable $error ) {
				wc_get_logger()->error( "A change of what to pick for order $id could not be announced: " . ErrorText::of( $error ), array( 'source' => Delivery::GROUP ) );
			}
		}
	}

	/**
	 * @throws Throwable When a listener does.
	 */
	public function deliver( int $order_id, int $revision, int $attempt ): void {
		$order = wc_get_order( $order_id );

		// There is nothing left to tell.
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		Delivery::attempt(
			self::DELIVER,
			array( $order_id, $revision ),
			$attempt,
			static function () use ( $order, $revision ): void {
				if ( ( WorkOrderRevision::of( $order )->number ?? 0 ) < $revision ) {
					throw new RuntimeException( 'The revision is not stored yet.' );
				}

				$type = 1 === $revision ? 'created' : 'corrected';

				do_action(
					self::EVENT, // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- It has the prefix.
					array(
						'event_id'   => Delivery::id( self::EVENT, $order->get_id(), $revision, $type ),
						'event_type' => $type,
						'site_id'    => get_current_blog_id(),
						'order_id'   => $order->get_id(),
						'revision'   => $revision,
					)
				);
			}
		);
	}
}
