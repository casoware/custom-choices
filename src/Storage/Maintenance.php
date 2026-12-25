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

	/** Goes on with the removal, after a part of it or after a failure. */
	public const SWEEP = 'cwchoice_sweep';

	private const GROUP = 'casoware-custom-choices';

	/** Rows of one statement, and statements of one action. */
	private const ROWS  = 1000;
	private const STEPS = 20;

	public function __construct(
		private Migrator $migrator,
		private Requests $requests,
		private Leases $leases,
		private References $references,
		private Repair $repair,
	) {}

	/**
	 * Bring the tables up to date and add the hooks. A failed migration does not stop the plugin: its guards keep
	 * working, a purchase that needs the tables fails, and Repair tries again after a while.
	 */
	public function register(): void {
		$this->repair->register();

		if ( ! $this->migrator->is_current() && ! Repair::is_waiting() ) {
			// A table that was just created is empty. Until it is filled, purchases read the documents.
			add_action( 'init', array( self::class, 'start_index' ), 20 );

			try {
				$this->migrator->migrate();
			} catch ( StorageFailure $error ) {
				Repair::suspect();
				wc_get_logger()->critical( 'The tables could not be updated: ' . $error->getMessage(), array( 'source' => self::GROUP ) );
			}
		}

		add_action( self::CLEANUP, array( $this, 'clean_up' ) );
		add_action( self::SWEEP, array( $this, 'remove_expired' ) );
		add_action( self::INDEX, array( $this, 'rebuild_index' ) );
		add_action( 'action_scheduler_ensure_recurring_actions', array( self::class, 'schedule' ) );
		add_filter( 'wpmu_drop_tables', array( self::class, 'add_tables' ) );

		// WooCommerce has just given the cart of the guest to the customer.
		add_action( 'woocommerce_guest_session_to_user_id', array( $this, 'follow_login' ), 10, 2 );
	}

	public function clean_up(): void {
		$this->repair->look( true );
		self::start_index();
		$this->remove_expired();
	}

	/** Remove requests and leases that have expired. What is left after a while is for the next action. */
	public function remove_expired(): void {
		$next = null;

		foreach ( array( $this->requests->delete_expired( ... ), $this->leases->delete_expired( ... ) ) as $delete ) {
			try {
				$steps = self::STEPS;

				while ( self::ROWS === $delete( self::ROWS ) ) {
					if ( 0 === --$steps ) {
						$next ??= 0;
						break;
					}
				}
			} catch ( StorageFailure $error ) {
				$next = HOUR_IN_SECONDS;
				wc_get_logger()->error( 'Expired rows could not be removed: ' . $error->getMessage(), array( 'source' => self::GROUP ) );
			}
		}

		if ( null !== $next ) {
			as_unschedule_all_actions( self::SWEEP, array(), self::GROUP );
			as_schedule_single_action( Clock::now()->getTimestamp() + $next, self::SWEEP, array(), self::GROUP );
		}
	}

	/** A login must not fail because of this. */
	public function follow_login( mixed $guest_id, mixed $user_id ): void {
		if ( ! Definitions::were_published() ) {
			return;
		}

		try {
			$this->requests->move( Requests::session_hash( (string) $guest_id ), Requests::session_hash( (string) $user_id ) );
		} catch ( StorageFailure $error ) {
			wc_get_logger()->error( 'The cart operations of a guest were not found again after the login: ' . $error->getMessage(), array( 'source' => self::GROUP ) );
		}
	}

	public static function start_index(): void {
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

	public static function is_scheduled(): bool {
		return function_exists( 'as_has_scheduled_action' ) && as_has_scheduled_action( self::CLEANUP, array(), self::GROUP );
	}

	public static function unschedule(): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			// Every action of the plugin is in the group, also those of other modules.
			as_unschedule_all_actions( '', array(), self::GROUP );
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
