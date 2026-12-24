<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Refund;

use Casoware\CustomChoices\Engine\Money;
use Casoware\CustomChoices\Storage\Leases;
use Casoware\CustomChoices\Storage\Refused;
use Closure;
use WC_Cache_Helper;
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

		return new Preview( $order, $account, $schedule, $balance->less( $shares ), $choice, $shares, $choice->restocks ? self::stocked( $account, $shares ) : array() );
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
			return $this->leases->hold( "refund:$order_id", self::LEASE, self::WAIT, fn(): Receipt => $this->create_alone( $order_id, $choice, $version, $request, $at_gateway, $reason ) );
		} catch ( Refused ) {
			RefundRefused::because( Problem::Busy );
		}
	}

	/**
	 * @throws RefundRefused See create().
	 */
	private function create_alone( int $order_id, Choice $choice, string $version, string $request, bool $at_gateway, string $reason ): Receipt {
		$order = $this->order( $order_id );

		foreach ( Accounts::refunds( $order ) as $refund ) {
			$note = RefundNote::of( $refund );

			if ( null !== $note && $request === $note->request ) {
				return $version === $note->version ? new Receipt( $refund->get_id(), Balance::sum( $note->shares ), $note->is_done ) : RefundRefused::because( Problem::Changed );
			}
		}

		try {
			$preview = $this->preview( $order, $choice );
		} catch ( RefundRefused ) {
			// It was possible when the preview was made.
			RefundRefused::because( Problem::Changed );
		}

		if ( $version !== $preview->version ) {
			RefundRefused::because( Problem::Changed );
		}

		if ( $at_gateway && null === self::gateway( $order ) ) {
			RefundRefused::because( Problem::NoGateway );
		}

		$note   = new RefundNote( $choice->group, $request, $version, $choice->way, $preview->shares );
		$refund = self::in_decimals( $preview->schedule->decimals, static fn(): WC_Order_Refund|WP_Error => self::refund( $order, $preview, $note, $at_gateway, $reason ) );

		return $refund instanceof WP_Error ? RefundRefused::because( Problem::Failed, $refund->get_error_message() ) : new Receipt( $refund->get_id(), $preview->gross(), true );
	}

	private static function refund( WC_Order $order, Preview $preview, RefundNote $note, bool $at_gateway, string $reason ): WC_Order_Refund|WP_Error {
		$decimals = $preview->schedule->decimals;
		$lines    = array();

		foreach ( $preview->shares as $path => $share ) {
			$lines[ $preview->account->items[ $path ]->get_id() ] = array(
				'qty'          => $share->units,
				'refund_total' => Money::format( $share->amounts->net, $decimals ),
				'refund_tax'   => array_map( static fn( int $tax ): string => Money::format( $tax, $decimals ), $share->amounts->taxes ),
			);
		}

		$sign = static function ( WC_Order_Refund $refund ) use ( $order, $note ): void {
			if ( $refund->get_parent_id() === $order->get_id() ) {
				$note->write( $refund );
			}
		};

		add_action( 'woocommerce_create_refund', $sign, PHP_INT_MAX );

		try {
			$refund = wc_create_refund(
				array(
					'order_id'       => $order->get_id(),
					'amount'         => Money::format( $preview->gross(), $decimals ),
					'reason'         => $reason,
					'line_items'     => $lines,
					'refund_payment' => $at_gateway,
				)
			);
		} finally {
			remove_action( 'woocommerce_create_refund', $sign, PHP_INT_MAX );
		}

		if ( $refund instanceof WC_Order_Refund ) {
			// Not by wc_create_refund(), which puts all units back, also those that are in stock already.
			foreach ( $preview->stocked as $path => $units ) {
				wc_restock_refunded_items( $order, array( $preview->account->items[ $path ]->get_id() => array( 'qty' => $units ) ) );
			}

			$note->done()->write( $refund );
			$refund->save();
		}

		return $refund;
	}

	private static function load( int $order_id ): WC_Order {
		WC_Cache_Helper::invalidate_cache_group( 'orders' );
		clean_post_cache( $order_id );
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
	 * The units that go back into stock: no more than WooCommerce took and did not put back, for example with a refund
	 * that was deleted later.
	 *
	 * @param array<string, Share> $shares
	 * @return array<string, int> By path.
	 */
	private static function stocked( Account $account, array $shares ): array {
		$units = array();

		foreach ( $shares as $path => $share ) {
			$product        = $account->items[ $path ]->get_product();
			$taken          = (int) $account->items[ $path ]->get_meta( '_reduced_stock' );
			$units[ $path ] = $product && $product->managing_stock() ? min( $share->units, max( 0, $taken ) ) : 0;
		}

		return array_filter( $units );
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
