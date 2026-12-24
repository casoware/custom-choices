<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Validation;

use Casoware\CustomChoices\Engine\Definition\EffectType;
use Casoware\CustomChoices\Engine\Definition\OperandSource;
use Casoware\CustomChoices\Engine\Definition\Operator;
use Casoware\CustomChoices\Engine\IssueCode;
use DateTimeImmutable;
use stdClass;

/**
 * The shapes of rules. rule() accepts what the schema accepts; check_usable() also refuses conditions and
 * effects that cannot be evaluated.
 */
final class RuleShapes {
	public const MAX_NESTING = 32;

	public static function rule(): Shape {
		return Shape::object(
			array(
				'id'     => DefinitionShapes::id(),
				'when'   => self::predicate(),
				'reason' => Shape::text(),
				'then'   => Shape::list_of( self::effect(), 1 ),
			),
			array( 'id', 'when', 'then' )
		);
	}

	/**
	 * @param stdClass $rule A rule that has the shape.
	 */
	public static function check_usable( stdClass $rule, string $path, Issues $issues ): void {
		self::check_predicate( $rule->when, "$path/when", 1, $issues );

		foreach ( $rule->then as $index => $effect ) {
			self::check_effect( $effect, "$path/then/$index", $issues );
		}
	}

	private static function predicate(): Shape {
		$parts      = Shape::list_of( Shape::lazy( self::predicate( ... ) ), 1 );
		$properties = array();

		foreach ( Operator::cases() as $operator ) {
			$properties[ $operator->value ] = match ( $operator ) {
				Operator::All, Operator::Any       => $parts,
				Operator::Not                      => Shape::lazy( self::predicate( ... ) ),
				Operator::IsSet, Operator::IsUnset => self::operand(),
				Operator::Between                  => Shape::object(
					array(
						'from' => Shape::text(),
						'to'   => Shape::text(),
					),
					array( 'from', 'to' )
				),
				default                            => Shape::list_of( null ),
			};
		}

		return Shape::object( $properties );
	}

	private static function operand(): Shape {
		$properties = array();

		foreach ( OperandSource::cases() as $source ) {
			$properties[ $source->value ] = match ( $source ) {
				OperandSource::Host     => Shape::one_of( array( 'quantity', 'productId', 'variationId' ) ),
				OperandSource::Customer => Shape::one_of( array( 'role' ) ),
				default                 => Shape::text(),
			};
		}

		return Shape::object( $properties );
	}

	private static function effect(): Shape {
		$target   = Shape::object(
			array(
				'field'  => Shape::text(),
				'slot'   => Shape::text(),
				'option' => Shape::text(),
			)
		);
		$products = Shape::object(
			array(
				'slot'     => Shape::text(),
				'products' => Shape::list_of( Shape::integer() ),
			),
			array( 'slot', 'products' )
		);
		$count    = Shape::integer( 0, 1000000 );

		return Shape::object(
			array(
				EffectType::Hide->value      => $target,
				EffectType::Disable->value   => $target,
				EffectType::Require->value   => $target,
				EffectType::AllowOnly->value => $products,
				EffectType::Exclude->value   => $products,
				EffectType::Units->value     => Shape::object(
					array(
						'slot' => Shape::text(),
						'min'  => $count,
						'max'  => $count,
					),
					array( 'slot' )
				),
			)
		);
	}

	private static function check_predicate( stdClass $predicate, string $path, int $level, Issues $issues ): void {
		if ( $level > self::MAX_NESTING ) {
			$issues->add( IssueCode::LimitExceeded, $path );
			return;
		}

		if ( ! self::has_members( $predicate, $path, $issues ) ) {
			return;
		}

		foreach ( Operator::cases() as $operator ) {
			$name = $operator->value;

			if ( ! property_exists( $predicate, $name ) ) {
				continue;
			}

			$value = $predicate->{$name};
			$at    = "$path/$name";

			if ( Operator::All === $operator || Operator::Any === $operator ) {
				foreach ( $value as $index => $part ) {
					self::check_predicate( $part, "$at/$index", $level + 1, $issues );
				}
			} elseif ( Operator::Not === $operator ) {
				self::check_predicate( $value, $at, $level + 1, $issues );
			} elseif ( Operator::Between === $operator ) {
				self::check_day( $value->from, "$at/from", $issues );
				self::check_day( $value->to, "$at/to", $issues );
			} elseif ( in_array( $operator, Operator::COMPARISONS, true ) ) {
				self::check_comparison( $operator, $value, $at, $issues );
			} else {
				self::check_operand( $value, $at, $issues );
			}
		}
	}

	/**
	 * An operand and a literal. The literal of `in` is a list with at least one value.
	 *
	 * @param list<mixed> $value
	 */
	private static function check_comparison( Operator $operator, array $value, string $path, Issues $issues ): void {
		if ( 2 !== count( $value ) ) {
			$issues->add( IssueCode::MalformedInput, $path );
			return;
		}

		if ( self::operand()->accepts( $value[0] ) ) {
			self::check_operand( $value[0], "$path/0", $issues );
		} else {
			$issues->add( IssueCode::MalformedInput, "$path/0" );
		}

		$literal = Shape::any_of( Shape::text(), Shape::boolean(), Shape::integer() );
		$literal = Operator::In === $operator ? Shape::list_of( $literal, 1 ) : $literal;
		$literal->check( $value[1], "$path/1", $issues );
	}

	private static function check_operand( stdClass $operand, string $path, Issues $issues ): void {
		if ( 1 !== count( get_object_vars( $operand ) ) ) {
			$issues->add( IssueCode::MalformedInput, $path );
		}
	}

	private static function check_day( string $day, string $path, Issues $issues ): void {
		$date = DateTimeImmutable::createFromFormat( '!Y-m-d', $day );

		if ( false === $date || $date->format( 'Y-m-d' ) !== $day ) {
			$issues->add( IssueCode::MalformedInput, $path );
		}
	}

	private static function check_effect( stdClass $effect, string $path, Issues $issues ): void {
		if ( ! self::has_members( $effect, $path, $issues ) ) {
			return;
		}

		foreach ( array( EffectType::Hide, EffectType::Disable, EffectType::Require ) as $type ) {
			$target = $effect->{$type->value} ?? null;

			if ( null !== $target && isset( $target->field ) === isset( $target->slot ) ) {
				$issues->add( IssueCode::MalformedInput, "$path/{$type->value}" );
			} elseif ( isset( $target->slot, $target->option ) ) {
				$issues->add( IssueCode::UnexpectedProperty, "$path/{$type->value}/option" );
			}
		}

		$units = $effect->{EffectType::Units->value} ?? null;

		if ( null !== $units && ! isset( $units->min ) && ! isset( $units->max ) ) {
			$issues->add( IssueCode::MalformedInput, "$path/units" );
		}
	}

	/**
	 * An empty condition or effect says nothing.
	 */
	private static function has_members( stdClass $data, string $path, Issues $issues ): bool {
		if ( array() !== get_object_vars( $data ) ) {
			return true;
		}

		$issues->add( IssueCode::MalformedInput, $path );

		return false;
	}
}
