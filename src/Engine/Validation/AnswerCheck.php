<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Validation;

use Casoware\CustomChoices\Engine\Decimal;
use Casoware\CustomChoices\Engine\Definition\Constraints;
use Casoware\CustomChoices\Engine\Definition\FieldNode;
use Casoware\CustomChoices\Engine\IssueCode;

/**
 * Whether a value is an acceptable answer to a field, apart from rules. Text and numbers have to be normalized:
 * trimmed, with \n for line breaks, numbers as decimals with a point.
 */
final class AnswerCheck {
	/**
	 * What is wrong with the value, null when nothing is. An empty text or list is no answer and always passes.
	 *
	 * @param string|bool|list<string> $value
	 */
	public static function refuse( FieldNode $field, string|bool|array $value ): ?IssueCode {
		return match ( true ) {
			$field->is_multiple()     => self::refuse_choices( $field, $value ),
			$field->is_choice()       => self::refuse_choice( $field, $value ),
			'toggle' === $field->type => is_bool( $value ) ? null : IssueCode::MalformedInput,
			! is_string( $value )     => IssueCode::MalformedInput,
			'' === $value             => null,
			$field->is_number()       => self::refuse_number( $field->constraints, $value ),
			default                   => self::refuse_text( $field, $value ),
		};
	}

	/**
	 * Characters as people count them: a letter with its accents or a family emoji is one.
	 */
	public static function graphemes( string $text ): int {
		return (int) preg_match_all( '/\X/u', $text );
	}

	/**
	 * @param string|bool|list<string> $value
	 */
	private static function refuse_choice( FieldNode $field, string|bool|array $value ): ?IssueCode {
		if ( ! is_string( $value ) ) {
			return is_array( $value ) ? IssueCode::MultipleAnswers : IssueCode::MalformedInput;
		}

		$option = $field->option( $value );

		if ( null === $option ) {
			return IssueCode::UnknownOption;
		}

		return $option->visible ? null : IssueCode::HiddenOption;
	}

	/**
	 * @param string|bool|list<string> $value
	 */
	private static function refuse_choices( FieldNode $field, string|bool|array $value ): ?IssueCode {
		if ( ! is_array( $value ) ) {
			return IssueCode::MalformedInput;
		}

		foreach ( $value as $id ) {
			$refused = self::refuse_choice( $field, $id );

			if ( null !== $refused ) {
				return $refused;
			}
		}

		if ( count( array_unique( $value ) ) !== count( $value ) ) {
			return IssueCode::MultipleAnswers;
		}

		$count = count( $value );

		return 0 !== $count && ( $count < ( $field->constraints->min_selected ?? 0 ) || $count > ( $field->constraints->max_selected ?? $count ) )
			? IssueCode::SelectionCount
			: null;
	}

	private static function refuse_number( Constraints $limits, string $value ): ?IssueCode {
		if ( ! Decimal::is_canonical( $value ) ) {
			return IssueCode::InvalidFormat;
		}

		$scale  = $limits->scale ?? Decimal::MAX_SCALE;
		$number = Decimal::scaled( $value, $scale );

		if ( null === $number ) {
			$dot = strpos( $value, '.' );

			return false !== $dot && strlen( $value ) - $dot - 1 > $scale ? IssueCode::InvalidFormat : IssueCode::OutOfRange;
		}

		$min  = null === $limits->min ? null : Decimal::scaled( $limits->min, $scale );
		$max  = null === $limits->max ? null : Decimal::scaled( $limits->max, $scale );
		$step = null === $limits->step ? null : Decimal::scaled( $limits->step, $scale );

		if ( ( null !== $min && $number < $min ) || ( null !== $max && $number > $max ) ) {
			return IssueCode::OutOfRange;
		}

		return null !== $step && 0 !== ( $number - ( $min ?? 0 ) ) % $step ? IssueCode::InvalidStep : null;
	}

	private static function refuse_text( FieldNode $field, string $value ): ?IssueCode {
		$limits = $field->constraints;
		$length = self::graphemes( $value );

		if ( 1 === preg_match( 'textarea' === $field->type ? '/[^\P{Cc}\n]/u' : '/\p{Cc}/u', $value ) ) {
			return IssueCode::InvalidFormat;
		}

		if ( $length < ( $limits->min_graphemes ?? 0 ) ) {
			return IssueCode::TooShort;
		}

		if ( $length > ( $limits->max_graphemes ?? $length ) ) {
			return IssueCode::TooLong;
		}

		$has_format = match ( $limits->charset ) {
			'letters'      => 1 === preg_match( '/^[\p{L}\p{M}]+$/Du', $value ),
			'digits'       => 1 === preg_match( '/^\p{Nd}+$/Du', $value ),
			'alphanumeric' => 1 === preg_match( '/^[\p{L}\p{M}\p{Nd}]+$/Du', $value ),
			default        => true,
		} && match ( $field->type ) {
			'email' => false !== filter_var( $value, FILTER_VALIDATE_EMAIL ),
			'url'   => 1 === preg_match( '~^https?://[^\s/?#@]+(?:[/?#]\S*)?$~Diu', $value ),
			default => true,
		};

		return $has_format ? null : IssueCode::InvalidFormat;
	}
}
