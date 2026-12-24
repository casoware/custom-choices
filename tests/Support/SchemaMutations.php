<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Support;

use PHPUnit\Framework\Assert;
use stdClass;

/**
 * Generates documents from a JSON Schema: a valid one that uses every property, and changed copies of any
 * document that aim at each keyword of the schema.
 *
 * @phpstan-type Mutation array{keyword: string, path: list<string|int>, value: mixed, delete: bool}
 */
final class SchemaMutations {
	/** One value of every JSON type, and the edges between types. */
	private const VALUES = '[null, true, false, 0, 1, -1, 2.0, 1.5, "", "x", "1", [], ["x"], [1], {}, {"x": 1}]';

	/** Tried until one matches the pattern of a string. */
	private const TEXTS = array( 'x', 'x@1+y@2', '#09afc8' );

	/** Keywords that a value can violate. */
	private const ASSERTIONS = array( 'type', 'const', 'enum', 'pattern', 'minimum', 'maximum', 'minItems', 'maxItems', 'required', 'anyOf' );

	public function __construct( private readonly stdClass $schema ) {}

	/**
	 * A valid document with every property; the inner copy of a recursive part is as small as possible.
	 */
	public function sample(): mixed {
		return $this->samples( $this->schema, array() )[0];
	}

	/**
	 * Every keyword that can be violated, by its position in the schema.
	 *
	 * @return list<string>
	 */
	public function keywords(): array {
		$found = array();
		$this->collect( $this->schema, '#', $found );

		return $found;
	}

	/**
	 * @return list<Mutation>
	 */
	public function of( mixed $document ): array {
		$mutations = array();
		$this->walk( $this->schema, '#', $document, array(), $mutations );

		return $mutations;
	}

	/**
	 * @param Mutation $mutation
	 */
	public static function apply( mixed $document, array $mutation ): mixed {
		$root   = (object) array( 'root' => Vectors::copy( $document ) );
		$path   = array( 'root', ...$mutation['path'] );
		$last   = array_pop( $path );
		$target = &$root;

		foreach ( $path as $key ) {
			if ( is_array( $target ) ) {
				$target = &$target[ $key ];
			} else {
				$target = &$target->{$key};
			}
		}

		if ( $mutation['delete'] ) {
			unset( $target->{$last} );
		} elseif ( is_array( $target ) ) {
			$target[ $last ] = $mutation['value'];
		} else {
			$target->{$last} = $mutation['value'];
		}

		return $root->root;
	}

	/**
	 * @param list<string> $found
	 */
	private function collect( mixed $schema, string $at, array &$found ): void {
		if ( is_array( $schema ) ) {
			foreach ( $schema as $index => $item ) {
				$this->collect( $item, "$at/$index", $found );
			}
		}

		if ( ! $schema instanceof stdClass ) {
			return;
		}

		foreach ( get_object_vars( $schema ) as $name => $value ) {
			if ( in_array( $name, array( 'properties', '$defs' ), true ) ) {
				foreach ( get_object_vars( $value ) as $property => $item ) {
					$this->collect( $item, "$at/$name/$property", $found );
				}
				continue;
			}

			if ( in_array( $name, self::ASSERTIONS, true ) || ( 'additionalProperties' === $name && false === $value ) ) {
				$found[] = "$at/$name";
			}

			if ( in_array( $name, array( 'items', 'additionalProperties', 'anyOf' ), true ) ) {
				$this->collect( $value, "$at/$name", $found );
			}
		}
	}

	/**
	 * @return array{stdClass, string} The schema behind references, and its position.
	 */
	private function resolve( stdClass $schema, string $at ): array {
		while ( isset( $schema->{'$ref'} ) ) {
			$at     = $schema->{'$ref'};
			$schema = $this->schema;

			foreach ( array_slice( explode( '/', $at ), 1 ) as $key ) {
				$schema = $schema->{$key};
			}
		}

		return array( $schema, $at );
	}

	/**
	 * Valid values, one per alternative.
	 *
	 * @param array<string, int> $open References that are being followed.
	 * @return non-empty-list<mixed>
	 */
	private function samples( stdClass $schema, array $open ): array {
		if ( isset( $schema->{'$ref'} ) ) {
			$name          = $schema->{'$ref'};
			$open[ $name ] = ( $open[ $name ] ?? 0 ) + 1;
			$schema        = $this->resolve( $schema, '' )[0];

			if ( $open[ $name ] > 1 && isset( $schema->properties ) ) {
				$schema = clone $schema;
				$small  = new stdClass();

				foreach ( $schema->required ?? array() as $property ) {
					$small->{$property} = $schema->properties->{$property};
				}

				$schema->properties = $small;
			}
		}

		if ( isset( $schema->anyOf ) ) {
			return array_merge( ...array_map( fn( stdClass $alternative ): array => $this->samples( $alternative, $open ), $schema->anyOf ) );
		}

		if ( isset( $schema->const ) || isset( $schema->enum ) ) {
			return array( $schema->const ?? $schema->enum[0] );
		}

		$values = array();
		$types  = (array) $schema->type;

		// A list first, because its items have a schema of their own.
		usort( $types, static fn( string $a, string $b ): int => ( 'array' === $b ) <=> ( 'array' === $a ) );

		foreach ( $types as $type ) {
			$values[] = match ( $type ) {
				'null'    => null,
				'boolean' => true,
				'integer' => max( 1, $schema->minimum ?? 1 ),
				'string'  => $this->text( $schema->pattern ?? '' ),
				'array'   => isset( $schema->items ) ? $this->samples( $schema->items, $open ) : array(),
				default   => $this->sample_object( $schema, $open ),
			};
		}

		return $values;
	}

	/**
	 * @param array<string, int> $open
	 */
	private function sample_object( stdClass $schema, array $open ): stdClass {
		$sample = new stdClass();

		foreach ( get_object_vars( $schema->properties ?? new stdClass() ) as $name => $property ) {
			$sample->{$name} = $this->samples( $property, $open )[0];
		}

		if ( ( $schema->additionalProperties ?? false ) instanceof stdClass ) {
			foreach ( $this->samples( $schema->additionalProperties, $open ) as $index => $value ) {
				$sample->{"key$index"} = $value;
			}
		}

		return $sample;
	}

	private function text( string $pattern ): string {
		foreach ( self::TEXTS as $text ) {
			if ( 1 === preg_match( "/$pattern/", $text ) ) {
				return $text;
			}
		}

		Assert::fail( "No sample for $pattern" );
	}

	/**
	 * @param list<string|int> $path
	 * @param list<Mutation>   $mutations
	 */
	private function walk( stdClass $schema, string $at, mixed $value, array $path, array &$mutations ): void {
		[ $schema, $at ] = $this->resolve( $schema, $at );

		$change = static function ( string $keyword, mixed $replacement, bool $delete, ?string $below ) use ( &$mutations, $path, $at ): void {
			$mutations[] = array(
				'keyword' => "$at/$keyword",
				'path'    => null === $below ? $path : array( ...$path, $below ),
				'value'   => $replacement,
				'delete'  => $delete,
			);
		};
		$set    = static fn( string $keyword, mixed $replacement ) => $change( $keyword, $replacement, false, null );

		foreach ( array( 'type', 'const', 'enum', 'anyOf' ) as $keyword ) {
			if ( isset( $schema->{$keyword} ) ) {
				foreach ( json_decode( self::VALUES ) as $replacement ) {
					$set( $keyword, $replacement );
				}
			}
		}

		foreach ( $schema->enum ?? array() as $allowed ) {
			$set( 'enum', $allowed );
			$set( 'enum', strtoupper( $allowed ) );
		}

		if ( isset( $schema->pattern ) ) {
			$long = str_repeat( 'a', 64 );

			foreach ( array( $long, "{$long}a", 'a b', "a\n", 'é', '1a', '_a', 'a-_9', 'a@1', "a@1\n", 'a@01', 'a@0', 'a@1+', '+a@1', "$long@9+$long@1", "a@1+{$long}a@1", 'a@1 +b@1', '#09afc8', "#09afc8\n", '#09AFC8', '#09afc', '#09afc80', '09afc8', '#09afg8' ) as $replacement ) {
				$set( 'pattern', $replacement );
			}
		}

		foreach ( array(
			'minimum' => -1,
			'maximum' => 1,
		) as $keyword => $outside ) {
			if ( isset( $schema->{$keyword} ) ) {
				$set( $keyword, $schema->{$keyword} );
				$set( $keyword, (float) $schema->{$keyword} );
				$set( $keyword, $schema->{$keyword} + $outside );
				$set( $keyword, $schema->{$keyword} + $outside / 2 );
			}
		}

		if ( isset( $schema->minItems ) ) {
			$set( 'minItems', array() );
		}

		if ( isset( $schema->maxItems ) ) {
			$small = $this->samples( $schema->items, array( ( $schema->items->{'$ref'} ?? '' ) => 1 ) )[0];
			$set( 'maxItems', array_fill( 0, $schema->maxItems, $small ) );
			$set( 'maxItems', array_fill( 0, $schema->maxItems + 1, $small ) );
		}

		if ( is_array( $value ) && isset( $schema->items ) ) {
			foreach ( $value as $index => $item ) {
				$this->walk( $schema->items, "$at/items", $item, array( ...$path, $index ), $mutations );
			}
		}

		if ( $value instanceof stdClass ) {
			foreach ( $schema->required ?? array() as $name ) {
				if ( property_exists( $value, $name ) ) {
					$change( 'required', null, true, $name );
				}
			}

			if ( isset( $schema->additionalProperties ) || isset( $schema->properties ) ) {
				foreach ( array( 'unitPrice', '0', '' ) as $name ) {
					$change( 'additionalProperties', 1, false, $name );
				}
			}

			foreach ( get_object_vars( $value ) as $name => $item ) {
				$known = $schema->properties->{$name} ?? null;
				$rest  = $schema->additionalProperties ?? null;

				if ( null !== $known ) {
					$this->walk( $known, "$at/properties/$name", $item, array( ...$path, (string) $name ), $mutations );
				} elseif ( $rest instanceof stdClass ) {
					$this->walk( $rest, "$at/additionalProperties", $item, array( ...$path, (string) $name ), $mutations );
				}
			}
		}

		foreach ( $schema->anyOf ?? array() as $index => $alternative ) {
			// Every alternative of the two schemas has another type.
			if ( ( 'object' === $alternative->type ) === ( $value instanceof stdClass ) ) {
				$this->walk( $alternative, "$at/anyOf/$index", $value, $path, $mutations );
			}
		}
	}
}
