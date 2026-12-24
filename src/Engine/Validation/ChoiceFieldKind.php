<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Validation;

use Casoware\CustomChoices\Engine\Definition\FieldNode;
use Casoware\CustomChoices\Engine\IssueCode;
use stdClass;

/**
 * A field with options.
 */
final class ChoiceFieldKind extends FieldKind {
	protected const CONSTRAINTS = array( 'minSelected', 'maxSelected' );

	public function types(): array {
		return FieldNode::CHOICE_TYPES;
	}

	public function properties( DefinitionShapes $shapes ): array {
		return parent::properties( $shapes ) + array( 'options' => Shape::list_of( $shapes->option() ) );
	}

	public function shape( DefinitionShapes $shapes ): Shape {
		$options = array( 'options' => Shape::list_of( $shapes->usable_option(), 1 ) );

		return $shapes->node_of( $this, array( 'options' ), $this->narrowed( $shapes ) + $options )->also(
			static function ( stdClass $data, string $path, Issues $issues ): void {
				if ( isset( $data->constraints ) && ! in_array( $data->type, FieldNode::MULTI_CHOICE_TYPES, true ) ) {
					$issues->add( IssueCode::UnexpectedProperty, Shape::join( $path, 'constraints' ) );
				}
			}
		);
	}

	protected function check_constraints( FieldNode $node, string $path, Issues $issues ): void {
		$visible = count( $node->visible_options() );
		$limits  = $node->constraints;

		if ( $node->required && $node->visible && 0 === $visible ) {
			$issues->add( IssueCode::Unreachable, "$path/options" );
		} elseif ( self::is_empty_range( $limits->min_selected, $limits->max_selected ) || 0 === $limits->max_selected ) {
			$issues->add( IssueCode::Unreachable, "$path/constraints/maxSelected" );
		} elseif ( ( $limits->min_selected ?? 0 ) > $visible ) {
			$issues->add( IssueCode::Unreachable, "$path/constraints/minSelected" );
		}
	}
}
