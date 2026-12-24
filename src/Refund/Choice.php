<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Refund;

/** What staff want to refund of one group. */
final readonly class Choice {
	/**
	 * @param array<string, int> $units    By path, for Way::Units.
	 * @param string             $amount   Decimal text with tax, for Way::Amount.
	 * @param bool               $restocks Whether the returned units go back into stock.
	 */
	public function __construct(
		public string $group,
		public Way $way,
		public array $units = array(),
		public string $amount = '',
		public bool $restocks = false,
	) {}
}
