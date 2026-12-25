<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Doubles;

use Exception;
use WC_Order;
use WC_Payment_Gateway;
use WP_Error;

final class Gateway extends WC_Payment_Gateway {
	public const ID = 'cwchoice_test';

	public function __construct() {
		$this->id           = self::ID;
		$this->method_title = 'Test payment';
		$this->title        = 'Test payment';
		$this->supports     = 'unsupported' === option( 'refund' ) ? array( 'products' ) : array( 'products', 'refunds' );
	}

	public function is_available(): bool {
		return '' !== option( 'gateway' );
	}

	/**
	 * @param int $order_id
	 * @return array{result: string, redirect: string}
	 */
	public function process_payment( $order_id ): array {
		$order    = wc_get_order( $order_id );
		$previous = array_column( array_filter( Log::read( 'gateway' ), static fn( array $entry ): bool => $entry['order'] === $order->get_id() ), 'event' );

		if ( ! in_array( 'charge', $previous, true ) ) {
			$declined = 'declined_once' === option( 'gateway' ) && array() === $previous;
			$this->record( $declined ? 'decline' : 'charge', $order );

			if ( $declined ) {
				throw new Exception( 'The payment was declined.' );
			}

			if ( 'lost_response' === option( 'gateway' ) ) {
				throw new Exception( 'The payment provider did not answer in time.' );
			}
		}

		$order->payment_complete( 'test-' . $order->get_id() );

		return array(
			'result'   => 'success',
			'redirect' => $this->get_return_url( $order ),
		);
	}

	/**
	 * @param int        $order_id
	 * @param float|null $amount
	 * @param string     $reason
	 */
	public function process_refund( $order_id, $amount = null, $reason = '' ): bool|WP_Error {
		if ( 'declined' === option( 'refund' ) ) {
			return new WP_Error( 'declined', 'The refund was <b>declined</b>.' );
		}

		Log::add(
			'gateway',
			array(
				'event'  => 'refund',
				'order'  => (int) $order_id,
				'amount' => wc_format_decimal( (string) $amount, wc_get_price_decimals() ),
				'reason' => $reason,
			)
		);

		if ( 'lost_response' === option( 'refund' ) ) {
			throw new Exception( 'The payment provider did not answer in time.' );
		}

		return true;
	}

	/** What a payment provider receives: every line of the order and the total it has to add up to. */
	private function record( string $event, WC_Order $order ): void {
		$lines = array();

		foreach ( $order->get_items( array( 'line_item', 'fee', 'shipping' ) ) as $item ) {
			$lines[] = array(
				'type'     => $item->get_type(),
				'name'     => $item->get_name(),
				'quantity' => $item->get_quantity(),
				'amount'   => $order->get_line_total( $item, false, false ),
			);
		}

		Log::add(
			'gateway',
			array(
				'event'    => $event,
				'order'    => $order->get_id(),
				'currency' => $order->get_currency(),
				'lines'    => $lines,
				'tax'      => $order->get_total_tax(),
				'total'    => $order->get_total(),
			)
		);
	}
}
