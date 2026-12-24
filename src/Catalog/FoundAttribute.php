<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Catalog;

/** An attribute in which the variations of a product differ. */
final readonly class FoundAttribute {
	/**
	 * @param string                $axis   Its name in a definition, such as `pa_finish`.
	 * @param string|null           $value  Of a variation; null when the variation leaves it open, and for a variable product.
	 * @param array<array-key, string> $values Names by value: every allowed one, or only the one that a variation has.
	 * @param bool                  $is_open Whether it is a variation that accepts any value.
	 */
	public function __construct(
		public string $axis,
		public string $name,
		public ?string $value,
		public array $values,
		public bool $is_open,
	) {}
}
