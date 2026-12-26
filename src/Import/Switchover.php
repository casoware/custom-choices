<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Import;

use Casoware\CustomChoices\Catalog\ProductProblem;
use Casoware\CustomChoices\Catalog\Publisher;
use Casoware\CustomChoices\Catalog\UnfitProducts;
use Casoware\CustomChoices\Clock;
use Casoware\CustomChoices\Engine\Definition;
use Casoware\CustomChoices\Engine\InvalidInput;
use Casoware\CustomChoices\Engine\Issue;
use Casoware\CustomChoices\Engine\IssueCode;
use Casoware\CustomChoices\Engine\Json;
use Casoware\CustomChoices\Storage\Database;
use Casoware\CustomChoices\Storage\Definitions;
use Casoware\CustomChoices\Storage\DefinitionStatus;
use Casoware\CustomChoices\Storage\Refused;
use Casoware\CustomChoices\Storage\Revisions;
use Casoware\CustomChoices\Storage\StorageFailure;
use Casoware\CustomChoices\Storage\StoredDefinition;
use stdClass;
use Throwable;

/**
 * Hands the options of one product over from the old dropdowns to its definition, and back.
 *
 * At every moment exactly one of the two charges. The row with the old dropdowns gets another key, which takes it away
 * from whoever reads the old one, and its text is never read, decoded or written again: going back gives the same
 * bytes. That and the publication are one transaction, so a process that dies in between leaves everything as it was.
 *
 * What a transaction cannot cover is written down before it: the record says that a switch is under way, and an action
 * is scheduled that looks at the product a minute later. settle() then finishes or undoes what it finds, and removes
 * what caches still hold from before.
 *
 * The caller holds the lease of the product for every method but missing(), which only reads.
 */
final readonly class Switchover {
	/** Action that settles a product. */
	public const SETTLE = 'cwchoice_import_settle';

	private const GROUP = 'casoware-custom-choices';

	/** Longer than a switch takes. */
	private const SETTLE_AFTER = 60;

	private const ACTIVATE  = 'activate';
	private const ROLL_BACK = 'roll_back';

	private OpenCarts $carts;

	public function __construct(
		private Database $database,
		private Definitions $definitions,
		private Publisher $publisher,
		private Records $records,
	) {
		$this->carts = new OpenCarts( $database );
	}

	/**
	 * Put the definition in force for the product and the old dropdowns aside.
	 *
	 * @param PlannedHost|null $planned       Made just now. Null when the product is not in the source any more.
	 * @param list<Problem>    $scope         Why the declared scope does not allow a switch.
	 * @param bool             $accepts_carts Whether the user knows about the open carts.
	 * @return bool False when it was done before.
	 * @throws ImportRefused  When anything is not as it was approved, or somebody else would still charge.
	 * @throws StorageFailure When the database fails. Nothing has changed then.
	 */
	public function activate( int $host_id, ?PlannedHost $planned, array $scope, bool $accepts_carts ): bool {
		$this->settle( $host_id );
		$state = $this->state( $host_id );
		$path  = (string) $host_id;

		if ( HostState::ACTIVE === $state->status() ) {
			return false;
		}

		$refusals = array(
			array( HostState::CONFLICT === $state->status(), IssueCode::OwnerConflict, 'dropdowns_again' ),
			array( HostState::PAUSED === $state->status(), IssueCode::StaleRevision, 'paused' ),
			array( ! $state->record->is_applied() || null === $state->definition, IssueCode::StaleRevision, 'not_applied' ),
			array( ( $state->record->approval['digest'] ?? null ) !== $planned?->digest, IssueCode::SourceChanged, 'changed_since_approval' ),
			array( DefinitionStatus::Trashed === $state->definition?->status, IssueCode::StaleRevision, 'definition_trashed' ),
			array( $state->has_edited_draft(), IssueCode::SourceChanged, 'draft_changed' ),
			array( $this->has_other_products( $state ), IssueCode::OwnerConflict, 'other_products' ),
		);

		foreach ( $refusals as list( $applies, $error, $reason ) ) {
			if ( $applies ) {
				ImportRefused::because( $error, $path, $reason );
			}
		}

		ImportRefused::throw_if( $scope );

		if ( array() !== $planned?->global_ids ) {
			ImportRefused::because( IssueCode::OwnerConflict, $path, 'global_group' );
		}

		$this->require_transactions( $path );
		$this->ask_about_carts( $host_id, $accepts_carts );

		$this->carry_out(
			$state,
			self::ACTIVATE,
			function () use ( $host_id, $planned ): void {
				$this->put_aside( $host_id, $planned );
			},
			DocumentBuilder::origins( $planned->source, $planned->mapping )
		);

		return true;
	}

	/**
	 * What the publication would refuse if the product was switched now. It asks the check of the switch itself.
	 *
	 * @return list<Problem>
	 */
	public function missing( PlannedHost $planned ): array {
		if ( null === $planned->document ) {
			return array();
		}

		$document           = DocumentBuilder::with_host( $planned->document, $planned->id );
		$document->revision = 1;

		try {
			$this->publisher->check( Definition::from_data( $document ) );
		} catch ( InvalidInput | UnfitProducts $error ) {
			$refused = self::refusal( $error, $planned->id, DocumentBuilder::origins( $planned->source, $planned->mapping ) );

			return $refused instanceof ImportRefused ? $refused->problems : throw $refused;
		}

		return array();
	}

	/**
	 * Take the definition out of force for the product and give it its old dropdowns back, byte by byte.
	 *
	 * @return bool False when there is nothing to go back to.
	 * @throws ImportRefused  When the old dropdowns are not the ones that were put aside, or the way back would leave two owners.
	 * @throws StorageFailure When the database fails. Nothing has changed then.
	 */
	public function roll_back( int $host_id, bool $accepts_carts ): bool {
		$this->settle( $host_id );
		$state = $this->state( $host_id );

		if ( ! $state->is_switched() ) {
			return false;
		}

		$this->check_way_back( $state );
		$this->require_transactions( (string) $host_id );
		$this->ask_about_carts( $host_id, $accepts_carts );

		$this->carry_out(
			$state,
			self::ROLL_BACK,
			function () use ( $host_id ): void {
				$state = $this->records->locked( $host_id );
				$this->check_way_back( $state );

				if ( null !== $state->definition ) {
					$this->retire( $state->definition, $host_id );
				}

				$this->bring_back( $state );
				$this->records->write(
					$state->record->with(
						'rolled_back',
						array(
							'active'  => null,
							'pending' => null,
						)
					)
				);
			}
		);

		return true;
	}

	/**
	 * Finish or undo a switch that was interrupted, and forget what caches hold. It can run at any time and any number
	 * of times.
	 *
	 * The old dropdowns win when both are there: they are what was charged before, and nobody has seen the switch end.
	 */
	public function settle( int $host_id ): void {
		$this->finish( $host_id, true );
	}

	/**
	 * @param bool $was_interrupted Whether nobody has heard why the switch ended. A refusal is not worth an entry in the history.
	 */
	private function finish( int $host_id, bool $was_interrupted ): void {
		$state = $this->state( $host_id );

		if ( null !== $state->record->pending ) {
			$this->database->atomically(
				function () use ( $host_id, $was_interrupted ): void {
					$state     = $this->records->locked( $host_id );
					$is_moving = array() !== $state->backup && ! $state->is_published();
					$undone    = self::ROLL_BACK === $state->record->pending ? 'roll_back_interrupted' : 'activation_interrupted';
					$event     = $was_interrupted ? $undone : null;
					$active    = $state->record->active;

					if ( array() !== $state->legacy && $state->is_published() && null !== $state->definition ) {
						$this->retire( $state->definition, $host_id );
						$active = null;
						$event  = $undone;
					} elseif ( $is_moving && array() === $state->legacy ) {
						// The definition is out of force already, so this is the second half of the way back.
						$this->definitions->release( DocumentBuilder::key( $host_id ) );
						$this->bring_back( $state );
						$active = null;
						$event  = 'rolled_back';
					} elseif ( array() !== $state->backup ) {
						$active ??= array( 'backup' => hash( 'sha256', $state->backup[0]['text'] ) );
						$event    = self::ACTIVATE === $state->record->pending ? 'activated' : $event;
					}

					$this->records->write(
						$state->record->with(
							$event,
							array(
								'active'  => $active,
								'pending' => null,
							)
						)
					);
				}
			);
		}

		self::forget( $host_id );
	}

	/**
	 * Settle the product a little later, when everything that ran beside the switch has ended.
	 *
	 * Not as a "unique" action: some versions of Action Scheduler then drop the action for a second product.
	 *
	 * @throws StorageFailure When nothing was scheduled, so that nobody starts what may never be settled.
	 */
	public static function schedule( int $host_id ): void {
		if ( 0 === as_schedule_single_action( Clock::now()->getTimestamp() + self::SETTLE_AFTER, self::SETTLE, array( $host_id ), self::GROUP ) ) {
			throw new StorageFailure( 'The check after the switch could not be scheduled.' );
		}
	}

	/** Hash of a document whatever its revision and its products. */
	public static function content_hash( string $json ): ?string {
		$document = json_decode( $json, false );

		if ( ! $document instanceof stdClass ) {
			return null;
		}

		unset( $document->revision );

		return Json::hash( Json::normalize( DocumentBuilder::with_host( $document, null ) ) );
	}

	/**
	 * Write down what is about to happen, do it, and look at the result.
	 *
	 * @param callable(): void  $work   In one transaction. It ends with a record that has no pending operation.
	 * @param list<array{SourceGroup, int|null}> $origins See DocumentBuilder::origins(), for texts about them.
	 */
	private function carry_out( HostState $before, string $operation, callable $work, array $origins = array() ): void {
		$host_id = $before->record->host_id;
		$failure = null;

		self::schedule( $host_id );
		$this->records->write( $before->record->with( null, array( 'pending' => $operation ) ) );

		try {
			$this->database->atomically( $work( ... ) );
		} catch ( Throwable $error ) {
			$failure = $error;
		}

		// After a failure the record still says that something is pending.
		$this->finish( $host_id, null === $failure );

		if ( null !== $failure ) {
			throw self::refusal( $failure, $host_id, $origins ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Carries data; whoever shows it escapes it.
		}

		$expected = self::ACTIVATE === $operation ? HostState::ACTIVE === $this->state( $host_id )->status() : ! $this->state( $host_id )->is_switched();

		if ( ! $expected ) {
			ImportRefused::because( IssueCode::CommitFailed, (string) $host_id, 'not_stored' );
		}
	}

	/**
	 * The switch itself, inside the transaction. It looks at everything again, now that nobody else can change it.
	 */
	private function put_aside( int $host_id, PlannedHost $planned ): void {
		$state = $this->records->locked( $host_id );
		$found = array() === $state->legacy ? null : hash( 'sha256', $state->legacy[0]['text'] );

		if ( $found !== $planned->stored_digest || count( $state->legacy ) > 1 || $state->is_switched() || null === $state->definition || null === $planned->document || self::ACTIVATE !== $state->record->pending ) {
			ImportRefused::because( IssueCode::SourceChanged, (string) $host_id, 'changed_since_approval' );
		}

		$key   = $state->definition->key;
		$draft = $this->definitions->save_draft( $key, $state->definition->lock_version, $state->definition->title, Json::canonical( DocumentBuilder::with_host( $planned->document, $host_id ) ) );

		$this->publisher->take_over( $key, $draft->lock_version, $draft->published_revision, fn( StoredDefinition $published ) => $this->move( $state, $published ) );

		$this->records->write(
			$state->record->with(
				'activated',
				array(
					'active'  => array( 'backup' => $found ),
					'pending' => null,
				)
			)
		);
	}

	/**
	 * Take the old dropdowns away from whoever reads them, now that the definition is published.
	 */
	private function move( HostState $state, StoredDefinition $published ): void {
		$host_id = $state->record->host_id;

		foreach ( $state->legacy as $row ) {
			// WordPress reconnects silently, which would lose the publication. The row moves only when that is there.
			$moved = $this->database->run(
				'UPDATE %i SET meta_key = %s WHERE meta_id = %d AND post_id = %d AND meta_key = %s
				AND EXISTS ( SELECT 1 FROM %i WHERE definition_key = %s AND status = %s AND published_revision = %d )',
				Database::store_table( 'postmeta' ),
				Records::BACKUP,
				$row['id'],
				$host_id,
				StoreReader::GROUPS,
				Database::table( 'definitions' ),
				$published->key,
				DefinitionStatus::Published->value,
				(int) $published->published_revision
			);

			if ( 1 !== $moved ) {
				throw new StorageFailure( 'The old dropdowns could not be put aside.' );
			}
		}

		self::forget( $host_id );

		// Now ask as another plugin would. A filter or a second place can still answer.
		if ( ! in_array( get_post_meta( $host_id, StoreReader::GROUPS, true ), array( '', array(), false ), true ) ) {
			ImportRefused::because( IssueCode::OwnerConflict, (string) $host_id, 'still_served' );
		}
	}

	/**
	 * Give the row its old key. Empty rows that were written in the meantime make room for it.
	 */
	private function bring_back( HostState $state ): void {
		$postmeta = Database::store_table( 'postmeta' );

		foreach ( $state->empty as $row ) {
			$this->database->run( 'DELETE FROM %i WHERE meta_id = %d AND meta_key = %s', $postmeta, $row['id'], StoreReader::GROUPS );
		}

		foreach ( $state->backup as $row ) {
			$moved = $this->database->run(
				'UPDATE %i SET meta_key = %s WHERE meta_id = %d AND meta_key = %s AND NOT EXISTS ( SELECT 1 FROM %i WHERE definition_key = %s AND status = %s )',
				$postmeta,
				StoreReader::GROUPS,
				$row['id'],
				Records::BACKUP,
				Database::table( 'definitions' ),
				DocumentBuilder::key( $state->record->host_id ),
				DefinitionStatus::Published->value
			);

			if ( 1 !== $moved ) {
				throw new StorageFailure( 'The old dropdowns could not be brought back.' );
			}
		}
	}

	/**
	 * Take the definition out of force, and leave nothing that would sell the options again when somebody resumes it:
	 * its last revision is for no product. Carts and orders name the revision that they were made with, which stays, and
	 * so do other products that somebody has put into the draft.
	 */
	private function retire( StoredDefinition $stored, int $host_id ): void {
		if ( ! in_array( $stored->status, array( DefinitionStatus::Published, DefinitionStatus::Paused ), true ) || null === $stored->published_revision ) {
			$this->definitions->release( $stored->key );
			return;
		}

		$json = $this->last_revision( $stored );
		$now  = $stored;

		try {
			$now = $this->definitions->save_draft( $stored->key, $stored->lock_version, $stored->title, self::for_nobody( $json ) );
			$now = $this->definitions->publish( $stored->key, $now->lock_version, $now->published_revision );
		} catch ( InvalidInput ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
			// Rules have changed since. Out of force is what counts.
		}

		// The product has its old dropdowns again, also when the last revision still names it.
		$now   = $this->definitions->release( $stored->key ) ?? $now;
		$draft = self::document( $stored->draft );

		if ( isset( $draft->targets->include ) && is_array( $draft->targets->include ) ) {
			$draft->targets->include = self::other_targets( $draft, $host_id );
		}

		$this->definitions->save_draft( $stored->key, $now->lock_version, $stored->title, Json::canonical( $draft ) );
	}

	private static function for_nobody( string $json ): string {
		return Json::canonical( DocumentBuilder::with_host( self::document( $json ), null ) );
	}

	/** Without its revision, so that it can become the next one. */
	private static function document( string $json ): stdClass {
		$document = Json::decode( $json, null, 128 );

		if ( ! $document instanceof stdClass ) {
			throw new StorageFailure( 'The definition cannot be read.' );
		}

		unset( $document->revision );

		return $document;
	}

	/**
	 * What a document is for besides this product. A category that contains the product is meant for others, too.
	 *
	 * @return list<mixed>
	 */
	private static function other_targets( stdClass $document, int $host_id ): array {
		$included = $document->targets->include ?? null;

		return is_array( $included ) ? array_values( array_filter( $included, static fn( mixed $target ): bool => ! $target instanceof stdClass || ( $target->productId ?? null ) !== $host_id ) ) : array(); // phpcs:ignore WordPress.NamingConventions.ValidVariableName -- As in the document.
	}

	/**
	 * @throws ImportRefused When going back would lose something or leave two owners.
	 */
	private function check_way_back( HostState $state ): void {
		$expected = $state->record->active['backup'] ?? null;
		$found    = array() === $state->backup ? null : hash( 'sha256', $state->backup[0]['text'] );
		$refusals = array(
			array( array() !== $state->legacy, IssueCode::OwnerConflict, 'dropdowns_again' ),
			array( count( $state->backup ) > 1 || ( null !== $state->record->active && $expected !== $found ), IssueCode::SourceChanged, 'backup_changed' ),
			array( $this->has_other_products( $state ), IssueCode::OwnerConflict, 'other_products' ),
		);

		foreach ( $refusals as list( $applies, $error, $reason ) ) {
			if ( $applies ) {
				ImportRefused::because( $error, (string) $state->record->host_id, $reason );
			}
		}
	}

	/**
	 * Whether the last revision is for more than this product. Those would lose their options, also when the definition
	 * is paused or in the trash at the moment: whoever brings it back expects them, and until then they can be off sale.
	 */
	private function has_other_products( HostState $state ): bool {
		$stored = $state->definition;

		if ( null === $stored?->published_revision ) {
			return false;
		}

		return array() !== self::other_targets( self::document( $this->last_revision( $stored ) ), $state->record->host_id );
	}

	/**
	 * What was published last, as it was, also when the rules for a document have changed since. The way back does not
	 * depend on them. The draft in place of a revision that is gone.
	 *
	 * @throws StorageFailure When somebody else changed it.
	 */
	private function last_revision( StoredDefinition $stored ): string {
		$revisions = new Revisions( $this->database );

		try {
			return $revisions->get( $stored->id, (int) $stored->published_revision )?->canonical_json() ?? $stored->draft;
		} catch ( InvalidInput ) {
			return (string) $revisions->texts( array( $stored->key => (int) $stored->published_revision ) )[ $stored->key ]['document'];
		}
	}

	/**
	 * @throws ImportRefused With the number of carts, unless the user knows about them.
	 */
	private function ask_about_carts( int $host_id, bool $accepts_carts ): void {
		$count = $accepts_carts ? 0 : $this->carts->with_product( $host_id );

		if ( $count > 0 ) {
			ImportRefused::throw_if( array( new Problem( IssueCode::CartConflict, (string) $host_id, 'open_carts', number: $count ) ) );
		}
	}

	/** Without transactions half a switch could stay. */
	private function require_transactions( string $path ): void {
		$tables  = array( Database::store_table( 'postmeta' ), Database::table( 'definitions' ), Database::table( 'revisions' ) );
		$engines = array_column( $this->database->rows( 'SELECT ENGINE AS name FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ( %s, %s, %s )', ...$tables ), 'name' );
		$is_off  = defined( 'WC_USE_TRANSACTIONS' ) && true !== constant( 'WC_USE_TRANSACTIONS' );

		if ( $is_off || count( $tables ) !== count( $engines ) || array( 'InnoDB' ) !== array_values( array_unique( $engines ) ) ) {
			ImportRefused::because( IssueCode::CommitFailed, $path, 'no_transactions' );
		}
	}

	private function state( int $host_id ): HostState {
		return $this->records->states( array( $host_id ) )[ $host_id ];
	}

	/** Everything that WordPress and WooCommerce may remember about the product. */
	private static function forget( int $host_id ): void {
		wp_cache_delete( $host_id, 'post_meta' );
		clean_post_cache( $host_id );
		wc_delete_product_transients( $host_id );
	}

	/**
	 * Reasons that the user can do something about, in the form of the import. Anything else is a failure.
	 *
	 * @param list<array{SourceGroup, int|null}> $origins See DocumentBuilder::origins().
	 */
	private static function refusal( Throwable $error, int $host_id, array $origins ): Throwable {
		$path     = (string) $host_id;
		$problems = match ( true ) {
			$error instanceof UnfitProducts => array(
				...array_map( static fn( ProductProblem $problem ): Problem => new Problem( $problem->issue->error, $path, IssueCode::OwnerConflict === $problem->issue->error ? 'still_served' : 'product_not_ready', number: $problem->product_id ), $error->problems ),
				...array_map( static fn( Issue $issue ): Problem => Problem::of_issue( $issue, $host_id, $origins ), $error->issues ),
			),
			$error instanceof InvalidInput  => array_map( static fn( Issue $issue ): Problem => Problem::of_issue( $issue, $host_id, $origins ), $error->issues ),
			$error instanceof Refused       => array( new Problem( $error->error, $path, 'definition_changed' ) ),
			default                         => array(),
		};

		return array() === $problems ? $error : new ImportRefused( $problems );
	}
}
