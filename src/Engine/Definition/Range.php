<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Definition;

final readonly class Range {
	public function __construct(
		public int $min,
		public int $max,
	) {}

	public function contains( int $value ): bool {
		return $value >= $this->min && $value <= $this->max;
	}
}
