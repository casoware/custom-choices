<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Catalog;

use Casoware\CustomChoices\Engine\Issue;

/** How far the check of a definition is that is about to be put in force. Nothing has changed in the shop yet. */
final readonly class CheckProgress {
	/**
	 * @param int                  $checked  Products that have been looked at.
	 * @param int                  $total    Products to look at.
	 * @param list<Issue>          $issues   What was found so far. With any of it, the definition will be refused in the end.
	 * @param list<ProductProblem> $problems
	 */
	public function __construct(
		public int $checked,
		public int $total,
		public array $issues,
		public array $problems,
	) {}
}
