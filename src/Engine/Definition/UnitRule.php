<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Definition;

/**
 * How many units of a chosen product the shopper may take.
 */
final readonly class UnitRule {
	public function __construct(
		public UnitBasis $per,
		public Range $range,
		public int $step,
		public int $default,
	) {}

	public function accepts( int $units ): bool {
		return $this->range->contains( $units ) && 0 === ( $units - $this->range->min ) % $this->step;
	}
}
