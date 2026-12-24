<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Node;

use Casoware\CustomChoices\Engine\Definition\Binding;
use Casoware\CustomChoices\Engine\Definition\FieldNode;
use Casoware\CustomChoices\Engine\Definition\Node;
use Casoware\CustomChoices\Engine\Definition\PriceMode;
use Casoware\CustomChoices\Engine\Definition\UnitBasis;
use Casoware\CustomChoices\Engine\Evaluation\Control;
use Casoware\CustomChoices\Engine\Evaluation\Occurrence;
use Casoware\CustomChoices\Engine\Evaluation\Showcase;
use Casoware\CustomChoices\Engine\Issue;
use Casoware\CustomChoices\Engine\IssueCode;
use Casoware\CustomChoices\Engine\Plan\Answer;
use Casoware\CustomChoices\Engine\PriceContext;
use Casoware\CustomChoices\Engine\Validation\AnswerCheck;
use Casoware\CustomChoices\Engine\Validation\DefinitionReader;
use Casoware\CustomChoices\Engine\Validation\DefinitionShapes;
use Casoware\CustomChoices\Engine\Validation\Issues;
use Casoware\CustomChoices\Engine\Validation\Shape;
use LogicException;
use stdClass;

/**
 * What all field types have in common.
 */
abstract class FieldType implements NodeType {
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
		if ( null !== $node->default && $issues->count() === $before && null !== $this->refuse_default( $node, $node->default ) ) {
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

	public function validate_answer( Control $control, PriceContext $prices ): array {
		$code = null === $control->value ? null : AnswerCheck::refuse( self::field_of( $control ), $control->value );

		return null === $code ? array() : array( new Issue( $code, $control->path ) );
	}

	public function lines( Control $control, PriceContext $prices ): array {
		if ( ! $control->is_answered() ) {
			return array();
		}

		return array_map( static fn( Binding $binding ): Occurrence => Occurrence::of_binding( $binding, $control ), self::field_of( $control )->bindings );
	}

	public function describe( Control $control, Showcase $showcase ): Description {
		$node = self::field_of( $control );

		return new Description(
			array(
				'placeholder' => $node->placeholder,
				'default'     => $node->default,
				'private'     => 'private' === $node->privacy,
				'products'    => self::bound_products( $node->bindings, $showcase ),
			),
			$this->answer( $control, $node )
		);
	}

	protected function answer( Control $control, FieldNode $node ): Answer {
		return new Answer(
			$control->path,
			$node->id,
			$node->label,
			(string) $node->type,
			null === $control->value ? Answer::OMITTED : Answer::VALUE,
			$control->value,
			is_private: 'private' === $node->privacy
		);
	}

	/**
	 * What an answer adds to the build.
	 *
	 * @param list<Binding> $bindings
	 * @return list<array<string, mixed>>
	 */
	protected static function bound_products( array $bindings, Showcase $showcase ): array {
		return array_map(
			static fn( Binding $binding ): array => array(
				'role'  => $binding->role,
				'per'   => $binding->per->value,
				'count' => $binding->count,
			) + $showcase->product( $binding->product, $binding->price ),
			$bindings
		);
	}

	protected static function field_of( Control $control ): FieldNode {
		return $control->node instanceof FieldNode ? $control->node : throw new LogicException( 'The node is not a field.' );
	}

	/**
	 * What is wrong with a default, as far as it can be said without the shop.
	 *
	 * @param string|bool|list<string> $value
	 */
	protected function refuse_default( FieldNode $node, string|bool|array $value ): ?IssueCode {
		return AnswerCheck::refuse( $node, $value );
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
