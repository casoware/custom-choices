<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Catalog;

use Casoware\CustomChoices\Engine\Definition;
use Casoware\CustomChoices\Engine\InvalidInput;
use Casoware\CustomChoices\Engine\Issue;
use Casoware\CustomChoices\Engine\Json;
use Casoware\CustomChoices\Storage\CheckRecords;
use Casoware\CustomChoices\Storage\Database;
use Casoware\CustomChoices\Storage\Definitions;
use Casoware\CustomChoices\Storage\DefinitionStatus;
use Casoware\CustomChoices\Storage\Refused;
use Casoware\CustomChoices\Storage\Revisions;
use Casoware\CustomChoices\Storage\StorageFailure;
use Casoware\CustomChoices\Storage\StoredDefinition;
use Closure;

/**
 * Puts a definition in force after it has been compared with the other definitions of all its hosts and with the
 * products in the store.
 *
 * A definition can be for every product of a large store. step() works for a while and says how far it is, so that no
 * request takes longer than a proxy waits; see PublicationRun.
 */
final readonly class Publisher {
	private const PAGE = 100;

	/** Seconds that a step works, before the part that it is at. Its last steps can take half as long again. */
	private const SECONDS = 10.0;

	/** Seconds for the answer to somebody who only wants to know. */
	private const LOOK_SECONDS = 2.0;

	private HostConflicts $conflicts;

	private CheckRecords $records;

	/**
	 * @param float $patience For tests: what a step may take, as a part of what it may take otherwise. With 0, every
	 *                        step is one part.
	 */
	public function __construct(
		private Database $database,
		private Definitions $definitions,
		private PublicationCheck $products,
		private float $patience = 1.0,
	) {
		$this->conflicts = new HostConflicts( $database );
		$this->records   = new CheckRecords( $database );
	}

	/**
	 * What would keep a document from being published, without publishing it. Some of the hosts at a time, so the size of
	 * the store does not matter.
	 *
	 * @param string $document Draft of the definition, stored or not.
	 * @param int    $after    `next` of the part before, 0 for the first one.
	 */
	public function findings( StoredDefinition $stored, string $document, int $after = 0 ): Findings {
		$start = hrtime( true );

		try {
			$definition = $this->definitions->upcoming( $stored, $document );
		} catch ( InvalidInput $error ) {
			return new Findings( $error->issues );
		}

		$is_first = 0 === $after;
		$change   = new TargetsChange( $this->database, $definition->id, $definition );
		$issues   = $is_first ? PublicationCheck::document( $definition ) : array();
		$problems = array();

		while ( true ) {
			$page     = $change->page( $after, self::PAGE );
			$after    = $page->next;
			$issues   = HostConflicts::once( array( ...$issues, ...$this->conflicts->on( $page, $definition ) ) );
			$problems = array( ...$problems, ...$this->products->on( $page, $definition ) );

			if ( null === $after || count( $problems ) >= PublicationRun::MAX_PROBLEMS || hrtime( true ) - $start >= $this->patience * self::LOOK_SECONDS * 1e9 ) {
				break;
			}

			PublicationRun::forget_products();
		}

		$problems                = $is_first ? array( ...$problems, ...$this->products->of( $definition ) ) : $problems;
		list( $checked, $total ) = $change->progress( $after );

		return new Findings( $issues, $problems, $after, $is_first && array() === $issues ? $this->products->warnings( $definition ) : array(), $checked, $total );
	}

	/**
	 * Go on with an operation until it is done or a few seconds are over. Whoever gets a CheckProgress asks again with the
	 * same operation.
	 *
	 * @throws InvalidInput   Also with ambiguous_replacement, cycle or id_collision; the path starts with the ID of the definition.
	 * @throws UnfitProducts  With the issues as well, when products of the store do not fit.
	 * @throws Refused        With stale_revision, or invalid_reference when there is no such revision.
	 * @throws StorageFailure When a revision is damaged.
	 */
	public function step( Operation $operation ): StoredDefinition|CheckProgress {
		return $this->work( $operation, $this->patience * self::SECONDS );
	}

	/**
	 * See Definitions::publish().
	 *
	 * @throws InvalidInput  As step(), and so are the others.
	 * @throws UnfitProducts
	 * @throws Refused
	 */
	public function publish( string $key, int $lock_version, ?int $expected_revision ): StoredDefinition {
		return $this->finish( Operation::publish( $key, $lock_version, $expected_revision ) );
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

		if ( null !== $definition ) {
			$this->check( $definition );
		}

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
	 * @throws InvalidInput   As step(), and so are the others.
	 * @throws UnfitProducts
	 * @throws Refused
	 * @throws StorageFailure
	 */
	public function rollback( string $key, int $lock_version, int $expected_revision, int $to_revision ): StoredDefinition {
		return $this->finish( Operation::rollback( $key, $lock_version, $expected_revision, $to_revision ) );
	}

	/**
	 * See Definitions::resume(). Others may have been published and products changed while it was paused.
	 *
	 * @throws InvalidInput   As step(), and so are the others.
	 * @throws UnfitProducts
	 * @throws Refused
	 * @throws StorageFailure
	 */
	public function resume( string $key, int $lock_version ): StoredDefinition {
		return $this->finish( Operation::resume( $key, $lock_version ) );
	}

	/**
	 * What would make a host of the definition impossible to sell.
	 *
	 * @return list<Issue> Each once, however many hosts have it.
	 */
	public function conflicts( Definition $definition ): array {
		$change = new TargetsChange( $this->database, $definition->id, $definition );
		$found  = array();
		$after  = 0;

		do {
			$page  = $change->page( $after, self::PAGE );
			$after = $page->next;
			$found = HostConflicts::once( array( ...$found, ...$this->conflicts->on( $page, $definition ) ) );
		} while ( null !== $after );

		return $found;
	}

	/** However long it takes. For whoever nobody waits for. */
	private function finish( Operation $operation ): StoredDefinition {
		do {
			$result = $this->work( $operation, INF );
		} while ( $result instanceof CheckProgress );

		return $result;
	}

	private function work( Operation $operation, float $seconds ): StoredDefinition|CheckProgress {
		$stored     = $this->seen( $operation->key, $operation->lock_version );
		$definition = null === $stored ? null : $this->definition( $stored, $operation );
		$carry_out  = fn(): StoredDefinition => $this->carry_out( $operation );

		if ( null === $definition ) {
			return $carry_out(); // It says why not.
		}

		wc_set_time_limit( 0 );

		$key = Json::hash( array( CWCHOICE_VERSION, $definition->id, $operation->kind, $operation->lock_version, $operation->expected_revision, $operation->to_revision, $definition->content_hash(), get_current_user_id() ) );
		$run = new PublicationRun( $this->database, $this->records, $this->products, $this->conflicts, $definition, $key, 'publish' === $operation->kind );

		return $run->work( $seconds, fn(): bool => null === $this->seen( $operation->key, $operation->lock_version ), $carry_out );
	}

	private function carry_out( Operation $operation ): StoredDefinition {
		return match ( $operation->kind ) {
			'publish'  => $this->definitions->publish( $operation->key, $operation->lock_version, $operation->expected_revision ),
			'rollback' => $this->definitions->rollback( $operation->key, $operation->lock_version, (int) $operation->expected_revision, (int) $operation->to_revision ),
			default    => $this->definitions->resume( $operation->key, $operation->lock_version ),
		};
	}

	/** What the operation would put in force. Null when it is not possible, whatever a check says. */
	private function definition( StoredDefinition $stored, Operation $operation ): ?Definition {
		$is_seen = $stored->published_revision === $operation->expected_revision && DefinitionStatus::Trashed !== $stored->status;

		return match ( $operation->kind ) {
			'publish'  => $is_seen ? $this->definitions->upcoming( $stored ) : null,
			'rollback' => $is_seen ? $this->revision( $stored, $operation->to_revision ) : null,
			default    => DefinitionStatus::Paused === $stored->status ? $this->revision( $stored, $stored->published_revision ) : null,
		};
	}

	/**
	 * What take_over() looks at before it begins: the definition, its products and every host at once, those that are not
	 * published as if they were. Nothing changes.
	 *
	 * @throws InvalidInput  When the definition does not fit.
	 * @throws UnfitProducts With the issues as well, when products of the store do not fit.
	 */
	public function check( Definition $definition ): void {
		wc_set_time_limit( 0 );

		$issues   = HostConflicts::once( array( ...PublicationCheck::document( $definition ), ...$this->conflicts( $definition ) ) );
		$problems = array();
		$after    = 0;

		do {
			$found    = $this->products->check( $definition, $after, is_take_over: true );
			$problems = array( ...$problems, ...$found->problems );
			$after    = count( $problems ) < PublicationRun::MAX_PROBLEMS ? $found->next : null;

			if ( null !== $after ) {
				PublicationRun::forget_products();
			}
		} while ( null !== $after );

		if ( array() !== $problems ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Carries data; whoever shows it escapes it.
			throw new UnfitProducts( array_slice( $problems, 0, PublicationRun::MAX_PROBLEMS ), $issues );
		}

		InvalidInput::throw_if( $issues );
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
