<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Refund;

/** The refund that a confirmation led to. */
final readonly class Receipt {
	/**
	 * @param int  $refund_id Of the refund in WooCommerce.
	 * @param int  $gross     Minor units.
	 * @param bool $is_done   False when the process that made it died before payment and stock were taken care of.
	 */
	public function __construct(
		public int $refund_id,
		public int $gross,
		public bool $is_done,
	) {}
}
