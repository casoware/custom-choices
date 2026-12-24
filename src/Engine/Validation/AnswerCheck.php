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
	/** Marks and signs that never stand alone: accents, vowel signs, skin tones, joiners and the letters of flags. */
	private const EXTENDING = '\p{M}\x{E33}\x{EB3}\x{200C}\x{FF9E}\x{FF9F}\x{1F3FB}-\x{1F3FF}\x{E0020}-\x{E007F}';

	/** What an emoji can consist of. */
	private const PICTURE = '[\p{So}\p{Sm}\x{203C}\x{2049}\x{1F000}-\x{1F1E5}\x{1F200}-\x{1F3FA}\x{1F400}-\x{1FAFF}]';

	/** Signs that join the letters around them to one character: the viramas of Unicode 17. */
	private const VIRAMA = '[\x{94D}\x{9CD}\x{ACD}\x{B4D}\x{C4D}\x{D4D}\x{1039}\x{17D2}\x{1A60}\x{1B44}\x{1BAB}\x{A9C0}\x{AAF6}\x{10A3F}\x{11133}\x{113D0}\x{1193E}\x{11A47}\x{11A99}\x{11F42}]';

	/** Marks that can stand beside a virama. */
	private const MARKS = '(?:(?!' . self::VIRAMA . ')[\p{Mn}\x{200D}])*+';

	/**
	 * One character of a text, as Unicode Standard Annex 29 describes it. The expression \X means the same, but its
	 * result depends on the library that PHP was built with.
	 */
	private const GRAPHEME = '/\r\n'
		. '|(?![\x{200C}\x{200D}\x{600}-\x{605}\x{6DD}\x{70F}\x{890}\x{891}\x{8E2}\x{E0020}-\x{E007F}])[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]'
		. '|[\x{600}-\x{605}\x{6DD}\x{70F}\x{890}\x{891}\x{8E2}]*(?:'
			. '[\x{1F1E6}-\x{1F1FF}]{2}'
			. '|' . self::PICTURE . '(?:[' . self::EXTENDING . ']*+\x{200D}' . self::PICTURE . ')*+'
			. '|[\x{1100}-\x{115F}\x{A960}-\x{A97C}]*+(?:[\x{AC00}-\x{D7A3}][\x{1160}-\x{11A7}]*+|[\x{1160}-\x{11A7}]++)[\x{11A8}-\x{11FF}]*+'
			. '|[\x{1100}-\x{115F}\x{A960}-\x{A97C}]++|[\x{11A8}-\x{11FF}]++'
			. '|(?:\p{Lo}(?:' . self::MARKS . self::VIRAMA . ')++' . self::MARKS . '(?=\p{Lo}))*+.'
		. ')[' . self::EXTENDING . '\x{200D}]*+/su';

	private const LETTER = '\p{L}[\p{M}\x{200C}\x{200D}]*+';

	/** A name or number between two points of a host. */
	private const LABEL = '[\p{L}\p{M}\p{N}_]++(?:-++[\p{L}\p{M}\p{N}_]++)*+';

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
		$count = preg_match_all( self::GRAPHEME, $text );

		// Whatever cannot be counted is longer than every limit.
		return false === $count ? PHP_INT_MAX : $count;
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
			'letters'      => 1 === preg_match( '/^(?:' . self::LETTER . ')++$/Du', $value ),
			'digits'       => 1 === preg_match( '/^\p{Nd}++$/Du', $value ),
			'alphanumeric' => 1 === preg_match( '/^(?:\p{Nd}|' . self::LETTER . ')++$/Du', $value ),
			default        => true,
		} && match ( $field->type ) {
			'email' => self::is_email( $value ),
			'url'   => self::is_web_address( $value ),
			default => true,
		};

		return $has_format ? null : IssueCode::InvalidFormat;
	}

	/**
	 * PHP also knows quoted names and numeric hosts in brackets, which no mailbox of a shopper has.
	 */
	private static function is_email( string $value ): bool {
		return false !== filter_var( $value, FILTER_VALIDATE_EMAIL ) && false === strpbrk( $value, '"[' );
	}

	/**
	 * An absolute HTTP or HTTPS address with a host that can exist. A name in front of the host is refused: it makes
	 * the address look like that of another site. Nothing is ever fetched.
	 */
	private static function is_web_address( string $value ): bool {
		$host = '(?<name>' . self::LABEL . '(?:\.' . self::LABEL . ')*+)\.?|\[(?<ip>[0-9a-f:.]++)\]';

		if ( 1 !== preg_match( '~^https?://(?:' . $host . ')(?::(?<port>[0-9]{1,5}))?(?:[/?#]\S*+)?$~Diu', $value, $parts, PREG_UNMATCHED_AS_NULL ) || 65535 < (int) $parts['port'] ) {
			return false;
		}

		if ( null !== $parts['ip'] ) {
			return false !== filter_var( $parts['ip'], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 );
		}

		// A host that ends in a number is an address, for browsers too.
		return 1 !== preg_match( '/(?:^|\.)[0-9]++$/D', (string) $parts['name'] ) || false !== filter_var( $parts['name'], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 );
	}
}
