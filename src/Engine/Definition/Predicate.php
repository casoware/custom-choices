<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Definition;

use Casoware\CustomChoices\Engine\Decimal;
use Closure;
use DateTimeInterface;

/**
 * A condition of a rule. Several operators in one object of the document have to hold together (All).
 */
final readonly class Predicate {
	/**
	 * @param list<self>                                   $parts   Of All, Any and Not.
	 * @param Operand|null                                 $operand Of comparisons, IsSet and IsUnset.
	 * @param string|int|bool|list<string|int|bool>|null   $literal Of comparisons; a list with In.
	 * @param string|null                                  $from    First day (YYYY-MM-DD) of Between.
	 * @param string|null                                  $to      Last day of Between.
	 */
	public function __construct(
		public Operator $operator,
		public array $parts = array(),
		public ?Operand $operand = null,
		public string|int|bool|array|null $literal = null,
		public ?string $from = null,
		public ?string $to = null,
	) {}

	/**
	 * True, false, or null when it cannot be said. A comparison without a value on the left is null, and so is its
	 * negation: a missing value satisfies only IsUnset. A condition holds only when the result is true.
	 *
	 * @param Closure(Operand): (string|int|bool|list<string|int|bool>|Unknown|null) $value Value of an operand, null when it has none.
	 * @param DateTimeInterface|null $now In the time zone of the shop; null when unknown.
	 */
	public function evaluate( Closure $value, ?DateTimeInterface $now ): ?bool {
		return match ( $this->operator ) {
			Operator::All     => $this->combine( $value, $now, false ),
			Operator::Any     => $this->combine( $value, $now, true ),
			Operator::Not     => self::negate( $this->parts[0]->evaluate( $value, $now ) ),
			Operator::Between => null === $now ? null : $now->format( 'Y-m-d' ) >= $this->from && $now->format( 'Y-m-d' ) <= $this->to,
			default           => $this->test( null === $this->operand ? null : $value( $this->operand ) ),
		};
	}

	/**
	 * Every operand that is read below this predicate.
	 *
	 * @return list<Operand>
	 */
	public function operands(): array {
		$operands = null === $this->operand ? array() : array( $this->operand );

		foreach ( $this->parts as $part ) {
			array_push( $operands, ...$part->operands() );
		}

		return $operands;
	}

	/**
	 * @param bool $decisive The part result that settles the whole: false for All, true for Any.
	 */
	private function combine( Closure $value, ?DateTimeInterface $now, bool $decisive ): ?bool {
		$result = ! $decisive;

		foreach ( $this->parts as $part ) {
			$truth = $part->evaluate( $value, $now );

			if ( $decisive === $truth ) {
				return $decisive;
			}

			if ( null === $truth ) {
				$result = null;
			}
		}

		return $result;
	}

	private static function negate( ?bool $truth ): ?bool {
		return null === $truth ? null : ! $truth;
	}

	/**
	 * @param string|int|bool|list<string|int|bool>|Unknown|null $value
	 */
	private function test( string|int|bool|array|Unknown|null $value ): ?bool {
		if ( $value instanceof Unknown ) {
			return null;
		}

		if ( Operator::IsSet === $this->operator || Operator::IsUnset === $this->operator ) {
			return ( null !== $value ) === ( Operator::IsSet === $this->operator );
		}

		if ( null === $value ) {
			return null;
		}

		if ( ! in_array( $this->operator, Operator::ORDERING, true ) ) {
			// A customer with several roles has each of them.
			$literals = Operator::In === $this->operator ? (array) $this->literal : array( $this->literal );
			$is_equal = false;

			foreach ( (array) $value as $one ) {
				$is_equal = $is_equal || self::is_in( $one, $literals );
			}

			return Operator::Ne === $this->operator ? ! $is_equal : $is_equal;
		}

		$order = is_bool( $value ) || is_array( $value ) || is_bool( $this->literal ) || is_array( $this->literal ) || null === $this->literal
			? null
			: Decimal::compare( (string) $value, (string) $this->literal );

		return null === $order ? null : match ( $this->operator ) {
			Operator::Lt  => $order < 0,
			Operator::Lte => $order <= 0,
			Operator::Gt  => $order > 0,
			default       => $order >= 0,
		};
	}

	/**
	 * Equality is typed, except that an integer equals the same number in the decimal text of an answer.
	 *
	 * @param array<int, mixed> $values
	 */
	private static function is_in( mixed $value, array $values ): bool {
		foreach ( $values as $candidate ) {
			if ( $candidate === $value
				|| ( is_int( $candidate ) && is_string( $value ) && (string) $candidate === $value )
				|| ( is_int( $value ) && is_string( $candidate ) && (string) $value === $candidate ) ) {
				return true;
			}
		}

		return false;
	}
}
