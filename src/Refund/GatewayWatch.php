<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Refund;

use RuntimeException;
use WC_Payment_Gateway;
use WC_Payment_Gateways;
use WP_Error;

/**
 * Takes the place of a payment method for one refund, and sees what that answers. The payment method does all the work.
 *
 * WooCommerce makes the same error of a refund that was declined, of one where the payment method failed before it knew
 * the answer, and of one that was paid and could not be completed. Only the first one may be tried again. Whatever was
 * not seen counts as possibly paid.
 *
 * It also reads the order once more: when that was paid in another way than staff confirmed, nobody is asked.
 */
final class GatewayWatch extends WC_Payment_Gateway {
	/** Whether the place was taken, so that WooCommerce can have come to the payment. */
	private bool $was_ready = false;

	private bool $is_paid     = false;
	private bool $is_declined = false;
	private bool $is_stale    = false;

	public function __construct(
		private readonly WC_Payment_Gateway $gateway,
		private readonly int $order_id,
		private readonly Payment $payment,
	) {
		$this->id           = $gateway->id;
		$this->title        = $gateway->title;
		$this->method_title = $gateway->method_title;
		$this->enabled      = $gateway->enabled;
		$this->supports     = $gateway->supports;
	}

	/**
	 * To be called right before WooCommerce stores the refund and asks for the money.
	 *
	 * @throws RuntimeException When another payment method or payment would be asked. WooCommerce removes the refund then.
	 */
	public function begin(): void {
		if ( ! $this->is_current() ) {
			throw new RuntimeException( 'The payment of the order was changed.' );
		}

		$this->was_ready = true;
		self::exchange( $this->gateway, $this );
	}

	/**
	 * To be called when WooCommerce has finished, however it did.
	 *
	 * @param bool $was_sure Whether begin() would have been called before a payment. Otherwise there may have been one.
	 */
	public function end( bool $was_sure ): void {
		// Still in its place without having been asked: WooCommerce did not come to the payment.
		$is_idle         = self::exchange( $this, $this->gateway );
		$this->was_ready = ! $was_sure || ( $this->was_ready && ! $is_idle );
	}

	/** Whether the payment method said that it returned the money. */
	public function has_paid(): bool {
		return $this->is_paid;
	}

	/** Whether nobody was asked, because the order was changed. */
	public function is_stale(): bool {
		return $this->is_stale;
	}

	public function may_have_paid(): bool {
		return $this->is_paid || ( $this->was_ready && ! $this->is_declined );
	}

	/** @param string $feature Of a payment method. */
	public function supports( $feature ): bool {
		return (bool) $this->gateway->supports( $feature );
	}

	/**
	 * @param int               $order_id
	 * @param float|string|null $amount
	 * @param string            $reason
	 */
	public function process_refund( $order_id, $amount = null, $reason = '' ): bool|WP_Error {
		if ( (int) $order_id !== $this->order_id ) {
			return $this->gateway->process_refund( $order_id, $amount, $reason );
		}

		self::exchange( $this, $this->gateway );

		if ( ! $this->is_current() ) {
			$this->is_declined = true;
			return new WP_Error( 'cwchoice_changed', 'The payment of the order was changed.' );
		}

		$is_cut_off = false;
		$listen     = static function ( mixed $response ) use ( &$is_cut_off ): void {
			$is_cut_off = $is_cut_off || self::is_unanswered( $response );
		};

		add_action( 'http_api_debug', $listen );

		try {
			$answer = $this->gateway->process_refund( $order_id, $amount, $reason );
		} finally {
			remove_action( 'http_api_debug', $listen );
		}

		$this->is_paid     = $answer && ! $answer instanceof WP_Error;
		$this->is_declined = ! $this->is_paid && ! $is_cut_off;

		return $answer instanceof WP_Error ? $answer : (bool) $answer;
	}

	/** Whether the order still is what staff confirmed, for whoever reads it now. */
	private function is_current(): bool {
		$order          = StoredOrder::read( $this->order_id );
		$this->is_stale = ! RefundPlanner::is_there( $order ) || ! Payment::of( $order )->is( $this->payment );

		return ! $this->is_stale;
	}

	/**
	 * Whether a request was sent and nobody knows what became of it. Payment methods often report that like a refusal.
	 */
	private static function is_unanswered( mixed $response ): bool {
		return $response instanceof WP_Error ? 'http_request_failed' === $response->get_error_code() : wp_remote_retrieve_response_code( $response ) >= 500;
	}

	/** @return bool Whether the first one was in the list of WooCommerce. */
	private static function exchange( WC_Payment_Gateway $old, WC_Payment_Gateway $by ): bool {
		$gateways = WC_Payment_Gateways::instance();
		$place    = array_search( $old, $gateways->payment_gateways, true );

		if ( false === $place ) {
			return false;
		}

		$gateways->payment_gateways[ $place ] = $by;

		return true;
	}
}
