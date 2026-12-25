<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Quote;

use Casoware\CustomChoices\Engine\Issue;
use Casoware\CustomChoices\Engine\IssueCode;
use Casoware\CustomChoices\Engine\Plan;
use Casoware\CustomChoices\Engine\Plan\ControlView;

/**
 * What the products of a slot or box tell about an issue, which its code does not say.
 */
final class OfferedProducts {
	private const LISTS = array( 'slot', 'box' );

	/**
	 * The products because of which nobody can make a choice that is asked for: so few of the others can be had that no
	 * other answer helps. Empty when the shopper can still do something about the issue.
	 *
	 * @return list<array<string, mixed>>
	 */
	public static function missing( Issue $issue, ?Plan $plan ): array {
		$control = in_array( $issue->error, array( IssueCode::Required, IssueCode::SelectionCount ), true ) ? self::control_of( $issue->path, $plan ) : null;

		if ( null === $control || ! $control->required ) {
			return array();
		}

		// What a rule refuses has its own reason beside it.
		$offered = array_filter( $control->details['products'] ?? array(), static fn( array $product ): bool => $product['enabled'] );
		$missing = array_filter( $offered, static fn( array $product ): bool => ! $product['available'] );

		return count( $offered ) - count( $missing ) < max( 1, $control->details['select']['min'] ?? 1 ) ? array_values( $missing ) : array();
	}

	/**
	 * Whether the stock is the reason why a product is not available. A product without a price here is not published, or
	 * cannot be sold.
	 *
	 * @param array<string, mixed> $product Of a control.
	 */
	public static function is_out_of_stock( array $product ): bool {
		return null !== $product['unitAmount'] && false === wc_get_product( $product['variationId'] ?? $product['productId'] )?->is_in_stock();
	}

	/** Whether a chosen product is not in its list any more. False as well when that is not known. */
	public static function is_withdrawn( Issue $issue, ?Plan $plan ): bool {
		$products = self::control_of( $issue->path, $plan )->details['products'] ?? null;

		if ( null === $products || IssueCode::IncompatibleChoice !== $issue->error ) {
			return false;
		}

		$offered = array_map( static fn( array $product ): int => $product['variationId'] ?? $product['productId'], $products );

		foreach ( $plan->selection->choices ?? array() as $choice ) {
			if ( $choice->path === $issue->path ) {
				return ! in_array( $choice->concrete_id(), $offered, true );
			}
		}

		return false;
	}

	/**
	 * The slot or box that a product is chosen in.
	 *
	 * @param string $path Of the product, or of the control itself.
	 */
	public static function control_of( string $path, ?Plan $plan ): ?ControlView {
		$found = null;

		foreach ( $plan->controls ?? array() as $control ) {
			if ( in_array( $control->kind, self::LISTS, true ) && ( $path === $control->path || str_starts_with( $path, "$control->path/" ) ) ) {
				$found = $control;
			}
		}

		return $found;
	}
}
