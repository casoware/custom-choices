<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Definition;

final readonly class PackageRule {
	public function __construct(
		public string $mode,
		public ?string $weight,
		public ?int $tare_grams,
		public ?int $fixed_grams,
	) {}
}
