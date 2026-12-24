<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Catalog;

use Casoware\CustomChoices\Engine\Catalog\HostProfile;
use Casoware\CustomChoices\Engine\Definition\Scope;
use Casoware\CustomChoices\Engine\Definition\Target;
use Casoware\CustomChoices\Storage\Database;

/**
 * The products of the store as targets see them. It reads the database and no cache, with the same number of
 * statements for one product as for a hundred.
 */
final readonly class TargetsHosts {
	private const CATEGORY = 'product_cat';
	private const TAG      = 'product_tag';
	private const TYPE     = 'product_type';

	/** What WooCommerce assumes for a product without a type. */
	private const DEFAULT_TYPE = 'simple';

	public function __construct( private Database $database ) {}

	/**
	 * @param list<int> $product_ids No variations.
	 * @return array<int, HostProfile> By product, also for one that does not exist.
	 */
	public function profiles( array $product_ids ): array {
		if ( array() === $product_ids ) {
			return array();
		}

		$terms = array();
		$types = array();
		$rows  = $this->database->rows(
			'SELECT r.object_id AS product, x.taxonomy, x.term_id AS term, t.slug FROM %i r JOIN %i x ON x.term_taxonomy_id = r.term_taxonomy_id JOIN %i t ON t.term_id = x.term_id
			WHERE x.taxonomy IN (%s, %s, %s) AND r.object_id ' . self::one_of( $product_ids ) . ' ORDER BY t.name, t.term_id',
			Database::store_table( 'term_relationships' ),
			Database::store_table( 'term_taxonomy' ),
			Database::store_table( 'terms' ),
			self::CATEGORY,
			self::TAG,
			self::TYPE,
			...$product_ids
		);

		foreach ( $rows as $row ) {
			$id = (int) $row['product'];

			if ( self::TYPE === $row['taxonomy'] ) {
				$types[ $id ] ??= (string) $row['slug'];
			} else {
				$terms[ $id ][ $row['taxonomy'] ][] = (int) $row['term'];
			}
		}

		$has_categories = array() !== array_filter( $terms, static fn( array $of_product ): bool => isset( $of_product[ self::CATEGORY ] ) );
		$parents        = $has_categories ? $this->category_parents() : array();
		$profiles       = array();

		foreach ( $product_ids as $id ) {
			$profiles[ $id ] = new HostProfile( $id, null, $types[ $id ] ?? self::DEFAULT_TYPE, self::with_parents( $terms[ $id ][ self::CATEGORY ] ?? array(), $parents ), $terms[ $id ][ self::TAG ] ?? array() );
		}

		return $profiles;
	}

	/**
	 * What a target can name of one product: the variation, or the product itself and all its enabled variations.
	 *
	 * @return non-empty-list<HostProfile>
	 */
	public function family( int $product_id, ?int $variation_id ): array {
		$profile    = $this->profiles( array( $product_id ) )[ $product_id ];
		$variations = null === $variation_id ? array( null, ...$this->variations( array( $product_id ) )[ $product_id ] ?? array() ) : array( $variation_id );

		return array_map( $profile->with_variation( ... ), $variations );
	}

	/**
	 * The enabled variations of some products.
	 *
	 * @param list<int> $product_ids
	 * @return array<int, list<int>> By product, in the order of the shop.
	 */
	public function variations( array $product_ids ): array {
		$found = array();

		if ( array() === $product_ids ) {
			return $found;
		}

		$rows = $this->database->rows(
			"SELECT ID AS id, post_parent AS product FROM %i WHERE post_type = 'product_variation' AND post_status = 'publish' AND post_parent " . self::one_of( $product_ids ) . ' ORDER BY menu_order, ID',
			Database::store_table( 'posts' ),
			...$product_ids
		);

		foreach ( $rows as $row ) {
			$found[ (int) $row['product'] ][] = (int) $row['id'];
		}

		return $found;
	}

	/**
	 * Products that targets can name: the published ones, and those that a target names by its ID, published or not.
	 *
	 * The list can contain products that no target names, for example when a target also asks for a type, and never
	 * misses one. Resolver decides.
	 *
	 * @param list<Target> $targets
	 * @param int          $after   Last product of the page before.
	 * @param int|null     $until   Last product to look at, null for no limit.
	 * @return list<int> By ID. A page that is not full is the last one.
	 */
	public function page( array $targets, int $after, int $limit, ?int $until = null ): array {
		list( $sql, $values ) = $this->named_by( $targets );

		$rows = $this->database->rows( "SELECT p.ID AS id FROM %i p WHERE p.ID > %d AND p.ID <= %d AND $sql ORDER BY p.ID LIMIT %d", Database::store_table( 'posts' ), $after, $until ?? PHP_INT_MAX, ...$values, ...array( $limit ) );

		return array_map( intval( ... ), array_column( $rows, 'id' ) );
	}

	/**
	 * How many products page() has up to one of them, and in all.
	 *
	 * @param list<Target> $targets
	 * @param int|null     $until   Null for all of them.
	 * @return array{int, int}
	 */
	public function progress( array $targets, ?int $until ): array {
		list( $sql, $values ) = $this->named_by( $targets );

		$row = $this->database->rows( "SELECT COALESCE( SUM( p.ID <= %d ), 0 ) AS done, COUNT(*) AS total FROM %i p WHERE $sql", $until ?? PHP_INT_MAX, Database::store_table( 'posts' ), ...$values )[0];

		return array( (int) $row['done'], (int) $row['total'] );
	}

	/**
	 * A condition for the product `p`: that page() has it.
	 *
	 * @param list<Target> $targets
	 * @return array{literal-string, list<int|string>}
	 */
	private function named_by( array $targets ): array {
		$others     = array_filter( $targets, static fn( Target $target ): bool => null === $target->product_id && null === $target->variation_id );
		$categories = array_filter( array_column( $others, 'category' ) );
		$is_wide    = array() !== array_filter( $others, static fn( Target $target ): bool => null === $target->category && null === $target->tag );

		// No object has the ID 0, so a list is never empty.
		$ids        = array( 0, ...array_filter( array_column( $targets, 'product_id' ) ) );
		$variations = array( 0, ...array_filter( array_column( $targets, 'variation_id' ) ) );
		$terms      = array( 0, ...array_filter( array_column( $others, 'tag' ) ), ...( array() === $categories ? array() : self::with_children( $categories, $this->category_parents() ) ) );

		$sql = "p.post_type = 'product' AND (
				( p.post_status = 'publish' AND ( %d = 1 OR p.ID IN ( SELECT r.object_id FROM %i r JOIN %i x ON x.term_taxonomy_id = r.term_taxonomy_id
				WHERE x.taxonomy IN (%s, %s) AND x.term_id " . self::one_of( $terms ) . ' ) ) )
				OR p.ID ' . self::one_of( $ids ) . ' OR p.ID IN ( SELECT v.post_parent FROM %i v WHERE v.ID ' . self::one_of( $variations ) . ' )
			)';

		return array(
			$sql,
			array(
				$is_wide ? 1 : 0,
				Database::store_table( 'term_relationships' ),
				Database::store_table( 'term_taxonomy' ),
				self::CATEGORY,
				self::TAG,
				...$terms,
				...$ids,
				Database::store_table( 'posts' ),
				...$variations,
			),
		);
	}

	/**
	 * How many published products each scope reaches, as if there were no other definition. A product counts once, also
	 * when only some of its variations are meant.
	 *
	 * @param array<string, Scope> $scopes
	 * @param int                  $max    Count no further than this for one scope.
	 * @return array<string, int> By the same key; one more than the maximum when there are more.
	 */
	public function counts( array $scopes, int $max ): array {
		$scopes = array_filter( $scopes, static fn( Scope $scope ): bool => array() !== $scope->include );

		if ( array() === $scopes ) {
			return array();
		}

		$targets = array_merge( ...array_map( static fn( Scope $scope ): array => array( ...$scope->include, ...$scope->exclude ), array_values( $scopes ) ) );
		$parents = array() === array_filter( array_column( $targets, 'category' ) ) ? array() : $this->category_parents();
		$queries = array();
		$values  = array();

		foreach ( array_values( $scopes ) as $index => $scope ) {
			// An excluded variation does not take its product away.
			$excluded  = array_values( array_filter( $scope->exclude, static fn( Target $target ): bool => null === $target->variation_id ) );
			$included  = self::any_of( $scope->include, $parents );
			$left_out  = self::any_of( $excluded, $parents );
			$queries[] = "( SELECT %d AS scope, COUNT(*) AS products FROM ( SELECT p.ID FROM %i p WHERE p.post_type = 'product' AND p.post_status = 'publish' AND {$included[0]} AND NOT {$left_out[0]} LIMIT %d ) AS found_$index )";

			array_push( $values, $index, Database::store_table( 'posts' ), ...$included[1], ...$left_out[1], ...array( $max + 1 ) );
		}

		$rows = $this->database->rows( implode( ' UNION ALL ', $queries ), ...$values );
		$keys = array_keys( $scopes );

		return array_column( array_map( static fn( array $row ): array => array( $keys[ (int) $row['scope'] ], (int) $row['products'] ), $rows ), 1, 0 );
	}

	/**
	 * A condition for the product `p`.
	 *
	 * @param list<Target>    $targets
	 * @param array<int, int> $parents Of categories.
	 * @return array{literal-string, list<int|string>}
	 */
	private static function any_of( array $targets, array $parents ): array {
		$sql    = '( 0 = 1';
		$values = array();

		foreach ( $targets as $target ) {
			$sql .= ' OR ( 1 = 1';

			if ( null !== $target->product_id ) {
				$sql     .= ' AND p.ID = %d';
				$values[] = $target->product_id;
			}

			if ( null !== $target->variation_id ) {
				$sql .= " AND p.ID IN ( SELECT v.post_parent FROM %i v WHERE v.ID = %d AND v.post_status = 'publish' )";
				array_push( $values, Database::store_table( 'posts' ), $target->variation_id );
			}

			foreach ( array(
				self::CATEGORY => null === $target->category ? null : self::with_children( array( $target->category ), $parents ),
				self::TAG      => null === $target->tag ? null : array( $target->tag ),
			) as $taxonomy => $terms ) {
				if ( null !== $terms && array() !== $terms ) {
					$sql .= ' AND p.ID IN ( SELECT r.object_id FROM %i r JOIN %i x ON x.term_taxonomy_id = r.term_taxonomy_id WHERE x.taxonomy = %s AND x.term_id ' . self::one_of( $terms ) . ' )';
					array_push( $values, Database::store_table( 'term_relationships' ), Database::store_table( 'term_taxonomy' ), $taxonomy, ...$terms );
				}
			}

			if ( null !== $target->product_type ) {
				$has_type = 'SELECT r.object_id FROM %i r JOIN %i x ON x.term_taxonomy_id = r.term_taxonomy_id JOIN %i t ON t.term_id = x.term_id WHERE x.taxonomy = %s';
				$tables   = array( Database::store_table( 'term_relationships' ), Database::store_table( 'term_taxonomy' ), Database::store_table( 'terms' ), self::TYPE );
				$sql     .= " AND ( p.ID IN ( $has_type AND t.slug = %s )";
				array_push( $values, ...$tables, ...array( $target->product_type ) );

				if ( self::DEFAULT_TYPE === $target->product_type ) {
					$sql .= " OR p.ID NOT IN ( $has_type )";
					array_push( $values, ...$tables );
				}

				$sql .= ' )';
			}

			$sql .= ' )';
		}

		return array( $sql . ' )', $values );
	}

	/**
	 * @param non-empty-array<int> $ids
	 * @return literal-string
	 */
	private static function one_of( array $ids ): string {
		return 'IN (%d' . str_repeat( ', %d', count( $ids ) - 1 ) . ')';
	}

	/**
	 * Products and variations that targets name and that do not exist.
	 *
	 * @param list<Target> $targets
	 * @return list<int>
	 */
	public function missing( array $targets ): array {
		$ids = array_values( array_unique( array_filter( array( ...array_column( $targets, 'product_id' ), ...array_column( $targets, 'variation_id' ) ) ) ) );

		if ( array() === $ids ) {
			return array();
		}

		$found = $this->database->rows( "SELECT ID AS id FROM %i WHERE post_type IN ('product', 'product_variation') AND ID " . self::one_of( $ids ), Database::store_table( 'posts' ), ...$ids );

		return array_values( array_diff( $ids, array_map( intval( ... ), array_column( $found, 'id' ) ) ) );
	}

	/**
	 * The category above each category that has one.
	 *
	 * @return array<int, int>
	 */
	private function category_parents(): array {
		$rows = $this->database->rows( 'SELECT term_id AS term, parent FROM %i WHERE taxonomy = %s AND parent > 0', Database::store_table( 'term_taxonomy' ), self::CATEGORY );

		return array_map( intval( ... ), array_column( $rows, 'parent', 'term' ) );
	}

	/**
	 * @param list<int>       $categories
	 * @param array<int, int> $parents
	 * @return list<int>
	 */
	private static function with_parents( array $categories, array $parents ): array {
		$found = array();

		foreach ( $categories as $category ) {
			// A damaged tree can contain a circle.
			for ( $next = $category; null !== $next && ! isset( $found[ $next ] ); $next = $parents[ $next ] ?? null ) {
				$found[ $next ] = true;
			}
		}

		return array_keys( $found );
	}

	/**
	 * @param array<int, int> $categories
	 * @param array<int, int> $parents
	 * @return list<int>
	 */
	private static function with_children( array $categories, array $parents ): array {
		$children = array_filter( array_keys( $parents ), static fn( int $category ): bool => array() !== array_intersect( self::with_parents( array( $category ), $parents ), $categories ) );

		return array_values( array_unique( array( ...$categories, ...$children ) ) );
	}
}
