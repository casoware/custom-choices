<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Catalog;

/** What was found for some of the hosts of a definition. */
final readonly class ProblemsPage {
	/**
	 * @param list<ProductProblem> $problems
	 * @param int|null             $next     Where the next page begins, null after the last one.
	 */
	public function __construct(
		public array $problems,
		public ?int $next,
	) {}
}
