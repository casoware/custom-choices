<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Phase;

use Casoware\CustomChoices\Engine\Evaluation\Evaluation;
use Casoware\CustomChoices\Engine\Issue;

/**
 * One step of an evaluation. The evaluator stops after the first step that finds issues.
 */
interface Phase {
	/**
	 * @return list<Issue> In display order. They depend on the input only, never on its order.
	 */
	public function run( Evaluation $evaluation ): array;
}
