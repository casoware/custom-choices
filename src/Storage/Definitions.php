<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Storage;

use Casoware\CustomChoices\Clock;
use Casoware\CustomChoices\Engine\Definition;
use Casoware\CustomChoices\Engine\InvalidInput;
use Casoware\CustomChoices\Engine\Issue;
use Casoware\CustomChoices\Engine\IssueCode;
use Casoware\CustomChoices\Engine\Json;
use Casoware\CustomChoices\Engine\Validation\DefinitionReader;
use Casoware\CustomChoices\Engine\Validation\Publication;
use stdClass;

/**
 * The definitions of the store, their drafts and which revision is published.
 *
 * Every change names the lock version that its author has seen, and is refused with stale_revision when the
 * definition has changed since. The author reads it again and decides anew.
 */
final class Definitions {
	/** Loaded with every request. There as soon as a definition was published, and from then on. */
	public const PUBLISHED = 'cwchoice_published';

	private const MAX_TITLE = 200;

	/** A document from elsewhere can bring any number. The later ones have to fit behind it, also in an address. */
	private const MAX_FIRST_REVISION = 1_000_000;

	private static int $changes = 0;

	public function __construct(
		private readonly Database $database,
		private readonly Revisions $revisions,
		private readonly References $references,
		private readonly Usage $usage,
	) {}

	/**
	 * Whether the store may have configured products, also in older carts. Costs nothing: get_option() would ask
	 * the database for an option that is not there.
	 */
	public static function were_published(): bool {
		return isset( wp_load_alloptions()[ self::PUBLISHED ] );
	}

	/** Remember that something was published. The cache may know it from a publication that was taken back. */
	public static function note_publication(): void {
		wp_cache_delete( 'alloptions', 'options' );
		update_option( self::PUBLISHED, '1', true );
	}

	/**
	 * A number that is another one after this process has changed a definition, or tried to. Whoever keeps an answer
	 * about definitions asks for a new one then.
	 */
	public static function changes(): int {
		return self::$changes;
	}

	/** @phpstan-impure */
	public function find( string $key ): ?StoredDefinition {
		$row = $this->database->rows( 'SELECT * FROM %i WHERE definition_key = %s', Database::table( 'definitions' ), $key )[0] ?? null;

		return null === $row ? null : StoredDefinition::from_row( $row );
	}

	/**
	 * @return list<StoredDefinition> In the order in which definitions apply: by priority, then by key.
	 */
	public function with_status( DefinitionStatus $status ): array {
		return array_map(
			StoredDefinition::from_row( ... ),
			$this->database->rows( 'SELECT * FROM %i WHERE status = %s ORDER BY priority, definition_key', Database::table( 'definitions' ), $status->value )
		);
	}

	/**
	 * Store a new definition as a draft. It belongs to the current user.
	 *
	 * @param string $draft JSON with a valid `id`; the rest may be unfinished.
	 * @throws InvalidInput When the draft has no valid ID or the title is too long.
	 * @throws Refused      With duplicate_key when the ID exists, also in the trash.
	 */
	public function create( string $title, string $draft ): StoredDefinition {
		$columns = self::describe( $title, $draft );
		$key     = $columns['definition_key'];
		$now     = Database::date( Clock::now() );

		if ( null !== $this->find( $key ) ) {
			Refused::because( IssueCode::DuplicateKey );
		}

		try {
			$this->database->insert(
				'definitions',
				$columns + array(
					'status'       => DefinitionStatus::Draft->value,
					'lock_version' => 1,
					'owner'        => get_current_user_id(),
					'created_at'   => $now,
					'updated_at'   => $now,
					'updated_by'   => get_current_user_id(),
				)
			);
		} catch ( StorageFailure $error ) {
			// Somebody else may have created it in the meantime.
			if ( null !== $this->find( $key ) ) {
				Refused::because( IssueCode::DuplicateKey );
			}

			throw $error;
		}

		return $this->reload( $key, 1 );
	}

	/**
	 * Replace the draft and the title. What is published stays as it is.
	 *
	 * @param string $draft JSON with the ID of the definition; the rest may be unfinished.
	 * @throws InvalidInput When the draft is not JSON or has another ID, or the title is too long.
	 * @throws Refused      With stale_revision.
	 */
	public function save_draft( string $key, int $lock_version, string $title, string $draft ): StoredDefinition {
		$columns = self::describe( $title, $draft );
		$stored  = $this->expect( $key, $lock_version, DefinitionStatus::Draft, DefinitionStatus::Published, DefinitionStatus::Paused );

		if ( $columns['definition_key'] !== $key ) {
			InvalidInput::throw_if( array( new Issue( IssueCode::InvalidReference, 'id' ) ) );
		}

		if ( null !== $stored->published_revision ) {
			unset( $columns['preset'], $columns['priority'] );
		}

		return $this->change( $stored, $columns );
	}

	/**
	 * What publish() would put in force, for checks and previews.
	 *
	 * @param string|null $draft Another text in place of the stored draft.
	 * @throws InvalidInput When the draft cannot be read.
	 */
	public function upcoming( StoredDefinition $stored, ?string $draft = null ): Definition {
		return $this->next_revision( $stored, $draft ?? $stored->draft );
	}

	/**
	 * Publish the draft as a new revision. A paused definition is in force again.
	 *
	 * Checks that need the catalog, or the other definitions of a host, belong to the caller: see Catalog\Publisher.
	 *
	 * @param int|null $expected_revision The published revision that the author has seen; null for none.
	 * @throws InvalidInput   With every reason why the draft cannot be published.
	 * @throws Refused        With stale_revision.
	 * @throws StorageFailure When the database fails; everything is as before then.
	 */
	public function publish( string $key, int $lock_version, ?int $expected_revision ): StoredDefinition {
		$stored = $this->expect( $key, $lock_version, DefinitionStatus::Draft, DefinitionStatus::Published, DefinitionStatus::Paused );

		return $this->put_in_force( $stored, $expected_revision, $stored->draft );
	}

	/**
	 * Publish the content of an older revision as a new one. The draft stays as it is.
	 *
	 * @param int $expected_revision The published revision that the author has seen.
	 * @throws InvalidInput When today's rules do not allow the old content any more.
	 * @throws Refused      With stale_revision, or invalid_reference when there is no such revision.
	 */
	public function rollback( string $key, int $lock_version, int $expected_revision, int $to_revision ): StoredDefinition {
		$stored = $this->expect( $key, $lock_version, DefinitionStatus::Published, DefinitionStatus::Paused );
		$old    = $this->revisions->get( $stored->id, $to_revision );

		if ( null === $old ) {
			Refused::because( IssueCode::InvalidReference );
		}

		return $this->put_in_force( $stored, $expected_revision, $old->canonical_json() );
	}

	/**
	 * Take a published definition out of force for a while. A product that would lack a part without it cannot be bought
	 * until then: see References::hold().
	 */
	public function pause( string $key, int $lock_version ): StoredDefinition {
		return $this->change( $this->expect( $key, $lock_version, DefinitionStatus::Published ), array( 'status' => DefinitionStatus::Paused->value ) );
	}

	/**
	 * Let the products of a definition be sold without it, because something else completes them from now on. A published
	 * one is paused, and one that is out of force already does not hold them any more.
	 */
	public function release( string $key ): ?StoredDefinition {
		return $this->database->atomically(
			function () use ( $key ): ?StoredDefinition {
				$stored = $this->find( $key );

				if ( DefinitionStatus::Published === $stored?->status ) {
					$stored = $this->pause( $key, $stored->lock_version );
				}

				$this->references->leave( $key );

				return $stored;
			}
		);
	}

	public function resume( string $key, int $lock_version ): StoredDefinition {
		return $this->change( $this->expect( $key, $lock_version, DefinitionStatus::Paused ), array( 'status' => DefinitionStatus::Published->value ) );
	}

	/**
	 * Move a definition to the trash. Its revisions stay, because orders name them.
	 *
	 * Its hosts come from the index, so that a damaged revision can go as well. While one is in force it stops the sale
	 * of its hosts, and they would be sold without their choices afterwards; somebody has to pause it first.
	 *
	 * The look at the carts and the change are two steps. A statement that does both locks the sessions while it reads
	 * them, so on a large store nobody could store a cart for seconds. A request that has read the definition before
	 * would still store its cart afterwards. Such a cart is no loss: it meets the same as after a pause, cannot be paid
	 * for, and is as before when the definition is.
	 *
	 * @throws InUse   When it is published for a published product, or an open cart holds it.
	 * @throws Refused With stale_revision.
	 */
	public function trash( string $key, int $lock_version ): StoredDefinition {
		$stored  = $this->expect( $key, $lock_version, DefinitionStatus::Draft, DefinitionStatus::Published, DefinitionStatus::Paused );
		$host_id = DefinitionStatus::Published === $stored->status ? $this->usage->published_host( $this->references->targets( $key ) ) : null;

		if ( null !== $host_id || ( null !== $stored->published_revision && $this->usage->has_open_cart( $key ) ) ) {
			InUse::by( $host_id );
		}

		return $this->change( $stored, array( 'status' => DefinitionStatus::Trashed->value ) );
	}

	/** Take a definition out of the trash. It is not in force until somebody resumes or publishes it. */
	public function restore( string $key, int $lock_version ): StoredDefinition {
		$stored = $this->expect( $key, $lock_version, DefinitionStatus::Trashed );
		$status = null === $stored->published_revision ? DefinitionStatus::Draft : DefinitionStatus::Paused;

		return $this->change( $stored, array( 'status' => $status->value ) );
	}

	/**
	 * The first revision keeps the number in its document, so that an imported definition and the selections that
	 * name it stay valid. Every later one gets the next number.
	 *
	 * @throws InvalidInput With every reason why the document cannot be read, or when its number is too large.
	 */
	private function next_revision( StoredDefinition $stored, string $json ): Definition {
		$document = self::decode( $json );

		// Also a number whose document got lost is not used again: carts and orders name it.
		$latest = $this->revisions->latest( $stored->id ) ?? $stored->published_revision;

		if ( null !== $latest || ! isset( $document->revision ) ) {
			$document->revision = ( $latest ?? 0 ) + 1;
		}

		$definition = Definition::from_data( $document );

		if ( null === $latest && $definition->revision > self::MAX_FIRST_REVISION ) {
			InvalidInput::throw_if( array( new Issue( IssueCode::LimitExceeded, 'revision' ) ) );
		}

		return $definition;
	}

	/**
	 * Write revision and index, then move the pointer, all in one transaction.
	 */
	private function put_in_force( StoredDefinition $stored, ?int $expected_revision, string $json ): StoredDefinition {
		if ( $stored->published_revision !== $expected_revision ) {
			Refused::because( IssueCode::StaleRevision );
		}

		$definition = $this->next_revision( $stored, $json );
		InvalidInput::throw_if( ( new Publication() )->check( $definition ) );

		self::note_publication();
		++self::$changes;

		$this->database->atomically(
			function () use ( $stored, $definition ): void {
				$table = Database::table( 'definitions' );

				// A simultaneous change waits here for this one, and then finds another lock version.
				if ( (int) $this->database->value( 'SELECT lock_version FROM %i WHERE id = %d FOR UPDATE', $table, $stored->id ) !== $stored->lock_version ) {
					Refused::because( IssueCode::StaleRevision );
				}

				$this->revisions->add( $stored->id, $definition );
				$this->references->add( $stored->id, $definition );

				// WordPress reconnects silently, which would lose the rows above. The pointer moves only to a revision that exists.
				$moved = $this->database->run(
					'UPDATE %i SET published_revision = %d, status = %s, preset = %s, priority = %d, lock_version = lock_version + 1, updated_at = %s, updated_by = %d
					WHERE id = %d AND lock_version = %d AND EXISTS ( SELECT 1 FROM %i WHERE definition_id = %d AND revision = %d )',
					$table,
					$definition->revision,
					DefinitionStatus::Published->value,
					$definition->preset,
					$definition->priority,
					Database::date( Clock::now() ),
					get_current_user_id(),
					$stored->id,
					$stored->lock_version,
					Database::table( 'revisions' ),
					$stored->id,
					$definition->revision
				);

				if ( 1 !== $moved ) {
					throw new StorageFailure( 'The new revision was lost before it was published.' );
				}

				$this->references->delete_older( $stored->id, $definition->revision );
				$this->references->enter( $stored->key, $definition->scope() );
			}
		);

		return $this->reload( $stored->key, $stored->lock_version + 1 );
	}

	/**
	 * The definition as the author has seen it.
	 *
	 * @throws Refused With stale_revision when it has changed, is gone, or is in another status.
	 */
	private function expect( string $key, int $lock_version, DefinitionStatus ...$statuses ): StoredDefinition {
		$stored = $this->find( $key );

		if ( null === $stored || $stored->lock_version !== $lock_version || ! in_array( $stored->status, $statuses, true ) ) {
			Refused::because( IssueCode::StaleRevision );
		}

		return $stored;
	}

	/**
	 * Compare the lock version and write, in one statement. What starts or ends to be in force is noted with it.
	 *
	 * @param array<string, int|string> $columns
	 */
	private function change( StoredDefinition $stored, array $columns ): StoredDefinition {
		$columns['lock_version'] = $stored->lock_version + 1;
		$columns['updated_at']   = Database::date( Clock::now() );
		$columns['updated_by']   = get_current_user_id();
		$expected                = array(
			'id'           => $stored->id,
			'lock_version' => $stored->lock_version,
		);

		++self::$changes;

		$this->database->atomically(
			function () use ( $stored, $columns, $expected ): void {
				if ( 1 !== $this->database->update( 'definitions', $columns, $expected ) ) {
					Refused::because( IssueCode::StaleRevision );
				}

				$status = $columns['status'] ?? $stored->status->value;

				if ( $status !== $stored->status->value && DefinitionStatus::Published->value === $status ) {
					$this->references->enter( $stored->key );
				} elseif ( $status !== $stored->status->value && DefinitionStatus::Published === $stored->status ) {
					$this->references->hold( $stored->key, (int) $stored->published_revision );
				}
			}
		);

		return $this->reload( $stored->key, $stored->lock_version + 1 );
	}

	/**
	 * The definition after a change. When somebody else changed it right after, it still has the lock version of this
	 * change, so that the next one of this author is refused.
	 */
	private function reload( string $key, int $lock_version ): StoredDefinition {
		$stored = $this->find( $key ) ?? throw new StorageFailure( 'The definition is gone.' );

		return $stored->lock_version === $lock_version ? $stored : new StoredDefinition( ...array_replace( get_object_vars( $stored ), array( 'lock_version' => $lock_version ) ) );
	}

	/**
	 * The columns that a draft decides.
	 *
	 * @return array{definition_key: string, title: string, draft: string, preset: string, priority: int}
	 */
	private static function describe( string $title, string $draft ): array {
		$document = self::decode( $draft );
		$key      = $document->id ?? null;
		$preset   = $document->preset ?? null;
		$priority = $document->priority ?? null;

		if ( ! is_string( $key ) || 1 !== preg_match( '/^[A-Za-z][A-Za-z0-9_-]{0,63}$/D', $key ) ) {
			InvalidInput::throw_if( array( new Issue( IssueCode::MalformedInput, 'id' ) ) );
		}

		if ( mb_strlen( $title ) > self::MAX_TITLE ) {
			InvalidInput::throw_if( array( new Issue( IssueCode::LimitExceeded, 'title' ) ) );
		}

		return array(
			'definition_key' => (string) $key,
			'title'          => $title,
			'draft'          => $draft,
			'preset'         => is_string( $preset ) && 1 === preg_match( '/^[a-z]{1,20}$/D', $preset ) ? $preset : '',
			'priority'       => is_int( $priority ) ? $priority : 0,
		);
	}

	private static function decode( string $json ): stdClass {
		$document = Json::decode( $json, null, DefinitionReader::MAX_DEPTH );

		return $document instanceof stdClass ? $document : InvalidInput::refuse( IssueCode::MalformedInput );
	}
}
