<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Validation;

use Casoware\CustomChoices\Engine\Definition;
use Casoware\CustomChoices\Engine\Definition\Binding;
use Casoware\CustomChoices\Engine\Definition\BoxNode;
use Casoware\CustomChoices\Engine\Definition\Constraints;
use Casoware\CustomChoices\Engine\Definition\Effect;
use Casoware\CustomChoices\Engine\Definition\EffectType;
use Casoware\CustomChoices\Engine\Definition\FieldNode;
use Casoware\CustomChoices\Engine\Definition\Fulfillment;
use Casoware\CustomChoices\Engine\Definition\HostIncentive;
use Casoware\CustomChoices\Engine\Definition\LinkMode;
use Casoware\CustomChoices\Engine\Definition\Node;
use Casoware\CustomChoices\Engine\Definition\Operand;
use Casoware\CustomChoices\Engine\Definition\OperandSource;
use Casoware\CustomChoices\Engine\Definition\Operator;
use Casoware\CustomChoices\Engine\Definition\Option;
use Casoware\CustomChoices\Engine\Definition\Outcome;
use Casoware\CustomChoices\Engine\Definition\PackageRule;
use Casoware\CustomChoices\Engine\Definition\Predicate;
use Casoware\CustomChoices\Engine\Definition\PriceBasis;
use Casoware\CustomChoices\Engine\Definition\PriceMode;
use Casoware\CustomChoices\Engine\Definition\PriceRule;
use Casoware\CustomChoices\Engine\Definition\ProductRef;
use Casoware\CustomChoices\Engine\Definition\Range;
use Casoware\CustomChoices\Engine\Definition\Rule;
use Casoware\CustomChoices\Engine\Definition\Scope;
use Casoware\CustomChoices\Engine\Definition\SlotNode;
use Casoware\CustomChoices\Engine\Definition\Target;
use Casoware\CustomChoices\Engine\Definition\UnitBasis;
use Casoware\CustomChoices\Engine\Definition\UnitRule;
use Casoware\CustomChoices\Engine\InvalidInput;
use Casoware\CustomChoices\Engine\Issue;
use Casoware\CustomChoices\Engine\IssueCode;
use Casoware\CustomChoices\Engine\Json;
use JsonException;
use LogicException;
use stdClass;

/**
 * Turns the JSON of a definition into value objects.
 */
final readonly class DefinitionReader {
	/** Deep enough for every nesting that the limits allow. */
	public const MAX_DEPTH = 128;

	private DefinitionShapes $shapes;

	public function __construct( private NodeKinds $kinds ) {
		$this->shapes = new DefinitionShapes( $kinds );
	}

	/**
	 * What schemas/definition.schema.json has to say about the document.
	 *
	 * @param mixed $data Decoded JSON with objects as stdClass.
	 * @return list<Issue>
	 */
	public function schema_issues( mixed $data ): array {
		$issues = new Issues();
		$this->shapes->document()->check( $data, '', $issues );

		return $issues->in_structure_order();
	}

	/**
	 * @param mixed $data Decoded JSON with objects as stdClass.
	 * @throws InvalidInput When the document does not follow the schema or cannot be used.
	 */
	public function read( mixed $data ): Definition {
		$data = Json::normalize( $data );
		InvalidInput::throw_if( $this->schema_issues( $data ) );
		InvalidInput::throw_if( $this->usage_issues( $data ) );

		try {
			$canonical = Json::canonical( $data );
		} catch ( JsonException ) {
			InvalidInput::refuse( IssueCode::MalformedInput );
		}

		return new Definition(
			$data->id,
			$data->revision,
			$data->preset,
			$data->priority ?? 0,
			$data->placement ?? 'form',
			array_map( $this->target( ... ), $data->targets->include ),
			array_map( $this->target( ... ), $data->targets->exclude ),
			isset( $data->package ) ? self::package( $data->package ) : null,
			$this->nodes( $data->nodes ),
			array_map( $this->rule( ... ), $data->rules ),
			$data->replaces ?? null,
			isset( $data->example ) ? Json::canonical( $data->example ) : null,
			array_map( get_object_vars( ... ), get_object_vars( $data->translations ?? new stdClass() ) ),
			$canonical
		);
	}

	/**
	 * Only for which hosts the document is meant. Its other parts can be anything.
	 *
	 * @param stdClass $data The document or a part of it.
	 * @throws InvalidInput When that cannot be said.
	 */
	public function scope( stdClass $data ): Scope {
		$issues = new Issues();
		$this->shapes->scope()->check( (object) array_intersect_key( get_object_vars( $data ), array_flip( DefinitionShapes::SCOPE ) ), '', $issues );
		InvalidInput::throw_if( $issues->in_structure_order() );

		return new Scope( $data->id, $data->revision, $data->priority ?? 0, array_map( $this->target( ... ), $data->targets->include ), array_map( $this->target( ... ), $data->targets->exclude ), $data->replaces ?? null );
	}

	/**
	 * @param list<stdClass> $nodes
	 * @return list<Node>
	 */
	public function nodes( array $nodes ): array {
		return array_map( fn( stdClass $node ): Node => $this->kind_of( $node )?->read( $node, $this ) ?? throw new LogicException( 'The node was not checked.' ), $nodes );
	}

	public function field( stdClass $data ): FieldNode {
		$limits = $data->constraints ?? new stdClass();

		return new FieldNode(
			$data->id,
			$data->type,
			$data->label ?? '',
			$data->help ?? '',
			$data->required ?? false,
			$data->visible ?? true,
			$data->placeholder ?? '',
			$data->privacy ?? 'public',
			$data->default ?? null,
			new Constraints(
				$limits->minGraphemes ?? null,
				$limits->maxGraphemes ?? null,
				$limits->charset ?? 'any',
				$limits->min ?? null,
				$limits->max ?? null,
				$limits->step ?? null,
				$limits->scale ?? null,
				$limits->minSelected ?? null,
				$limits->maxSelected ?? null
			),
			array_map( $this->option( ... ), $data->options ?? array() ),
			array_map( $this->binding( ... ), $data->bindings ?? array() ),
			'item' === ( $data->shownAs ?? 'choice' ),
			$data->relativeTo ?? null
		);
	}

	public function slot( stdClass $data ): SlotNode {
		return new SlotNode(
			$data->id,
			$data->label ?? '',
			$data->help ?? '',
			$data->required ?? false,
			$data->visible ?? true,
			array_map( $this->product( ... ), $data->source->products ),
			$this->price( $data->price ),
			LinkMode::from( $data->link ),
			Fulfillment::from( $data->fulfillment ),
			new Range( $data->select->min, $data->select->max ),
			new UnitRule( UnitBasis::from( $data->units->per ), new Range( $data->units->min, $data->units->max ), $data->units->step, $data->units->default ),
			isset( $data->hostIncentive ) ? new HostIncentive( $data->hostIncentive->percentOffBps ?? null, $data->hostIncentive->amountOff ?? null ) : null,
			$this->nodes( $data->children ?? array() )
		);
	}

	public function box( stdClass $data ): BoxNode {
		return new BoxNode(
			$data->id,
			$data->label ?? '',
			$data->help ?? '',
			$data->required ?? false,
			$data->visible ?? true,
			array_map( $this->product( ... ), $data->source->products ),
			$this->price( $data->price ),
			LinkMode::from( $data->link ?? LinkMode::Linked->value ),
			Fulfillment::from( $data->fulfillment ),
			new Range( $data->fill->min, $data->fill->max )
		);
	}

	public function price( stdClass $data ): PriceRule {
		return new PriceRule( PriceMode::from( $data->mode ), $data->amount ?? null, PriceBasis::from( $data->basis ?? PriceBasis::Active->value ), $data->bps ?? null, $data->saleCap ?? false );
	}

	public function binding( stdClass $data ): Binding {
		return new Binding( $data->role, $this->product( $data ), UnitBasis::from( $data->units->per ), $data->units->count, $this->price( $data->price ), Fulfillment::from( $data->fulfillment ) );
	}

	public function option( stdClass $data ): Option {
		return new Option(
			$data->id,
			$data->label,
			Outcome::from( $data->outcome ),
			array_map( $this->binding( ... ), $data->bindings ?? array() ),
			$data->visible ?? true,
			$data->instruction ?? '',
			$data->help ?? '',
			$data->code ?? null,
			$data->imageId ?? null,
			$data->color ?? null
		);
	}

	/**
	 * @param stdClass $data Anything with productId, variationId and attributes.
	 */
	public function product( stdClass $data ): ProductRef {
		$attributes = get_object_vars( $data->attributes ?? new stdClass() );
		$fixed      = array_filter( $attributes, is_string( ... ) );

		return new ProductRef( $data->productId, $data->variationId ?? null, $fixed, array_map( strval( ... ), array_keys( array_diff_key( $attributes, $fixed ) ) ) );
	}

	private static function package( stdClass $data ): PackageRule {
		$size = isset( $data->lengthMm ) ? array( $data->lengthMm, $data->widthMm, $data->heightMm ) : null;

		return new PackageRule( $data->mode, $data->weight ?? null, $data->tareGrams ?? null, $data->fixedGrams ?? null, $size, $data->shippingClass ?? null );
	}

	/**
	 * Limits and combinations that the schema cannot express.
	 *
	 * @return list<Issue>
	 */
	private function usage_issues( stdClass $data ): array {
		$issues = new Issues();

		foreach ( array( 'include', 'exclude' ) as $side ) {
			foreach ( $data->targets->{$side} as $index => $target ) {
				if ( array() === get_object_vars( $target ) ) {
					$issues->add( IssueCode::MalformedInput, "targets/$side/$index" );
				}
			}
		}

		$sizes = array( 'lengthMm', 'widthMm', 'heightMm' );
		$given = array_keys( array_intersect_key( get_object_vars( $data->package ?? new stdClass() ), array_flip( $sizes ) ) );

		// A carrier can do nothing with two of the three.
		foreach ( array() === $given ? array() : array_diff( $sizes, $given ) as $name ) {
			$issues->add( IssueCode::MalformedInput, "package/$name" );
		}

		$total = $this->check_nodes( $data->nodes, 'nodes', $issues );

		if ( $total > DefinitionShapes::MAX_NODES ) {
			$issues->add( IssueCode::LimitExceeded, 'nodes' );
		}

		foreach ( $data->rules as $index => $rule ) {
			RuleShapes::check_usable( $rule, "rules/$index", $issues );
		}

		// Only the example can still hold numbers that are not integers.
		$this->check_numbers( $data->example ?? null, 'example', $issues );

		return $issues->in_structure_order();
	}

	/**
	 * @param list<stdClass> $nodes
	 * @return int Number of nodes, children included.
	 */
	private function check_nodes( array $nodes, string $path, Issues $issues ): int {
		$total = count( $nodes );

		foreach ( $nodes as $index => $node ) {
			$at   = "$path/$index";
			$kind = $this->kind_of( $node );

			if ( null === $kind ) {
				$issues->add( IssueCode::MalformedInput, "$at/type" );
				continue;
			}

			$kind->shape( $this->shapes )->check( $node, $at, $issues );
			$total += $this->check_nodes( $node->children ?? array(), "$at/children", $issues );
		}

		return $total;
	}

	private function check_numbers( mixed $value, string $path, Issues $issues ): void {
		if ( is_float( $value ) ) {
			$issues->add( Json::is_integral( $value ) ? IssueCode::LimitExceeded : IssueCode::MalformedInput, $path );
		} elseif ( is_array( $value ) || $value instanceof stdClass ) {
			foreach ( is_array( $value ) ? $value : get_object_vars( $value ) as $key => $item ) {
				$this->check_numbers( $item, "$path/$key", $issues );
			}
		}
	}

	/**
	 * A kind without types is found even when a type is given; its shape then refuses the type.
	 */
	private function kind_of( stdClass $node ): ?NodeKind {
		return $this->kinds->find( $node->kind, $node->type ?? null ) ?? $this->kinds->find( $node->kind, null );
	}

	private function target( stdClass $data ): Target {
		return new Target( $data->productId ?? null, $data->variationId ?? null, $data->category ?? null, $data->tag ?? null, $data->productType ?? null, $data->all ?? false );
	}

	private function rule( stdClass $data ): Rule {
		$effects = array();

		foreach ( $data->then as $effect ) {
			foreach ( EffectType::cases() as $type ) {
				if ( isset( $effect->{$type->value} ) ) {
					$effects[] = $this->effect( $type, $effect->{$type->value} );
				}
			}
		}

		return new Rule( $data->id, $this->predicate( $data->when ), $effects, $data->reason ?? '' );
	}

	private function effect( EffectType $type, stdClass $data ): Effect {
		return new Effect( $type, $data->slot ?? $data->field, isset( $data->slot ), $data->option ?? null, $data->products ?? array(), $data->min ?? null, $data->max ?? null );
	}

	private function predicate( stdClass $data ): Predicate {
		$parts = array();

		foreach ( Operator::cases() as $operator ) {
			$value = $data->{$operator->value} ?? null;

			if ( null === $value ) {
				continue;
			}

			$parts[] = match ( true ) {
				Operator::All === $operator, Operator::Any === $operator => new Predicate( $operator, array_map( $this->predicate( ... ), $value ) ),
				Operator::Not === $operator                              => new Predicate( $operator, array( $this->predicate( $value ) ) ),
				Operator::Between === $operator                          => new Predicate( $operator, from: $value->from, to: $value->to ),
				in_array( $operator, Operator::COMPARISONS, true )                               => new Predicate( $operator, operand: $this->operand( $value[0] ), literal: $value[1] ),
				default                                                  => new Predicate( $operator, operand: $this->operand( $value ) ),
			};
		}

		return 1 === count( $parts ) ? $parts[0] : new Predicate( Operator::All, $parts );
	}

	private function operand( stdClass $data ): Operand {
		$source = (string) array_key_first( get_object_vars( $data ) );

		return new Operand( OperandSource::from( $source ), $data->{$source} );
	}
}
