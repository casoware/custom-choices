<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Cart;

use Casoware\CustomChoices\Quote\Offer;
use Casoware\CustomChoices\Quote\Rejection;

/**
 * What an evaluation in this request said about a group in the cart.
 */
final readonly class Assessment {
	/**
	 * @param Rejection|null $reason     Why it cannot be paid for; null when it can.
	 * @param Offer|null     $offer      The evaluation. With GroupState::Changed it is what the shopper has to accept.
	 * @param bool           $is_reduced Whether the group just became cheaper. That is applied already.
	 * @param bool           $is_off     Whether the cart calculates other amounts than the plan has. The shopper can do
	 *                                   nothing about that.
	 */
	public function __construct(
		public GroupState $state,
		public ?Rejection $reason,
		public ?Offer $offer,
		public bool $is_reduced = false,
		public bool $is_off = false,
	) {}

	/** Why it cannot be paid for, and what the shopper can do. Empty when it can. */
	public function explanation(): string {
		if ( $this->is_off ) {
			return __( 'The price of this product cannot be confirmed at the moment, so it cannot be ordered. Please contact the shop, or remove the product.', 'casoware-custom-choices' );
		}

		return match ( $this->reason?->code() ) {
			null          => '',
			'linked_item' => __( 'Parts of this product are missing in your cart or were changed. Please configure it again or remove it.', 'casoware-custom-choices' ),
			default       => implode( ' ', $this->reason->messages() ),
		};
	}
}
