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
	 * @param bool         $is_fresh Whether the shopper chose nothing yet. The submission then has the defaults of the merchant.
	 * @param Offer|null   $refused  The offer for what was submitted, when the form has to leave something out.
	 * @param list<array{path: string, text: string}> $removed That, with the reasons.
	 * @param list<array{path: string, text: string}> $adjusted Numbers that took the only value there is now, in words.
	 * @param string       $again    ID in Reorders of the earlier build that this repeats.
	 * @param array{order: string, texts: list<string>}|null $changes How it differs from that one. See ReorderChanges.
	 */
	public function __construct(
		public Submission $submission,
		public Offer $offer,
		public ?string $group = null,
		public int $version = 0,
		public string $token = '',
		public array $messages = array(),
		public bool $is_fresh = false,
		public ?Offer $refused = null,
		public array $removed = array(),
		public array $adjusted = array(),
		public string $again = '',
		public ?array $changes = null,
	) {}

	/** Whether the shopper asked for a price, so that an open question is a mistake now. */
	public function is_submitted(): bool {
		return '' !== $this->token || ( null !== $this->group && ! ( $this->refused ?? $this->offer )->is_valid() );
	}
}
