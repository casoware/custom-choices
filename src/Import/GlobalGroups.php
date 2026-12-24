<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Import;

use Casoware\CustomChoices\Catalog\TargetsHosts;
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
	private function __construct( private TargetsHosts $hosts, private array $groups ) {}

	/** Two statements, however many groups there are. */
	public static function read( Database $database ): self {
		$rows = $database->rows(
			"SELECT p.ID AS id, m.meta_value AS every FROM %i p LEFT JOIN %i m ON m.post_id = p.ID AND m.meta_key = '_all_products'
			WHERE p.post_type = %s AND p.post_status NOT IN ( 'trash', 'auto-draft', 'draft', 'pending' ) ORDER BY p.ID",
			Database::store_table( 'posts' ),
			Database::store_table( 'postmeta' ),
			self::POST_TYPE
		);

		$categories = array() === $rows ? array() : self::categories( $database );
		$groups     = array();

		foreach ( $rows as $row ) {
			$own = $categories[ (int) $row['id'] ] ?? array();
			// Without a word about all products and without a category nobody can say where the group applies.
			$groups[ (int) $row['id'] ] = '1' === $row['every'] || ( null === $row['every'] && array() === $own ) ? null : $own;
		}

		return new self( new TargetsHosts( $database ), $groups );
	}

	public function count(): int {
		return count( $this->groups );
	}

	/**
	 * Groups that products get, also through a category above their own, unless a product says itself that it wants none.
	 *
	 * @param array<int, bool> $opt_outs Whether it wants none, by product.
	 * @return array<int, list<int>> IDs of the groups, by the same products.
	 */
	public function applying_to( array $opt_outs ): array {
		$ids      = array() === $this->groups ? array() : array_keys( $opt_outs, false, true );
		$profiles = array() === array_filter( $this->groups, is_array( ... ) ) ? array() : $this->hosts->profiles( $ids );
		$found    = array_fill_keys( array_keys( $opt_outs ), array() );

		foreach ( $ids as $id ) {
			$found[ $id ] = array_keys( array_filter( $this->groups, static fn( ?array $categories ): bool => null === $categories || array() !== array_intersect( $categories, $profiles[ $id ]->categories ?? array() ) ) );
		}

		return $found;
	}

	/**
	 * @return array<int, list<int>> By group.
	 */
	private static function categories( Database $database ): array {
		$found = array();

		foreach ( $database->rows(
			'SELECT r.object_id AS id, t.term_id AS term FROM %i p JOIN %i r ON r.object_id = p.ID JOIN %i t ON t.term_taxonomy_id = r.term_taxonomy_id WHERE p.post_type = %s AND t.taxonomy = %s ORDER BY t.term_id',
			Database::store_table( 'posts' ),
			Database::store_table( 'term_relationships' ),
			Database::store_table( 'term_taxonomy' ),
			self::POST_TYPE,
			self::CATEGORY
		) as $row ) {
			$found[ (int) $row['id'] ][] = (int) $row['term'];
		}

		return $found;
	}
}
