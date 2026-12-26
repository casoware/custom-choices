<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine;

use Casoware\CustomChoices\Engine\Definition\EffectType;
use Casoware\CustomChoices\Engine\Definition\FieldNode;
use Casoware\CustomChoices\Engine\Definition\Node;
use Casoware\CustomChoices\Engine\Definition\OperandSource;
use Casoware\CustomChoices\Engine\Definition\Operator;
use Casoware\CustomChoices\Engine\Definition\Predicate;
use Casoware\CustomChoices\Engine\Definition\Rule;

/**
 * Choices that belong to one option of another one, such as "Which color?" to "With a shade": a rule hides them unless
 * that option is chosen, and nothing else is said about them. Whoever asks what a product costs at least, or whether it
 * can be sold without choices, can count them as a part of the option.
 */
final class FollowUps {
	/**
	 * @return array<string, array{field: FieldNode, option: string, rule: Rule}> By ID of the choice that follows.
	 */
	public static function of( Definition $definition ): array {
		$nodes   = array_column( $definition->nodes, null, 'id' );
		$touched = array_count_values( array_merge( ...array_map( static fn( Rule $rule ): array => array_column( $rule->effects, 'node' ), $definition->rules ) ) );
		$found   = array();

		foreach ( $definition->rules as $rule ) {
			$effect = $rule->effects[0];
			$answer = self::answer( $rule->when );

			if ( null !== $answer && EffectType::Hide === $effect->type && null === $effect->option && 1 === count( $rule->effects ) && 1 === $touched[ $effect->node ]
				&& self::is_one_choice( $nodes[ $answer['field'] ] ?? null ) && self::is_one_choice( $nodes[ $effect->node ] ?? null ) && $nodes[ $effect->node ]->required && $nodes[ $effect->node ]->visible ) {
				$found[ $effect->node ] = array(
					'field'  => $nodes[ $answer['field'] ],
					'option' => $answer['option'],
					'rule'   => $rule,
				);
			}
		}

		return array_filter( $found, static fn( array $follow_up ): bool => ! isset( $found[ $follow_up['field']->id ] ) );
	}

	/**
	 * The option without which a condition holds: no answer at all, or another one.
	 *
	 * @return array{field: string, option: string}|null
	 */
	private static function answer( Predicate $when ): ?array {
		list( $unset, $other ) = $when->parts + array( null, null );

		return Operator::Any === $when->operator && 2 === count( $when->parts )
			&& Operator::IsUnset === $unset?->operator && Operator::Ne === $other?->operator
			&& OperandSource::Field === $unset->operand?->source && OperandSource::Field === $other->operand?->source
			&& $unset->operand->name === $other->operand->name && is_string( $other->literal )
			? array(
				'field'  => $unset->operand->name,
				'option' => $other->literal,
			) : null;
	}

	/** @phpstan-assert-if-true FieldNode $node */
	private static function is_one_choice( ?Node $node ): bool {
		return $node instanceof FieldNode && array() !== $node->options && ! $node->is_multiple();
	}

	/**
	 * Tell each option what comes after it, so that a form can show its price before anybody chooses it.
	 *
	 * @param list<Definition>                    $definitions
	 * @param array<string, array<string, mixed>> $details     Of the controls, by ID of the node.
	 * @return array<string, array<string, mixed>>
	 */
	public static function attach( array $definitions, array $details ): array {
		foreach ( $definitions as $definition ) {
			foreach ( self::of( $definition ) as $id => $follow_up ) {
				foreach ( $details[ $follow_up['field']->id ]['options'] ?? array() as $at => $option ) {
					if ( $option['id'] === $follow_up['option'] && isset( $details[ $id ]['options'] ) ) {
						$details[ $follow_up['field']->id ]['options'][ $at ]['next'] = array(
							'node'    => $id,
							'options' => $details[ $id ]['options'],
						);
					}
				}
			}
		}

		return $details;
	}
}
