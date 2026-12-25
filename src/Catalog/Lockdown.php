<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Catalog;

use Casoware\CustomChoices\Engine\Catalog\SalesMode;
use Casoware\CustomChoices\Storage\Database;
use WC_Product_Variable;
use WP_Post;

/**
 * Takes the products off sale that are not sold on their own, before the plugin that enforces this is switched off, and
 * gives them back their status later.
 *
 * WooCommerce sells what is published. A product becomes a draft, a variation is disabled. The status it had is kept in
 * its metadata first, so that an interruption loses nothing, and stays there when the plugin is deleted.
 */
final readonly class Lockdown {
	/** Product metadata with the status before the lockdown. */
	public const META = '_cwchoice_lockdown';

	/** Products that the report names. */
	public const NAMED = 50;

	/** Products of one part. */
	private const BATCH = 100;

	/** What is for sale now, or will be on its day, and says itself that it is not sold on its own. Compares bytes, as PHP does. */
	private const OPEN = "FROM %i p WHERE p.post_type IN ( 'product', 'product_variation' ) AND p.post_status IN ( 'publish', 'future' )
		AND p.ID IN ( SELECT m.post_id FROM %i m WHERE m.meta_key = %s AND CAST( m.meta_value AS BINARY ) NOT IN ( '', %s, %s ) )";

	public function __construct( private Database $database ) {}

	public function register(): void {
		add_filter( 'woocommerce_duplicate_product_exclude_meta', static fn( mixed $keys ): array => array( ...(array) $keys, self::META ) );
	}

	/** Whether the user may take products of everybody off sale and put them back. */
	public static function is_allowed(): bool {
		// phpcs:ignore WordPress.WP.Capabilities.Unknown -- Of WooCommerce and of this plugin.
		return current_user_can( 'cwchoice_manage' ) && current_user_can( 'edit_others_products' ) && current_user_can( 'edit_published_products' ) && current_user_can( 'publish_products' );
	}

	public function report(): LockdownReport {
		$products = array();

		foreach ( $this->open( self::NAMED ) as $row ) {
			$product    = wc_get_product( (int) $row['id'] );
			$products[] = new OpenProduct( (int) $row['id'], $product ? wp_strip_all_tags( $product->get_name() ) : '', $product ? $product->get_sku() : '', (string) get_post_meta( (int) $row['id'], SalesModes::META, true ), (string) $row['status'] );
		}

		return new LockdownReport( $this->count_open(), $this->count_locked(), $products );
	}

	/** How many products and variations could be bought on their own without this plugin. */
	public function count_open(): int {
		return (int) $this->database->value( 'SELECT COUNT(*) ' . self::OPEN, ...self::values() );
	}

	public function count_locked(): int {
		return (int) $this->database->value( 'SELECT COUNT(*) FROM %i m JOIN %i p ON p.ID = m.post_id WHERE m.meta_key = %s', Database::store_table( 'postmeta' ), Database::store_table( 'posts' ), self::META );
	}

	/** Take a part of the open products off sale. */
	public function lock(): LockdownStep {
		$changed = array();

		foreach ( $this->open( self::BATCH ) as $row ) {
			$id = (int) $row['id'];
			update_post_meta( $id, self::META, (string) $row['status'] );

			if ( $this->change( $id, (string) $row['status'], self::closed_status( (string) $row['type'] ) ) ) {
				$changed[] = $id;
			} else {
				// Somebody was faster, and that status is not one to go back from.
				delete_post_meta( $id, self::META );
			}
		}

		self::settle( $changed );

		return new LockdownStep( count( $changed ), $this->count_open() );
	}

	/** Give a part of the locked products back what they had. */
	public function restore(): LockdownStep {
		$changed = array();
		$kept    = array();
		$rows    = $this->database->rows(
			'SELECT p.ID AS id, p.post_type AS type, p.post_status AS status, m.meta_value AS earlier FROM %i m JOIN %i p ON p.ID = m.post_id WHERE m.meta_key = %s ORDER BY p.ID LIMIT %d',
			Database::store_table( 'postmeta' ),
			Database::store_table( 'posts' ),
			self::META,
			self::BATCH
		);

		foreach ( $rows as $row ) {
			$id = (int) $row['id'];

			// Whoever gave it another status since the lockdown meant that.
			if ( self::closed_status( (string) $row['type'] ) === $row['status'] && $this->change( $id, (string) $row['status'], (string) $row['earlier'] ) ) {
				$changed[] = $id;
			} elseif ( $row['status'] !== $row['earlier'] ) {
				$kept[] = $id;
			}

			delete_post_meta( $id, self::META );
		}

		self::settle( $changed );

		return new LockdownStep( count( $changed ), $this->count_locked(), $kept );
	}

	/**
	 * @return list<array<string, string|null>>
	 */
	private function open( int $limit ): array {
		return $this->database->rows( 'SELECT p.ID AS id, p.post_type AS type, p.post_status AS status ' . self::OPEN . ' ORDER BY p.ID LIMIT %d', ...array( ...self::values(), $limit ) );
	}

	/**
	 * @return list<string> For the placeholders of OPEN.
	 */
	private static function values(): array {
		return array( Database::store_table( 'posts' ), Database::store_table( 'postmeta' ), SalesModes::META, ...array_column( SalesMode::STANDALONE, 'value' ) );
	}

	private static function closed_status( string $type ): string {
		return 'product_variation' === $type ? 'private' : 'draft';
	}

	/**
	 * Only the status. wp_update_post() would also filter the texts of the product and change its dates.
	 */
	private function change( int $id, string $from, string $to ): bool {
		if ( 0 === $this->database->run( 'UPDATE %i SET post_status = %s WHERE ID = %d AND post_status = %s', Database::store_table( 'posts' ), $to, $id, $from ) ) {
			return false;
		}

		clean_post_cache( $id );
		$post = get_post( $id );

		if ( $post instanceof WP_Post ) {
			wp_transition_post_status( $to, $from, $post );
		}

		return true;
	}

	/**
	 * Prices and stock of a variable product come from the variations that are for sale.
	 *
	 * @param list<int> $ids
	 */
	private static function settle( array $ids ): void {
		$parents = array_filter( array_map( static fn( int $id ): int => (int) wp_get_post_parent_id( $id ), $ids ) );

		foreach ( array_unique( array( ...$ids, ...$parents ) ) as $id ) {
			wc_delete_product_transients( $id );
		}

		foreach ( array_unique( $parents ) as $id ) {
			WC_Product_Variable::sync( $id );
		}
	}
}
