<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Definition;

/**
 * What a chosen offer takes off the host product.
 */
final readonly class HostIncentive {
	/**
	 * @param int|null $percent_off Basis points; exactly one of the two is set.
	 * @param int|null $amount_off  Minor units.
	 */
	public function __construct(
		public ?int $percent_off,
		public ?int $amount_off,
	) {}
}
