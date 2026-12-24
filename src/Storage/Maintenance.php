<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Storage;

use Casoware\CustomChoices\Clock;

/**
 * The hooks of the storage: tables that fit the code, and a daily job that removes what has expired and compares the
 * index with the documents.
 */
final readonly class Maintenance {
	public const CLEANUP = 'cwchoice_cleanup';

	/** One part of the index. The next one is an action of its own, so that none runs long. */
	public const INDEX = 'cwchoice_index';

	private const GROUP = 'casoware-custom-choices';

	public function __construct(
		private Migrator $migrator,
		private Requests $requests,
		private Leases $leases,
		private References $references,
	) {}

	/**
	 * Bring the tables up to date and add the hooks. A failed migration does not stop the plugin: its guards keep
	 * working, a purchase that needs the tables fails, and the next request tries again.
	 */
	public function register(): void {
		// A table that was just created is empty. Until it is filled, purchases read the documents.
		if ( ! $this->migrator->is_current() ) {
			add_action( 'init', array( $this, 'start_index' ), 20 );
		}

		try {
			$this->migrator->migrate();
		} catch ( StorageFailure $error ) {
			wc_get_logger()->critical( 'The tables could not be updated: ' . $error->getMessage(), array( 'source' => self::GROUP ) );
		}

		add_action( self::CLEANUP, array( $this, 'clean_up' ) );
		add_action( self::INDEX, array( $this, 'rebuild_index' ) );
		add_action( 'action_scheduler_ensure_recurring_actions', array( self::class, 'schedule' ) );
		add_filter( 'wpmu_drop_tables', array( self::class, 'add_tables' ) );
	}

	public function clean_up(): void {
		$this->requests->delete_expired();
		$this->leases->delete_expired();
		$this->start_index();
	}

	public function start_index(): void {
		as_enqueue_async_action( self::INDEX, array( 0 ), self::GROUP, true );
	}

	/**
	 * @param int $after ID of the last definition of the part before.
	 */
	public function rebuild_index( int $after ): void {
		$report = $this->references->rebuild( $after );

		foreach ( $report->damaged as $key ) {
			wc_get_logger()->critical( "The published revision of the definition $key is damaged. Its products cannot be bought while it is in force. Publish it again or roll it back.", array( 'source' => self::GROUP ) );
		}

		if ( null !== $report->next ) {
			as_enqueue_async_action( self::INDEX, array( $report->next ), self::GROUP );
		}
	}

	/** Action Scheduler asks for this once a day; activation does it at once. */
	public static function schedule(): void {
		if ( function_exists( 'as_schedule_recurring_action' ) && ! as_has_scheduled_action( self::CLEANUP, array(), self::GROUP ) ) {
			as_schedule_recurring_action( Clock::now()->getTimestamp() + DAY_IN_SECONDS, DAY_IN_SECONDS, self::CLEANUP, array(), self::GROUP, true );
		}
	}

	public static function unschedule(): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::CLEANUP, array(), self::GROUP );
			as_unschedule_all_actions( self::INDEX );
		}
	}

	/**
	 * WordPress drops these tables when it deletes a site of a network.
	 *
	 * @param array<string> $tables
	 * @return array<string>
	 */
	public static function add_tables( array $tables ): array {
		return array_merge( $tables, array_map( Database::table( ... ), Schema::TABLES ) );
	}
}
