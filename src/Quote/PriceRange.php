<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Quote;

/**
 * What one piece of a product costs with everything that the shopper has to choose. Minor units as the shop displays
 * them, before coupons.
 */
final readonly class PriceRange {
	/**
	 * @param int|null $from     Null when the price is not known before the shopper has chosen.
	 * @param int      $subtotal The smallest amount as the shop enters its prices.
	 */
	private function __construct(
		public ?int $from,
		public ?int $to,
		public int $subtotal = 0,
	) {}

	public static function of( int $from, int $to, int $subtotal ): self {
		return new self( $from, $to, $subtotal );
	}

	public static function unknown(): self {
		return new self( null, null );
	}

	/** @phpstan-assert-if-true !null $this->from */
	public function is_one_price(): bool {
		return null !== $this->from && $this->from === $this->to;
	}
}
