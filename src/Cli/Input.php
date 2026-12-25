<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Cli;

/**
 * The arguments of a command. The commands check them here and not with a synopsis, because WP-CLI ends with the code
 * for a failure when an argument is missing.
 */
final readonly class Input {
	private const MAX_BYTES = 33554432;

	/**
	 * @param list<string>               $arguments
	 * @param array<string, string|bool> $options   True for one without a value.
	 */
	private function __construct(
		private array $arguments,
		private array $options,
	) {}

	/**
	 * @param array<array-key, mixed> $arguments As WP-CLI passes them.
	 * @param array<array-key, mixed> $options
	 * @param list<string>            $names     Of the arguments, in their order. A last one with `...` can be there many times.
	 * @param list<string>            $allowed   Names of the options.
	 * @throws Stop For anything else, so that a typing error never does something else than was meant.
	 */
	public static function read( array $arguments, array $options, array $names = array(), array $allowed = array() ): self {
		$unknown = array_diff( array_map( strval( ... ), array_keys( $options ) ), $allowed );

		if ( array() !== $unknown ) {
			throw Stop::invalid( 'Unknown option: --' . implode( ', --', $unknown ) . ( array() === $allowed ? '' : '. Known: --' . implode( ', --', $allowed ) ) . '.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Printed as JSON.
		}

		if ( count( $arguments ) > count( $names ) && ! str_ends_with( (string) end( $names ), '...' ) ) {
			throw Stop::invalid( 'Too many arguments.' );
		}

		return new self( array_values( array_map( strval( ... ), $arguments ) ), $options );
	}

	/**
	 * @return list<string>
	 */
	public function arguments(): array {
		return $this->arguments;
	}

	public function argument( int $index, string $name ): string {
		$value = $this->arguments[ $index ] ?? '';

		return '' === $value ? throw Stop::invalid( "Missing: <$name>." ) : $value; // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Printed as JSON.
	}

	public function has( string $name ): bool {
		return isset( $this->options[ $name ] );
	}

	/** Whether an option without a value is there. */
	public function flag( string $name ): bool {
		$value = $this->options[ $name ] ?? false;

		return is_bool( $value ) ? $value : throw Stop::invalid( "--$name takes no value." ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Printed as JSON.
	}

	public function text( string $name ): string {
		$value = $this->options[ $name ] ?? '';

		return is_string( $value ) && '' !== $value ? $value : throw Stop::invalid( "Missing: --$name=<value>." ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Printed as JSON.
	}

	public function number( string $name, int $least = 1 ): int {
		return self::whole( $this->text( $name ), "--$name", $least );
	}

	public function optional_number( string $name ): ?int {
		return $this->has( $name ) ? $this->number( $name ) : null;
	}

	/**
	 * @return list<int>|null Null without the option.
	 */
	public function numbers( string $name ): ?array {
		return $this->has( $name ) ? array_map( static fn( string $one ): int => self::whole( trim( $one ), "--$name", 1 ), explode( ',', $this->text( $name ) ) ) : null;
	}

	/**
	 * @return array<string, string> Of `name:value,name:value`. Empty without the option.
	 */
	public function pairs( string $name ): array {
		$pairs = array();

		foreach ( $this->has( $name ) ? explode( ',', $this->text( $name ) ) : array() as $pair ) {
			$parts = explode( ':', $pair, 2 );

			if ( 2 !== count( $parts ) || '' === trim( $parts[0] ) ) {
				throw Stop::invalid( "--$name has to look like name:value,name:value." ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Printed as JSON.
			}

			$pairs[ trim( $parts[0] ) ] = $parts[1];
		}

		return $pairs;
	}

	public static function whole( string $value, string $name, int $least ): int {
		return 1 === preg_match( '/^(0|[1-9][0-9]{0,17})$/D', $value ) && (int) $value >= $least ? (int) $value : throw Stop::invalid( "$name has to be a whole number, $least or more." ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Printed as JSON.
	}

	/** The content of a file, or of the standard input for `-`. */
	public static function content( string $file ): string {
		$text = '-' === $file || is_file( $file ) ? file_get_contents( '-' === $file ? 'php://stdin' : $file, false, null, 0, self::MAX_BYTES + 1 ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A file that the operator names.

		if ( false === $text ) {
			throw Stop::invalid( "The file $file cannot be read." ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Printed as JSON.
		}

		return strlen( $text ) > self::MAX_BYTES ? throw Stop::invalid( 'The file is too long.' ) : $text;
	}
}
