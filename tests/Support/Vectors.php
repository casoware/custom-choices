<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Support;

use PHPUnit\Framework\Assert;
use stdClass;

/**
 * Loads the acceptance cases of tests/fixtures for every PHP suite.
 */
final class Vectors {
	public const FOLDER = __DIR__ . '/../fixtures';

	private const FILES = array( 'BUILDER-CASES.json', 'CHOICE-CASES.json' );

	/** Context keys that are applied here. */
	private const PATCHES = array( 'catalogPatch', 'legacyPatch', 'repeatFor' );

	/** @var array<string, list<Vector>>|null By ID, one per channel. */
	private static ?array $vectors = null;

	/**
	 * @return list<string>
	 */
	public static function ids(): array {
		return array_keys( self::load() );
	}

	/**
	 * The case; of a repeated one, the first channel.
	 */
	public static function get( string $id ): Vector {
		return self::load()[ $id ][0] ?? Assert::fail( "No vector $id" );
	}

	/**
	 * Data sets for a provider, one per case and channel.
	 *
	 * @param list<string>|null $ids Null for all.
	 * @return array<string, array{Vector}>
	 */
	public static function data_sets( ?array $ids = null ): array {
		$sets = array();

		foreach ( $ids ?? self::ids() as $id ) {
			foreach ( self::load()[ $id ] ?? Assert::fail( "No vector $id" ) as $vector ) {
				$sets[ $vector->name() ] = array( $vector );
			}
		}

		return $sets;
	}

	/**
	 * Data sets of every case that coverage.json assigns to a test, so that the manifest decides what runs.
	 *
	 * @param string $test As in the manifest: `tests/unit/SomeTest.php::test_name`.
	 * @return array<string, array{Vector}>
	 */
	public static function for_test( string $test ): array {
		$ids = array();

		foreach ( self::read( 'coverage.json' )->vectors as $id => $entry ) {
			if ( in_array( $test, $entry->tests, true ) ) {
				$ids[] = $id;
			}
		}

		return self::data_sets( $ids );
	}

	/**
	 * A decoded file of the fixtures folder, with objects as stdClass.
	 */
	public static function read( string $file ): stdClass {
		return json_decode( (string) file_get_contents( self::FOLDER . "/$file" ), false, 512, JSON_THROW_ON_ERROR );
	}

	/**
	 * Applies `add` and `replace` of RFC 6902 to a copy.
	 *
	 * @param list<stdClass> $operations
	 */
	public static function patch( stdClass $document, array $operations ): stdClass {
		$copy = self::copy( $document );

		foreach ( $operations as $operation ) {
			$keys   = array_map( static fn( string $key ): string => str_replace( array( '~1', '~0' ), array( '/', '~' ), $key ), array_slice( explode( '/', $operation->path ), 1 ) );
			$last   = (string) array_pop( $keys );
			$target = &$copy;

			foreach ( $keys as $key ) {
				if ( ! self::has( $target, $key ) ) {
					Assert::fail( "Nothing at {$operation->path}" );
				}

				if ( is_array( $target ) ) {
					$target = &$target[ (int) $key ];
				} else {
					$target = &$target->{$key};
				}
			}

			$value = self::copy( $operation->value );

			if ( 'replace' === $operation->op && ! self::has( $target, $last ) ) {
				Assert::fail( "Nothing at {$operation->path}" );
			}

			if ( ! in_array( $operation->op, array( 'add', 'replace' ), true ) ) {
				Assert::fail( "No operation {$operation->op}" );
			}

			if ( ! is_array( $target ) ) {
				$target->{$last} = $value;
			} elseif ( 'add' === $operation->op ) {
				array_splice( $target, '-' === $last ? count( $target ) : (int) $last, 0, array( $value ) );
			} else {
				$target[ (int) $last ] = $value;
			}

			unset( $target );
		}

		return $copy;
	}

	private static function has( mixed $target, string $key ): bool {
		return is_array( $target ) ? isset( $target[ (int) $key ] ) : $target instanceof stdClass && property_exists( $target, $key );
	}

	public static function copy( mixed $value ): mixed {
		if ( is_array( $value ) ) {
			return array_map( self::copy( ... ), $value );
		}

		return $value instanceof stdClass ? (object) array_map( self::copy( ... ), get_object_vars( $value ) ) : $value;
	}

	/**
	 * @return array<mixed>
	 */
	private static function to_array( mixed $value ): array {
		return json_decode( (string) json_encode( $value ), true, 512, JSON_THROW_ON_ERROR );
	}

	/**
	 * @return array<string, list<Vector>>
	 */
	private static function load(): array {
		if ( null !== self::$vectors ) {
			return self::$vectors;
		}

		$fixtures = self::read( 'definitions.json' );
		$vectors  = array();

		foreach ( self::FILES as $file ) {
			$suite = self::read( $file );

			foreach ( $suite->cases as $case ) {
				if ( isset( $vectors[ $case->id ] ) ) {
					Assert::fail( "Two vectors {$case->id}" );
				}

				$vectors[ $case->id ] = self::build( $case, $suite, $fixtures );
			}
		}

		self::$vectors = $vectors;

		return $vectors;
	}

	/**
	 * @return list<Vector>
	 */
	private static function build( stdClass $test_case, stdClass $suite, stdClass $fixtures ): array {
		$inputs    = $test_case->inputs ?? ( isset( $test_case->input ) ? array( $test_case->input ) : array() );
		$context   = self::to_array( $test_case->context ?? new stdClass() );
		$documents = get_object_vars( self::copy( $fixtures->definitions ) );
		$patch     = $fixtures->casePatches->{$test_case->id} ?? null;

		if ( null !== $patch ) {
			$key               = $inputs[0]->definitionRevision;
			$documents[ $key ] = self::patch( $documents[ $key ], $patch );
		}

		$catalog = self::to_array( $suite->catalog );

		foreach ( $context['catalogPatch'] ?? array() as $id => $changes ) {
			$catalog[ $id ] = array_replace( $catalog[ $id ] ?? Assert::fail( "{$test_case->id}: no product $id" ), $changes );
		}

		$legacy = self::to_array( $suite->legacy ?? new stdClass() );

		foreach ( $context['legacyPatch'] ?? array() as $host => $changes ) {
			$index = array_search( (string) $host, array_column( $legacy['groups'], 'host' ), true );

			if ( false === $index ) {
				Assert::fail( "{$test_case->id}: no legacy group $host" );
			}

			$legacy['groups'][ $index ] = array_replace( $legacy['groups'][ $index ], $changes );
		}

		return array_map(
			static fn( ?string $channel ): Vector => new Vector(
				$test_case->id,
				$test_case->title,
				$suite->suite,
				$channel,
				$inputs,
				$documents,
				$catalog,
				$legacy,
				array_diff_key( $context, array_flip( self::PATCHES ) ),
				$test_case->actions ?? array(),
				self::to_array( $test_case->expect )
			),
			$context['repeatFor'] ?? array( null )
		);
	}
}
