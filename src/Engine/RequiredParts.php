<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine;

use Casoware\CustomChoices\Engine\Definition\EffectType;
use Casoware\CustomChoices\Engine\Definition\Node;
use Casoware\CustomChoices\Engine\Definition\ProductNode;

/**
 * Whether a product is incomplete when it is sold without its choices: one that has to be made, always or by a rule,
 * brings another product. A required question alone, such as for a name, brings none.
 */
final readonly class RequiredParts {
	/**
	 * @param list<Definition> $definitions
	 */
	public static function are_in( array $definitions ): bool {
		foreach ( $definitions as $definition ) {
			$demanded = self::demanded_by_rules( $definition );
			$follow   = FollowUps::of( $definition );

			foreach ( $definition->nodes as $node ) {
				// What follows one option is asked for only together with the choice of that option.
				if ( self::is_asked( $follow[ $node->id ]['field'] ?? $node, $demanded ) && self::brings_product( $node, $demanded ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * @return array<string, true> By ID of the node.
	 */
	public static function demanded_by_rules( Definition $definition ): array {
		$demanded = array();

		foreach ( $definition->rules as $rule ) {
			foreach ( $rule->effects as $effect ) {
				if ( EffectType::Require === $effect->type ) {
					$demanded[ $effect->node ] = true;
				}
			}
		}

		return $demanded;
	}

	/**
	 * @param array<string, true> $demanded Nodes that a rule can require.
	 */
	public static function is_asked( Node $node, array $demanded ): bool {
		return $node->visible && ( $node->required || isset( $demanded[ $node->id ] ) );
	}

	/**
	 * @param array<string, true> $demanded Nodes that a rule can require.
	 */
	private static function brings_product( Node $node, array $demanded ): bool {
		return self::is_asked( $node, $demanded )
			&& ( $node instanceof ProductNode || array() !== array_merge( ...$node->binding_sets() ) );
	}
}
