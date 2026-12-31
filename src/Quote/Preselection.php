<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Quote;

use Casoware\CustomChoices\Engine\Json;
use Casoware\CustomChoices\Engine\Selection\Choice;
use stdClass;

/** What is chosen in a form before the shopper has touched it. */
final class Preselection {
	/**
	 * The defaults of the merchant that can be had as the form is now.
	 *
	 * @param list<array<string, mixed>> $controls Of the form.
	 * @return array<string, string|bool|list<string>> By path.
	 */
	public static function answers( array $controls ): array {
		$answers = array();

		foreach ( $controls as $control ) {
			$default = $control['visible'] && $control['enabled'] ? self::possible( $control ) : null;

			if ( null !== $default ) {
				$answers[ $control['path'] ] = $default;
			}
		}

		return $answers;
	}

	/**
	 * @param array<string, mixed> $control
	 * @return string|bool|list<string>|null
	 */
	private static function possible( array $control ): string|bool|array|null {
		$default = $control['default'] ?? null;

		if ( in_array( $default, array( null, '', array() ), true ) ) {
			return null;
		}

		if ( ! isset( $control['options'] ) ) {
			// Zero units of a product need none.
			$is_nothing = false === $default || ( is_string( $default ) && 'number' === $control['type'] && 0.0 === (float) $default );

			return $is_nothing || array() === AnswerParts::missing( $control ) ? $default : null;
		}

		$offered = array_column( array_filter( $control['options'], static fn( array $option ): bool => $option['enabled'] && array() === AnswerParts::missing( $option ) ), 'id' );

		if ( ! is_array( $default ) ) {
			return in_array( $default, $offered, true ) ? $default : null;
		}

		$left = array_values( array_intersect( $default, $offered ) );

		return array() === $left || count( $left ) < ( $control['minSelected'] ?? 1 ) ? null : $left;
	}

	/**
	 * The products of a required part that offers no more than the shopper has to take. Never of an optional one, and
	 * never of a box, which holds as much of each product as the shopper likes.
	 *
	 * @param list<array<string, mixed>> $controls Of the form.
	 * @return list<Choice>
	 */
	public static function choices( array $controls ): array {
		$choices = array();

		foreach ( $controls as $control ) {
			if ( ! $control['visible'] || 'slot' !== $control['kind'] || ! $control['enabled'] || ! $control['required'] || count( $control['products'] ) > max( 1, $control['select']['min'] ) ) {
				continue;
			}

			// With one of them missing, the shopper reads why at the choice.
			if ( array() !== array_filter( $control['products'], static fn( array $product ): bool => ! $product['enabled'] || ! $product['available'] ) ) {
				continue;
			}

			foreach ( $control['products'] as $product ) {
				$key       = implode( '-', array_filter( array( $product['productId'], $product['variationId'] ) ) );
				$choices[] = new Choice( $control['multiple'] ? "{$control['path']}/$key" : $control['path'], $product['productId'], $product['variationId'], array(), $control['units']['default'], null, array() );
			}
		}

		return $choices;
	}

	/**
	 * A selection with whatever is preselected in some questions that it does not answer.
	 *
	 * @param stdClass                   $selection As a client sends it. It is not changed.
	 * @param list<array<string, mixed>> $controls  Of the form, those questions.
	 * @return stdClass|null Null when nothing is.
	 */
	public static function add( stdClass $selection, array $controls ): ?stdClass {
		$copy          = Json::normalize( $selection );
		$copy->choices = array_values( (array) ( $copy->choices ?? array() ) );
		$copy->answers = (object) ( $copy->answers ?? array() );
		$chosen        = array_column( $copy->choices, null, 'path' );
		$has_something = false;

		foreach ( self::choices( $controls ) as $choice ) {
			$slot = strtok( $choice->path, '/' );

			if ( array() === array_filter( array_keys( $chosen ), static fn( string|int $path ): bool => strtok( (string) $path, '/' ) === $slot ) ) {
				$copy->choices[] = $choice->to_data();
				$has_something   = true;
			}
		}

		foreach ( self::answers( $controls ) as $path => $answer ) {
			$slash = strrpos( $path, '/' );
			$owner = false === $slash ? $copy : $chosen[ substr( $path, 0, $slash ) ] ?? null;
			$node  = false === $slash ? $path : substr( $path, $slash + 1 );

			if ( null !== $owner && ! isset( $owner->answers->{$node} ) ) {
				$owner->answers        ??= new stdClass();
				$owner->answers->{$node} = $answer;
				$has_something           = true;
			}
		}

		return $has_something ? $copy : null;
	}
}
