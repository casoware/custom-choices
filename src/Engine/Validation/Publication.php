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
use Casoware\CustomChoices\Engine\Definition\Operator;
use Casoware\CustomChoices\Engine\Definition\Predicate;
use Casoware\CustomChoices\Engine\InvalidInput;
use Casoware\CustomChoices\Engine\Issue;
use Casoware\CustomChoices\Engine\IssueCode;
use Casoware\CustomChoices\Engine\Json;
use Casoware\CustomChoices\Engine\Selection;

/**
 * What has to hold before a definition is published, as far as it can be said without the catalog.
 *
 * Paths point into the document. Each step needs the ones before it, so a definition with colliding IDs or
 * broken references is not searched for cycles, and one with cycles not for dead ends.
 */
final readonly class Publication {
	/** The path of the host product; no node or role may have it. */
	private const RESERVED = 'host';

	private NodeKinds $kinds;

	public function __construct( ?NodeKinds $kinds = null ) {
		$this->kinds = $kinds ?? NodeKinds::built_in();
	}

	/**
	 * @return list<Issue> Empty when nothing speaks against publishing.
	 */
	public function check( Definition $definition ): array {
		$issues = self::collisions( $definition );
		$found  = new Issues();
		$by_id  = array();

		foreach ( $definition->all_nodes() as $node ) {
			$by_id[ $node->id ] ??= $node;
		}

		foreach ( $definition->rules as $index => $rule ) {
			$this->check_predicate( $rule->when, "rules/$index/when", $by_id, $found );

			foreach ( $rule->effects as $effect ) {
				$this->check_effect( $effect, "rules/$index/then", $by_id, $found );
			}
		}

		if ( $definition->replaces === $definition->id ) {
			$found->add( IssueCode::InvalidReference, 'replaces' );
		}

		foreach ( $definition->all_nodes() as $path => $node ) {
			$this->kinds->of( $node )->check( $node, $path, $found );
		}

		$issues = array( ...$issues, ...$found->all(), ...self::check_example( $definition ) );

		if ( array() !== $issues ) {
			return $issues;
		}

		$cycle = RuleGraph::of( $definition->rules, $definition->nodes )->cycle;

		if ( array() !== $cycle ) {
			return array_map( static fn( int $index ): Issue => new Issue( IssueCode::Cycle, "rules/$index" ), $cycle );
		}

		return DeadEnds::find( $definition );
	}

	/**
	 * IDs that are not unique among definitions that share a host. With more than one definition the path
	 * starts with the ID of the definition.
	 *
	 * Rule and node IDs are unique. A role is unique too, except that the options of a single choice may repeat it,
	 * because only one of them is in force, and that a field may give its own ID to its product.
	 *
	 * @return list<Issue>
	 */
	public static function collisions( Definition ...$definitions ): array {
		$issues = new Issues();
		$nodes  = array();
		$rules  = array();
		$roles  = array();

		foreach ( $definitions as $definition ) {
			$prefix = count( $definitions ) > 1 ? "{$definition->id}/" : '';

			foreach ( $definition->all_nodes() as $path => $node ) {
				if ( self::RESERVED === $node->id || isset( $nodes[ $node->id ] ) ) {
					$issues->add( IssueCode::IdCollision, "$prefix$path/id" );
				} else {
					$nodes[ $node->id ] = $node;
				}
			}

			foreach ( $definition->rules as $index => $rule ) {
				if ( isset( $rules[ $rule->id ] ) ) {
					$issues->add( IssueCode::IdCollision, "{$prefix}rules/$index/id" );
				}

				$rules[ $rule->id ] = true;
			}
		}

		foreach ( $definitions as $definition ) {
			$prefix = count( $definitions ) > 1 ? "{$definition->id}/" : '';

			foreach ( $definition->all_nodes() as $path => $node ) {
				self::check_options( $node, "$prefix$path", $issues );
				$own = array();

				foreach ( $node->binding_sets() as $bindings ) {
					$set = array();

					foreach ( $bindings as $at => $binding ) {
						$role  = $binding->role;
						$other = $nodes[ $role ] ?? null;

						if ( self::RESERVED === $role || isset( $roles[ $role ] ) || isset( $set[ $role ] )
							|| ( null !== $other && ( $other !== $node || array() !== $node->candidates() ) ) ) {
							$issues->add( IssueCode::IdCollision, "$prefix$path/$at/role" );
						}

						$set[ $role ] = true;
					}

					$own += $set;
				}

				$roles += $own;
			}
		}

		return $issues->all();
	}

	private static function check_options( Node $node, string $path, Issues $issues ): void {
		$seen = array();

		foreach ( $node instanceof FieldNode ? $node->options : array() as $index => $option ) {
			if ( isset( $seen[ $option->id ] ) ) {
				$issues->add( IssueCode::IdCollision, "$path/options/$index/id" );
			}

			$seen[ $option->id ] = true;
		}
	}

	/**
	 * @param array<string, Node> $nodes By ID.
	 */
	private function check_predicate( Predicate $predicate, string $path, array $nodes, Issues $issues ): void {
		foreach ( $predicate->parts as $part ) {
			$this->check_predicate( $part, $path, $nodes, $issues );
		}

		if ( Operator::Between === $predicate->operator && $predicate->from > $predicate->to ) {
			$issues->add( IssueCode::Unreachable, $path );
		}

		if ( null === $predicate->operand ) {
			return;
		}

		$code = $this->refuse_operand( $predicate->operand, $predicate, $nodes );

		if ( null !== $code ) {
			$issues->add( $code, $path );
		}
	}

	/**
	 * @param array<string, Node> $nodes
	 */
	private function refuse_operand( Operand $operand, Predicate $predicate, array $nodes ): ?IssueCode {
		$id = $operand->node_id();

		if ( null !== $id ) {
			$node = $nodes[ $id ] ?? null;
			$word = OperandSource::Field === $operand->source ? 'field' : 'slot';

			if ( null === $node || $node->rule_word() !== $word || ! $node->takes_input() ) {
				return IssueCode::InvalidReference;
			}

			if ( ! in_array( $predicate->operator, Operator::COMPARISONS, true ) ) {
				return null;
			}

			if ( OperandSource::Count !== $operand->source ) {
				return $node->refuse_comparison( $predicate->operator, $predicate->literal );
			}
		}

		if ( ! in_array( $predicate->operator, Operator::COMPARISONS, true ) ) {
			return null;
		}

		// Counts and host properties are integers, attributes are texts; a customer can have several roles.
		$is_number = in_array( $operand->source, array( OperandSource::Count, OperandSource::Host ), true );
		$is_usable = Operator::Contains === $predicate->operator ? OperandSource::Customer === $operand->source : $is_number || ! in_array( $predicate->operator, Operator::ORDERING, true );

		foreach ( Operator::In === $predicate->operator ? (array) $predicate->literal : array( $predicate->literal ) as $value ) {
			$is_usable = $is_usable && ( $is_number ? is_int( $value ) : is_string( $value ) );
		}

		return $is_usable ? null : IssueCode::MalformedInput;
	}

	/**
	 * @param array<string, Node> $nodes By ID.
	 */
	private function check_effect( Effect $effect, string $path, array $nodes, Issues $issues ): void {
		$node = $nodes[ $effect->node ] ?? null;

		if ( null === $node || $node->rule_word() !== ( $effect->is_slot ? 'slot' : 'field' )
			|| ( EffectType::Hide !== $effect->type && ! $node->takes_input() )
			|| ( null !== $effect->option && ( ! $node instanceof FieldNode || null === $node->option( $effect->option ) || EffectType::Require === $effect->type ) ) ) {
			$issues->add( IssueCode::InvalidReference, $path );
			return;
		}

		$known = array_map( static fn( Definition\ProductRef $product ): int => $product->concrete_id(), $node->candidates() );

		if ( array() !== array_diff( $effect->products, $known ) ) {
			$issues->add( IssueCode::InvalidReference, $path );
		}

		if ( null !== $effect->min && null !== $effect->max && $effect->min > $effect->max ) {
			$issues->add( IssueCode::Unreachable, $path );
		}
	}

	/**
	 * The saved example has to be a selection. Whether it can be bought is for the evaluator to say.
	 *
	 * @return list<Issue>
	 */
	private static function check_example( Definition $definition ): array {
		if ( null === $definition->example ) {
			return array();
		}

		try {
			$issues = Selection::from_data( Json::decode( $definition->example, null, DefinitionReader::MAX_DEPTH ) )->structure_issues();
		} catch ( InvalidInput $error ) {
			$issues = $error->issues;
		}

		return array_map( static fn( Issue $issue ): Issue => new Issue( $issue->error, rtrim( "example/{$issue->path}", '/' ) ), $issues );
	}
}
