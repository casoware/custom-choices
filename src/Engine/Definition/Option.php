<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Definition;

final readonly class Option {
	/**
	 * @param list<Binding> $bindings Not empty exactly when the outcome is Bindings.
	 * @param string|null   $color    `#rrggbb`, only of a swatch.
	 */
	public function __construct(
		public string $id,
		public string $label,
		public Outcome $outcome,
		public array $bindings,
		public bool $visible,
		public string $instruction,
		public string $help,
		public ?string $code,
		public ?int $image_id,
		public ?string $color,
	) {}
}
