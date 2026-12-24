<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Import;

use Casoware\CustomChoices\Engine\IssueCode;
use Casoware\CustomChoices\Storage\Database;

/**
 * Reads the dropdowns of products from the database itself. get_post_meta() would have WordPress turn the text into
 * values, objects included, and could answer from a cache.
 */
final readonly class StoreReader {
	/** Metadata of a product with its dropdowns. */
	public const GROUPS = '_product_addons';

	/** `1` keeps the groups for many products away from this one. */
	public const OPT_OUT = '_product_addons_exclude_global';

	/** How an empty list is stored: nothing to import and nothing that charges. */
	private const EMPTY = array( '', 'a:0:{}', '[]' );

	public function __construct( private Database $database ) {}

	/**
	 * Products that have dropdowns, ascending, those in the trash left out.
	 *
	 * @return list<int>
	 */
	public function ids(): array {
		return array_map(
			intval( ... ),
			array_column(
				$this->database->rows(
					"SELECT DISTINCT m.post_id AS id FROM %i m JOIN %i p ON p.ID = m.post_id
					WHERE m.meta_key = %s AND m.meta_value NOT IN ( '', 'a:0:{}', '[]' ) AND p.post_type IN ( 'product', 'product_variation' ) AND p.post_status NOT IN ( 'trash', 'auto-draft' )
					ORDER BY m.post_id",
					Database::store_table( 'postmeta' ),
					Database::store_table( 'posts' ),
					self::GROUPS
				),
				'id'
			)
		);
	}

	/**
	 * @param list<int> $ids
	 * @return array<int, SourceHost> By ID, ascending. A product without dropdowns is missing.
	 */
	public function hosts( array $ids ): array {
		$hosts = array();

		foreach ( $this->rows( $ids, self::GROUPS, self::OPT_OUT ) as $id => $rows ) {
			$texts = array_column( self::filled( $rows[ self::GROUPS ] ?? array() ), 'text' );

			if ( array() === $texts ) {
				continue;
			}

			$host = GroupReader::host( $id, $texts[0], self::is_opt_out( $rows[ self::OPT_OUT ] ?? array() ) );

			// Nobody can say which of several values another plugin would use.
			$hosts[ $id ] = 1 === count( $rows[ self::GROUPS ] ) ? $host : new SourceHost( $id, '', $host->format, $host->digest, $host->content_digest, $host->excludes_global, null, array(), array( new Problem( IssueCode::MalformedSource, (string) $id, 'several_values', self::GROUPS ) ) );
		}

		return $hosts;
	}

	/**
	 * Rows with dropdowns, without those that hold an empty list.
	 *
	 * @param list<array{id: int, text: string}> $rows Of StoreReader::GROUPS.
	 * @return list<array{id: int, text: string}>
	 */
	public static function filled( array $rows ): array {
		return array_values( array_filter( $rows, static fn( array $row ): bool => ! in_array( $row['text'], self::EMPTY, true ) ) );
	}

	/** @param list<array{id: int, text: string}> $rows Of StoreReader::OPT_OUT. */
	public static function is_opt_out( array $rows ): bool {
		return array( '1' ) === array_column( $rows, 'text' );
	}

	/**
	 * Metadata as the database holds it, byte by byte.
	 *
	 * @param list<int> $ids
	 * @return array<int, array<string, list<array{id: int, text: string}>>> ID and text of each row, by product, ascending, and key.
	 */
	public function rows( array $ids, string ...$keys ): array {
		$found = array();

		foreach ( array() === $ids ? array() : array_chunk( $ids, 500 ) as $some ) {
			$rows = $this->database->rows(
				'SELECT meta_id, post_id, meta_key, meta_value FROM %i WHERE post_id IN (%d' . str_repeat( ', %d', count( $some ) - 1 ) . ') AND meta_key IN (%s' . str_repeat( ', %s', count( $keys ) - 1 ) . ') ORDER BY post_id, meta_id',
				Database::store_table( 'postmeta' ),
				...$some,
				...$keys
			);

			foreach ( $rows as $row ) {
				$found[ (int) $row['post_id'] ][ (string) $row['meta_key'] ][] = array(
					'id'   => (int) $row['meta_id'],
					'text' => (string) $row['meta_value'],
				);
			}
		}

		ksort( $found );

		return $found;
	}
}
