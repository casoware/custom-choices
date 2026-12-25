<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Quote;

use Casoware\CustomChoices\Engine\Selection\Choice;

/** What is chosen in a form before the shopper has touched it. */
final class Preselection {
	/**
	 * The defaults of the merchant.
	 *
	 * @param list<array<string, mixed>> $controls Of the form.
	 * @return array<string, string|bool|list<string>> By path.
	 */
	public static function answers( array $controls ): array {
		return array_filter( array_column( $controls, 'default', 'path' ), static fn( mixed $default ): bool => ! in_array( $default, array( null, '', array() ), true ) );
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
	 * The same as it is written in a selection.
	 *
	 * @param list<array<string, mixed>> $controls Of the form.
	 * @return list<object>
	 */
	public static function data( array $controls ): array {
		return array_map( static fn( Choice $choice ): object => $choice->to_data(), self::choices( $controls ) );
	}
}
