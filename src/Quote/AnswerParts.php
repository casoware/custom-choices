<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Quote;

/**
 * What a shopper needs to get one answer of a form: the products that it adds, and one answer to every question that is
 * asked only with it. See Engine\FollowUps.
 */
final class AnswerParts {
	/**
	 * The products because of which nobody can have an answer. Empty when it can be had.
	 *
	 * @param array<string, mixed> $answer An option, or a control without any, with `products` and `next`.
	 * @return list<array<string, mixed>>
	 */
	public static function missing( array $answer ): array {
		$missing = self::unavailable( $answer['products'] ?? array() );

		foreach ( $answer['next'] ?? array() as $question ) {
			array_push( $missing, ...self::missing_after( $question ) );
		}

		return $missing;
	}

	/**
	 * @param array<string, mixed> $question That follows.
	 * @return list<array<string, mixed>>
	 */
	private static function missing_after( array $question ): array {
		if ( ! isset( $question['options'] ) ) {
			$products = $question['products'] ?? array();
			$missing  = self::unavailable( $products );

			// A list to choose from does not need all of them. Of a number, zero units of a product are possible.
			return isset( $products[0]['role'] ) ? array_values( array_filter( $missing, static fn( array $product ): bool => 'answer' !== $product['per'] ) )
				: ( count( $products ) - count( $missing ) < max( 1, $question['select']['min'] ?? 1 ) ? $missing : array() );
		}

		$lacking = array_filter( array_map( self::missing( ... ), $question['options'] ) );

		if ( count( $question['options'] ) - count( $lacking ) >= max( 1, $question['minSelected'] ?? 1 ) ) {
			return array();
		}

		// One that is only sold out can come back.
		foreach ( $lacking as $missing ) {
			if ( array() === array_filter( $missing, static fn( array $product ): bool => ! OfferedProducts::is_out_of_stock( $product ) ) ) {
				return $missing;
			}
		}

		return array_merge( ...array_values( $lacking ) );
	}

	/**
	 * @param list<array<string, mixed>> $products
	 * @return list<array<string, mixed>>
	 */
	private static function unavailable( array $products ): array {
		return array_values( array_filter( $products, static fn( array $product ): bool => ! $product['available'] ) );
	}
}
