<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Storage;

use Casoware\CustomChoices\Clock;
use Casoware\CustomChoices\Engine\Definition;
use Casoware\CustomChoices\Engine\InvalidInput;
use Casoware\CustomChoices\Engine\Validation\DefinitionShapes;

/**
 * Published documents. A revision is written once: there is no way to change or delete one here, because carts
 * and orders name it, and a document that was changed in the database is refused.
 */
final class Revisions {
	/** Checked documents that are kept for the request at most. */
	private const MOST = 50;

	/** @var array<string, Definition> By the hash of the text. What a text means does not depend on the tables. */
	private static array $checked = array();

	public function __construct( private readonly Database $database ) {}

	/**
	 * @return Definition|null Null when the revision does not exist.
	 * @throws StorageFailure When the document is not the one that was published.
	 */
	public function get( int $definition_id, int $revision ): ?Definition {
		$row = $this->database->rows( 'SELECT document, content_hash FROM %i WHERE definition_id = %d AND revision = %d', Database::table( 'revisions' ), $definition_id, $revision )[0] ?? null;

		if ( null === $row ) {
			return null;
		}

		return self::read( $definition_id, $revision, $row );
	}

	/**
	 * Many revisions, in one statement.
	 *
	 * @param array<string, int> $revisions Revision by the key of its definition.
	 * @return array<string, Definition|null> By the same key, in the same order. Null when the document is not there, is
	 *                                        not the one that was published, or cannot be read.
	 */
	public function documents( array $revisions ): array {
		$found = array_fill_keys( array_keys( $revisions ), null );

		foreach ( $this->texts( $revisions ) as $key => $row ) {
			try {
				$found[ $key ] = self::read( (int) $row['definition_id'], $revisions[ $key ], $row );
			} catch ( StorageFailure | InvalidInput ) {
				continue; // It stays null. The caller knows what that means for its hosts.
			}
		}

		return $found;
	}

	/**
	 * What is stored, whether it is right or not.
	 *
	 * @param array<string, int> $revisions Revision by the key of its definition.
	 * @return array<string, array<string, string|null>> Columns by the same key; missing when there is no such revision.
	 */
	public function texts( array $revisions ): array {
		if ( array() === $revisions ) {
			return array();
		}

		$pairs = array();

		foreach ( $revisions as $key => $revision ) {
			array_push( $pairs, $key, $revision );
		}

		return array_column(
			$this->database->rows(
				'SELECT d.definition_key, r.definition_id, r.document, r.content_hash FROM %i d JOIN %i r ON r.definition_id = d.id
				WHERE d.definition_key IN (%s' . str_repeat( ', %s', count( $revisions ) - 1 ) . ') AND ( ( d.definition_key = %s AND r.revision = %d )' . str_repeat( ' OR ( d.definition_key = %s AND r.revision = %d )', count( $revisions ) - 1 ) . ' )',
				Database::table( 'definitions' ),
				Database::table( 'revisions' ),
				...array_keys( $revisions ),
				...$pairs
			),
			null,
			'definition_key'
		);
	}

	/**
	 * The text is compared with its hash at every read. Only the slow part, to make a definition of it, is done once.
	 *
	 * @param array<string, string|null> $row
	 */
	private static function read( int $definition_id, int $revision, array $row ): Definition {
		$hash = hash( 'sha256', (string) $row['document'] );

		if ( $hash !== $row['content_hash'] ) {
			throw new StorageFailure( sprintf( 'Revision %d of definition %d is damaged.', (int) $revision, (int) $definition_id ) );
		}

		$definition = self::$checked[ $hash ] ?? Definition::from_json( (string) $row['document'] );

		// The one that was used last goes to the end, and the first one goes away.
		unset( self::$checked[ $hash ] );
		self::$checked[ $hash ] = $definition;

		if ( count( self::$checked ) > self::MOST ) {
			unset( self::$checked[ array_key_first( self::$checked ) ] );
		}

		return $definition;
	}

	/**
	 * @return list<StoredRevision> Newest first.
	 */
	public function history( int $definition_id ): array {
		return array_map(
			static fn( array $row ): StoredRevision => new StoredRevision( (int) $row['revision'], (int) $row['schema_version'], (string) $row['content_hash'], (int) $row['author'], Database::moment( (string) $row['created_at'] ) ),
			$this->database->rows( 'SELECT revision, schema_version, content_hash, author, created_at FROM %i WHERE definition_id = %d ORDER BY revision DESC', Database::table( 'revisions' ), $definition_id )
		);
	}

	/**
	 * How many revisions some definitions have.
	 *
	 * @param list<int> $definition_ids
	 * @return array<int, int> By definition; missing for one without any.
	 */
	public function counts( array $definition_ids ): array {
		if ( array() === $definition_ids ) {
			return array();
		}

		$rows = $this->database->rows( 'SELECT definition_id, COUNT(*) AS revisions FROM %i WHERE definition_id IN (%d' . str_repeat( ', %d', count( $definition_ids ) - 1 ) . ') GROUP BY definition_id', Database::table( 'revisions' ), ...$definition_ids );

		return array_map( intval( ... ), array_column( $rows, 'revisions', 'definition_id' ) );
	}

	/** The highest number in use, null before the first revision. */
	public function latest( int $definition_id ): ?int {
		$latest = $this->database->value( 'SELECT MAX(revision) FROM %i WHERE definition_id = %d', Database::table( 'revisions' ), $definition_id );

		return null === $latest ? null : (int) $latest;
	}

	/** Definitions publishes; nothing else calls this. */
	public function add( int $definition_id, Definition $definition ): void {
		$this->database->insert(
			'revisions',
			array(
				'definition_id'  => $definition_id,
				'revision'       => $definition->revision,
				'document'       => $definition->canonical_json(),
				'schema_version' => DefinitionShapes::SCHEMA_VERSION,
				'content_hash'   => $definition->content_hash(),
				'author'         => get_current_user_id(),
				'created_at'     => Database::date( Clock::now() ),
			)
		);
	}
}
