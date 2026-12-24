<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Definition;

final readonly class PriceRule {
	/**
	 * @param int|null $amount Minor units, with the modes fixed and amountOff.
	 * @param int|null $bps    Basis points, with the percentage modes.
	 */
	public function __construct(
		public PriceMode $mode,
		public ?int $amount,
		public PriceBasis $basis,
		public ?int $bps,
		public bool $sale_cap,
	) {}
}
