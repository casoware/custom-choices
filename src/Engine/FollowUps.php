<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine;

use Casoware\CustomChoices\Engine\Definition\FieldNode;

/**
 * Questions that belong to an answer to another one, such as "Which color?" and "Which size?" to "With a shade": rules
 * ask for them only together with that answer, and it cannot be bought without them.
 */
final class FollowUps {
	/**
	 * For whoever asks what can be sold without any choice: what follows an optional question is not asked either.
	 *
	 * @return array<string, FieldNode> The question before, by ID of the one that is only asked after an answer to it.
	 */
	public static function of( Definition $definition ): array {
		return array_column( array_filter( self::keyed( $definition ), static fn( array $follow_up ): bool => ! $follow_up['first'] ), 'field', 'id' );
	}

	/**
	 * Tell each answer what comes after it, so that a form can show its price, and whether it can be had, before anybody
	 * chooses it.
	 *
	 * @param list<Definition>                    $definitions
	 * @param array<string, array<string, mixed>> $details     Of the controls, by ID of the node.
	 * @return array<string, array<string, mixed>> With `next` at an option, or at a yes or no: every question that follows.
	 */
	public static function attach( array $definitions, array $details ): array {
		foreach ( $definitions as $definition ) {
			$open = self::keyed( $definition );

			// The last ones first, because a question that follows can have others after it.
			while ( array() !== $open ) {
				$last = array_diff_key( $open, array_flip( array_map( static fn( array $follow_up ): string => $follow_up['field']->id, $open ) ) );
				$open = array() === $last ? array() : array_diff_key( $open, $last );

				foreach ( $last as $id => $follow_up ) {
					$details = self::attach_one( $id, $follow_up['field'], $follow_up['answers'], $details );
				}
			}
		}

		return $details;
	}

	/**
	 * @param list<string|true>                   $answers
	 * @param array<string, array<string, mixed>> $details
	 * @return array<string, array<string, mixed>>
	 */
	private static function attach_one( string $id, FieldNode $field, array $answers, array $details ): array {
		if ( ! isset( $details[ $id ], $details[ $field->id ] ) ) {
			return $details;
		}

		// Not what other answers make of it: this one may change that.
		$needed = static fn( array $part ): array => array_diff_key( $part, array_flip( array( 'enabled', 'reason' ) ) );
		$next   = array( 'node' => $id ) + array_intersect_key( $details[ $id ], array_flip( array( 'products', 'minSelected', 'select' ) ) );

		if ( isset( $next['products'] ) ) {
			$next['products'] = array_map( $needed, $next['products'] );
		}

		if ( isset( $details[ $id ]['options'] ) ) {
			$next['options'] = array_map( static fn( array $option ): array => array_intersect_key( $option, array_flip( array( 'id', 'products', 'next' ) ) ), $details[ $id ]['options'] );
		}

		if ( array( true ) === $answers ) {
			$details[ $field->id ]['next'][] = $next;
		}

		foreach ( $details[ $field->id ]['options'] ?? array() as $at => $option ) {
			if ( in_array( $option['id'], $answers, true ) ) {
				$details[ $field->id ]['options'][ $at ]['next'][] = $next;
			}
		}

		return $details;
	}

	/**
	 * @return array<string, array{id: string, field: FieldNode, answers: list<string|true>, first: bool}> See Ways::after_one().
	 */
	private static function keyed( Definition $definition ): array {
		$found = Ways::after_one( $definition );

		return array_combine( array_keys( $found ), array_map( static fn( string|int $id, array $follow_up ): array => array( 'id' => (string) $id ) + $follow_up, array_keys( $found ), $found ) );
	}
}
