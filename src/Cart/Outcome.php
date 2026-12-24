<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Cart;

use Casoware\CustomChoices\Quote\Rejection;

/**
 * The result of a cart operation. It was carried out completely, or the cart is as it was before.
 */
final readonly class Outcome {
	/**
	 * @param Group|null     $group     As it is in the cart now; null after a removal.
	 * @param Rejection|null $rejection Why nothing was done. After `quote_changed` its offer is the new one.
	 * @param bool           $is_replay Whether an earlier attempt of the same request did it.
	 */
	public function __construct(
		public ?Group $group,
		public ?Rejection $rejection = null,
		public bool $is_replay = false,
	) {}

	/**
	 * @param string $code Of an issue, such as `malformed_input`.
	 * @param string $path What of the input has it.
	 */
	public static function refused( string $code, string $path = '' ): self {
		return new self( null, Rejection::because( $code, $path ) );
	}

	/**
	 * Whether the refusal says nothing about the request itself. An earlier attempt can have been carried out, or can
	 * still be running, so whoever tries again has to send the same request ID.
	 */
	public function is_undecided(): bool {
		return in_array( $this->rejection?->code(), array( 'lease_busy', 'rate_limited', 'commit_failed' ), true );
	}

	/** @phpstan-assert-if-false !null $this->rejection */
	public function is_done(): bool {
		return null === $this->rejection;
	}
}
