<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Validation;

use Casoware\CustomChoices\Engine\Definition\FieldNode;
use Casoware\CustomChoices\Engine\IssueCode;

final class TextFieldKind extends BoundFieldKind {
	protected const CONSTRAINTS = array( 'minGraphemes', 'maxGraphemes', 'charset' );

	public function types(): array {
		return FieldNode::TEXT_TYPES;
	}

	protected function check_constraints( FieldNode $node, string $path, Issues $issues ): void {
		if ( self::is_empty_range( $node->constraints->min_graphemes, $node->constraints->max_graphemes ) || 0 === $node->constraints->max_graphemes ) {
			$issues->add( IssueCode::Unreachable, "$path/constraints/maxGraphemes" );
		}
	}
}
