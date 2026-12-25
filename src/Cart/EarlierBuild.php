<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Cart;

/**
 * A configured product that the shopper bought before, to order it again. It says what was chosen and what it cost
 * then. None of its amounts is ever charged: they are only compared with those of today.
 */
final readonly class EarlierBuild {
	/**
	 * @param string                     $order        Number of the order, as the customer knows it.
	 * @param string                     $selection    JSON, under the revisions of that time.
	 * @param string                     $currency     Of the amounts.
	 * @param int                        $decimals     Of the amounts, which are minor units.
	 * @param bool                       $tax_included Whether the amounts contain tax.
	 * @param list<array<string, mixed>> $lines        See Engine\Plan\Line::to_array().
	 * @param list<array<string, mixed>> $answers      See Engine\Plan\Answer::to_array(), private ones included.
	 */
	public function __construct(
		public string $order,
		public string $selection,
		public string $currency,
		public int $decimals,
		public bool $tax_included,
		public array $lines,
		public array $answers,
	) {}
}
