<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Validation;

use Casoware\CustomChoices\Engine\IssueCode;
use Casoware\CustomChoices\Engine\Json;
use Closure;
use stdClass;

/**
 * What a JSON value has to look like. The constructors cover what the two schema files use.
 *
 * Issues come in the order in which the shape names its properties, never in the order of the input.
 */
final readonly class Shape {
	/**
	 * @param Closure(mixed, string, Issues): void $check
	 */
	private function __construct( private Closure $check ) {}

	public function check( mixed $value, string $path, Issues $issues ): void {
		( $this->check )( $value, $path, $issues );
	}

	public function accepts( mixed $value ): bool {
		$issues = new Issues();
		$this->check( $value, '', $issues );

		return $issues->is_empty();
	}

	/**
	 * This shape and, for a value that has it, one more check.
	 *
	 * @param Closure(mixed, string, Issues): void $check
	 */
	public function also( Closure $check ): self {
		return new self(
			function ( mixed $value, string $path, Issues $issues ) use ( $check ): void {
				$before = $issues->count();
				$this->check( $value, $path, $issues );

				if ( $issues->count() === $before ) {
					$check( $value, $path, $issues );
				}
			}
		);
	}

	/**
	 * A shape that contains itself.
	 *
	 * @param Closure(): self $shape
	 */
	public static function lazy( Closure $shape ): self {
		return new self( static fn( mixed $value, string $path, Issues $issues ) => $shape()->check( $value, $path, $issues ) );
	}

	/**
	 * @param string|null $pattern Regular expression with delimiters; anchor it with the modifier D.
	 */
	public static function text( ?string $pattern = null ): self {
		return self::when( static fn( mixed $value ): bool => is_string( $value ) && ( null === $pattern || 1 === preg_match( $pattern, $value ) ) );
	}

	public static function boolean(): self {
		return self::when( is_bool( ... ) );
	}

	public static function nothing(): self {
		return self::when( is_null( ... ) );
	}

	/**
	 * Exactly one of these values; 1.0 is 1.
	 *
	 * @param list<string|int|bool> $values
	 */
	public static function one_of( array $values ): self {
		return self::when( static fn( mixed $value ): bool => in_array( Json::normalize( $value ), $values, true ) );
	}

	public static function integer( ?int $minimum = null, ?int $maximum = null ): self {
		return new self(
			static function ( mixed $value, string $path, Issues $issues ) use ( $minimum, $maximum ): void {
				if ( ( ! is_int( $value ) && ! is_float( $value ) ) || ! Json::is_integral( $value )
					|| ( null !== $minimum && $value < $minimum ) || ( null !== $maximum && $value > $maximum ) ) {
					$issues->add( IssueCode::MalformedInput, $path );
				} elseif ( abs( $value ) > Json::MAX_INTEGER ) {
					$issues->add( IssueCode::LimitExceeded, $path );
				}
			}
		);
	}

	/**
	 * @param self|null $item Shape of every item, null for any value.
	 */
	public static function list_of( ?self $item, int $minimum = 0, ?int $maximum = null ): self {
		return new self(
			static function ( mixed $value, string $path, Issues $issues ) use ( $item, $minimum, $maximum ): void {
				if ( ! is_array( $value ) || ! array_is_list( $value ) || count( $value ) < $minimum ) {
					$issues->add( IssueCode::MalformedInput, $path );
				} elseif ( null !== $maximum && count( $value ) > $maximum ) {
					$issues->add( IssueCode::LimitExceeded, $path );
				} elseif ( null !== $item ) {
					foreach ( $value as $index => $entry ) {
						$item->check( $entry, self::join( $path, $index ), $issues );
					}
				}
			}
		);
	}

	/**
	 * An object with these properties and no others.
	 *
	 * @param array<string, self> $properties
	 * @param list<string>        $required
	 */
	public static function object( array $properties, array $required = array() ): self {
		return new self(
			static function ( mixed $value, string $path, Issues $issues ) use ( $properties, $required ): void {
				if ( ! $value instanceof stdClass ) {
					$issues->add( IssueCode::MalformedInput, $path );
					return;
				}

				$given = get_object_vars( $value );

				foreach ( $properties as $name => $shape ) {
					if ( array_key_exists( $name, $given ) ) {
						$shape->check( $given[ $name ], self::join( $path, $name ), $issues );
					} elseif ( in_array( $name, $required, true ) ) {
						$issues->add( IssueCode::MalformedInput, self::join( $path, $name ) );
					}
				}

				$unexpected = array_map( strval( ... ), array_keys( array_diff_key( $given, $properties ) ) );
				sort( $unexpected, SORT_STRING );

				foreach ( $unexpected as $name ) {
					$issues->add( IssueCode::UnexpectedProperty, self::join( $path, $name ) );
				}
			}
		);
	}

	/**
	 * An object with any keys.
	 *
	 * @param self|null $item Shape of every value, null for any value.
	 */
	public static function map_of( ?self $item ): self {
		return new self(
			static function ( mixed $value, string $path, Issues $issues ) use ( $item ): void {
				if ( ! $value instanceof stdClass ) {
					$issues->add( IssueCode::MalformedInput, $path );
					return;
				}

				if ( null === $item ) {
					return;
				}

				$given = get_object_vars( $value );
				ksort( $given, SORT_STRING );

				foreach ( $given as $name => $entry ) {
					$item->check( $entry, self::join( $path, $name ), $issues );
				}
			}
		);
	}

	public static function any_of( self ...$shapes ): self {
		return self::when(
			static function ( mixed $value ) use ( $shapes ): bool {
				foreach ( $shapes as $shape ) {
					if ( $shape->accepts( $value ) ) {
						return true;
					}
				}

				return false;
			}
		);
	}

	public static function join( string $path, string|int $name ): string {
		return '' === $path ? (string) $name : "$path/$name";
	}

	/**
	 * @param Closure(mixed): bool $holds
	 */
	private static function when( Closure $holds ): self {
		return new self(
			static function ( mixed $value, string $path, Issues $issues ) use ( $holds ): void {
				if ( ! $holds( $value ) ) {
					$issues->add( IssueCode::MalformedInput, $path );
				}
			}
		);
	}
}
