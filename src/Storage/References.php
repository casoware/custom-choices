<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Storage;

use Casoware\CustomChoices\Engine\Definition;
use Casoware\CustomChoices\Engine\Definition\OperandSource;
use Casoware\CustomChoices\Engine\Definition\ProductRef;

/**
 * Which definitions name a product, category, tag or attribute. The index is a hint for the merchant and can be
 * built again from the documents; a purchase never relies on it.
 */
final readonly class References {
	private const BATCH = 100;

	public function __construct( private Database $database ) {}

	/**
	 * Where the published revisions name an object.
	 *
	 * @return list<Reference>
	 */
	public function to( ReferenceKind $kind, int $object_id ): array {
		$rows = $this->database->rows(
			'SELECT d.definition_key, r.revision, r.occurrence FROM %i r JOIN %i d ON d.id = r.definition_id AND d.published_revision = r.revision
			WHERE r.kind = %s AND r.object_id = %d ORDER BY d.definition_key, r.occurrence',
			Database::table( 'refs' ),
			Database::table( 'definitions' ),
			$kind->value,
			$object_id
		);

		return array_map( static fn( array $row ): Reference => new Reference( (string) $row['definition_key'], (int) $row['revision'], (string) $row['occurrence'] ), $rows );
	}

	/** Index a revision that is not indexed yet. */
	public function add( int $definition_id, Definition $definition ): void {
		foreach ( array_chunk( self::of( $definition ), self::BATCH ) as $batch ) {
			$values = array();

			foreach ( $batch as list( $kind, $object_id, $occurrence ) ) {
				array_push( $values, $definition_id, $definition->revision, $kind->value, $object_id, $occurrence );
			}

			$this->database->run(
				'INSERT INTO %i (definition_id, revision, kind, object_id, occurrence) VALUES (%d, %d, %s, %d, %s)' . str_repeat( ', (%d, %d, %s, %d, %s)', count( $batch ) - 1 ),
				Database::table( 'refs' ),
				...$values
			);
		}
	}

	/** Forget the revisions before this one. */
	public function delete_older( int $definition_id, int $revision ): void {
		$this->database->run( 'DELETE FROM %i WHERE definition_id = %d AND revision < %d', Database::table( 'refs' ), $definition_id, $revision );
	}

	/**
	 * @return list<array{ReferenceKind, int, string}> Kind, object ID and occurrence, each combination once.
	 */
	private static function of( Definition $definition ): array {
		$found = array();

		foreach ( array(
			'include' => $definition->include,
			'exclude' => $definition->exclude,
		) as $list => $targets ) {
			foreach ( $targets as $index => $target ) {
				$at      = "targets/$list/$index";
				$found[] = array( ReferenceKind::Product, $target->product_id, $at );
				$found[] = array( ReferenceKind::Variation, $target->variation_id, $at );
				$found[] = array( ReferenceKind::Category, $target->category, $at );
				$found[] = array( ReferenceKind::Tag, $target->tag, $at );
			}
		}

		foreach ( $definition->all_nodes() as $path => $node ) {
			foreach ( $node->candidates() as $index => $product ) {
				array_push( $found, ...self::of_product( $product, "$path/source/products/$index" ) );
			}

			foreach ( $node->binding_sets() as $bindings ) {
				foreach ( $bindings as $at => $binding ) {
					array_push( $found, ...self::of_product( $binding->product, "$path/$at" ) );
				}
			}
		}

		foreach ( $definition->rules as $index => $rule ) {
			$names = array();

			foreach ( $rule->when->operands() as $operand ) {
				if ( OperandSource::Attribute === $operand->source ) {
					$names[] = $operand->name;
				}
			}

			array_push( $found, ...self::of_attributes( $names, "rules/$index/when" ) );
		}

		// A target names some of the kinds, and an attribute of one product is not a global one.
		return array_values( array_filter( $found, static fn( array $reference ): bool => $reference[1] > 0 ) );
	}

	/**
	 * @return list<array{ReferenceKind, int|null, string}>
	 */
	private static function of_product( ProductRef $product, string $occurrence ): array {
		return array(
			array( ReferenceKind::Product, $product->product_id, $occurrence ),
			array( ReferenceKind::Variation, $product->variation_id, $occurrence ),
			...self::of_attributes( array( ...array_map( strval( ... ), array_keys( $product->attributes ) ), ...$product->ask ), $occurrence ),
		);
	}

	/**
	 * @param list<string> $names Such as `pa_color`.
	 * @return list<array{ReferenceKind, int, string}>
	 */
	private static function of_attributes( array $names, string $occurrence ): array {
		return array_map( static fn( string $name ): array => array( ReferenceKind::Attribute, wc_attribute_taxonomy_id_by_name( $name ), $occurrence ), array_values( array_unique( $names ) ) );
	}
}
