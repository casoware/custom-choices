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
	 * @param bool           $has_form   Whether the shopper can choose again. See HostForm.
	 * @param bool           $is_plain   Whether the product is sold without any choices now. See HostForm.
	 * @param bool           $is_repacked Whether the ways of shipping just got other packages to see.
	 */
	public function __construct(
		public GroupState $state,
		public ?Rejection $reason,
		public ?Offer $offer,
		public bool $is_reduced = false,
		public bool $is_off = false,
		public bool $has_form = true,
		public bool $is_plain = false,
		public bool $is_repacked = false,
	) {}

	public function without_form( bool $is_plain ): self {
		return new self( $this->state, $this->reason, $this->offer, $this->is_reduced, $this->is_off, false, $is_plain, $this->is_repacked );
	}

	/** Why it cannot be paid for, and what the shopper can do. Empty when it can. */
	public function explanation(): string {
		if ( $this->is_off ) {
			return __( 'The price of this product cannot be confirmed at the moment, so it cannot be ordered. Please contact the shop, or remove the product.', 'casoware-custom-choices' );
		}

		if ( null !== $this->reason && ! $this->has_form ) {
			return $this->farewell( $this->reason );
		}

		return match ( $this->reason?->code() ) {
			null          => '',
			'linked_item' => __( 'Parts of this product are missing in your cart or were changed. Please configure it again or remove it.', 'casoware-custom-choices' ),
			default       => implode( ' ', $this->reason->messages() ),
		};
	}

	/** There is nothing to configure, so all that is left is to remove it, or to wait. Its page can offer something else. */
	private function farewell( Rejection $reason ): string {
		return match ( $reason->code() ) {
			'linked_item'                       => __( 'Parts of this product are missing in your cart or were changed. Please remove it.', 'casoware-custom-choices' ),
			'out_of_stock', 'insufficient_stock' => implode( ' ', $reason->messages() ) . ' ' . __( 'Please remove it from your cart, or try again later.', 'casoware-custom-choices' ),
			default                             => $this->is_plain
				? __( 'The choices of this product are no longer offered. Please remove it from your cart. Its page shows what you can order now.', 'casoware-custom-choices' )
				: __( 'This product is not available at the moment. Please remove it from your cart, or try again later.', 'casoware-custom-choices' ),
		};
	}
}
