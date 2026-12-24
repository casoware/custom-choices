<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Catalog;

use stdClass;

/** A definition in force with products that do not fit any more. */
final readonly class BrokenDefinition {
	/**
	 * @param list<stdClass>                 $targets  For which products it is, as in the document.
	 * @param non-empty-list<ProductProblem> $problems
	 */
	public function __construct(
		public string $key,
		public string $title,
		public array $targets,
		public array $problems,
	) {}
}
