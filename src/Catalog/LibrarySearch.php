<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Catalog;

use Casoware\CustomChoices\Storage\Database;
use Casoware\CustomChoices\Storage\DefinitionState;
use Casoware\CustomChoices\Storage\DefinitionStatus;
use Casoware\CustomChoices\Storage\DocumentOutline;
use Casoware\CustomChoices\Storage\Library;
use Casoware\CustomChoices\Storage\LibraryQuery;
use Casoware\CustomChoices\Storage\OutlinePlace;
use Casoware\CustomChoices\Storage\Revisions;
use Closure;

/**
 * Finds definitions by what they say, drafts included, and tells how many products each of them reaches.
 *
 * A page takes the same number of statements whatever is on it. A filter that needs the documents takes one more for
 * every hundred definitions whose text could fit; there is no index of drafts that could be outdated.
 */
final readonly class LibrarySearch {
	/** Products are counted up to here. Above it, a list only says that there are more. */
	private const MAX_COUNT = 100;

	/** Properties with which a target can reach a product without naming its ID. */
	private const WIDE = array( '"variationId"', '"category"', '"tag"', '"productType"', '"all"' );

	private Library $library;

	private Revisions $revisions;

	private TargetsHosts $hosts;

	public function __construct( private Database $database ) {
		$this->library   = new Library( $database );
		$this->revisions = new Revisions( $database );
		$this->hosts     = new TargetsHosts( $database );
	}

	public function page( LibraryQuery $query, LibraryFilters $filters ): LibraryPage {
		$tests = $this->tests( $filters );
		$ids   = null;

		if ( array() === $tests ) {
			$counts = $this->library->counts( $query );
		} else {
			$found  = $this->library->matches(
				$query,
				array_values( array_filter( array_column( $tests, 0 ) ) ),
				static fn( DocumentOutline $outline ): bool => array() === array_filter( $tests, static fn( array $test ): bool => ! $test[1]( $outline ) )
			);
			$counts = array_count_values( array_column( $found, 'value' ) );
			$ids    = array_keys( $found );
		}

		$counts     = array_replace( array_fill_keys( array_column( DefinitionStatus::cases(), 'value' ), 0 ), $counts );
		$total      = null === $query->status ? array_sum( $counts ) - $counts[ DefinitionStatus::Trashed->value ] : $counts[ $query->status->value ];
		$states     = DefinitionState::of( $this->revisions, ...$this->library->page( $query, $ids ) );
		$outlines   = array_map( static fn( DefinitionState $state ): ?DocumentOutline => DocumentOutline::of( $state->stored->draft ), $states );
		$scopes     = array();
		$items      = array();
		$product_id = array();
		$term_ids   = array();

		foreach ( $outlines as $index => $outline ) {
			if ( null !== $outline?->scope ) {
				$scopes[ "s$index" ] = $outline->scope;
			}
		}

		$reached = $this->hosts->counts( $scopes, self::MAX_COUNT );

		foreach ( $states as $index => $state ) {
			$targets  = $outlines[ $index ]->include ?? array();
			$products = $reached[ "s$index" ] ?? 0;
			$items[]  = new LibraryItem( $state, $outlines[ $index ], $targets, count( $outlines[ $index ]->exclude ?? array() ), min( $products, self::MAX_COUNT ), $products > self::MAX_COUNT );

			foreach ( $targets as $target ) {
				array_push( $product_id, $target->productId ?? null, $target->variationId ?? null );
				array_push( $term_ids, $target->category ?? null, $target->tag ?? null );
			}
		}

		return new LibraryPage(
			$items,
			$total,
			$counts,
			$this->product_names( $product_id ),
			$this->term_names( $term_ids )
		);
	}

	/**
	 * @param list<mixed> $ids Of products and variations, as documents have them.
	 * @return array<int, string> By ID; missing for one that is gone.
	 */
	public function product_names( array $ids ): array {
		return $this->names( 'SELECT ID AS id, post_title AS name FROM %i WHERE ID', 'posts', $ids );
	}

	/**
	 * @param list<mixed> $ids Of categories and tags.
	 * @return array<int, string>
	 */
	public function term_names( array $ids ): array {
		return $this->names( 'SELECT term_id AS id, name FROM %i WHERE term_id', 'terms', $ids );
	}

	/**
	 * What a document has to pass. Every test comes with texts of which such a document contains at least one.
	 *
	 * @return list<array{list<string>, Closure(DocumentOutline): bool}>
	 */
	private function tests( LibraryFilters $filters ): array {
		$tests = array();

		if ( null !== $filters->product ) {
			$tests[] = $this->reaches( $filters->product, null );
		}

		if ( null !== $filters->variation ) {
			$tests[] = $this->reaches( (int) wp_get_post_parent_id( $filters->variation ), $filters->variation );
		}

		foreach ( array(
			'category' => $filters->category,
			'tag'      => $filters->tag,
		) as $property => $term ) {
			if ( null !== $term ) {
				$tests[] = array( array( (string) $term ), static fn( DocumentOutline $outline ): bool => in_array( $term, array_map( static fn( object $target ): mixed => $target->{$property} ?? null, array( ...$outline->include, ...$outline->exclude ) ), true ) );
			}
		}

		if ( null !== $filters->sku ) {
			$tests[] = $this->has_sku( $filters->sku );
		}

		if ( null !== $filters->field ) {
			$tests[] = self::has_field( $filters->field );
		}

		if ( null !== $filters->component ) {
			$tests[] = self::offers( $filters->component );
		}

		return $tests;
	}

	/**
	 * @return array{list<string>, Closure(DocumentOutline): bool}
	 */
	private function reaches( int $product_id, ?int $variation_id ): array {
		$hosts = $this->hosts->family( $product_id, $variation_id );

		return array(
			array( (string) $product_id, ...self::WIDE ),
			static function ( DocumentOutline $outline ) use ( $hosts ): bool {
				foreach ( $hosts as $host ) {
					if ( null !== $outline->scope?->width( $host ) ) {
						return true;
					}
				}

				return false;
			},
		);
	}

	/**
	 * @return array{list<string>, Closure(DocumentOutline): bool}
	 */
	private static function offers( int $id ): array {
		$parent = 'product_variation' === get_post_type( $id ) ? (int) wp_get_post_parent_id( $id ) : null;

		return array(
			array_map( strval( ... ), array( $id, ...array_filter( array( $parent ) ) ) ),
			static fn( DocumentOutline $outline ): bool => array() !== self::places( $outline, $id, $parent ),
		);
	}

	/**
	 * Where a document offers or adds a product or variation. A product that is named without a variation stands for all.
	 *
	 * @param int|null $parent Of a variation.
	 * @return list<OutlinePlace>
	 */
	public static function places( DocumentOutline $outline, int $id, ?int $parent ): array {
		return array_values(
			array_filter(
				$outline->places,
				static fn( OutlinePlace $place ): bool => $id === $place->product_id || $id === $place->variation_id || ( $parent === $place->product_id && null === $place->variation_id )
			)
		);
	}

	/**
	 * @return array{list<string>, Closure(DocumentOutline): bool}
	 */
	private function has_sku( string $sku ): array {
		$rows  = '' === $sku ? array() : $this->database->rows( 'SELECT product_id AS id FROM %i WHERE sku = %s ORDER BY product_id LIMIT 10', Database::store_table( 'wc_product_meta_lookup' ), $sku );
		$tests = array();

		foreach ( array_map( intval( ... ), array_column( $rows, 'id' ) ) as $id ) {
			$is_variation = 'product_variation' === get_post_type( $id );

			array_push( $tests, self::offers( $id ), $is_variation ? $this->reaches( (int) wp_get_post_parent_id( $id ), $id ) : $this->reaches( $id, null ) );
		}

		return array(
			// Without a product there is nothing to find, and no document contains this.
			array() === $tests ? array( '"no product"' ) : array_values( array_unique( array_merge( ...array_column( $tests, 0 ) ) ) ),
			static fn( DocumentOutline $outline ): bool => array() !== array_filter( $tests, static fn( array $test ): bool => $test[1]( $outline ) ),
		);
	}

	/**
	 * JSON can write a letter beyond ASCII and some signs in several ways, so the hint is the longest part without any.
	 *
	 * @return array{list<string>, Closure(DocumentOutline): bool}
	 */
	private static function has_field( string $text ): array {
		preg_match_all( '/[A-Za-z0-9 ]+/', $text, $found );
		$parts = $found[0];
		usort( $parts, static fn( string $a, string $b ): int => strlen( $b ) <=> strlen( $a ) );

		return array(
			array_slice( $parts, 0, 1 ),
			static fn( DocumentOutline $outline ): bool => array() !== array_filter( $outline->names, static fn( string $name ): bool => false !== mb_stripos( $name, $text ) ),
		);
	}

	/**
	 * @param literal-string $select Up to the column of the ID.
	 * @param list<mixed>    $ids
	 * @return array<int, string>
	 */
	private function names( string $select, string $table, array $ids ): array {
		$ids = array_values( array_unique( array_filter( $ids, is_int( ... ) ) ) );

		if ( array() === $ids ) {
			return array();
		}

		$rows = $this->database->rows( $select . ' IN (%d' . str_repeat( ', %d', count( $ids ) - 1 ) . ')', Database::store_table( $table ), ...$ids );

		return array_map( static fn( ?string $name ): string => html_entity_decode( (string) $name, ENT_QUOTES, 'UTF-8' ), array_column( $rows, 'name', 'id' ) );
	}
}
