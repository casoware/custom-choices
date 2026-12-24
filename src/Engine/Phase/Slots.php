<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Phase;

use Casoware\CustomChoices\Engine\Evaluation\Evaluation;
use Casoware\CustomChoices\Engine\Issue;
use Casoware\CustomChoices\Engine\IssueCode;
use Casoware\CustomChoices\Engine\Overflow;
use Casoware\CustomChoices\Engine\Validation\SelectionReader;

/**
 * Phase 4: the chosen products are offered and allowed, in valid numbers. Afterwards all occurrences are known.
 *
 * A part that an answer brings never leaves the group, whatever the request says about it.
 */
final class Slots implements Phase {
	public function run( Evaluation $evaluation ): array {
		$issues = array();

		foreach ( $evaluation->controls->all() as $control ) {
			if ( $control->is_active() && 'slot' === $control->node->rule_word() && $control->is_answered() ) {
				array_push( $issues, ...$control->type->validate_answer( $control, $evaluation->prices ) );
			}
		}

		foreach ( $evaluation->controls->detached() as $choice ) {
			$product  = $evaluation->catalog->product( $choice->concrete_id() );
			$issues[] = new Issue( null === $product || $evaluation->catalog->sells_standalone( $product ) ? IssueCode::LinkedItem : IssueCode::ComponentOnlyDetach, $choice->path );
		}

		if ( array() !== $issues ) {
			return $issues;
		}

		$evaluation->occurrences = array( $evaluation->host_occurrence(), ...$evaluation->lines_of( '', $issues ) );

		if ( count( $evaluation->occurrences ) > SelectionReader::MAX_LINES ) {
			return array( new Issue( IssueCode::LimitExceeded, '' ) );
		}

		foreach ( $evaluation->occurrences as $occurrence ) {
			try {
				$evaluation->units[ $occurrence->path ] = $occurrence->units( $evaluation->selection->quantity );
			} catch ( Overflow ) {
				$issues[] = new Issue( IssueCode::LimitExceeded, $occurrence->path );
			}
		}

		return $issues;
	}
}
