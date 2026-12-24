<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Node;

use Casoware\CustomChoices\Engine\Decimal;
use Casoware\CustomChoices\Engine\Definition\Binding;
use Casoware\CustomChoices\Engine\Definition\FieldNode;
use Casoware\CustomChoices\Engine\Definition\Fulfillment;
use Casoware\CustomChoices\Engine\Definition\Node;
use Casoware\CustomChoices\Engine\Definition\PriceMode;
use Casoware\CustomChoices\Engine\Definition\UnitBasis;
use Casoware\CustomChoices\Engine\Evaluation\Control;
use Casoware\CustomChoices\Engine\Evaluation\Occurrence;
use Casoware\CustomChoices\Engine\Evaluation\Showcase;
use Casoware\CustomChoices\Engine\Issue;
use Casoware\CustomChoices\Engine\IssueCode;
use Casoware\CustomChoices\Engine\PriceContext;
use Casoware\CustomChoices\Engine\Validation\Issues;

final class NumberFieldType extends BoundFieldType {
	protected const CONSTRAINTS = array( 'min', 'max', 'step', 'scale' );

	public function types(): array {
		return FieldNode::NUMBER_TYPES;
	}

	public function normalize( Node $node, string|bool|array $given ): string|bool|array|null {
		if ( ! is_string( $given ) ) {
			return $given;
		}

		$text = trim( $given, " \n\r\t" );

		return '' === $text ? null : Decimal::canonical( $text ) ?? $text;
	}

	/**
	 * An amount pays for something: it is the price of a service.
	 */
	public function check( Node $node, string $path, Issues $issues ): void {
		parent::check( $node, $path, $issues );

		if ( ! $node instanceof FieldNode || 'amount' !== $node->type ) {
			return;
		}

		$services = array_filter( $node->bindings, static fn( Binding $binding ): bool => PriceMode::Answer === $binding->price->mode );

		if ( array() === $services ) {
			$issues->add( IssueCode::InvalidReference, "$path/bindings" );
		}

		foreach ( $services as $index => $binding ) {
			if ( Fulfillment::Virtual !== $binding->fulfillment ) {
				$issues->add( IssueCode::InvalidReference, "$path/bindings/$index/fulfillment" );
			}
		}
	}

	public function validate_answer( Control $control, PriceContext $prices ): array {
		$issues = parent::validate_answer( $control, $prices );
		$scale  = self::needed_scale( self::field_of( $control ), $prices->decimals );
		$code   = array() === $issues && null !== $scale && is_string( $control->value ) ? self::refuse_use( self::field_of( $control ), $control->value, $scale ) : null;

		return null === $code ? $issues : array( new Issue( $code, $control->path ) );
	}

	/**
	 * Decimals of an amount depend on the currency, so the shop judges them.
	 */
	protected function refuse_default( FieldNode $node, string|bool|array $value ): ?IssueCode {
		$scale = self::needed_scale( $node, Decimal::MAX_SCALE );

		return parent::refuse_default( $node, $value ) ?? ( null !== $scale && is_string( $value ) && '' !== $value ? self::refuse_use( $node, $value, $scale ) : null );
	}

	/**
	 * An amount has at most the decimals of the currency and is not negative; units are whole and not negative.
	 *
	 * @param int $scale From needed_scale().
	 */
	private static function refuse_use( FieldNode $node, string $value, int $scale ): ?IssueCode {
		$number = Decimal::scaled( $value, Decimal::MAX_SCALE );
		$usable = Decimal::scaled( $value, $scale );
		$finer  = 'amount' === $node->type ? IssueCode::InvalidFormat : IssueCode::InvalidStep;

		return match ( true ) {
			null === $number, 0 > $number => IssueCode::OutOfRange,
			null === $usable              => $finer,
			default                       => null,
		};
	}

	/**
	 * Zero units buy nothing; an amount of zero is a line without a charge.
	 */
	public function lines( Control $control, PriceContext $prices ): array {
		$node  = self::field_of( $control );
		$scale = self::needed_scale( $node, $prices->decimals );

		if ( null === $scale || ! is_string( $control->value ) ) {
			return parent::lines( $control, $prices );
		}

		$number = Decimal::scaled( $control->value, $scale );
		$lines  = array();

		foreach ( $node->bindings as $binding ) {
			$is_amount = 'amount' === $node->type;

			if ( null !== $number && ( 0 !== $number || UnitBasis::Answer !== $binding->per ) ) {
				$lines[] = Occurrence::of_binding( $binding, $control, $is_amount ? 1 : $number, $is_amount ? $number : null );
			}
		}

		return $lines;
	}

	public function describe( Control $control, Showcase $showcase ): Description {
		$limits      = self::field_of( $control )->constraints;
		$description = parent::describe( $control, $showcase );

		return new Description(
			$description->details + array(
				'min'   => $limits->min,
				'max'   => $limits->max,
				'step'  => $limits->step,
				'scale' => $limits->scale,
			),
			$description->answer
		);
	}

	/**
	 * Decimal places that the use of the number allows; null when nothing is counted or charged by it.
	 *
	 * @param int $decimals Of the currency.
	 */
	private static function needed_scale( FieldNode $node, int $decimals ): ?int {
		if ( 'amount' === $node->type ) {
			return $decimals;
		}

		return array() === array_filter( $node->bindings, static fn( Binding $binding ): bool => UnitBasis::Answer === $binding->per ) ? null : 0;
	}

	protected function check_constraints( FieldNode $node, string $path, Issues $issues ): void {
		$limits = $node->constraints;
		$scaled = array();

		foreach ( array(
			'min'  => $limits->min,
			'max'  => $limits->max,
			'step' => $limits->step,
		) as $name => $text ) {
			$scaled[ $name ] = null === $text ? null : Decimal::scaled( $text, $limits->scale ?? Decimal::MAX_SCALE );

			if ( null !== $text && ( null === $scaled[ $name ] || ( 'step' === $name && $scaled[ $name ] <= 0 ) ) ) {
				$issues->add( IssueCode::MalformedInput, "$path/constraints/$name" );
				return;
			}
		}

		if ( self::is_empty_range( $scaled['min'], $scaled['max'] ) ) {
			$issues->add( IssueCode::Unreachable, "$path/constraints/max" );
			return;
		}

		$scale  = $limits->scale ?? Decimal::MAX_SCALE;
		$needed = self::needed_scale( $node, $scale );

		if ( null !== $needed && ! self::has_usable_number( $scaled['min'] ?? 0, $scaled['max'], $scaled['step'] ?? 1, 10 ** ( $scale - $needed ) ) ) {
			$issues->add( IssueCode::Unreachable, "$path/constraints" );
		}
	}

	/**
	 * Whether one of the numbers $start, $start + $step and so on up to $max is a multiple of $unit and not negative.
	 */
	private static function has_usable_number( int $start, ?int $max, int $step, int $unit ): bool {
		$number = 0 > $start ? ( $step + $start % $step ) % $step : $start;
		$max    = min( $max ?? 10 ** Decimal::MAX_DIGITS, 10 ** Decimal::MAX_DIGITS );

		// The remainders repeat after $unit steps at the latest.
		for ( $tries = 0; $tries < $unit && $number <= $max; $tries++ ) {
			if ( 0 === $number % $unit ) {
				return true;
			}

			$number += $step;
		}

		return false;
	}
}
