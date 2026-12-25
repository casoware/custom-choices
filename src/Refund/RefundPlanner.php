<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Refund;

use Automattic\WooCommerce\Caches\OrderCache;
use Casoware\CustomChoices\Engine\Money;
use Casoware\CustomChoices\Storage\Lease;
use Casoware\CustomChoices\Storage\Leases;
use Casoware\CustomChoices\Storage\Refused;
use Closure;
use Throwable;
use WC_Cache_Helper;
use WC_Data_Store;
use WC_Order;
use WC_Order_Refund;
use WC_Payment_Gateway;
use WP_Error;

/**
 * Refunds of configured products: what is possible, a preview, and the refund itself.
 *
 * WooCommerce creates the refund, talks to the payment provider and puts units back into stock; this only says how much
 * each line gets. Nobody is asked here whether they may do that: every caller has to check may_refund().
 */
final readonly class RefundPlanner {
	/** Seconds. A payment provider can take long to answer, and the next refund must not start before that. */
	private const LEASE = 300;
	private const WAIT  = 15;

	public function __construct(
		private Accounts $accounts,
		private Leases $leases,
	) {}

	/** What WooCommerce asks for on its own refund form. */
	public static function may_refund(): bool {
		return current_user_can( 'edit_shop_orders' ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Of WooCommerce.
	}

	/**
	 * An order as it is stored now, whatever this or another process has in a cache.
	 *
	 * @throws RefundRefused When there is no such order.
	 */
	public function order( int $order_id ): WC_Order {
		$order    = self::load( $order_id );
		$decimals = $this->accounts->decimals( $order );

		return null === $decimals || wc_get_price_decimals() === $decimals ? $order : self::in_decimals( $decimals, static fn(): WC_Order => self::load( $order_id ) );
	}

	/** Whether the order has configured products. */
	public function has_groups( WC_Order $order ): bool {
		return array() !== $this->accounts->groups( $order );
	}

	/** Whether somebody has to say what became of a refund. */
	public function has_attempts( WC_Order $order ): bool {
		return array() !== Attempts::of( $order ) && array() !== array_filter( $this->accounts( $order ), static fn( Account $account ): bool => array() !== $account->attempts );
	}

	/**
	 * @return array<string, Account> By group.
	 */
	public function accounts( WC_Order $order ): array {
		return $this->accounts->of( $order );
	}

	/** The payment method of an order when it can return money by itself. */
	public static function gateway( WC_Order $order ): ?WC_Payment_Gateway {
		$gateway = wc_get_payment_gateway_by_order( $order );

		return $gateway instanceof WC_Payment_Gateway && $gateway->can_refund_order( $order ) ? $gateway : null;
	}

	/**
	 * @throws RefundRefused When it cannot be refunded like this.
	 */
	public function preview( WC_Order $order, Choice $choice ): Preview {
		$account  = $this->accounts( $order )[ $choice->group ] ?? null;
		$schedule = $account?->schedule;
		$balance  = $account?->balance;

		if ( null === $account || null === $schedule || null === $balance || ! in_array( $choice->way, $account->ways(), true ) ) {
			RefundRefused::because( Problem::Unavailable );
		}

		$shares = match ( $choice->way ) {
			Way::Units  => $balance->units( $choice->units ),
			Way::Whole  => $balance->all(),
			Way::Amount => $balance->money( self::minor( $choice->amount, $schedule->decimals, $account->most() ) ),
		};

		if ( array() === $shares ) {
			RefundRefused::because( Problem::Nothing );
		}

		if ( ! $account->is_free( $shares ) ) {
			RefundRefused::because( Problem::Unsettled );
		}

		return new Preview( $order, $account, $schedule, $balance->less( $shares ), $choice, $shares, $choice->restocks ? Restock::of( $account, $shares ) : array(), $choice->restocks ? Restock::obstacles( $account, $shares ) : array() );
	}

	/**
	 * Carry out a preview that staff have confirmed. The same request again gives the same refund.
	 *
	 * @param string $version    Of the preview.
	 * @param string $request    Chosen by the client for this confirmation.
	 * @param bool   $at_gateway Whether the payment provider is to return the money.
	 * @param string $reason     The customer can read it.
	 *
	 * @throws RefundRefused When nothing was refunded.
	 */
	public function create( int $order_id, Choice $choice, string $version, string $request, bool $at_gateway, string $reason ): Receipt {
		try {
			return $this->leases->hold( "refund:$order_id", self::LEASE, self::WAIT, fn( Lease $lease ): Receipt => $this->create_alone( $lease, $order_id, $choice, $version, $request, $at_gateway, $reason ) );
		} catch ( Refused ) {
			RefundRefused::because( Problem::Busy );
		}
	}

	/**
	 * Say what became of an attempt, and record its refund, or remove what is left of it. The payment provider is not
	 * asked.
	 *
	 * @return Receipt|null Null when no refund was recorded.
	 *
	 * @throws RefundRefused When nothing was changed.
	 */
	public function settle( int $order_id, string $attempt_id, Verdict $verdict ): ?Receipt {
		try {
			return $this->leases->hold( "refund:$order_id", self::LEASE, self::WAIT, fn(): ?Receipt => $this->settle_alone( $order_id, $attempt_id, $verdict ) );
		} catch ( Refused ) {
			RefundRefused::because( Problem::Busy );
		}
	}

	/**
	 * @throws RefundRefused See create().
	 */
	private function create_alone( Lease $lease, int $order_id, Choice $choice, string $version, string $request, bool $at_gateway, string $reason ): Receipt {
		$order = $this->order( $order_id );
		$open  = array_column( $this->accounts( $order )[ $choice->group ]->attempts ?? array(), null, 'id' );

		foreach ( Accounts::refunds( $order ) as $refund ) {
			$note = RefundNote::of( $refund );

			if ( null !== $note && $request === $note->request ) {
				if ( $version !== $note->version ) {
					RefundRefused::because( Problem::Changed );
				}

				return isset( $open[ $note->attempt ] ) ? RefundRefused::because( Problem::Unsettled ) : new Receipt( $refund->get_id(), Balance::sum( $note->shares ), $note->is_done );
			}
		}

		if ( $at_gateway && array() !== $open ) {
			RefundRefused::because( Problem::Unsettled );
		}

		try {
			$preview = $this->preview( $order, $choice );
		} catch ( RefundRefused $refused ) {
			// It was possible when the preview was made.
			RefundRefused::because( Problem::Unsettled === $refused->problem ? Problem::Unsettled : Problem::Changed );
		}

		if ( $version !== $preview->version ) {
			RefundRefused::because( Problem::Changed );
		}

		if ( $at_gateway ) {
			$gateway = self::gateway( $order ) ?? RefundRefused::because( Problem::NoGateway );

			return self::in_decimals( $preview->schedule->decimals, fn(): Receipt => $this->pay( $lease, $order, $preview, Attempt::of( $preview, $request, $reason ), new GatewayWatch( $gateway, $order_id ) ) );
		}

		$note = new RefundNote( $choice->group, $request, $version, $choice->way, $preview->shares );

		return self::in_decimals(
			$preview->schedule->decimals,
			static function () use ( $order, $preview, $note, $reason ): Receipt {
				$refund = self::refund( $order, $preview->account, $note, $reason, $preview->schedule->decimals );

				if ( $refund instanceof WP_Error ) {
					RefundRefused::because( Problem::Failed, $refund->get_error_message() );
				}

				return self::finish( $order, $preview->account, $refund, $note, $preview->stocked );
			}
		);
	}

	/**
	 * Refund through the payment provider. The attempt is stored first. It is removed only when the refund is complete or
	 * when it is certain that no money was returned.
	 *
	 * @throws RefundRefused When the refund is not complete.
	 */
	private function pay( Lease $lease, WC_Order $order, Preview $preview, Attempt $attempt, GatewayWatch $watch ): Receipt {
		$order_id = $order->get_id();

		if ( ! self::store( $order_id, $attempt ) ) {
			Attempts::remove( self::load( $order_id ), $attempt->id );
			RefundRefused::because( Problem::NotStored );
		}

		try {
			$refund = self::refund( $order, $preview->account, $attempt->note(), $attempt->reason, $attempt->decimals, $watch );
		} catch ( Throwable $error ) {
			// WooCommerce catches exceptions, but no errors, and its deletion of the refund can fail as well.
			self::give_up( $order_id, $attempt, $watch, $error->getMessage() );
			throw $error;
		}

		if ( $refund instanceof WP_Error ) {
			$is_open = self::give_up( $order_id, $attempt, $watch, $refund->get_error_message() );
			RefundRefused::because( $is_open ? Problem::Lost : Problem::Failed, $refund->get_error_message() );
		}

		if ( ! $this->leases->extend( $lease, self::LEASE ) ) {
			// The provider took so long that somebody else may have settled the attempt already.
			self::give_up( $order_id, $attempt, $watch, '' );
			RefundRefused::because( Problem::Lost );
		}

		$receipt = self::finish( $order, $preview->account, $refund, $attempt->note(), $preview->stocked );
		Attempts::remove( self::load( $order_id ), $attempt->id );

		return $receipt;
	}

	/**
	 * After a refund that was not completed. When it is certain that no money was returned, nothing is left of it.
	 *
	 * @return bool Whether the attempt stays, because the money was or may have been returned.
	 */
	private static function give_up( int $order_id, Attempt $attempt, GatewayWatch $watch, string $detail ): bool {
		if ( $watch->may_have_paid() ) {
			self::store( $order_id, $attempt->failed( $watch->has_paid(), $detail ) );
			return true;
		}

		self::drop( $order_id, $attempt );
		return false;
	}

	/**
	 * @throws RefundRefused See settle().
	 */
	private function settle_alone( int $order_id, string $attempt_id, Verdict $verdict ): ?Receipt {
		$order   = $this->order( $order_id );
		$account = null;
		$attempt = null;

		foreach ( $this->accounts( $order ) as $candidate ) {
			$found   = array_column( $candidate->attempts, null, 'id' )[ $attempt_id ] ?? null;
			$attempt = $found ?? $attempt;
			$account = null === $found ? $account : $candidate;
		}

		if ( null === $account || null === $attempt ) {
			RefundRefused::because( Problem::Settled );
		}

		$can_record = $account->can_record( $attempt );

		if ( Verdict::Paid !== $verdict ) {
			if ( Verdict::NotPaid === $verdict ? $attempt->is_paid : $can_record ) {
				RefundRefused::because( Problem::Settled );
			}

			self::drop( $order_id, $attempt );
			return null;
		}

		if ( ! $can_record ) {
			RefundRefused::because( Problem::NoRoom );
		}

		return self::in_decimals( $attempt->decimals, static fn(): Receipt => self::record( $order, $account, $attempt ) );
	}

	/**
	 * The refund of an attempt that was paid: the one that is there, or a new one.
	 *
	 * @throws RefundRefused When WooCommerce did not make it. The attempt stays.
	 */
	private static function record( WC_Order $order, Account $account, Attempt $attempt ): Receipt {
		$units  = Restock::of_attempt( $account, $attempt );
		$refund = null === $attempt->refund_id ? self::refund( $order, $account, $attempt->note(), $attempt->reason, $attempt->decimals ) : wc_get_order( $attempt->refund_id );

		if ( ! $refund instanceof WC_Order_Refund ) {
			RefundRefused::because( Problem::Failed, $refund instanceof WP_Error ? $refund->get_error_message() : '' );
		}

		$refund->set_refunded_payment( true );
		$receipt = self::finish( $order, $account, $refund, $attempt->note(), $units );
		Attempts::remove( self::load( $order->get_id() ), $attempt->id );

		return $receipt;
	}

	/** Remove an attempt, and first the refund that it left, whose units and money are available again then. */
	private static function drop( int $order_id, Attempt $attempt ): void {
		foreach ( Accounts::refunds( self::load( $order_id ) ) as $refund ) {
			if ( RefundNote::of( $refund )?->attempt === $attempt->id ) {
				$refund_id = $refund->get_id();
				$refund->delete( true );
				do_action( 'woocommerce_refund_deleted', $refund_id, $order_id ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Of WooCommerce, as when staff delete a refund.
			}
		}

		Attempts::remove( self::load( $order_id ), $attempt->id );
	}

	/** @return bool Whether the database has it now, whatever other plugins do when metadata is written. */
	private static function store( int $order_id, Attempt $attempt ): bool {
		Attempts::write( self::load( $order_id ), $attempt );

		foreach ( Attempts::of( self::load( $order_id ) ) as $stored ) {
			if ( $attempt->to_json() === $stored->to_json() ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Create a refund in WooCommerce. Units do not go back into stock here; see finish().
	 *
	 * @param GatewayWatch|null $watch Null when the payment provider is not to be asked.
	 */
	private static function refund( WC_Order $order, Account $account, RefundNote $note, string $reason, int $decimals, ?GatewayWatch $watch = null ): WC_Order_Refund|WP_Error {
		$lines = array();

		foreach ( $note->shares as $path => $share ) {
			$lines[ $account->items[ $path ]->get_id() ] = array(
				'qty'          => $share->units,
				'refund_total' => Money::format( $share->amounts->net, $decimals ),
				'refund_tax'   => array_map( static fn( int $tax ): string => Money::format( $tax, $decimals ), $share->amounts->taxes ),
			);
		}

		// WooCommerce stores the refund once before that hook, to calculate its taxes. Extensions can make other refunds
		// of the order on the way.
		$own  = null;
		$sign = static function ( WC_Order_Refund $refund ) use ( $order, $note, $watch, &$own ): void {
			$is_last = doing_action( 'woocommerce_create_refund' );

			if ( null === $own && $refund->get_parent_id() === $order->get_id() && ( $is_last || 0 === $refund->get_id() ) ) {
				$own = $refund;
			}

			if ( $refund === $own ) {
				$note->write( $refund );

				if ( $is_last ) {
					$watch?->begin();
				}
			}
		};

		add_action( 'woocommerce_before_order_refund_object_save', $sign, PHP_INT_MIN );
		add_action( 'woocommerce_create_refund', $sign, PHP_INT_MAX );

		try {
			$refund = wc_create_refund(
				array(
					'order_id'       => $order->get_id(),
					'amount'         => Money::format( Balance::sum( $note->shares ), $decimals ),
					'reason'         => $reason,
					'line_items'     => $lines,
					'refund_payment' => null !== $watch,
				)
			);
		} finally {
			remove_action( 'woocommerce_before_order_refund_object_save', $sign, PHP_INT_MIN );
			$watch?->end( remove_action( 'woocommerce_create_refund', $sign, PHP_INT_MAX ) );
		}

		// WooCommerce goes on without paying when it could not store the refund.
		return $refund instanceof WC_Order_Refund && 0 === $refund->get_id() ? new WP_Error( 'cwchoice_not_created', __( 'WooCommerce could not store the refund.', 'casoware-custom-choices' ) ) : $refund;
	}

	/**
	 * Put units back into stock and note that the refund is complete.
	 *
	 * @param array<string, int> $units By path.
	 */
	private static function finish( WC_Order $order, Account $account, WC_Order_Refund $refund, RefundNote $note, array $units ): Receipt {
		// The payment provider can have taken minutes, in which somebody changed a product.
		foreach ( array_intersect_key( $account->items, $units ) as $item ) {
			array_map( clean_post_cache( ... ), array_filter( array( $item->get_product_id(), $item->get_variation_id() ) ) );
		}

		$allowed = array_intersect_key( Restock::of( $account, $note->shares ), $units );

		// Not by wc_create_refund(), which puts all units back, also those that are in stock already.
		foreach ( array_intersect_key( $units, $allowed ) as $path => $count ) {
			wc_restock_refunded_items( $order, array( $account->items[ $path ]->get_id() => array( 'qty' => $count ) ) );
		}

		$note->done()->write( $refund );
		$refund->save();

		return new Receipt( $refund->get_id(), Balance::sum( $note->shares ), true, count( $allowed ) === count( $units ) );
	}

	private static function load( int $order_id ): WC_Order {
		$store = WC_Data_Store::load( 'order' );
		WC_Cache_Helper::invalidate_cache_group( 'orders' );
		clean_post_cache( $order_id );
		wc_get_container()->get( OrderCache::class )->remove( $order_id );

		if ( $store->has_callable( 'clear_cached_data' ) ) {
			$store->clear_cached_data( array( $order_id ) ); // @phpstan-ignore method.notFound (Passed on to the store of orders.)
		}

		$order = wc_get_order( $order_id );

		return $order instanceof WC_Order ? $order : RefundRefused::because( Problem::Unavailable );
	}

	/**
	 * WooCommerce rounds the total of an order whenever it reads it, to the decimals that the shop has now. The shop can
	 * have another currency than when the order was made.
	 *
	 * @template T
	 * @param Closure(): T $work
	 * @return T
	 */
	private static function in_decimals( int $decimals, Closure $work ): mixed {
		$filter = static fn(): int => $decimals;
		add_filter( 'wc_get_price_decimals', $filter, PHP_INT_MAX );

		try {
			return $work();
		} finally {
			remove_filter( 'wc_get_price_decimals', $filter, PHP_INT_MAX );
		}
	}

	/**
	 * @throws RefundRefused When the text is no amount between one minor unit and the most.
	 */
	private static function minor( string $text, int $decimals, int $most ): int {
		$minor = Money::parse( $text, $decimals );

		// Money::parse() rounds. Here a third decimal is a mistake.
		if ( null === $minor || $minor < 1 || $minor > $most || Money::parse( $text, $decimals + 4 ) !== $minor * 10 ** 4 ) {
			RefundRefused::because( Problem::Amount );
		}

		return $minor;
	}
}
