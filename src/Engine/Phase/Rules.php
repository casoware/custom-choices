<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Phase;

use Casoware\CustomChoices\Engine\Evaluation\Control;
use Casoware\CustomChoices\Engine\Evaluation\Evaluation;
use Casoware\CustomChoices\Engine\Evaluation\Occurrence;
use Casoware\CustomChoices\Engine\Issue;
use Casoware\CustomChoices\Engine\IssueCode;

/**
 * Phase 3: the rules act on the controls; then every active control has a valid answer or needs none, and no
 * other control has one.
 */
final class Rules implements Phase {
	public function run( Evaluation $evaluation ): array {
		if ( array() !== $evaluation->rules->cycle ) {
			return array_map( static fn( int $index ): Issue => new Issue( IssueCode::Cycle, "rules/$index" ), $evaluation->rules->cycle );
		}

		$evaluation->apply_rules();
		$issues = array();

		foreach ( $evaluation->controls->all() as $control ) {
			$code = $this->refuse( $control );

			if ( null !== $code ) {
				$issues[] = new Issue( $code, $control->path );
			} elseif ( $control->is_active() && 'field' === $control->node->rule_word() ) {
				array_push( $issues, ...$control->type->validate_answer( $control, $evaluation->prices ) );
			}
		}

		return array() === $issues ? $this->stale_attributes( $evaluation ) : $issues;
	}

	private function refuse( Control $control ): ?IssueCode {
		return match ( true ) {
			! $control->is_active() && $control->is_answered()       => IssueCode::InactiveAnswer,
			! $control->is_required()                                => null,
			! $control->has_valid_choice()                           => IssueCode::NoValidChoice,
			! $control->is_answered()                                => IssueCode::Required,
			default                                                  => null,
		};
	}

	/**
	 * Attributes for a product that the answers do not buy.
	 *
	 * @return list<Issue>
	 */
	private function stale_attributes( Evaluation $evaluation ): array {
		$issues = array();
		$paths  = array_map( static fn( Occurrence $line ): string => $line->path, $evaluation->lines_of( 'field', $issues ) );
		$stale  = array_map( strval( ... ), array_keys( array_diff_key( array_filter( $evaluation->selection->binding_attributes ), array_flip( $paths ) ) ) );
		sort( $stale, SORT_STRING );

		return array( ...$issues, ...array_map( static fn( string $path ): Issue => new Issue( IssueCode::InactiveAnswer, $path ), $stale ) );
	}
}
