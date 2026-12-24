<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Validation;

use Casoware\CustomChoices\Engine\Definition\FieldNode;
use Casoware\CustomChoices\Engine\Definition\Node;
use Casoware\CustomChoices\Engine\Definition\PriceMode;
use Casoware\CustomChoices\Engine\Definition\UnitBasis;
use Casoware\CustomChoices\Engine\IssueCode;
use stdClass;

/**
 * What all field types have in common.
 */
abstract class FieldKind implements NodeKind {
	/** @var list<string> Constraints that these types know. */
	protected const CONSTRAINTS = array();

	public function kind(): string {
		return 'field';
	}

	public function properties( DefinitionShapes $shapes ): array {
		return $shapes->field() + ( array() === static::CONSTRAINTS ? array() : array( 'constraints' => $shapes->constraints() ) );
	}

	public function shape( DefinitionShapes $shapes ): Shape {
		return $shapes->node_of( $this, array(), $this->narrowed( $shapes ) );
	}

	public function read( stdClass $data, DefinitionReader $reader ): Node {
		return $reader->field( $data );
	}

	public function check( Node $node, string $path, Issues $issues ): void {
		if ( ! $node instanceof FieldNode ) {
			return;
		}

		$before = $issues->count();
		$this->check_constraints( $node, $path, $issues );

		// A default is only as good as the constraints that it is held against.
		if ( null !== $node->default && $issues->count() === $before && null !== AnswerCheck::refuse( $node, $node->default ) ) {
			$issues->add( IssueCode::InvalidDefault, "$path/default" );
		}

		foreach ( $node->binding_sets() as $bindings ) {
			foreach ( $bindings as $at => $binding ) {
				if ( UnitBasis::Answer === $binding->per && 'number' !== $node->type ) {
					$issues->add( IssueCode::InvalidReference, "$path/$at/units/per" );
				}

				if ( PriceMode::Answer === $binding->price->mode && 'amount' !== $node->type ) {
					$issues->add( IssueCode::InvalidReference, "$path/$at/price/mode" );
				}
			}
		}
	}

	/**
	 * Constraints that no answer can meet.
	 */
	protected function check_constraints( FieldNode $node, string $path, Issues $issues ): void {}

	/**
	 * @return array<string, Shape>
	 */
	protected function narrowed( DefinitionShapes $shapes ): array {
		return array() === static::CONSTRAINTS ? array() : array( 'constraints' => $shapes->usable_constraints( static::CONSTRAINTS ) );
	}

	protected static function is_empty_range( int|null $min, int|null $max ): bool {
		return null !== $min && null !== $max && $min > $max;
	}
}
