<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Storage;

use Closure;

/**
 * Lists of definitions. Every method takes one statement, however many definitions there are, except matches(), which
 * takes one for every hundred that it has to read.
 */
final readonly class Library {
	private const BATCH = 100;

	private const COLUMNS = array(
		'title'    => 'title',
		'updated'  => 'updated_at',
		'priority' => 'priority',
	);

	public function __construct( private Database $database ) {}

	/**
	 * Definitions of any status whose draft or published document passes a test.
	 *
	 * @param LibraryQuery                   $query Only its search counts.
	 * @param list<list<string>>             $hints Texts of which the document contains at least one of each list, in
	 *                                              small letters or not. They only keep the database from sending
	 *                                              documents that cannot pass; use letters, digits, spaces and the
	 *                                              names of properties.
	 * @param Closure(DocumentOutline): bool $test
	 * @return array<int, DefinitionStatus> By ID.
	 */
	public function matches( LibraryQuery $query, array $hints, Closure $test ): array {
		list( $condition, $values ) = self::search( $query->search );

		foreach ( $hints as $texts ) {
			$condition .= ' AND ( 0 = 1' . str_repeat( ' OR d.draft LIKE %s OR r.document LIKE %s', count( $texts ) ) . ' )';

			foreach ( $texts as $text ) {
				$like = '%' . $GLOBALS['wpdb']->esc_like( $text ) . '%';
				array_push( $values, $like, $like );
			}
		}

		$found = array();
		$after = 0;

		do {
			$rows = $this->database->rows(
				"SELECT d.id, d.status, d.draft, r.document FROM %i d LEFT JOIN %i r ON r.definition_id = d.id AND r.revision = d.published_revision
				WHERE d.id > %d AND $condition ORDER BY d.id LIMIT %d",
				Database::table( 'definitions' ),
				Database::table( 'revisions' ),
				$after,
				...$values,
				...array( self::BATCH )
			);

			foreach ( $rows as $row ) {
				$after = (int) $row['id'];

				foreach ( array_unique( array_filter( array( $row['draft'], $row['document'] ) ) ) as $text ) {
					$outline = DocumentOutline::of( $text );

					if ( null !== $outline && $test( $outline ) ) {
						$found[ $after ] = DefinitionStatus::from( (string) $row['status'] );
						break;
					}
				}
			}

			$is_last = count( $rows ) < self::BATCH;
		} while ( ! $is_last );

		return $found;
	}

	/**
	 * How many definitions of each status the search finds.
	 *
	 * @return array<string, int>
	 */
	public function counts( LibraryQuery $query ): array {
		list( $condition, $values ) = self::search( $query->search );

		return array_map( intval( ... ), array_column( $this->database->rows( "SELECT d.status, COUNT(*) AS found FROM %i d WHERE $condition GROUP BY d.status", Database::table( 'definitions' ), ...$values ), 'found', 'status' ) );
	}

	/**
	 * One page.
	 *
	 * @param list<int>|null $ids Only these, null for all.
	 * @return list<StoredDefinition>
	 */
	public function page( LibraryQuery $query, ?array $ids = null ): array {
		if ( array() === $ids ) {
			return array();
		}

		list( $condition, $values ) = self::search( $query->search );

		$condition .= null === $query->status ? ' AND d.status <> %s' : ' AND d.status = %s';
		$values[]   = ( $query->status ?? DefinitionStatus::Trashed )->value;

		if ( null !== $ids ) {
			$condition .= ' AND d.id IN (%d' . str_repeat( ', %d', count( $ids ) - 1 ) . ')';
			array_push( $values, ...$ids );
		}

		$direction = $query->is_descending ? 'DESC' : 'ASC';
		$rows      = $this->database->rows(
			"SELECT d.* FROM %i d WHERE $condition ORDER BY d.%i $direction, d.definition_key LIMIT %d OFFSET %d",
			Database::table( 'definitions' ),
			...$values,
			...array( self::COLUMNS[ $query->order_by ], $query->per_page, ( $query->page - 1 ) * $query->per_page )
		);

		return array_map( StoredDefinition::from_row( ... ), $rows );
	}

	/**
	 * WordPress refuses letters beyond ASCII in a statement on a table that mixes character sets, so the text travels
	 * as hexadecimal digits.
	 *
	 * @return array{literal-string, list<int|string>}
	 */
	private static function search( string $text ): array {
		if ( '' === $text ) {
			return array( '1 = 1', array() );
		}

		$like = bin2hex( '%' . $GLOBALS['wpdb']->esc_like( $text ) . '%' );

		return array( '( CONVERT( d.title USING utf8mb4 ) LIKE CONVERT( UNHEX( %s ) USING utf8mb4 ) OR CONVERT( d.definition_key USING utf8mb4 ) LIKE CONVERT( UNHEX( %s ) USING utf8mb4 ) )', array( $like, $like ) );
	}
}
