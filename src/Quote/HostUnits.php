<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Quote;

use Casoware\CustomChoices\Engine\Definition;
use Casoware\CustomChoices\Engine\Definition\OperandSource;
use Casoware\CustomChoices\Engine\Definition\Predicate;

/** Numbers of units of a main product, and which of them its rules can tell apart. */
final class HostUnits {
	/** More than anybody orders. The amounts of that many units still fit an integer. */
	private const MOST = 1_000_000_000;

	/** Units of a row, or of what is about to become one. Some shops sell half a unit; a rule counts it as a whole one. */
	public static function of( int|float $quantity ): int {
		return (int) min( self::MOST, max( 1, ceil( $quantity ) ) );
	}

	/**
	 * Numbers that stand for all others: a rule compares the quantity with fixed numbers, so between two of these nothing
	 * changes.
	 *
	 * @param list<Definition> $definitions
	 * @return non-empty-list<int>
	 */
	public static function cases( array $definitions ): array {
		$cases = array( 1 => true );

		foreach ( $definitions as $definition ) {
			foreach ( $definition->rules as $rule ) {
				foreach ( self::compared( $rule->when ) as $number ) {
					foreach ( array( floor( $number ), ceil( $number ) ) as $near ) {
						$cases += array(
							self::of( $near - 1 ) => true,
							self::of( $near )     => true,
							self::of( $near + 1 ) => true,
						);
					}
				}
			}
		}

		ksort( $cases );

		return array_keys( $cases );
	}

	/**
	 * @return list<float>
	 */
	private static function compared( Predicate $when ): array {
		$is_quantity = OperandSource::Host === $when->operand?->source && 'quantity' === $when->operand->name;
		$numbers     = $is_quantity ? array_map( floatval( ... ), array_values( array_filter( (array) $when->literal, is_numeric( ... ) ) ) ) : array();

		foreach ( $when->parts as $part ) {
			array_push( $numbers, ...self::compared( $part ) );
		}

		return $numbers;
	}
}
