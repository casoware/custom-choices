<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Quote;

use Casoware\CustomChoices\Engine\Evaluation\Occurrence;
use Casoware\CustomChoices\Engine\Issue;
use Casoware\CustomChoices\Engine\IssueCode;
use Casoware\CustomChoices\Engine\Plan;
use Casoware\CustomChoices\Engine\Plan\Answer;
use Casoware\CustomChoices\Engine\Plan\ControlView;
use Casoware\CustomChoices\Engine\Plan\StockDemand;

/**
 * An issue about the stock: which products are short, and beside which choice that belongs. The path of the issue only
 * names the first product that takes from the stock, which can be the main product while a part is one too many.
 *
 * Whoever prints a text escapes it.
 */
final class StockIssue {
	/** A longer list of products says no more than a sentence. */
	public const MAX_NAMES = 3;

	/**
	 * Path of the main product, or of the product that the shopper can choose differently. For any other issue its own.
	 */
	public static function place( Issue $issue, ?Plan $plan ): string {
		$paths = self::short( $issue, $plan );
		$parts = array_values( array_diff( $paths, array( Occurrence::HOST ) ) );

		if ( count( $paths ) < 2 || array() === $parts ) {
			return $paths[0] ?? $issue->path;
		}

		// The last one was probably chosen last.
		$open = array_values( array_filter( $parts, static fn( string $path ): bool => self::is_open( self::control_of( $path, $plan ) ) ) );

		return end( $open ) ?: end( $parts ); // phpcs:ignore Universal.Operators.DisallowShortTernary.Found
	}

	/**
	 * What is missing, by name. Null for an issue that is not about the stock, and when a product may not be named.
	 */
	public static function text( Issue $issue, ?Plan $plan ): ?string {
		$names = array();

		foreach ( self::short( $issue, $plan ) as $path ) {
			$names[] = self::name( $path, $plan );
		}

		$names  = array_values( array_unique( $names ) );
		$demand = self::demand( $issue, $plan );
		$left   = $issue->remaining ?? 0;

		if ( array() === $names || in_array( '', $names, true ) || count( $names ) > self::MAX_NAMES ) {
			return null;
		}

		return match ( true ) {
			$left > 0 && 1 === count( $names ) => sprintf(
				/* translators: 1: number of units, 2: name of a product. */
				_n( 'Only %1$s of %2$s is left.', 'Only %1$s of %2$s are left.', $left, 'casoware-custom-choices' ),
				number_format_i18n( $left ),
				$names[0]
			),
			$left > 0                          => sprintf(
				/* translators: 1: names of products, 2: number of units. */
				_n( '%1$s share one stock. Only %2$s is left.', '%1$s share one stock. Only %2$s are left.', $left, 'casoware-custom-choices' ),
				wp_sprintf( '%l', $names ),
				number_format_i18n( $left )
			),
			// There are some, but not for this one.
			null !== $demand && $demand->available > 0 => sprintf(
				/* translators: %s: names of products. */
				__( 'Your cart already has all that is left of %s.', 'casoware-custom-choices' ),
				wp_sprintf( '%l', $names )
			),
			default                            => self::out_of_stock( $names ),
		};
	}

	/**
	 * @param non-empty-list<string> $names Of products.
	 */
	public static function out_of_stock( array $names ): string {
		/* translators: %s: names of products. */
		return sprintf( _n( '%s is out of stock.', '%s are out of stock.', count( $names ), 'casoware-custom-choices' ), wp_sprintf( '%l', $names ) );
	}

	/** Whether there is none of the main product, whatever is chosen with it and whatever is in the cart. */
	public static function is_host_sold_out( Issue $issue, ?Plan $plan ): bool {
		return array( Occurrence::HOST ) === self::short( $issue, $plan ) && ( self::demand( $issue, $plan )->available ?? 0 ) < 1;
	}

	/**
	 * Paths of the products of which there are not enough. When there is not enough for the main product alone, it is only
	 * that one, whatever else takes from the same stock.
	 *
	 * @return list<string> Empty for an issue that is not about the stock.
	 */
	private static function short( Issue $issue, ?Plan $plan ): array {
		if ( null === $plan || ! in_array( $issue->error, array( IssueCode::OutOfStock, IssueCode::InsufficientStock ), true ) ) {
			return array();
		}

		$paths = self::demand( $issue, $plan )->paths ?? array( $issue->path );

		return in_array( Occurrence::HOST, $paths, true ) && $plan->selection->quantity > ( $issue->remaining ?? 0 ) ? array( Occurrence::HOST ) : $paths;
	}

	/** Null when the product is called sold out, whatever its balance is. */
	private static function demand( Issue $issue, ?Plan $plan ): ?StockDemand {
		foreach ( IssueCode::InsufficientStock === $issue->error ? $plan->demand ?? array() : array() as $demand ) {
			if ( $demand->owner_id === $issue->owner ) {
				return $demand;
			}
		}

		return null;
	}

	/**
	 * A product as the shopper knows it: the main product and what is chosen from a list by its name, and what an answer
	 * adds with the answer. Empty when it may not be named.
	 */
	private static function name( string $path, ?Plan $plan ): string {
		$name    = $plan->names[ $path ] ?? '';
		$control = '' === $name ? null : self::control_of( $path, $plan );

		if ( null === $control || self::is_list( $control ) ) {
			return $name;
		}

		$answer = self::answer( $control, $path, $plan );

		return match ( true ) {
			'' === $answer, is_int( mb_stripos( $name, $answer ) ) => $name,
			is_int( mb_stripos( $answer, $name ) )                 => $answer,
			/* translators: 1: a choice, 2: the product that it adds. */
			default                                                => sprintf( __( '%1$s (%2$s)', 'casoware-custom-choices' ), $answer, $name ),
		};
	}

	/** The chosen option that adds a product, or else the question. */
	private static function answer( ControlView $control, string $path, ?Plan $plan ): string {
		$chosen = array_column( array_filter( $plan->answers ?? array(), static fn( Answer $answer ): bool => $control->path === $answer->path ), 'value' )[0] ?? null;

		foreach ( $control->details['options'] ?? array() as $option ) {
			if ( in_array( $option['id'], (array) $chosen, true ) && in_array( $path, self::paths( $control, $option['products'] ), true ) ) {
				return $option['label'];
			}
		}

		return $control->label;
	}

	/** The control that a product comes from. */
	private static function control_of( string $path, ?Plan $plan ): ?ControlView {
		foreach ( $plan->controls ?? array() as $control ) {
			$products = array_merge( self::is_list( $control ) ? array() : $control->details['products'] ?? array(), ...array_column( $control->details['options'] ?? array(), 'products' ) );

			if ( in_array( $path, self::paths( $control, $products ), true ) ) {
				return $control;
			}
		}

		return OfferedProducts::control_of( $path, $plan );
	}

	/**
	 * @param list<array<string, mixed>> $products That the answers of a control add.
	 * @return list<string>
	 */
	private static function paths( ControlView $control, array $products ): array {
		$scope = substr( $control->path, 0, (int) strrpos( "/$control->path", '/' ) );

		return array_map( static fn( array $product ): string => $scope . $product['role'], $products );
	}

	/** Whether the shopper can answer in another way. */
	private static function is_open( ?ControlView $control ): bool {
		return null !== $control && $control->enabled && ( ! $control->required || count( $control->details['options'] ?? $control->details['products'] ?? array() ) > 1 );
	}

	private static function is_list( ControlView $control ): bool {
		return in_array( $control->kind, OfferedProducts::LISTS, true );
	}
}
