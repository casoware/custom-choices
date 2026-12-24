<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Catalog;

use Casoware\CustomChoices\Engine\Issue;

/** What speaks against publishing a document: a part of the hosts at a time. */
final readonly class Findings {
	/**
	 * @param list<Issue>          $issues   Of the document and with the other definitions; in the first part only.
	 * @param list<ProductProblem> $problems Of products in the store.
	 * @param int|null             $next     Where the next part begins, null after the last one.
	 * @param list<PriceWarning>   $warnings They speak against nothing. In the first part only.
	 */
	public function __construct(
		public array $issues,
		public array $problems = array(),
		public ?int $next = null,
		public array $warnings = array(),
	) {}
}
