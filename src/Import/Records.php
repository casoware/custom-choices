<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Import;

use Casoware\CustomChoices\Storage\Database;
use Casoware\CustomChoices\Storage\Definitions;
use Casoware\CustomChoices\Storage\StorageFailure;

/** The records of the import, and what the store has for a product at this moment. Nothing here comes from a cache. */
final readonly class Records {
	/** Metadata with the record of a product. */
	public const META = '_cwchoice_import';

	/** Metadata with the dropdowns that were put aside, byte by byte as they were. */
	public const BACKUP = '_cwchoice_import_backup';

	private StoreReader $store;

	public function __construct( private Database $database, private Definitions $definitions ) {
		$this->store = new StoreReader( $database );
	}

	/**
	 * Every product with a record or with dropdowns put aside, ascending.
	 *
	 * @return list<int>
	 */
	public function ids(): array {
		return array_map(
			intval( ... ),
			array_column(
				$this->database->rows(
					"SELECT DISTINCT m.post_id AS id FROM %i m JOIN %i p ON p.ID = m.post_id
					WHERE m.meta_key IN ( %s, %s ) AND p.post_type = 'product' AND p.post_status NOT IN ( 'trash', 'auto-draft' ) ORDER BY m.post_id",
					Database::store_table( 'postmeta' ),
					Database::store_table( 'posts' ),
					self::META,
					self::BACKUP
				),
				'id'
			)
		);
	}

	/**
	 * @param list<int> $ids
	 * @return array<int, HostRecord> Of every one of them.
	 */
	public function read( array $ids ): array {
		$rows  = $this->store->rows( $ids, self::META );
		$found = array();

		foreach ( $ids as $id ) {
			$found[ $id ] = HostRecord::from_json( $id, $rows[ $id ][ self::META ][0]['text'] ?? null );
		}

		return $found;
	}

	/**
	 * @param list<int> $ids
	 * @return array<int, HostState> Of every one of them.
	 */
	public function states( array $ids ): array {
		$rows  = $this->store->rows( $ids, self::META, self::BACKUP, StoreReader::GROUPS );
		$found = array();

		foreach ( $ids as $id ) {
			$found[ $id ] = $this->state_of( $id, $rows[ $id ] ?? array() );
		}

		return $found;
	}

	/**
	 * One product, with its rows locked until the end of the transaction.
	 */
	public function locked( int $id ): HostState {
		$rows = array();

		foreach ( $this->database->rows(
			'SELECT meta_id, meta_key, meta_value FROM %i WHERE post_id = %d AND meta_key IN ( %s, %s, %s ) ORDER BY meta_id FOR UPDATE',
			Database::store_table( 'postmeta' ),
			$id,
			self::META,
			self::BACKUP,
			StoreReader::GROUPS
		) as $row ) {
			$rows[ (string) $row['meta_key'] ][] = array(
				'id'   => (int) $row['meta_id'],
				'text' => (string) $row['meta_value'],
			);
		}

		return $this->state_of( $id, $rows );
	}

	/**
	 * Store a record. The caller holds the lease of the host.
	 *
	 * @throws StorageFailure When it is not there afterwards.
	 */
	public function write( HostRecord $record ): void {
		$json = $record->to_json();

		// WordPress takes slashes off what it stores.
		update_post_meta( $record->host_id, self::META, wp_slash( $json ) );

		if ( ( $this->store->rows( array( $record->host_id ), self::META )[ $record->host_id ][ self::META ][0]['text'] ?? null ) !== $json ) {
			throw new StorageFailure( 'The record of the import was not stored.' );
		}
	}

	/**
	 * @param array<string, list<array{id: int, text: string}>> $rows By key.
	 */
	private function state_of( int $id, array $rows ): HostState {
		$groups = $rows[ StoreReader::GROUPS ] ?? array();
		$empty  = array_filter( $groups, static fn( array $row ): bool => in_array( $row['text'], StoreReader::EMPTY, true ) );

		return new HostState(
			HostRecord::from_json( $id, $rows[ self::META ][0]['text'] ?? null ),
			array_values( array_diff_key( $groups, $empty ) ),
			array_values( $empty ),
			$rows[ self::BACKUP ] ?? array(),
			$this->definitions->find( DocumentBuilder::key( $id ) )
		);
	}
}
