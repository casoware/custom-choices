<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Validation;

use Casoware\CustomChoices\Engine\Decimal;
use Casoware\CustomChoices\Engine\Definition\FieldNode;
use Casoware\CustomChoices\Engine\IssueCode;

final class NumberFieldKind extends BoundFieldKind {
	protected const CONSTRAINTS = array( 'min', 'max', 'step', 'scale' );

	public function types(): array {
		return FieldNode::NUMBER_TYPES;
	}

	protected function check_constraints( FieldNode $node, string $path, Issues $issues ): void {
		$limits = $node->constraints;
		$scaled = array();

		foreach ( array(
			'min'  => $limits->min,
			'max'  => $limits->max,
			'step' => $limits->step,
		) as $name => $text ) {
			$scaled[ $name ] = null === $text ? null : Decimal::scaled( $text, $limits->scale ?? Decimal::MAX_SCALE );

			if ( null !== $text && ( null === $scaled[ $name ] || ( 'step' === $name && $scaled[ $name ] <= 0 ) ) ) {
				$issues->add( IssueCode::MalformedInput, "$path/constraints/$name" );
				return;
			}
		}

		if ( self::is_empty_range( $scaled['min'], $scaled['max'] ) ) {
			$issues->add( IssueCode::Unreachable, "$path/constraints/max" );
		}
	}
}
