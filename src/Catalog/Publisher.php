<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Catalog;

use Casoware\CustomChoices\Engine\Definition;
use Casoware\CustomChoices\Engine\InvalidInput;
use Casoware\CustomChoices\Engine\Issue;
use Casoware\CustomChoices\Engine\Validation\Publication;
use Casoware\CustomChoices\Storage\Database;
use Casoware\CustomChoices\Storage\Definitions;
use Casoware\CustomChoices\Storage\Refused;
use Casoware\CustomChoices\Storage\Revisions;
use Casoware\CustomChoices\Storage\StorageFailure;
use Casoware\CustomChoices\Storage\StoredDefinition;

/**
 * Puts a definition in force after it has been compared with the other definitions of all its hosts.
 *
 * When two people publish at the same moment, neither sees the other one. A host with a conflict is then refused at
 * the purchase.
 */
final readonly class Publisher {
	private const PAGE = 500;

	public function __construct( private Database $database, private Definitions $definitions ) {}

	/**
	 * See Definitions::publish().
	 *
	 * @throws InvalidInput Also with ambiguous_replacement, cycle or id_collision; the path starts with the ID of the definition.
	 * @throws Refused      With stale_revision.
	 */
	public function publish( string $key, int $lock_version, ?int $expected_revision ): StoredDefinition {
		$stored = $this->definitions->find( $key );
		$this->check( null === $stored || $stored->lock_version !== $lock_version ? null : $this->definitions->upcoming( $stored ) );

		return $this->definitions->publish( $key, $lock_version, $expected_revision );
	}

	/**
	 * See Definitions::rollback().
	 *
	 * @throws InvalidInput As publish().
	 * @throws Refused      With stale_revision, or invalid_reference when there is no such revision.
	 * @throws StorageFailure When the revision is damaged.
	 */
	public function rollback( string $key, int $lock_version, int $expected_revision, int $to_revision ): StoredDefinition {
		$this->check( $this->revision( $this->definitions->find( $key ), $lock_version, $to_revision ) );

		return $this->definitions->rollback( $key, $lock_version, $expected_revision, $to_revision );
	}

	/**
	 * See Definitions::resume(). Others may have been published while it was paused.
	 *
	 * @throws InvalidInput As publish().
	 * @throws Refused      With stale_revision.
	 * @throws StorageFailure When the revision is damaged.
	 */
	public function resume( string $key, int $lock_version ): StoredDefinition {
		$stored = $this->definitions->find( $key );
		$this->check( $this->revision( $stored, $lock_version, $stored?->published_revision ) );

		return $this->definitions->resume( $key, $lock_version );
	}

	/**
	 * What would make a host of the definition impossible to sell.
	 *
	 * @return list<Issue> Each once, however many hosts have it.
	 */
	public function conflicts( Definition $definition ): array {
		$change  = new TargetsChange( $this->database, $definition->id, $definition );
		$found   = array();
		$checked = array();
		$after   = 0;

		do {
			$page = $change->page( $after, self::PAGE );
			$sets = array();

			foreach ( $page->hosts as $host ) {
				$found = array( ...$found, ...$host->conflicts( $definition->id ) );
				$key   = $host->after->key();

				if ( ! isset( $checked[ $key ] ) && isset( $host->after->revisions[ $definition->id ] ) && count( $host->after->revisions ) > 1 ) {
					$checked[ $key ] = true;
					$sets[]          = $host->after->revisions;
				}
			}

			$found = array( ...$found, ...$this->collisions( $definition, $sets ) );
			$found = array_values( array_column( array_map( static fn( Issue $issue ): array => array( "{$issue->error->value} {$issue->path}", $issue ), $found ), 1, 0 ) );
			$after = $page->next;
		} while ( null !== $after );

		return $found;
	}

	private function check( ?Definition $definition ): void {
		InvalidInput::throw_if( null === $definition ? array() : $this->conflicts( $definition ) );
	}

	/**
	 * @param list<array<string, int>> $sets Revision by definition.
	 * @return list<Issue>
	 */
	private function collisions( Definition $definition, array $sets ): array {
		$documents = array( $definition->id => $definition ) + ( new Revisions( $this->database ) )->documents( array_diff_key( array_merge( ...$sets ), array( $definition->id => true ) ) );
		$issues    = array();

		foreach ( $sets as $revisions ) {
			// A damaged document is no reason to refuse this one.
			$issues = array( ...$issues, ...Publication::collisions( ...array_values( array_filter( array_intersect_key( $documents, $revisions ) ) ) ) );
		}

		return $issues;
	}

	/** A stored revision of the definition as the author has seen it. Null when the operation itself will refuse. */
	private function revision( ?StoredDefinition $stored, int $lock_version, ?int $revision ): ?Definition {
		return null === $stored || null === $revision || $stored->lock_version !== $lock_version ? null : ( new Revisions( $this->database ) )->get( $stored->id, $revision );
	}
}
