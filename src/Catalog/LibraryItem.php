<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Catalog;

use Casoware\CustomChoices\Storage\DefinitionState;
use Casoware\CustomChoices\Storage\DocumentOutline;
use stdClass;

/** A definition as the library lists it. Targets, exclusions and products are those of the draft. */
final readonly class LibraryItem {
	/**
	 * @param DocumentOutline|null $draft    Null when the draft is damaged.
	 * @param list<stdClass>     $targets    As in the document.
	 * @param int                $exclusions Number of them.
	 * @param int                $products   Published products that the targets reach.
	 * @param bool               $has_more   Whether there are more than that.
	 */
	public function __construct(
		public DefinitionState $state,
		public ?DocumentOutline $draft,
		public array $targets,
		public int $exclusions,
		public int $products,
		public bool $has_more,
	) {}
}
