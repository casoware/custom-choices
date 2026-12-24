<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Definition;

final readonly class Effect {
	/**
	 * @param string      $node     ID of the field or slot.
	 * @param bool        $is_slot  Whether the document names it as a slot.
	 * @param string|null $option   Option of the field; null for the whole node.
	 * @param list<int>   $products Concrete product IDs, with AllowOnly and Exclude.
	 * @param int|null    $min      Units, with Units.
	 * @param int|null    $max      Units, with Units.
	 */
	public function __construct(
		public EffectType $type,
		public string $node,
		public bool $is_slot,
		public ?string $option = null,
		public array $products = array(),
		public ?int $min = null,
		public ?int $max = null,
	) {}
}
