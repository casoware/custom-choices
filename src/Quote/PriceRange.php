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
	 * @param int|null $with_tax The one amount with tax. Null when nobody asked for it, or when it is not one.
	 * @param int|null $without_tax The same without tax.
	 */
	private function __construct(
		public ?int $from,
		public ?int $to,
		public int $subtotal = 0,
		public ?int $with_tax = null,
		public ?int $without_tax = null,
	) {}

	public static function of( int $from, int $to, int $subtotal ): self {
		return new self( $from, $to, $subtotal );
	}

	public static function unknown(): self {
		return new self( null, null );
	}

	/** Whether the shop writes amounts with or without tax behind its prices. */
	public static function needs_taxes(): bool {
		return str_contains( (string) get_option( 'woocommerce_price_display_suffix' ), '{' );
	}

	/** The same price with what it is with and without tax. */
	public function with_taxes( self $with, self $without ): self {
		return new self( $this->from, $this->to, $this->subtotal, $with->is_one_price() ? $with->from : null, $without->is_one_price() ? $without->from : null );
	}

	/** @phpstan-assert-if-true !null $this->from */
	public function is_one_price(): bool {
		return null !== $this->from && $this->from === $this->to;
	}
}
