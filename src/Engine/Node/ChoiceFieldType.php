<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Node;

use Casoware\CustomChoices\Engine\Definition\FieldNode;
use Casoware\CustomChoices\Engine\Definition\Node;
use Casoware\CustomChoices\Engine\Definition\Option;
use Casoware\CustomChoices\Engine\Definition\Outcome;
use Casoware\CustomChoices\Engine\Evaluation\Control;
use Casoware\CustomChoices\Engine\Evaluation\Occurrence;
use Casoware\CustomChoices\Engine\Evaluation\Showcase;
use Casoware\CustomChoices\Engine\Issue;
use Casoware\CustomChoices\Engine\IssueCode;
use Casoware\CustomChoices\Engine\Plan\Answer;
use Casoware\CustomChoices\Engine\PriceContext;
use Casoware\CustomChoices\Engine\Validation\DefinitionShapes;
use Casoware\CustomChoices\Engine\Validation\Issues;
use Casoware\CustomChoices\Engine\Validation\Shape;
use stdClass;

/**
 * A field with options.
 */
final class ChoiceFieldType extends FieldType {
	protected const CONSTRAINTS = array( 'minSelected', 'maxSelected' );

	public function types(): array {
		return FieldNode::CHOICE_TYPES;
	}

	public function properties( DefinitionShapes $shapes ): array {
		return parent::properties( $shapes ) + array(
			'options'    => Shape::list_of( $shapes->option() ),
			'relativeTo' => $shapes->id(),
		);
	}

	public function shape( DefinitionShapes $shapes ): Shape {
		$options = array( 'options' => Shape::list_of( $shapes->usable_option(), 1 ) );

		return $shapes->node_of( $this, array( 'options' ), $this->narrowed( $shapes ) + $options )->also(
			static function ( stdClass $data, string $path, Issues $issues ): void {
				if ( isset( $data->constraints ) && ! in_array( $data->type, FieldNode::MULTI_CHOICE_TYPES, true ) ) {
					$issues->add( IssueCode::UnexpectedProperty, Shape::join( $path, 'constraints' ) );
				}

				foreach ( 'swatch' === $data->type ? array() : $data->options as $index => $option ) {
					if ( isset( $option->color ) ) {
						$issues->add( IssueCode::UnexpectedProperty, "$path/options/$index/color" );
					}
				}
			}
		);
	}

	public function check( Node $node, string $path, Issues $issues ): void {
		parent::check( $node, $path, $issues );

		if ( ! $node instanceof FieldNode || null === $node->relative_to || null !== $node->reference() ) {
			return;
		}

		$option = $node->option( $node->relative_to );
		$issues->add(
			match ( true ) {
				! $node->is_comparable() => IssueCode::UnexpectedProperty,
				null === $option         => IssueCode::UnknownOption,
				default                  => IssueCode::HiddenOption,
			},
			"$path/relativeTo"
		);
	}

	/**
	 * Several answers are a set, kept in the order of the options.
	 */
	public function normalize( Node $node, string|bool|array $given ): string|bool|array|null {
		if ( '' === $given || array() === $given ) {
			return null;
		}

		if ( is_array( $given ) && $node instanceof FieldNode && $node->is_multiple() ) {
			$order = array_flip( array_map( static fn( Option $option ): string => $option->id, $node->options ) );
			usort( $given, static fn( string $a, string $b ): int => array( $order[ $a ] ?? PHP_INT_MAX, $a ) <=> array( $order[ $b ] ?? PHP_INT_MAX, $b ) );
		}

		return $given;
	}

	public function validate_answer( Control $control, PriceContext $prices ): array {
		$issues = parent::validate_answer( $control, $prices );

		foreach ( array() === $issues ? self::chosen( $control ) : array() as $option ) {
			if ( $control->is_option_refused( $option->id ) ) {
				return array( new Issue( IssueCode::InactiveAnswer, $control->path ) );
			}
		}

		return $issues;
	}

	public function lines( Control $control, PriceContext $prices ): array {
		$lines = array();

		foreach ( self::chosen( $control ) as $option ) {
			foreach ( $option->bindings as $binding ) {
				$lines[] = Occurrence::of_binding( $binding, $control );
			}
		}

		return $lines;
	}

	public function describe( Control $control, Showcase $showcase ): Description {
		$node        = self::field_of( $control );
		$description = parent::describe( $control, $showcase );
		$details     = $description->details;
		$options     = array();
		unset( $details['products'] );

		foreach ( $node->visible_options() as $option ) {
			if ( ! $control->is_option_hidden( $option->id ) ) {
				$options[] = array(
					'id'       => $option->id,
					'label'    => $option->label,
					'help'     => $option->help,
					'imageId'  => $option->image_id,
					'color'    => $option->color,
					'enabled'  => ! $control->is_option_refused( $option->id ),
					'reason'   => $control->option_reason( $option->id ),
					'products' => self::bound_products( $option->bindings, $showcase ),
				);
			}
		}

		return new Description(
			$details + array(
				'options'     => $options,
				'minSelected' => $node->constraints->min_selected,
				'maxSelected' => $node->constraints->max_selected,
			) + self::relative_to( $node, $options ),
			$description->answer
		);
	}

	/**
	 * The option that amounts are relative to, while its amount is there to compare with. Stock and rules that only disable
	 * it change nothing.
	 *
	 * @param list<array<string, mixed>> $options That the form shows.
	 * @return array{relativeTo?: string}
	 */
	private static function relative_to( FieldNode $node, array $options ): array {
		$id    = $node->reference()?->id;
		$shown = array_column( $options, 'products', 'id' )[ $id ?? '' ] ?? null;

		return null === $id || null === $shown || in_array( null, array_column( $shown, 'unitAmount' ), true ) ? array() : array( 'relativeTo' => $id );
	}

	/**
	 * With several options the outcome is the strongest one: products, then "supplied with the product", then none.
	 */
	protected function answer( Control $control, FieldNode $node ): Answer {
		$options  = self::chosen( $control );
		$outcomes = array_map( static fn( Option $option ): Outcome => $option->outcome, $options );
		$outcome  = Answer::OMITTED;

		foreach ( array( Outcome::None, Outcome::Base, Outcome::Bindings ) as $candidate ) {
			$outcome = in_array( $candidate, $outcomes, true ) ? $candidate->value : $outcome;
		}

		return new Answer(
			$control->path,
			$node->id,
			$node->label,
			(string) $node->type,
			$outcome,
			$control->value,
			array_map( static fn( Option $option ): string => $option->label, $options ),
			'private' === $node->privacy,
			array_values( array_filter( array_map( static fn( Option $option ): string => $option->code ?? '', $options ) ) ),
			array_values( array_filter( array_map( static fn( Option $option ): string => $option->instruction, $options ) ) )
		);
	}

	/**
	 * @return list<Option> In the order of the options. An unknown ID has none.
	 */
	private static function chosen( Control $control ): array {
		return array_values( array_filter( self::field_of( $control )->options, static fn( Option $option ): bool => in_array( $option->id, (array) $control->value, true ) ) );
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
