<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Validation;

use Casoware\CustomChoices\Engine\Definition;
use Casoware\CustomChoices\Engine\Definition\Effect;
use Casoware\CustomChoices\Engine\Definition\EffectType;
use Casoware\CustomChoices\Engine\Definition\FieldNode;
use Casoware\CustomChoices\Engine\Definition\Node;
use Casoware\CustomChoices\Engine\Definition\Operand;
use Casoware\CustomChoices\Engine\Definition\OperandSource;
use Casoware\CustomChoices\Engine\Definition\ProductNode;
use Casoware\CustomChoices\Engine\Definition\SlotNode;
use Casoware\CustomChoices\Engine\Definition\Unknown;
use Casoware\CustomChoices\Engine\Issue;
use Casoware\CustomChoices\Engine\IssueCode;

/**
 * Finds options and products that no valid selection can contain, and nodes that can never be satisfied.
 *
 * It assumes one choice at a time and leaves everything else unknown, so what it reports is certain. It does not
 * find dead ends that need two choices together: whether a valid selection exists at all is proven by evaluating.
 */
final class DeadEnds {
	/** @var list<Effect> Effects that certainly apply. */
	private array $certain = array();

	/** @var array<string, true> IDs of nodes that may be hidden. */
	private array $maybe_hidden = array();

	/**
	 * @param string|int|null $value Option ID or concrete product ID.
	 */
	private function __construct( private readonly Definition $definition, private readonly ?Node $chosen, private readonly string|int|null $value ) {
		foreach ( $definition->rules as $rule ) {
			$truth = $rule->when->evaluate( $this->value_of( ... ), null );

			foreach ( false === $truth ? array() : $rule->effects as $effect ) {
				if ( true === $truth ) {
					$this->certain[] = $effect;
				}

				if ( EffectType::Hide === $effect->type && null === $effect->option ) {
					$this->maybe_hidden[ $effect->node ] = true;
				}
			}
		}
	}

	/**
	 * @param Definition $definition With valid references and without cycles.
	 * @return list<Issue>
	 */
	public static function find( Definition $definition ): array {
		$paths = array_flip( array_map( static fn( Node $node ): string => $node->id, $definition->all_nodes() ) );
		$dead  = ( new self( $definition, null, null ) )->unsatisfiable();

		if ( array() !== $dead ) {
			return array_map( static fn( string $id ): Issue => new Issue( IssueCode::Unreachable, (string) $paths[ $id ] ), $dead );
		}

		$mentioned = array();
		$issues    = array();

		foreach ( $definition->rules as $rule ) {
			foreach ( $rule->when->operands() as $operand ) {
				$mentioned[ (string) $operand->node_id() ] = true;
			}

			foreach ( $rule->effects as $effect ) {
				$mentioned[ $effect->node ] = true;
			}
		}

		foreach ( $definition->nodes as $index => $node ) {
			foreach ( isset( $mentioned[ $node->id ] ) ? self::choices( $node ) : array() as $path => $value ) {
				if ( ( new self( $definition, $node, $value ) )->is_impossible() ) {
					$issues[] = new Issue( IssueCode::Unreachable, "nodes/$index/$path" );
				}
			}
		}

		return $issues;
	}

	/**
	 * Values that can be assumed: of nodes that take exactly one.
	 *
	 * @return array<string, string|int> By position in the node.
	 */
	private static function choices( Node $node ): array {
		$choices = array();

		if ( $node instanceof FieldNode && ! $node->is_multiple() ) {
			foreach ( $node->options as $index => $option ) {
				if ( $option->visible ) {
					$choices[ "options/$index" ] = $option->id;
				}
			}
		} elseif ( $node instanceof SlotNode && ! $node->is_multiple() ) {
			foreach ( $node->products as $index => $product ) {
				$choices[ "source/products/$index" ] = $product->concrete_id();
			}
		}

		return $choices;
	}

	private function value_of( Operand $operand ): string|int|Unknown {
		return null !== $this->chosen && $operand->node_id() === $this->chosen->id && OperandSource::Count !== $operand->source && null !== $this->value
			? $this->value
			: Unknown::Value;
	}

	private function is_impossible(): bool {
		foreach ( $this->certain as $effect ) {
			if ( null !== $this->chosen && $effect->node === $this->chosen->id && $this->forbids( $effect ) ) {
				return true;
			}
		}

		return array() !== $this->unsatisfiable();
	}

	/**
	 * Whether the effect on the chosen node rules out the chosen value.
	 */
	private function forbids( Effect $effect ): bool {
		return match ( $effect->type ) {
			EffectType::Hide, EffectType::Disable => null === $effect->option || $effect->option === $this->value,
			EffectType::AllowOnly                 => ! in_array( $this->value, $effect->products, true ),
			EffectType::Exclude                   => in_array( $this->value, $effect->products, true ),
			default                               => false,
		};
	}

	/**
	 * Nodes that need a valid choice and cannot have one. A node that may be hidden needs none.
	 *
	 * @return list<string> Node IDs.
	 */
	private function unsatisfiable(): array {
		$dead = array();

		foreach ( $this->definition->nodes as $node ) {
			$effects  = array_filter( $this->certain, static fn( Effect $effect ): bool => $effect->node === $node->id );
			$required = $node->required;

			foreach ( $effects as $effect ) {
				$required = $required || EffectType::Require === $effect->type;
			}

			if ( $required && $node->visible && ! isset( $this->maybe_hidden[ $node->id ] ) && ! self::has_choice( $node, $effects ) ) {
				$dead[] = $node->id;
			}
		}

		return $dead;
	}

	/**
	 * @param array<int, Effect> $effects That certainly apply to the node.
	 */
	private static function has_choice( Node $node, array $effects ): bool {
		$options  = $node instanceof FieldNode && $node->is_choice() ? array_map( static fn( Definition\Option $option ): string => $option->id, $node->visible_options() ) : null;
		$products = $node instanceof ProductNode ? array_map( static fn( Definition\ProductRef $product ): int => $product->concrete_id(), $node->products ) : null;
		$min      = $node instanceof SlotNode ? $node->units->range->min : 0;
		$max      = $node instanceof SlotNode ? $node->units->range->max : PHP_INT_MAX;

		foreach ( $effects as $effect ) {
			if ( EffectType::Disable === $effect->type && null === $effect->option ) {
				return false;
			}

			if ( null !== $effect->option ) {
				$options = array_diff( $options ?? array(), array( $effect->option ) );
			}

			if ( EffectType::AllowOnly === $effect->type ) {
				$products = array_intersect( $products ?? array(), $effect->products );
			} elseif ( EffectType::Exclude === $effect->type ) {
				$products = array_diff( $products ?? array(), $effect->products );
			}

			$min = max( $min, $effect->min ?? $min );
			$max = min( $max, $effect->max ?? $max );
		}

		$needed = $node instanceof FieldNode ? $node->least_answers() : 1;

		return ( null === $options || count( $options ) >= $needed ) && array() !== $products && $min <= $max;
	}
}
