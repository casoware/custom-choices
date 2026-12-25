<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Storage;

use Closure;

/**
 * Brings the tables of the current site to the version that the code needs, and makes missing ones again.
 *
 * The option holds the number of the last finished step. A process that dies leaves that number, and the next
 * one continues after it.
 */
final readonly class Migrator {
	public const OPTION = 'cwchoice_schema';

	private const LEASE = 'migration';

	private const LEASE_SECONDS = 30;

	private const WAIT_SECONDS = 2;

	/** @var array<int, Closure(Database): void> */
	private array $steps;

	/**
	 * @param array<int, Closure(Database): void>|null $steps By version, ascending; the released ones by default.
	 */
	public function __construct( private Database $database, private Leases $leases, ?array $steps = null ) {
		$this->steps = $steps ?? Schema::steps();
	}

	/** Costs nothing: the option is loaded with every request. */
	public function is_current(): bool {
		return (int) get_option( self::OPTION, 0 ) >= array_key_last( $this->steps );
	}

	/**
	 * @return bool False when another process is still working on it.
	 * @throws StorageFailure When a step fails. The steps before it stay recorded.
	 */
	public function migrate(): bool {
		return $this->is_current() || $this->run( false );
	}

	/**
	 * The tables that are not there, whatever the option says.
	 *
	 * @return list<string> Full names.
	 */
	public function missing(): array {
		$names = array_map( Database::table( ... ), Schema::TABLES );
		$found = $this->database->rows( 'SELECT TABLE_NAME AS name FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ( %s' . str_repeat( ', %s', count( $names ) - 1 ) . ' )', ...$names );

		return array_values( array_diff( $names, array_column( $found, 'name' ) ) );
	}

	/**
	 * Run every step again, also those that are recorded. What is there stays as it is.
	 *
	 * @return bool False when another process is still working on it.
	 * @throws StorageFailure When a step fails.
	 */
	public function repair(): bool {
		return $this->run( true );
	}

	private function run( bool $is_repair ): bool {
		Schema::create_locks( $this->database );

		try {
			return $this->leases->hold( self::LEASE, self::LEASE_SECONDS, self::WAIT_SECONDS, fn( Lease $lease ): bool => $this->run_steps( $lease, $is_repair ) );
		} catch ( Refused ) {
			return false;
		}
	}

	private function run_steps( Lease $lease, bool $is_repair ): bool {
		// Another process may have finished the work while this one waited, and caches may not know.
		wp_cache_delete_multiple( array( self::OPTION, 'alloptions', 'notoptions' ), 'options' );
		$version = (int) get_option( self::OPTION, 0 );

		foreach ( $this->steps as $number => $step ) {
			if ( $number <= $version && ! $is_repair ) {
				continue;
			}

			if ( ! $this->leases->extend( $lease, self::LEASE_SECONDS ) ) {
				return false;
			}

			$step( $this->database );

			if ( $number > $version ) {
				update_option( self::OPTION, (string) $number, true );
			}
		}

		if ( $is_repair ) {
			Schema::skip_used_ids( $this->database );
		}

		return true;
	}
}
