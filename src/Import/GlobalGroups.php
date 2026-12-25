<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Import;

use Casoware\CustomChoices\Storage\Database;

/**
 * Groups of options that another plugin keeps for many products at once. They are counted and never imported: a product
 * for which one applies has a second owner of its price.
 *
 * Only what the other plugin itself applies counts, because everything else would close a product for nothing: a
 * published group that is for all products, or that shares a category with the product. A category above the one of the
 * product is another category there.
 */
final readonly class GlobalGroups {
	public const POST_TYPE = 'global_product_addon';

	private const CATEGORY = 'product_cat';

	/**
	 * @param array<int, list<int>|null> $groups Categories by the ID of the group; null for all products.
	 */
	private function __construct( private Database $database, private array $groups ) {}

	/** Two statements, however many groups there are. A group for nobody is left out. */
	public static function read( Database $database ): self {
		$rows = $database->rows(
			"SELECT p.ID AS id, EXISTS ( SELECT 1 FROM %i m WHERE m.post_id = p.ID AND m.meta_key = '_all_products' AND m.meta_value = '1' ) AS is_for_all
			FROM %i p WHERE p.post_type = %s AND p.post_status = 'publish' ORDER BY p.ID",
			Database::store_table( 'postmeta' ),
			Database::store_table( 'posts' ),
			self::POST_TYPE
		);

		$ids        = array_map( static fn( array $row ): int => (int) $row['id'], $rows );
		$categories = self::categories( $database, $ids );
		$groups     = array();

		foreach ( $rows as $row ) {
			$id = (int) $row['id'];

			if ( '1' === $row['is_for_all'] ) {
				$groups[ $id ] = null;
			} elseif ( isset( $categories[ $id ] ) ) {
				$groups[ $id ] = $categories[ $id ];
			}
		}

		return new self( $database, $groups );
	}

	public function count(): int {
		return count( $this->groups );
	}

	/**
	 * Groups that products get, unless a product says itself that it wants none.
	 *
	 * @param array<int, bool> $opt_outs Whether it wants none, by product.
	 * @return array<int, list<int>> IDs of the groups, by the same products.
	 */
	public function applying_to( array $opt_outs ): array {
		$ids   = array() === $this->groups ? array() : array_keys( $opt_outs, false, true );
		$own   = array() === array_filter( $this->groups, is_array( ... ) ) ? array() : self::categories( $this->database, $ids );
		$found = array_fill_keys( array_keys( $opt_outs ), array() );

		foreach ( $ids as $id ) {
			$found[ $id ] = array_keys( array_filter( $this->groups, static fn( ?array $categories ): bool => null === $categories || array() !== array_intersect( $categories, $own[ $id ] ?? array() ) ) );
		}

		return $found;
	}

	/**
	 * The categories that somebody has chosen for some groups or products, without those above them.
	 *
	 * @param list<int> $ids
	 * @return array<int, list<int>> By the same IDs; missing for one without any.
	 */
	private static function categories( Database $database, array $ids ): array {
		$found = array();

		foreach ( array() === $ids ? array() : $database->rows(
			'SELECT r.object_id AS id, t.term_id AS term FROM %i r JOIN %i t ON t.term_taxonomy_id = r.term_taxonomy_id WHERE t.taxonomy = %s AND r.object_id IN (%d' . str_repeat( ', %d', count( $ids ) - 1 ) . ') ORDER BY t.term_id',
			Database::store_table( 'term_relationships' ),
			Database::store_table( 'term_taxonomy' ),
			self::CATEGORY,
			...$ids
		) as $row ) {
			$found[ (int) $row['id'] ][] = (int) $row['term'];
		}

		return $found;
	}
}
