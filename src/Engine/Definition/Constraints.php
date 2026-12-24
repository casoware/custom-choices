<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Definition;

/**
 * Limits of a field. Null means no limit.
 */
final readonly class Constraints {
	/**
	 * @param string|null $min  Canonical decimal, as max and step.
	 * @param int|null    $scale Decimal places that an answer may have.
	 */
	public function __construct(
		public ?int $min_graphemes = null,
		public ?int $max_graphemes = null,
		public string $charset = 'any',
		public ?string $min = null,
		public ?string $max = null,
		public ?string $step = null,
		public ?int $scale = null,
		public ?int $min_selected = null,
		public ?int $max_selected = null,
	) {}
}
