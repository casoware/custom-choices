<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Validation;

use Casoware\CustomChoices\Engine\Definition\Node;
use Casoware\CustomChoices\Engine\Definition\Rule;

/**
 * The order in which rules have to be evaluated: a rule that changes a node comes before every rule that reads it.
 */
final readonly class RuleGraph {
	/**
	 * @param list<Rule> $order Rules in evaluation order; without the ones that wait for each other.
	 * @param list<int>  $cycle Positions, in the given list, of rules that depend on themselves.
	 */
	private function __construct(
		public array $order,
		public array $cycle,
	) {}

	/**
	 * @param list<Rule> $rules Several definitions of one host contribute one list.
	 * @param list<Node> $nodes With unique IDs, children included in their parents.
	 */
	public static function of( array $rules, array $nodes ): self {
		$inside  = array();
		$readers = array();

		self::collect_descendants( $nodes, $inside );

		foreach ( $rules as $index => $rule ) {
			foreach ( $rule->when->operands() as $operand ) {
				$node = $operand->node_id();

				if ( null !== $node ) {
					$readers[ $node ][ $index ] = true;
				}
			}
		}

		$next    = array();
		$waiting = array_fill( 0, count( $rules ), 0 );

		foreach ( $rules as $index => $rule ) {
			$followers = array();

			foreach ( $rule->effects as $effect ) {
				foreach ( $inside[ $effect->node ] ?? array( $effect->node ) as $node ) {
					$followers += $readers[ $node ] ?? array();
				}
			}

			$next[ $index ] = array_keys( $followers );

			foreach ( $next[ $index ] as $follower ) {
				++$waiting[ $follower ];
			}
		}

		$order = self::sort( $next, $waiting );
		$stuck = array_diff( array_keys( $rules ), $order );

		return new self(
			array_map( static fn( int $index ): Rule => $rules[ $index ], $order ),
			array_values( array_filter( $stuck, static fn( int $index ): bool => self::returns_to( $index, $next ) ) )
		);
	}

	/**
	 * A node together with everything inside it: hiding a slot hides its questions.
	 *
	 * @param list<Node>                  $nodes
	 * @param array<string, list<string>> $inside
	 * @return list<string> IDs of the nodes and everything inside them.
	 */
	private static function collect_descendants( array $nodes, array &$inside ): array {
		$all = array();

		foreach ( $nodes as $node ) {
			$inside[ $node->id ] = array( $node->id, ...self::collect_descendants( $node->children(), $inside ) );
			array_push( $all, ...$inside[ $node->id ] );
		}

		return $all;
	}

	/**
	 * Of the rules that wait for nothing, the first in the list goes first.
	 *
	 * @param array<int, list<int>> $next
	 * @param array<int, int>       $waiting Number of rules that have to come before.
	 * @return list<int>
	 */
	private static function sort( array $next, array $waiting ): array {
		$ready = array_keys( $waiting, 0, true );
		$order = array();

		while ( array() !== $ready ) {
			$index = min( $ready );
			unset( $ready[ array_search( $index, $ready, true ) ] );
			$order[] = $index;

			foreach ( $next[ $index ] as $follower ) {
				if ( 0 === --$waiting[ $follower ] ) {
					$ready[] = $follower;
				}
			}
		}

		return $order;
	}

	/**
	 * @param array<int, list<int>> $next
	 */
	private static function returns_to( int $start, array $next ): bool {
		$seen = array();
		$todo = $next[ $start ];

		while ( array() !== $todo ) {
			$index = array_pop( $todo );

			if ( $index === $start ) {
				return true;
			}

			if ( ! isset( $seen[ $index ] ) ) {
				$seen[ $index ] = true;
				array_push( $todo, ...$next[ $index ] );
			}
		}

		return false;
	}
}
