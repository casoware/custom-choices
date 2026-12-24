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
use Closure;

/**
 * Puts a definition in force after it has been compared with the other definitions of all its hosts and with the
 * products in the store.
 *
 * When two people publish at the same moment, neither sees the other one. A host with a conflict is then refused at
 * the purchase.
 */
final readonly class Publisher {
	private const PAGE = 500;

	/** Problems after which a refusal looks no further. */
	private const MAX_PROBLEMS = 100;

	public function __construct( private Database $database, private Definitions $definitions, private PublicationCheck $products ) {}

	/**
	 * What would keep a document from being published, without publishing it. One part of the hosts at a time, so the
	 * size of the store does not matter.
	 *
	 * @param string $document Draft of the definition, stored or not.
	 * @param int    $after    `next` of the part before, 0 for the first one.
	 */
	public function findings( StoredDefinition $stored, string $document, int $after = 0 ): Findings {
		try {
			$definition = $this->definitions->upcoming( $stored, $document );
		} catch ( InvalidInput $error ) {
			return new Findings( $error->issues );
		}

		$found = $this->look( $definition, $after );

		return 0 === $after && array() === $found->issues ? new Findings( $found->issues, $found->problems, $found->next, ( new PriceWarnings( $this->database ) )->of( $definition ) ) : $found;
	}

	/**
	 * See Definitions::publish().
	 *
	 * @throws InvalidInput  Also with ambiguous_replacement, cycle or id_collision; the path starts with the ID of the definition.
	 * @throws UnfitProducts With the issues as well, when products of the store do not fit.
	 * @throws Refused       With stale_revision.
	 */
	public function publish( string $key, int $lock_version, ?int $expected_revision ): StoredDefinition {
		$stored = $this->seen( $key, $lock_version );
		$this->check( null === $stored || $stored->published_revision !== $expected_revision ? null : $this->definitions->upcoming( $stored ) );

		return $this->definitions->publish( $key, $lock_version, $expected_revision );
	}

	/**
	 * Put a definition in force while another plugin stops to charge for the options of its hosts.
	 *
	 * That plugin charges until it has let go, so this asks about it afterwards instead of before, and in the same
	 * transaction: when it still charges for any host, nothing has happened. Whoever calls this and lets go of nothing
	 * is refused as by publish().
	 *
	 * @param Closure(StoredDefinition): void $let_go Changes only the database. It is undone with the publication.
	 * @throws InvalidInput  As publish().
	 * @throws UnfitProducts As publish().
	 * @throws Refused       With stale_revision.
	 */
	public function take_over( string $key, int $lock_version, ?int $expected_revision, Closure $let_go ): StoredDefinition {
		$stored     = $this->seen( $key, $lock_version );
		$definition = null === $stored || $stored->published_revision !== $expected_revision ? null : $this->definitions->upcoming( $stored );

		$this->check( $definition, true );

		return $this->database->atomically(
			function () use ( $key, $lock_version, $expected_revision, $definition, $let_go ): StoredDefinition {
				$published = $this->definitions->publish( $key, $lock_version, $expected_revision );
				$let_go( $published );
				$after = 0;

				while ( null !== $after && null !== $definition ) {
					$found = $this->products->owned( $definition, $after );
					$after = $found->next;

					if ( array() !== $found->problems ) {
						throw new UnfitProducts( $found->problems ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- As in check().
					}
				}

				return $published;
			}
		);
	}

	/**
	 * See Definitions::rollback().
	 *
	 * @throws InvalidInput   As publish().
	 * @throws UnfitProducts  As publish().
	 * @throws Refused        With stale_revision, or invalid_reference when there is no such revision.
	 * @throws StorageFailure When the revision is damaged.
	 */
	public function rollback( string $key, int $lock_version, int $expected_revision, int $to_revision ): StoredDefinition {
		$stored = $this->seen( $key, $lock_version );
		$this->check( $stored?->published_revision === $expected_revision ? $this->revision( $stored, $to_revision ) : null );

		return $this->definitions->rollback( $key, $lock_version, $expected_revision, $to_revision );
	}

	/**
	 * See Definitions::resume(). Others may have been published and products changed while it was paused.
	 *
	 * @throws InvalidInput   As publish().
	 * @throws UnfitProducts  As publish().
	 * @throws Refused        With stale_revision.
	 * @throws StorageFailure When the revision is damaged.
	 */
	public function resume( string $key, int $lock_version ): StoredDefinition {
		$stored = $this->seen( $key, $lock_version );
		$this->check( $this->revision( $stored, $stored?->published_revision ) );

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

			$found = self::once( array( ...$found, ...$this->collisions( $definition, $sets ) ) );
			$after = $page->next;
		} while ( null !== $after );

		return $found;
	}

	/**
	 * @param Definition|null $definition      Null when the operation itself will refuse.
	 * @param bool            $has_other_owner See PublicationCheck::check().
	 */
	private function check( ?Definition $definition, bool $has_other_owner = false ): void {
		if ( null === $definition ) {
			return;
		}

		// A definition for the whole store takes a while.
		wc_set_time_limit( 0 );

		$issues   = array();
		$problems = array();
		$after    = 0;

		do {
			$found    = $this->look( $definition, $after, $has_other_owner );
			$issues   = array( ...$issues, ...$found->issues );
			$problems = array( ...$problems, ...$found->problems );
			$after    = $found->next;

			// The products of one part are not needed for the next one.
			if ( null !== $after && wp_cache_supports( 'flush_runtime' ) ) {
				wp_cache_flush_runtime();
			}

			$is_enough = count( $problems ) >= self::MAX_PROBLEMS;
		} while ( null !== $after && ! $is_enough );

		if ( array() !== $problems ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Carries data; whoever shows it escapes it.
			throw new UnfitProducts( array_slice( $problems, 0, self::MAX_PROBLEMS ), $issues );
		}

		InvalidInput::throw_if( $issues );
	}

	private function look( Definition $definition, int $after, bool $has_other_owner = false ): Findings {
		$products = $this->products->check( $definition, $after, has_other_owner: $has_other_owner );

		return new Findings( 0 === $after ? self::once( array( ...( new Publication() )->check( $definition ), ...$this->conflicts( $definition ) ) ) : array(), $products->problems, $products->next );
	}

	/**
	 * @param list<Issue> $issues
	 * @return list<Issue>
	 */
	private static function once( array $issues ): array {
		return array_values( array_column( array_map( static fn( Issue $issue ): array => array( "{$issue->error->value} {$issue->path}", $issue ), $issues ), 1, 0 ) );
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

	/** The definition as the author has seen it. Null when the operation itself will refuse. */
	private function seen( string $key, int $lock_version ): ?StoredDefinition {
		$stored = $this->definitions->find( $key );

		return $stored?->lock_version === $lock_version ? $stored : null;
	}

	private function revision( ?StoredDefinition $stored, ?int $revision ): ?Definition {
		return null === $stored || null === $revision ? null : ( new Revisions( $this->database ) )->get( $stored->id, $revision );
	}
}
