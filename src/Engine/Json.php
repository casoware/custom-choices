<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine;

use InvalidArgumentException;
use JsonException;
use stdClass;

/**
 * JSON as the engine uses it: objects are stdClass, so that {} and [] stay different; numbers are integers.
 */
final class Json {
	/** Larger integers do not survive a round trip through a browser. */
	public const MAX_INTEGER = 9007199254740991;

	private const ENCODING = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;

	/**
	 * @param int|null $max_bytes Longest text that is read, null for no limit.
	 * @param int      $max_depth Deepest nesting of arrays and objects.
	 * @throws InvalidInput When the text is too long, too deep or not JSON.
	 */
	public static function decode( string $json, ?int $max_bytes, int $max_depth ): mixed {
		if ( null !== $max_bytes && strlen( $json ) > $max_bytes ) {
			InvalidInput::refuse( IssueCode::LimitExceeded );
		}

		try {
			return self::normalize( json_decode( $json, false, $max_depth, JSON_THROW_ON_ERROR ) );
		} catch ( JsonException $error ) {
			$code = JSON_ERROR_DEPTH === $error->getCode() ? IssueCode::LimitExceeded : IssueCode::MalformedInput;

			InvalidInput::refuse( $code );
		}
	}

	/**
	 * A deep copy in which a number such as 1.0, which JSON does not tell apart from 1, is an integer.
	 * Fractions and numbers that are too large stay floats, for the validator to refuse.
	 */
	public static function normalize( mixed $value ): mixed {
		if ( is_float( $value ) ) {
			return self::is_integral( $value ) && abs( $value ) <= self::MAX_INTEGER ? (int) $value : $value;
		}

		if ( is_array( $value ) ) {
			return array_map( self::normalize( ... ), $value );
		}

		return $value instanceof stdClass ? (object) array_map( self::normalize( ... ), get_object_vars( $value ) ) : $value;
	}

	/**
	 * Whether JSON Schema counts the number as an integer.
	 */
	public static function is_integral( int|float $number ): bool {
		return is_int( $number ) || ( is_finite( $number ) && floor( $number ) === $number );
	}

	/**
	 * One text per value: keys sorted by byte, no spaces, no floats. A PHP array is a list when its keys are
	 * 0, 1, 2 and so on, otherwise an object; pass a map that can be empty or have such keys as an object.
	 *
	 * @throws InvalidArgumentException When the value contains a float or something JSON does not know.
	 * @throws JsonException            When a text is not valid UTF-8.
	 */
	public static function canonical( mixed $value ): string {
		if ( is_array( $value ) && array_is_list( $value ) ) {
			return '[' . implode( ',', array_map( self::canonical( ... ), $value ) ) . ']';
		}

		if ( is_array( $value ) || $value instanceof stdClass ) {
			$map = is_array( $value ) ? $value : get_object_vars( $value );
			ksort( $map, SORT_STRING );
			$members = array();

			foreach ( $map as $key => $item ) {
				$members[] = self::encode( (string) $key ) . ':' . self::canonical( $item );
			}

			return '{' . implode( ',', $members ) . '}';
		}

		if ( null !== $value && ! is_bool( $value ) && ! is_int( $value ) && ! is_string( $value ) ) {
			throw new InvalidArgumentException( 'Canonical JSON holds integers, texts, true, false, null, lists and maps.' );
		}

		return self::encode( $value );
	}

	public static function hash( mixed $value ): string {
		return hash( 'sha256', self::canonical( $value ) );
	}

	private static function encode( string|int|bool|null $value ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- The engine runs without WordPress.
		return json_encode( $value, self::ENCODING );
	}
}
