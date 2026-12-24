<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Storefront;

use Casoware\CustomChoices\Quote\Offer;

/**
 * What the form of one product shows.
 */
final readonly class FormState {
	/**
	 * @param string|null  $group    ID of the group in the cart that is edited.
	 * @param int          $version  Of that group.
	 * @param string       $token    Of the review; empty when this is none.
	 * @param list<string> $messages What to say besides the issues of the offer.
	 */
	public function __construct(
		public Submission $submission,
		public Offer $offer,
		public ?string $group = null,
		public int $version = 0,
		public string $token = '',
		public array $messages = array(),
	) {}

	/** Whether the shopper chose nothing yet. */
	public function is_fresh(): bool {
		return 0 === $this->submission->host_id();
	}

	/** Whether the shopper asked for a price, so that an open question is a mistake now. */
	public function is_submitted(): bool {
		return '' !== $this->token || ( null !== $this->group && ! $this->offer->is_valid() );
	}
}
