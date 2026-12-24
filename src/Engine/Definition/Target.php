<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Definition;

/**
 * Host products that a definition applies to. Several properties have to hold together.
 */
final readonly class Target {
	public function __construct(
		public ?int $product_id = null,
		public ?int $variation_id = null,
		public ?int $category = null,
		public ?int $tag = null,
		public ?string $product_type = null,
		public bool $all = false,
	) {}
}
