<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Phase;

use Casoware\CustomChoices\Engine\Evaluation\Evaluation;
use Casoware\CustomChoices\Engine\Issue;
use Casoware\CustomChoices\Engine\IssueCode;

/**
 * Phase 1: everything that was submitted belongs to a node, once. The schema was checked when the selection was read.
 *
 * What a selection for another revision contains cannot be judged here; the next phase refuses it.
 */
final class Structure implements Phase {
	public function run( Evaluation $evaluation ): array {
		$unknown = $evaluation->selection->revisions === $evaluation->revisions() ? $evaluation->controls->unknown() : array();

		return array(
			...array_map( static fn( string $position ): Issue => new Issue( IssueCode::UnknownNode, $position ), $unknown ),
			...$evaluation->selection->structure_issues(),
		);
	}
}
