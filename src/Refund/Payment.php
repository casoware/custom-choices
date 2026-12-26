<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Refund;

use WC_Order;

/** How an order was paid: who would return money for it now, and for which payment. */
final readonly class Payment {
	/**
	 * @param string $method      ID of the payment method. Empty without one.
	 * @param string $title       What staff call it.
	 * @param string $transaction The number that the payment provider gave the payment. Empty when it is not known.
	 * @param string $total       Of the order, as stored.
	 */
	public function __construct(
		public string $method,
		public string $title,
		public string $transaction,
		public string $currency,
		public string $total,
	) {}

	public static function of( WC_Order $order ): self {
		$title = (string) RefundPlanner::gateway( $order )?->method_title;

		return new self( $order->get_payment_method( 'edit' ), '' === $title ? $order->get_payment_method_title() : $title, $order->get_transaction_id( 'edit' ), $order->get_currency( 'edit' ), (string) (float) $order->get_total( 'edit' ) );
	}

	/** Whether the same provider would be asked about the same payment. A new title makes no difference. */
	public function is( self $other ): bool {
		return $this->identity() === $other->identity();
	}

	/**
	 * @return array<string, string>
	 */
	public function identity(): array {
		return array_diff_key( $this->to_array(), array( 'title' => '' ) );
	}

	/**
	 * @return array<string, string>
	 */
	public function to_array(): array {
		return get_object_vars( $this );
	}

	/**
	 * @return self|null Null when the data are no payment.
	 */
	public static function from( mixed $data ): ?self {
		$names = array( 'method', 'title', 'transaction', 'currency', 'total' );
		$texts = is_array( $data ) ? array_filter( array_intersect_key( $data, array_flip( $names ) ), is_string( ... ) ) : array();

		return count( $names ) === count( $texts ) ? new self( ...$texts ) : null;
	}
}
