<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Fulfillment;

/** An order that was asked for and is not on the list, so that nobody has to miss it. */
final readonly class Unlisted {
	/**
	 * @param string $status Without `wc-`. Empty when there is no such order.
	 */
	public function __construct(
		public string $number,
		public string $status,
	) {}

	/** The reason, for people. */
	public function text(): string {
		return '' === $this->status
			/* translators: %s: number of an order. */
			? sprintf( __( 'There is no order #%s.', 'casoware-custom-choices' ), $this->number )
			/* translators: 1: number of an order, 2: its status, 3: list of statuses. */
			: sprintf( __( 'Order #%1$s is not on the list, because its status is "%2$s". Listed are: %3$s.', 'casoware-custom-choices' ), $this->number, wc_get_order_status_name( $this->status ), implode( ', ', OrderStatuses::names() ) );
	}
}
