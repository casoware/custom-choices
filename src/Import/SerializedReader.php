<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Import;

use Casoware\CustomChoices\Engine\IssueCode;

/**
 * Reads the text that PHP writes for arrays, texts, numbers and booleans, and nothing else.
 *
 * PHP's own function would create objects and run their code. This reader has no way to do that: an object, a
 * reference, null and every other form end it, and so does anything after the value. An integer that does not fit
 * into 64 bits stays a text with all its digits.
 */
final class SerializedReader {
	private int $at = 0;

	private int $elements = 0;

	private function __construct( private readonly string $text ) {}

	/**
	 * @return array<mixed>|string|int|float|bool
	 * @throws Unreadable When the text is anything else.
	 */
	public static function read( string $text ): array|string|int|float|bool {
		$reader = new self( $text );
		$value  = $reader->value( 0 );

		return strlen( $text ) === $reader->at ? $value : Unreadable::because( 'trailing_data' );
	}

	/**
	 * @return array<mixed>|string|int|float|bool
	 */
	private function value( int $depth ): array|string|int|float|bool {
		if ( ++$this->elements > MetaValue::MAX_ELEMENTS ) {
			Unreadable::because( 'too_many_elements', error: IssueCode::LimitExceeded );
		}

		return match ( substr( $this->text, $this->at, 2 ) ) {
			'a:'       => $this->map( $depth + 1 ),
			's:'       => $this->string(),
			'i:'       => $this->integer(),
			'd:'       => (float) $this->token( '/\Gd:(-?[0-9]+(?:\.[0-9]+)?(?:[Ee][+-]?[0-9]+)?);/' ),
			'b:'       => '1' === $this->token( '/\Gb:([01]);/' ),
			'O:', 'C:', 'E:' => Unreadable::because( 'object' ),
			'R:', 'r:' => Unreadable::because( 'reference' ),
			default    => Unreadable::because( 'not_serialized' ),
		};
	}

	/**
	 * @return array<mixed>
	 */
	private function map( int $depth ): array {
		if ( $depth > MetaValue::MAX_DEPTH ) {
			Unreadable::because( 'too_deep', error: IssueCode::LimitExceeded );
		}

		$count = $this->token( '/\Ga:(0|[1-9][0-9]{0,8}):\{/' );
		$map   = array();

		for ( $index = 0; $index < (int) $count; $index++ ) {
			$key = match ( substr( $this->text, $this->at, 2 ) ) {
				'i:'    => $this->integer(),
				's:'    => $this->string(),
				default => Unreadable::because( 'bad_key' ),
			};

			if ( array_key_exists( $key, $map ) ) {
				Unreadable::because( 'repeated_key' );
			}

			$map[ $key ] = $this->value( $depth );
		}

		$this->token( '/\G(\})/' );

		return $map;
	}

	/** The length counts bytes, so a text that was changed by hand does not end where it says. */
	private function string(): string {
		$length = $this->token( '/\Gs:(0|[1-9][0-9]{0,8}):"/' );
		$text   = substr( $this->text, $this->at, (int) $length );

		$this->at += (int) $length;
		$this->token( '/\G(";)/' );

		return $text;
	}

	private function integer(): int|string {
		$digits = $this->token( '/\Gi:(0|-?[1-9][0-9]*);/' );

		return (string) (int) $digits === $digits ? (int) $digits : $digits;
	}

	/** The first group of a pattern that has to match here, and the place after it. */
	private function token( string $pattern ): string {
		if ( 1 !== preg_match( $pattern, $this->text, $found, 0, $this->at ) ) {
			Unreadable::because( 'not_serialized' );
		}

		$this->at += strlen( $found[0] );

		return $found[1];
	}
}
