<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Storage;

use Casoware\CustomChoices\Clock;

/**
 * The hooks of the storage: tables that fit the code, and a daily job that removes what has expired.
 */
final readonly class Maintenance {
	public const CLEANUP = 'cwchoice_cleanup';

	private const GROUP = 'casoware-custom-choices';

	public function __construct(
		private Migrator $migrator,
		private Requests $requests,
		private Leases $leases,
	) {}

	/**
	 * Bring the tables up to date and add the hooks. A failed migration does not stop the plugin: its guards keep
	 * working, a purchase that needs the tables fails, and the next request tries again.
	 */
	public function register(): void {
		try {
			$this->migrator->migrate();
		} catch ( StorageFailure $error ) {
			wc_get_logger()->critical( 'The tables could not be updated: ' . $error->getMessage(), array( 'source' => self::GROUP ) );
		}

		add_action( self::CLEANUP, array( $this, 'clean_up' ) );
		add_action( 'action_scheduler_ensure_recurring_actions', array( self::class, 'schedule' ) );
		add_filter( 'wpmu_drop_tables', array( self::class, 'add_tables' ) );
	}

	public function clean_up(): void {
		$this->requests->delete_expired();
		$this->leases->delete_expired();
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
