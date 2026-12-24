<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Node;

use Casoware\CustomChoices\Engine\Decimal;
use Casoware\CustomChoices\Engine\Definition\Binding;
use Casoware\CustomChoices\Engine\Definition\FieldNode;
use Casoware\CustomChoices\Engine\Definition\Node;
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

		$text = trim( $given );

		return '' === $text ? null : Decimal::canonical( $text ) ?? $text;
	}

	/**
	 * An amount has at most the decimals of the currency and is not negative; units are whole and not negative.
	 */
	public function validate_answer( Control $control, PriceContext $prices ): array {
		$issues = parent::validate_answer( $control, $prices );
		$scale  = $this->needed_scale( self::field_of( $control ), $prices );

		if ( array() !== $issues || null === $scale || ! is_string( $control->value ) ) {
			return $issues;
		}

		$number = Decimal::scaled( $control->value, Decimal::MAX_SCALE );
		$usable = Decimal::scaled( $control->value, $scale );
		$finer  = 0 === $scale ? IssueCode::InvalidStep : IssueCode::InvalidFormat;
		$code   = match ( true ) {
			null === $number, 0 > $number => IssueCode::OutOfRange,
			null === $usable              => $finer,
			default                       => null,
		};

		return null === $code ? array() : array( new Issue( $code, $control->path ) );
	}

	/**
	 * Zero units buy nothing; an amount of zero is a line without a charge.
	 */
	public function lines( Control $control, PriceContext $prices ): array {
		$node  = self::field_of( $control );
		$scale = $this->needed_scale( $node, $prices );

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
	 */
	private function needed_scale( FieldNode $node, PriceContext $prices ): ?int {
		if ( 'amount' === $node->type ) {
			return $prices->decimals;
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
		}
	}
}
