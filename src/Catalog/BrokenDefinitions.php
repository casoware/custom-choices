<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Catalog;

use Casoware\CustomChoices\Engine\Definition;
use Casoware\CustomChoices\Engine\Definition\Target;
use Casoware\CustomChoices\Storage\Database;
use Casoware\CustomChoices\Storage\Definitions;
use Casoware\CustomChoices\Storage\DefinitionStatus;
use Casoware\CustomChoices\Storage\References;
use Casoware\CustomChoices\Storage\Revisions;
use stdClass;

/**
 * Definitions in force that were fine when they were published, and offer or add products that somebody has changed
 * since. A quote refuses such a product by itself; this is for the people who have to repair it.
 */
final readonly class BrokenDefinitions {
	/** Definitions in an answer. Whoever repairs these finds the others next. */
	public const MOST = 20;

	/** Products in a statement. */
	private const BATCH = 500;

	private References $references;

	private Revisions $revisions;

	public function __construct( Database $database, private Definitions $definitions, private PublicationCheck $check ) {
		$this->references = new References( $database );
		$this->revisions  = new Revisions( $database );
	}

	/**
	 * Definitions that need one of these products and have something broken.
	 *
	 * @param list<int> $ids Products and variations, also some that are gone.
	 * @return list<BrokenDefinition>
	 */
	public function around( array $ids ): array {
		$keys = array();

		foreach ( array_chunk( $ids, self::BATCH ) as $batch ) {
			$keys += array_fill_keys( $this->references->needing( $batch, self::MOST ), true );

			if ( count( $keys ) >= self::MOST ) {
				break;
			}
		}

		return $this->among( array_map( strval( ... ), array_keys( $keys ) ) );
	}

	/**
	 * Those of these definitions that are in force and have something broken.
	 *
	 * @param list<string> $keys
	 * @return list<BrokenDefinition>
	 */
	public function among( array $keys ): array {
		$titles    = array();
		$revisions = array();

		foreach ( array_slice( $keys, 0, self::MOST ) as $key ) {
			$stored = $this->definitions->find( $key );

			if ( null !== $stored?->published_revision && DefinitionStatus::Published === $stored->status ) {
				$titles[ $key ]    = $stored->title;
				$revisions[ $key ] = $stored->published_revision;
			}
		}

		$documents = array() === $revisions ? array() : array_filter( $this->revisions->documents( $revisions ) );
		$found     = array();

		foreach ( array() === $documents ? array() : $this->check->parts_of( $documents ) as $key => $problems ) {
			if ( array() !== $problems ) {
				$found[] = new BrokenDefinition( (string) $key, $titles[ $key ], self::targets( $documents[ $key ] ), $problems );
			}
		}

		return $found;
	}

	/**
	 * @return list<stdClass>
	 */
	private static function targets( Definition $definition ): array {
		return array_map( static fn( Target $target ): stdClass => (object) get_object_vars( $target->to_data() ), $definition->include );
	}
}
