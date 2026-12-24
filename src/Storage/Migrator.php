<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Storage;

use Closure;

/**
 * Brings the tables of the current site to the version that the code needs.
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
		if ( $this->is_current() ) {
			return true;
		}

		Schema::create_locks( $this->database );

		try {
			return $this->leases->hold( self::LEASE, self::LEASE_SECONDS, self::WAIT_SECONDS, $this->run_steps( ... ) );
		} catch ( Refused ) {
			return false;
		}
	}

	private function run_steps( Lease $lease ): bool {
		// Another process may have finished the work while this one waited, and caches may not know.
		wp_cache_delete_multiple( array( self::OPTION, 'alloptions', 'notoptions' ), 'options' );
		$version = (int) get_option( self::OPTION, 0 );

		foreach ( $this->steps as $number => $step ) {
			if ( $number <= $version ) {
				continue;
			}

			if ( ! $this->leases->extend( $lease, self::LEASE_SECONDS ) ) {
				return false;
			}

			$step( $this->database );
			update_option( self::OPTION, (string) $number, true );
		}

		return true;
	}
}
