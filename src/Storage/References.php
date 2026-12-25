<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Storage;

use Casoware\CustomChoices\Engine\Definition;
use Casoware\CustomChoices\Engine\Definition\OperandSource;
use Casoware\CustomChoices\Engine\Definition\ProductRef;
use Casoware\CustomChoices\Engine\Definition\Scope;
use Casoware\CustomChoices\Engine\Definition\Target;
use Casoware\CustomChoices\Engine\InvalidInput;
use Casoware\CustomChoices\Engine\RequiredParts;

/**
 * The index of the published documents: which of them name a product, category, tag or attribute, and for which hosts
 * each is in force. It can be built again from the documents.
 *
 * The index is a hint. A purchase uses an entry only to leave out a definition that does not concern the host, and
 * only when the entry carries the hash of the document that is in force and has not been changed since. Of every other
 * definition it reads the document.
 */
final readonly class References {
	private const BATCH = 100;

	/** Whether nobody has changed the entry `s` since it was written. */
	private const IS_INTACT = "s.checksum = CONVERT( MD5( CONCAT_WS( '|', s.definition_id, s.revision, s.content_hash, s.product_id, s.scope ) ) USING ascii )";

	private Revisions $revisions;

	private InForce $in_force;

	public function __construct( private Database $database ) {
		$this->revisions = new Revisions( $database );
		$this->in_force  = new InForce( $database );
	}

	/**
	 * Where the published revisions name an object.
	 *
	 * @return list<Reference>
	 */
	public function to( ReferenceKind $kind, int $object_id ): array {
		$rows = $this->database->rows(
			'SELECT d.definition_key, r.revision, r.occurrence FROM %i r JOIN %i d ON d.id = r.definition_id AND d.published_revision = r.revision
			WHERE r.kind = %s AND r.object_id = %d ORDER BY d.definition_key, r.occurrence',
			Database::table( 'refs' ),
			Database::table( 'definitions' ),
			$kind->value,
			$object_id
		);

		return array_map( static fn( array $row ): Reference => new Reference( (string) $row['definition_key'], (int) $row['revision'], (string) $row['occurrence'] ), $rows );
	}

	/**
	 * The definitions in force that offer one of these products in a slot or a box, whatever the link.
	 *
	 * @param non-empty-list<int> $product_ids Of variations the parent.
	 * @return array<int, array<string, int>> Revision by key, by product.
	 */
	public function offering( array $product_ids ): array {
		$found = array();
		$rows  = $this->database->rows(
			'SELECT DISTINCT r.object_id, d.definition_key, d.published_revision FROM %i r JOIN %i d ON d.id = r.definition_id AND d.published_revision = r.revision
			WHERE d.status = %s AND r.kind = %s AND r.occurrence LIKE %s AND r.object_id IN (%d' . str_repeat( ', %d', count( $product_ids ) - 1 ) . ') ORDER BY d.definition_key',
			Database::table( 'refs' ),
			Database::table( 'definitions' ),
			DefinitionStatus::Published->value,
			ReferenceKind::Product->value,
			'%/source/products/%',
			...$product_ids
		);

		foreach ( $rows as $row ) {
			$found[ (int) $row['object_id'] ][ (string) $row['definition_key'] ] = (int) $row['published_revision'];
		}

		return $found;
	}

	/**
	 * The definitions in force that offer or add one of these products or variations.
	 *
	 * @param non-empty-list<int> $ids   Also of products that are gone.
	 * @param int                 $limit So many at most.
	 * @return list<string> Their keys, sorted.
	 */
	public function needing( array $ids, int $limit ): array {
		$rows = $this->database->rows(
			'SELECT DISTINCT d.definition_key FROM %i r JOIN %i d ON d.id = r.definition_id AND d.published_revision = r.revision
			WHERE d.status = %s AND r.kind IN (%s, %s) AND r.occurrence NOT LIKE %s AND r.object_id IN (%d' . str_repeat( ', %d', count( $ids ) - 1 ) . ') ORDER BY d.definition_key LIMIT %d',
			Database::table( 'refs' ),
			Database::table( 'definitions' ),
			DefinitionStatus::Published->value,
			ReferenceKind::Product->value,
			ReferenceKind::Variation->value,
			'targets/%',
			...array( ...$ids, $limit )
		);

		return array_map( strval( ... ), array_column( $rows, 'definition_key' ) );
	}

	/**
	 * The scopes of the published definitions, each with the revision that is in force.
	 *
	 * Of a definition whose document is damaged, the list has every scope that is still known: the one of the index, else
	 * what the document still says and what the index said about an earlier revision. When nothing is known, the
	 * definition may concern any product, and gets a scope for all of them.
	 *
	 * A store that never published anything is not asked. When the tables cannot be read, or definitions are missing in
	 * them, the answer comes from what InForce knows, so that all other products are sold as usual.
	 *
	 * @param int ...$product_ids Leave out definitions that surely concern none of these products. None for every definition.
	 * @return list<Scope>
	 */
	public function in_force( int ...$product_ids ): array {
		return $this->look( ...$product_ids )['in_force'];
	}

	/**
	 * The scopes of the published definitions, as in_force() has them, and those of the paused and trashed ones whose
	 * products cannot be sold without their parts. The latter decide only for a product without a published definition.
	 * Both come from the same statement.
	 *
	 * @return array{in_force: list<Scope>, on_hold: list<Scope>}
	 */
	public function look( int ...$product_ids ): array {
		$nothing = array(
			'in_force' => array(),
			'on_hold'  => array(),
		);

		if ( ! Definitions::were_published() ) {
			return $nothing;
		}

		try {
			$scopes = $this->in_tables( array_values( $product_ids ) );
		} catch ( StorageFailure $error ) {
			// Whoever writes has to know that it failed.
			if ( Transaction::is_open() ) {
				throw $error;
			}

			// One line in the log until somebody has looked at it again.
			if ( ! Repair::is_waiting() ) {
				wc_get_logger()->critical( 'The definitions cannot be read, so their products are not sold: ' . $error->getMessage(), array( 'source' => 'casoware-custom-choices' ) );
			}

			Repair::suspect();

			// Of a paused one, too: without its table nobody can say that it is paused.
			return array( 'in_force' => array_values( $this->in_force->all() ) ) + $nothing;
		}

		if ( null !== $scopes && ! Repair::is_lost() ) {
			return $scopes;
		}

		$scopes ??= $nothing;
		$lost     = array_diff_key( $this->lost(), array_column( $scopes['in_force'], 'revision', 'id' ), array_column( $scopes['on_hold'], 'revision', 'id' ) );

		// Either nobody knows yet, or it is over.
		if ( Repair::is_lost() !== ( array() !== $lost ) ) {
			Repair::suspect();
		}

		return array( 'in_force' => array( ...$scopes['in_force'], ...array_values( $lost ) ) ) + $scopes;
	}

	/**
	 * What was in force, or is on hold, and what the tables do not have any more as a revision.
	 *
	 * @return array<string, Scope> By key.
	 */
	public function lost(): array {
		try {
			$rows = $this->database->rows(
				'SELECT d.definition_key FROM %i d JOIN %i r ON r.definition_id = d.id AND r.revision = d.published_revision',
				Database::table( 'definitions' ),
				Database::table( 'revisions' )
			);
		} catch ( StorageFailure ) {
			$rows = array();
		}

		return array_diff_key( $this->in_force->all(), array_column( $rows, 'definition_key', 'definition_key' ) );
	}

	/**
	 * Note that a definition is in force now, in the transaction that brings it there.
	 *
	 * @param Scope|null $scope Of its published revision. Null to look it up.
	 */
	public function enter( string $key, ?Scope $scope = null ): void {
		$scopes = null === $scope ? $this->scopes_of( $key ) : array( $scope );

		if ( array() !== $scopes ) {
			$this->in_force->write( $scopes );
		}
	}

	/**
	 * Note that a definition was paused or moved to the trash, in the transaction that does it. Its products are sold
	 * without choices from now on, unless they would lack a part. The entry of such a definition stays, and holds them.
	 *
	 * @param int $revision The published one.
	 */
	public function hold( string $key, int $revision ): void {
		if ( ! $this->holds( $key, $revision ) ) {
			$this->leave( $key );
			return;
		}

		$document = $this->revisions->documents( array( $key => $revision ) )[ $key ] ?? null;

		if ( null !== $document ) {
			$this->in_force->write( array( $document->scope() ) );
		}
	}

	/**
	 * Whether the products of a definition would lack a part without it. When the revision is damaged, nobody knows; as
	 * long as its entry says which products it was for, exactly those are not sold.
	 */
	public function holds( string $key, int $revision ): bool {
		$document = $this->revisions->documents( array( $key => $revision ) )[ $key ] ?? null;

		return null === $document ? $revision === $this->in_force->of( $key )?->revision : RequiredParts::are_in( array( $document ) );
	}

	/** Note that a definition is not in force any more and holds nothing. */
	public function leave( string $key ): void {
		$this->in_force->delete( $key );
	}

	/** Note what is in force and was not noted yet, such as after tables were restored from a backup. */
	public function write_down(): void {
		$noted = $this->in_force->all();
		$found = array();

		foreach ( $this->in_force() as $scope ) {
			$found[ $scope->id ][] = $scope;
		}

		foreach ( $found as $scopes ) {
			$scope = $scopes[0];

			if ( 1 === count( $scopes ) && isset( $noted[ $scope->id ] ) && $noted[ $scope->id ]->to_json() === $scope->to_json() ) {
				continue;
			}

			$this->database->atomically(
				function () use ( $scope, $scopes ): void {
					// Whoever pauses it at this moment waits here, or has done it already.
					$revision = $this->database->value( 'SELECT published_revision FROM %i WHERE definition_key = %s AND status = %s FOR UPDATE', Database::table( 'definitions' ), $scope->id, DefinitionStatus::Published->value );

					if ( (string) $scope->revision === $revision ) {
						$this->in_force->write( $scopes );
					}
				}
			);
		}
	}

	/**
	 * What a published definition is for, as far as anybody knows when it is damaged. See in_force().
	 *
	 * @return list<Target>
	 */
	public function targets( string $key ): array {
		return array_merge( ...array_map( static fn( Scope $scope ): array => $scope->include, $this->scopes_of( $key ) ) );
	}

	/**
	 * @return list<Scope>
	 */
	private function scopes_of( string $key ): array {
		return array_values( array_filter( $this->in_force(), static fn( Scope $scope ): bool => $scope->id === $key ) );
	}

	/**
	 * @param list<int> $product_ids See in_force().
	 * @return array{in_force: list<Scope>, on_hold: list<Scope>}|null Null when there is no definition at all, not even a draft.
	 */
	private function in_tables( array $product_ids ): ?array {
		$scopes  = array();
		$held    = array();
		$unknown = array();

		foreach ( $this->entries( $product_ids ) as $row ) {
			if ( null === $row['definition_key'] ) {
				return null;
			}

			$key      = (string) $row['definition_key'];
			$revision = (int) $row['published_revision'];
			$scope    = '1' === $row['is_intact'] ? self::scope_in( (string) $row['scope'], $key, $revision ) : null;

			if ( '1' !== $row['is_in_force'] ) {
				$held[ $key ] = true;
			}

			if ( null !== $scope && '1' === $row['is_current'] ) {
				$scopes[] = $scope;
			} else {
				$unknown[ $key ] = array( $revision, $scope );
			}
		}

		foreach ( array_chunk( $unknown, self::BATCH, true ) as $batch ) {
			array_push( $scopes, ...$this->without_index( $batch ) );
		}

		return array(
			'in_force' => array_values( array_filter( $scopes, static fn( Scope $scope ): bool => ! isset( $held[ $scope->id ] ) ) ),
			'on_hold'  => array_values( array_filter( $scopes, static fn( Scope $scope ): bool => isset( $held[ $scope->id ] ) ) ),
		);
	}

	/** Index a revision. The entry of the scope then belongs to this revision. */
	public function add( int $definition_id, Definition $definition ): void {
		$found = array_map(
			static fn( array $reference ): array => array( $definition_id, $definition->revision, $reference[0]->value, $reference[1], $reference[2] ),
			self::of( $definition )
		);

		foreach ( array_chunk( $found, self::BATCH ) as $batch ) {
			$this->database->run(
				'INSERT INTO %i (definition_id, revision, kind, object_id, occurrence) VALUES (%d, %d, %s, %d, %s)' . str_repeat( ', (%d, %d, %s, %d, %s)', count( $batch ) - 1 ),
				Database::table( 'refs' ),
				...array_merge( ...$batch )
			);
		}

		$scope = $definition->scope();
		$entry = array(
			'definition_id' => $definition_id,
			'revision'      => $definition->revision,
			'content_hash'  => $definition->content_hash(),
			'product_id'    => $scope->only_product() ?? 0,
			'scope'         => $scope->to_json(),
		);
		$this->database->run( 'DELETE FROM %i WHERE definition_id = %d', Database::table( 'scopes' ), $definition_id );
		$this->database->insert( 'scopes', $entry + array( 'checksum' => md5( implode( '|', $entry ) ) ) );
	}

	/** Forget the revisions before this one. */
	public function delete_older( int $definition_id, int $revision ): void {
		$this->database->run( 'DELETE FROM %i WHERE definition_id = %d AND revision < %d', Database::table( 'refs' ), $definition_id, $revision );
	}

	/**
	 * Compare a part of the index with the documents and change nothing.
	 *
	 * @param int $after `next` of the part before; 0 for the first one.
	 */
	public function check( int $after = 0 ): ReferencesReport {
		return $this->inspect( $after, false );
	}

	/**
	 * Compare a part of the index with the documents and build again what differs. Each definition is one transaction, so
	 * this can stop at any time. What is known about a damaged document stays as it is.
	 *
	 * @param int $after `next` of the part before; 0 for the first one.
	 */
	public function rebuild( int $after = 0 ): ReferencesReport {
		return $this->inspect( $after, true );
	}

	private function inspect( int $after, bool $is_rebuild ): ReferencesReport {
		$rows      = $this->database->rows( 'SELECT id, definition_key, published_revision FROM %i WHERE id > %d AND published_revision IS NOT NULL ORDER BY id LIMIT %d', Database::table( 'definitions' ), $after, self::BATCH );
		$ids       = array_map( intval( ... ), array_column( $rows, 'id', 'definition_key' ) );
		$documents = $this->revisions->documents( array_map( intval( ... ), array_column( $rows, 'published_revision', 'definition_key' ) ) );
		$stored    = $this->stored( array_values( $ids ) );
		$outdated  = array();
		$damaged   = array();

		foreach ( $documents as $key => $definition ) {
			if ( null === $definition ) {
				$damaged[] = $key;
			} elseif ( ( $stored[ $ids[ $key ] ] ?? array() ) !== self::expected( $definition ) ) {
				$outdated[] = $key;

				if ( $is_rebuild ) {
					$this->replace( $ids[ $key ], $definition );
				}
			}
		}

		return new ReferencesReport( self::BATCH === count( $rows ) ? (int) end( $rows )['id'] : null, $outdated, $damaged );
	}

	private function replace( int $definition_id, Definition $definition ): void {
		$this->database->atomically(
			function () use ( $definition_id, $definition ): void {
				// Whoever publishes at this moment writes the index too, and waits here or has done it already.
				if ( (int) $this->database->value( 'SELECT published_revision FROM %i WHERE id = %d FOR UPDATE', Database::table( 'definitions' ), $definition_id ) === $definition->revision ) {
					$this->database->run( 'DELETE FROM %i WHERE definition_id = %d', Database::table( 'refs' ), $definition_id );
					$this->add( $definition_id, $definition );
				}
			}
		);
	}

	/**
	 * What the index has about each definition, in a form that expected() has as well.
	 *
	 * @param list<int> $ids
	 * @return array<int, list<string>>
	 */
	private function stored( array $ids ): array {
		if ( array() === $ids ) {
			return array();
		}

		$found = array();
		$in    = 'IN (%d' . str_repeat( ', %d', count( $ids ) - 1 ) . ')';

		foreach ( $this->database->rows( "SELECT definition_id, revision, kind, object_id, occurrence FROM %i WHERE definition_id $in", Database::table( 'refs' ), ...$ids ) as $row ) {
			$found[ (int) $row['definition_id'] ][] = "{$row['revision']} {$row['kind']} {$row['object_id']} {$row['occurrence']}";
		}

		foreach ( $this->database->rows( 'SELECT definition_id, revision, content_hash FROM %i s WHERE ' . self::IS_INTACT . " AND definition_id $in", Database::table( 'scopes' ), ...$ids ) as $row ) {
			$found[ (int) $row['definition_id'] ][] = "{$row['revision']} scope {$row['content_hash']}";
		}

		return array_map( self::sorted( ... ), $found );
	}

	/**
	 * @return list<string>
	 */
	private static function expected( Definition $definition ): array {
		$lines   = array_map( static fn( array $reference ): string => "{$definition->revision} {$reference[0]->value} {$reference[1]} {$reference[2]}", self::of( $definition ) );
		$lines[] = "{$definition->revision} scope {$definition->content_hash()}";

		return self::sorted( $lines );
	}

	/**
	 * @param list<string> $lines
	 * @return list<string>
	 */
	private static function sorted( array $lines ): array {
		sort( $lines, SORT_STRING );

		return $lines;
	}

	/**
	 * Every definition that is published or holds its products, except those whose entry says that they are for one other
	 * product. When the table has no definition at all, the only row has no key: where something was published, that is a loss.
	 *
	 * @param list<int> $product_ids None for every definition.
	 * @return list<array<string, string|null>>
	 */
	private function entries( array $product_ids ): array {
		$definitions = Database::table( 'definitions' );
		$published   = DefinitionStatus::Published->value;
		$columns     = 'd.definition_key, d.published_revision, d.status = %s AS is_in_force';
		// Of the others, InForce has an entry for those that hold their products.
		$counts     = '( d.status = %s OR ( d.status IN (%s, %s) AND EXISTS ( SELECT 1 FROM %i o WHERE o.option_name = CONCAT( %s, MD5( d.definition_key ) ) ) ) )';
		$known      = array( $published, DefinitionStatus::Paused->value, DefinitionStatus::Trashed->value, Database::store_table( 'options' ), InForce::PREFIX );
		$is_current = 's.revision = d.published_revision AND s.content_hash = r.content_hash';
		// Without a product nothing is left out: the condition is then the number 0.
		$is_other = array() === $product_ids ? '%d' : 's.product_id NOT IN (%d' . str_repeat( ', %d', count( $product_ids ) ) . ')';

		try {
			return $this->database->rows(
				"SELECT $columns, s.scope, " . self::IS_INTACT . " AS is_intact, $is_current AS is_current
				FROM %i d LEFT JOIN %i s ON s.definition_id = d.id LEFT JOIN %i r ON r.definition_id = d.id AND r.revision = d.published_revision
				WHERE $counts AND NOT COALESCE( $is_other AND $is_current AND " . self::IS_INTACT . ', 0 )
				UNION ALL SELECT NULL, NULL, 0, NULL, 0, 0 FROM DUAL WHERE NOT EXISTS ( SELECT 1 FROM %i )',
				$published,
				$definitions,
				Database::table( 'scopes' ),
				Database::table( 'revisions' ),
				...$known,
				...array( 0 ),
				...$product_ids,
				...array( $definitions )
			);
		} catch ( StorageFailure $error ) {
			// Without its table, such as in the middle of an update, there is no index. That is slow, and nothing else.
			Repair::suspect();
			wc_get_logger()->warning( 'The index of the definitions cannot be read: ' . $error->getMessage(), array( 'source' => 'casoware-custom-choices' ) );

			return $this->database->rows( "SELECT $columns, NULL AS scope, 0 AS is_intact, 0 AS is_current FROM %i d WHERE $counts", $published, $definitions, ...$known );
		}
	}

	/**
	 * @param array<string, array{int, Scope|null}> $definitions Revision in force and an outdated scope, by key.
	 * @return list<Scope>
	 */
	private function without_index( array $definitions ): array {
		$revisions = array_map( static fn( array $definition ): int => $definition[0], $definitions );
		$scopes    = array();
		$damaged   = array();

		foreach ( $this->revisions->documents( $revisions ) as $key => $document ) {
			if ( null === $document ) {
				$damaged[ $key ] = $revisions[ $key ];
			} else {
				$scopes[] = $document->scope();
			}
		}

		$texts = $this->revisions->texts( $damaged );
		$noted = array() === $damaged ? array() : $this->in_force->all();

		foreach ( $damaged as $key => $revision ) {
			// Written with this revision, so nothing else has to be guessed.
			if ( ( $noted[ $key ]->revision ?? null ) === $revision ) {
				$scopes[] = $noted[ $key ];
				continue;
			}

			$known = array_filter( array( self::scope_in( (string) ( $texts[ $key ]['document'] ?? '' ), $key, $revision ), $definitions[ $key ][1] ) );
			array_push( $scopes, ...( array() === $known ? array( new Scope( $key, $revision, 0, array( new Target( all: true ) ), array(), null ) ) : array_values( $known ) ) );
		}

		return $scopes;
	}

	/** The scope that a text describes, for the revision that is in force. Null when it describes none. */
	private static function scope_in( string $json, string $key, int $revision ): ?Scope {
		try {
			$scope = Scope::from_json( $json );
		} catch ( InvalidInput ) {
			return null;
		}

		return new Scope( $key, $revision, $scope->priority, $scope->include, $scope->exclude, $scope->replaces );
	}

	/**
	 * @return list<array{ReferenceKind, int, string}> Kind, object ID and occurrence, each combination once.
	 */
	private static function of( Definition $definition ): array {
		$found = array();

		foreach ( array(
			'include' => $definition->include,
			'exclude' => $definition->exclude,
		) as $list => $targets ) {
			foreach ( $targets as $index => $target ) {
				$at      = "targets/$list/$index";
				$found[] = array( ReferenceKind::Product, $target->product_id, $at );
				$found[] = array( ReferenceKind::Variation, $target->variation_id, $at );
				$found[] = array( ReferenceKind::Category, $target->category, $at );
				$found[] = array( ReferenceKind::Tag, $target->tag, $at );
			}
		}

		foreach ( $definition->all_nodes() as $path => $node ) {
			foreach ( $node->candidates() as $index => $product ) {
				array_push( $found, ...self::of_product( $product, "$path/source/products/$index" ) );
			}

			foreach ( $node->binding_sets() as $bindings ) {
				foreach ( $bindings as $at => $binding ) {
					array_push( $found, ...self::of_product( $binding->product, "$path/$at" ) );
				}
			}
		}

		foreach ( $definition->rules as $index => $rule ) {
			$names = array();

			foreach ( $rule->when->operands() as $operand ) {
				if ( OperandSource::Attribute === $operand->source ) {
					$names[] = $operand->name;
				}
			}

			array_push( $found, ...self::of_attributes( $names, "rules/$index/when" ) );
		}

		// A target names some of the kinds, and an attribute of one product is not a global one.
		return array_values( array_filter( $found, static fn( array $reference ): bool => $reference[1] > 0 ) );
	}

	/**
	 * @return list<array{ReferenceKind, int|null, string}>
	 */
	private static function of_product( ProductRef $product, string $occurrence ): array {
		return array(
			array( ReferenceKind::Product, $product->product_id, $occurrence ),
			array( ReferenceKind::Variation, $product->variation_id, $occurrence ),
			...self::of_attributes( array( ...array_map( strval( ... ), array_keys( $product->attributes ) ), ...$product->ask ), $occurrence ),
		);
	}

	/**
	 * @param list<string> $names Such as `pa_color`.
	 * @return list<array{ReferenceKind, int, string}>
	 */
	private static function of_attributes( array $names, string $occurrence ): array {
		return array_map( static fn( string $name ): array => array( ReferenceKind::Attribute, wc_attribute_taxonomy_id_by_name( $name ), $occurrence ), array_values( array_unique( $names ) ) );
	}
}
