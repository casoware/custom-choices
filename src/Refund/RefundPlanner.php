<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Refund;

use Casoware\CustomChoices\Engine\Money;
use Casoware\CustomChoices\Storage\Lease;
use Casoware\CustomChoices\Storage\Leases;
use Casoware\CustomChoices\Storage\Refused;
use Closure;
use Error;
use Throwable;
use WC_Order;
use WC_Order_Item_Product;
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

	private const DELETED = 'cwchoice_deleted';

	private Restocking $restocking;

	public function __construct(
		private Accounts $accounts,
		private Leases $leases,
	) {
		$this->restocking = new Restocking( $leases );
	}

	/** What WooCommerce asks for on its own refund form. */
	public static function may_refund(): bool {
		return current_user_can( 'edit_shop_orders' ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Of WooCommerce.
	}

	/**
	 * Whether an order can be refunded at all. One in the trash cannot: with orders stored as posts, WooCommerce hides its
	 * refunds then, and all of its money would look available.
	 */
	public static function is_there( WC_Order $order ): bool {
		return 'trash' !== $order->get_status( 'edit' );
	}

	/**
	 * An order as it is stored now, whatever this or another process has in a cache.
	 *
	 * @throws RefundRefused When there is no such order, or when it is in the trash.
	 */
	public function order( int $order_id ): WC_Order {
		$order = StoredOrder::read( $order_id );

		if ( ! self::is_there( $order ) ) {
			RefundRefused::because( Problem::Unavailable );
		}

		$decimals = $this->accounts->decimals( $order );

		return null === $decimals || wc_get_price_decimals() === $decimals ? $order : self::in_decimals( $decimals, static fn(): WC_Order => StoredOrder::read( $order_id ) );
	}

	/** Whether the order has configured products, or a refund of one that somebody has to settle. */
	public function has_groups( WC_Order $order ): bool {
		return array() !== $this->accounts->groups( $order );
	}

	/** Whether somebody has to say what became of a refund. */
	public function has_attempts( WC_Order $order ): bool {
		return array() !== $this->open_groups( $order );
	}

	/**
	 * @return list<string> Groups with a refund that somebody has to settle.
	 */
	public function open_groups( WC_Order $order ): array {
		$accounts = array() === Attempts::of( $order ) ? array() : $this->accounts( $order );

		return array_map( strval( ... ), array_keys( array_filter( $accounts, static fn( Account $account ): bool => array() !== $account->attempts ) ) );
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

			return self::in_decimals( $preview->schedule->decimals, fn(): Receipt => $this->pay( $lease, $order, $preview, Attempt::of( $preview, $request, $reason ), new GatewayWatch( $gateway, $order_id, $preview->payment ) ) );
		}

		$note = new RefundNote( $choice->group, $request, $version, $choice->way, $preview->shares );

		return self::in_decimals(
			$preview->schedule->decimals,
			function () use ( $order, $order_id, $preview, $note, $reason ): Receipt {
				$stock  = $this->restock( $order, $preview->account, $preview->stocked );
				$refund = self::refund( $order, $preview->account->items, $note, $reason, $preview->schedule->decimals, $stock );

				if ( $refund instanceof WP_Error ) {
					RefundRefused::because( Problem::Failed, $refund->get_error_message() );
				}

				return self::finish( $order_id, $refund, $note, $stock ) ?? RefundRefused::because( Problem::Failed, self::deleted() );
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
			Attempts::remove( StoredOrder::read( $order_id ), $attempt->id );
			RefundRefused::because( Problem::NotStored );
		}

		$back   = array();
		$stock  = $this->restock(
			$order,
			$preview->account,
			$preview->stocked,
			$back,
			fn(): bool => $this->leases->extend( $lease, self::LEASE ),
			static function ( array $back ) use ( $order_id, $attempt, $watch ): void {
				self::store( $order_id, $attempt->failed( $watch->has_paid(), '', $back ) );
			}
		);
		$failed = static function ( string $detail ) use ( $order_id, $attempt, $watch, &$back ): bool {
			return self::give_up( $order_id, $attempt, $watch, $detail, $back );
		};

		try {
			$refund = self::refund( $order, $preview->account->items, $attempt->note(), $attempt->reason, $attempt->decimals, $stock, $watch );
		} catch ( Throwable $error ) {
			// WooCommerce catches exceptions, but no errors, and its deletion of the refund can fail as well.
			$failed( $error->getMessage() );
			throw $error;
		}

		if ( $refund instanceof WP_Error ) {
			$is_open = $failed( $refund->get_error_message() );
			$problem = $watch->is_stale() ? Problem::Changed : Problem::Failed;
			$is_open ? self::lose( $order_id, $refund->get_error_message() ) : RefundRefused::because( $problem, $refund->get_error_message() );
		}

		if ( ! $this->leases->extend( $lease, self::LEASE ) ) {
			// The provider took so long that somebody else may have settled the attempt already.
			$failed( '' );
			self::lose( $order_id );
		}

		$receipt = self::finish( $order_id, $refund, $attempt->note(), $stock );

		if ( null === $receipt ) {
			$failed( self::deleted() );
			self::lose( $order_id );
		}

		self::complete( $order_id, $attempt );

		return $receipt;
	}

	/**
	 * The payment provider was asked, and the refund is not complete. With the order, the question about it is gone.
	 *
	 * @throws RefundRefused Always.
	 */
	private static function lose( int $order_id, string $detail = '' ): never {
		try {
			StoredOrder::read( $order_id );
		} catch ( RefundRefused ) {
			RefundRefused::because( Problem::Gone, $detail );
		}

		RefundRefused::because( Problem::Lost, $detail );
	}

	/**
	 * After a refund that was not completed. When it is certain that no money was returned, nothing is left of it.
	 *
	 * @param array<string, int> $back See Attempt::failed().
	 * @return bool Whether the attempt stays, because the money was or may have been returned.
	 */
	private static function give_up( int $order_id, Attempt $attempt, GatewayWatch $watch, string $detail, array $back ): bool {
		if ( $watch->may_have_paid() ) {
			try {
				self::store( $order_id, $attempt->failed( $watch->has_paid(), $detail, $back ) );
			} catch ( RefundRefused ) {
				// The order was deleted for good, and with it every question about it.
			}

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

		if ( Verdict::Paid !== $verdict ) {
			if ( Verdict::NotPaid === $verdict ? $attempt->is_paid : $account->is_whole( $attempt ) ) {
				RefundRefused::because( Problem::Settled );
			}

			self::drop( $order_id, $attempt );
			return null;
		}

		if ( ! $account->can_record( $attempt ) ) {
			RefundRefused::because( Problem::NoRoom );
		}

		return self::in_decimals( $attempt->decimals, fn(): Receipt => $this->record( $order, $account, $attempt ) );
	}

	/**
	 * The refund of an attempt that was paid: the one that is there, or a new one. That has all of the money, but names only
	 * the lines that the order still has.
	 *
	 * @throws RefundRefused When WooCommerce did not make it. The attempt stays.
	 */
	private function record( WC_Order $order, Account $account, Attempt $attempt ): Receipt {
		$order_id = $order->get_id();
		$before   = Restock::returned( $account, $attempt );
		$back     = array();
		$keep     = static function ( array $back ) use ( $order_id, $attempt, $before ): void {
			foreach ( $back as $path => $units ) {
				$before[ $path ] = ( $before[ $path ] ?? 0 ) + $units;
			}

			self::store( $order_id, $attempt->failed( true, $attempt->detail, $before ) );
		};
		$stock    = $this->restock( $order, $account, Restock::of_attempt( $account, $attempt ), $back, null, $keep );
		$refund   = null === $attempt->refund_id ? self::refund( $order, array_intersect_key( $account->items, $account->lines_of( $attempt ) ), $attempt->note(), $attempt->reason, $attempt->decimals, $stock ) : wc_get_order( $attempt->refund_id );

		if ( $refund instanceof WP_Error && self::DELETED !== $refund->get_error_code() ) {
			RefundRefused::because( Problem::Failed, $refund->get_error_message() );
		}

		$receipt = null;

		if ( $refund instanceof WC_Order_Refund ) {
			$refund->set_refunded_payment( true );
			$receipt = self::finish( $order_id, $refund, $attempt->note(), $stock );
		}

		if ( null === $receipt ) {
			// Staff have said that it was paid.
			$keep( $back );
			RefundRefused::because( Problem::Lost );
		}

		self::complete( $order_id, $attempt );

		return $receipt;
	}

	/** Remove an attempt, and first the refund that it left, whose units and money are available again then. */
	private static function drop( int $order_id, Attempt $attempt ): void {
		foreach ( Accounts::refunds( StoredOrder::read( $order_id ) ) as $refund ) {
			if ( RefundNote::of( $refund )?->attempt === $attempt->id ) {
				$refund_id = $refund->get_id();
				$refund->delete( true );
				do_action( 'woocommerce_refund_deleted', $refund_id, $order_id ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Of WooCommerce, as when staff delete a refund.
			}
		}

		Attempts::remove( StoredOrder::read( $order_id ), $attempt->id );
	}

	/** @return bool Whether the database has it now, whatever other plugins do when metadata is written. */
	private static function store( int $order_id, Attempt $attempt ): bool {
		Attempts::write( StoredOrder::read( $order_id ), $attempt );

		foreach ( Attempts::of( StoredOrder::read( $order_id ) ) as $stored ) {
			if ( $attempt->to_json() === $stored->to_json() ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Create a refund in WooCommerce.
	 *
	 * @param array<string, WC_Order_Item_Product> $items Lines that it can name, by path. All money is refunded in any case.
	 * @param (Closure(): bool)|null               $stock See restock(). It is called where WooCommerce would do that: after the
	 *                                                    payment, and before the emails and most other listeners.
	 * @param GatewayWatch|null                    $watch Null when the payment provider is not to be asked.
	 */
	private static function refund( WC_Order $order, array $items, RefundNote $note, string $reason, int $decimals, ?Closure $stock, ?GatewayWatch $watch = null ): WC_Order_Refund|WP_Error {
		$lines = array();

		foreach ( array_intersect_key( $note->shares, $items ) as $path => $share ) {
			$lines[ $items[ $path ]->get_id() ] = array(
				'qty'          => $share->units,
				'refund_total' => Money::format( $share->amounts->net, $decimals ),
				'refund_tax'   => array_map( static fn( int $tax ): string => Money::format( $tax, $decimals ), $share->amounts->taxes ),
			);
		}

		// WooCommerce stores the refund once before that hook, to calculate its taxes. Extensions can make other refunds
		// of the order on the way.
		$own  = null;
		$sign = static function ( WC_Order_Refund $refund, bool $is_last = false ) use ( $order, $note, $watch, &$own ): void {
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

		$last = static fn( WC_Order_Refund $refund ) => $sign( $refund, true );

		// Not by WooCommerce, which would put all units back from what it read before the payment.
		$instead = static function ( mixed $is_allowed, mixed $of, mixed $items ) use ( $order, $lines, $stock, &$own, &$instead ): mixed {
			// Listeners can make other refunds of the order meanwhile.
			if ( null === $stock || null === $own || $items !== $lines || ! $of instanceof WC_Order || $of->get_id() !== $order->get_id() ) {
				return $is_allowed;
			}

			remove_filter( 'woocommerce_can_restock_refunded_items', $instead, PHP_INT_MIN );

			if ( null !== self::stored( $order->get_id(), $own ) ) {
				$stock();
			}

			return false;
		};

		add_filter( 'woocommerce_can_restock_refunded_items', $instead, PHP_INT_MIN, 3 );
		add_action( 'woocommerce_before_order_refund_object_save', $sign, PHP_INT_MIN, 1 );
		add_action( 'woocommerce_create_refund', $last, PHP_INT_MAX, 1 );

		try {
			$refund = wc_create_refund(
				array(
					'order_id'       => $order->get_id(),
					'amount'         => Money::format( Balance::sum( $note->shares ), $decimals ),
					'reason'         => $reason,
					'line_items'     => $lines,
					'refund_payment' => null !== $watch,
					'restock_items'  => null !== $stock,
				)
			);
		} catch ( Error $error ) {
			// A listener that does not expect that somebody deletes the refund meanwhile; WooCommerce has one itself.
			if ( null === $own || 0 === $own->get_id() || null !== self::stored( $order->get_id(), $own ) ) {
				throw $error;
			}

			wc_get_logger()->error( 'A refund was deleted before it was complete: ' . $error->getMessage(), array( 'source' => 'casoware-custom-choices' ) );
			$refund = new WP_Error( self::DELETED, self::deleted() );
		} finally {
			remove_filter( 'woocommerce_can_restock_refunded_items', $instead, PHP_INT_MIN );
			remove_action( 'woocommerce_before_order_refund_object_save', $sign, PHP_INT_MIN );
			$watch?->end( remove_action( 'woocommerce_create_refund', $last, PHP_INT_MAX ) );
		}

		// WooCommerce goes on without paying when it could not store the refund.
		return $refund instanceof WC_Order_Refund && 0 === $refund->get_id() ? new WP_Error( 'cwchoice_not_created', __( 'WooCommerce could not store the refund.', 'casoware-custom-choices' ) ) : $refund;
	}

	/**
	 * Puts units back into stock when it is called for the first time.
	 *
	 * @param array<string, int> $units By path.
	 * @param array<string, int> $back  What went back, by path.
	 * @param (Closure(): bool)|null $may Whether nobody else can have done this already.
	 * @param (Closure(array<string, int>): void)|null $keep Notes what went back, before anybody else can fail.
	 * @return (Closure(): bool)|null Whether it is certain that all of them are in stock now. Null without units.
	 */
	private function restock( WC_Order $order, Account $account, array $units, array &$back = array(), ?Closure $may = null, ?Closure $keep = null ): ?Closure {
		if ( array() === $units ) {
			return null;
		}

		$is_sure = null;

		return function () use ( $order, $account, $units, &$back, $may, $keep, &$is_sure ): bool {
			if ( null === $is_sure ) {
				// Also when a listener throws, this is not done again.
				$is_sure = false;
				$is_sure = ( null === $may || $may() ) && $this->restocking->put_back( $order->get_id(), $account, $units, $back );

				if ( null !== $keep && 0 !== array_sum( $back ) ) {
					$keep( $back );
				}
			}

			return $is_sure;
		};
	}

	/**
	 * Note that the refund is complete.
	 *
	 * @param (Closure(): bool)|null $stock See restock(). Not called yet when WooCommerce already had the refund.
	 * @return Receipt|null Null when the order does not have the refund, because somebody deleted it meanwhile.
	 */
	private static function finish( int $order_id, WC_Order_Refund $refund, RefundNote $note, ?Closure $stock ): ?Receipt {
		if ( null === self::stored( $order_id, $refund ) ) {
			return null;
		}

		$is_stocked = null === $stock || $stock();
		$note->done()->write( $refund );
		$refund->save();
		$stored = self::stored( $order_id, $refund );

		// Not only what was saved: that says nothing about a refund that is not there any more.
		return null !== $stored && true === RefundNote::of( $stored )?->is_done && (float) $stored->get_amount( 'edit' ) === (float) $refund->get_amount( 'edit' )
			? new Receipt( $refund->get_id(), Balance::sum( $note->shares ), true, $is_stocked )
			: null;
	}

	private static function complete( int $order_id, Attempt $attempt ): void {
		try {
			Attempts::complete( StoredOrder::read( $order_id ), $attempt->id );
		} catch ( RefundRefused ) {
			// The order was deleted for good. The refund was made all the same, and staff have to know that.
			return;
		}
	}

	/** A refund as the order has it in the database. Null when somebody deleted it, or the order. */
	private static function stored( int $order_id, WC_Order_Refund $refund ): ?WC_Order_Refund {
		try {
			$refunds = Accounts::refunds( StoredOrder::read( $order_id ) );
		} catch ( RefundRefused ) {
			return null;
		}

		return array_column( array_map( static fn( WC_Order_Refund $stored ): array => array( $stored->get_id(), $stored ), $refunds ), 1, 0 )[ $refund->get_id() ] ?? null;
	}

	private static function deleted(): string {
		return __( 'Somebody deleted the refund before it was complete. Units that are in stock again stay there.', 'casoware-custom-choices' );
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
