<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Import;

use Casoware\CustomChoices\Engine\IssueCode;
use Casoware\CustomChoices\Engine\Json;
use JsonException;

/** Metadata as a product stores it, or as a file carries it: JSON or serialized, read without running any of it. */
final readonly class MetaValue {
	/** Bytes of one value. */
	public const MAX_BYTES = 1048576;

	/** Arrays inside each other. Groups, a group, options, an option and its image are five. */
	public const MAX_DEPTH = 8;

	/** Values in all arrays together. */
	public const MAX_ELEMENTS = 20000;

	/**
	 * @param string       $format `json`, `serialized` or, without a value, `empty`.
	 * @param array<mixed> $value
	 */
	private function __construct(
		public string $format,
		public array $value,
	) {}

	/**
	 * @throws Unreadable When it is not an array in one of the two forms.
	 */
	public static function read( string $text ): self {
		if ( '' === trim( $text ) ) {
			return new self( 'empty', array() );
		}

		if ( strlen( $text ) > self::MAX_BYTES ) {
			Unreadable::because( 'too_long', error: IssueCode::LimitExceeded );
		}

		if ( ! mb_check_encoding( $text, 'UTF-8' ) ) {
			Unreadable::because( 'encoding' );
		}

		$is_json = in_array( ltrim( $text )[0], array( '[', '{' ), true );
		$value   = $is_json ? self::json( $text ) : SerializedReader::read( $text );

		return is_array( $value ) ? new self( $is_json ? 'json' : 'serialized', $value ) : Unreadable::because( 'not_a_list' );
	}

	/**
	 * Names the content: the same for JSON and serialized data that say the same.
	 */
	public function digest(): string {
		return Json::hash( self::texts( $this->value ) );
	}

	/** A number or text as it was written. Null for what cannot be written without a loss, or is no such value. */
	public static function text( mixed $value ): ?string {
		return match ( true ) {
			is_string( $value ) => $value,
			is_int( $value )    => (string) $value,
			is_float( $value )  => 1 === preg_match( '/^-?[0-9]+(?:\.[0-9]+)?$/D', (string) $value ) ? (string) $value : null,
			default             => null,
		};
	}

	/**
	 * Whole numbers that are too large stay texts with all their digits.
	 */
	private static function json( string $text ): mixed {
		try {
			$value = json_decode( $text, true, self::MAX_DEPTH + 1, JSON_BIGINT_AS_STRING | JSON_THROW_ON_ERROR );
		} catch ( JsonException $error ) {
			Unreadable::because( JSON_ERROR_DEPTH === $error->getCode() ? 'too_deep' : 'not_json', error: JSON_ERROR_DEPTH === $error->getCode() ? IssueCode::LimitExceeded : IssueCode::MalformedSource );
		}

		$elements = 0;

		if ( is_array( $value ) ) {
			array_walk_recursive(
				$value,
				static function () use ( &$elements ): void {
					++$elements;
				}
			);
		}

		return $elements > self::MAX_ELEMENTS ? Unreadable::because( 'too_many_elements', error: IssueCode::LimitExceeded ) : $value;
	}

	private static function texts( mixed $value ): mixed {
		return match ( true ) {
			is_array( $value ) => (object) array_map( self::texts( ... ), $value ),
			is_bool( $value )  => $value ? '1' : '',
			is_float( $value ) => (string) $value,
			default            => (string) $value,
		};
	}
}
