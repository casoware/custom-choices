<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Catalog;

use Casoware\CustomChoices\Engine\Definition;
use Casoware\CustomChoices\Engine\Issue;
use Casoware\CustomChoices\Engine\Validation\Publication;
use Casoware\CustomChoices\Storage\Database;
use Casoware\CustomChoices\Storage\Revisions;

/** What the other definitions in force have against one that is about to be: afterwards a host could not be sold. */
final readonly class HostConflicts {
	private Revisions $revisions;

	public function __construct( Database $database ) {
		$this->revisions = new Revisions( $database );
	}

	/**
	 * @param TargetsPage $page Of the change that puts the definition in force.
	 * @return list<Issue> Each once, however many hosts have it.
	 */
	public function on( TargetsPage $page, Definition $definition ): array {
		$found = array();
		$sets  = array();

		foreach ( $page->hosts as $host ) {
			array_push( $found, ...$host->conflicts( $definition->id ) );

			if ( isset( $host->after->revisions[ $definition->id ] ) && count( $host->after->revisions ) > 1 ) {
				$sets[ $host->after->key() ] = $host->after->revisions;
			}
		}

		return self::once( array( ...$found, ...$this->collisions( $definition, array_values( $sets ) ) ) );
	}

	/**
	 * @param list<Issue> $issues
	 * @return list<Issue>
	 */
	public static function once( array $issues ): array {
		return array_values( array_column( array_map( static fn( Issue $issue ): array => array( "{$issue->error->value} {$issue->path}", $issue ), $issues ), 1, 0 ) );
	}

	/**
	 * @param list<array<string, int>> $sets Revision by definition.
	 * @return list<Issue>
	 */
	private function collisions( Definition $definition, array $sets ): array {
		$documents = array( $definition->id => $definition ) + $this->revisions->documents( array_diff_key( array_merge( ...$sets ), array( $definition->id => true ) ) );
		$issues    = array();

		foreach ( $sets as $revisions ) {
			// A damaged document is no reason to refuse this one.
			$issues = array( ...$issues, ...Publication::collisions( ...array_values( array_filter( array_intersect_key( $documents, $revisions ) ) ) ) );
		}

		return $issues;
	}
}
