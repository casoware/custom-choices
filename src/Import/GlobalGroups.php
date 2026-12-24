<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Import;

use Casoware\CustomChoices\Storage\Database;

/**
 * Groups of options that another plugin keeps for many products at once. They are counted and never imported: a product
 * for which one applies has a second owner of its price.
 */
final readonly class GlobalGroups {
	public const POST_TYPE = 'global_product_addon';

	private const CATEGORY = 'product_cat';

	/**
	 * @param array<int, list<int>|null> $groups Categories by the ID of the group; null for all products.
	 */
	private function __construct( private array $groups ) {}

	public static function read( Database $database ): self {
		$rows   = $database->rows(
			"SELECT p.ID AS id, m.meta_value AS every FROM %i p LEFT JOIN %i m ON m.post_id = p.ID AND m.meta_key = '_all_products'
			WHERE p.post_type = %s AND p.post_status NOT IN ( 'trash', 'auto-draft', 'draft', 'pending' ) ORDER BY p.ID",
			Database::store_table( 'posts' ),
			Database::store_table( 'postmeta' ),
			self::POST_TYPE
		);
		$groups = array();

		foreach ( $rows as $row ) {
			$categories = self::categories( $database, (int) $row['id'] );
			// Without a word about all products and without a category nobody can say where the group applies.
			$groups[ (int) $row['id'] ] = '1' === $row['every'] || ( null === $row['every'] && array() === $categories ) ? null : $categories;
		}

		return new self( $groups );
	}

	public function count(): int {
		return count( $this->groups );
	}

	/**
	 * Groups that a product gets, unless it says itself that it wants none.
	 *
	 * @return list<int>
	 */
	public function applying_to( int $product_id, bool $excludes_global ): array {
		if ( array() === $this->groups || $excludes_global ) {
			return array();
		}

		$own = wc_get_product_term_ids( $product_id, self::CATEGORY );
		$own = array_merge( $own, ...array_map( static fn( int $id ): array => get_ancestors( $id, self::CATEGORY, 'taxonomy' ), $own ) );

		return array_keys( array_filter( $this->groups, static fn( ?array $categories ): bool => null === $categories || array() !== array_intersect( $categories, $own ) ) );
	}

	/**
	 * @return list<int>
	 */
	private static function categories( Database $database, int $group_id ): array {
		return array_map(
			intval( ... ),
			array_column(
				$database->rows(
					'SELECT t.term_id AS id FROM %i r JOIN %i t ON t.term_taxonomy_id = r.term_taxonomy_id WHERE r.object_id = %d AND t.taxonomy = %s ORDER BY t.term_id',
					Database::store_table( 'term_relationships' ),
					Database::store_table( 'term_taxonomy' ),
					$group_id,
					self::CATEGORY
				),
				'id'
			)
		);
	}
}
