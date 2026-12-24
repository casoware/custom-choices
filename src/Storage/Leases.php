<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Storage;

use Casoware\CustomChoices\Clock;
use Casoware\CustomChoices\Engine\IssueCode;
use Closure;

/**
 * Named locks that end by themselves, so that a process that dies blocks others only for a while.
 *
 * They use a connection of their own. On the connection of the site, a surrounding transaction would hide the
 * lease from others until it commits and would undo it in a rollback; and with an older snapshot MariaDB would
 * answer a taken lease by rolling that transaction back.
 */
final class Leases {
	/** Microseconds between two attempts. */
	private const PAUSE = 100_000;

	private const ATTEMPTS_PER_SECOND = 10;

	private ?Database $database = null;

	/** The name of the lease that guards the cart of a session; see Requests::session_hash(). */
	public static function session( string $session_hash ): string {
		return "session:$session_hash";
	}

	/**
	 * Hold a lease while the work runs.
	 *
	 * @template T
	 * @param int               $seconds Life of the lease. Work that may take longer calls extend().
	 * @param int               $wait    Seconds to wait for another holder.
	 * @param Closure(Lease): T $work
	 * @return T
	 * @throws Refused With lease_busy when another holder keeps the lease.
	 */
	public function hold( string $name, int $seconds, int $wait, Closure $work ): mixed {
		$lease = $this->acquire( $name, $seconds, $wait );

		if ( null === $lease ) {
			Refused::because( IssueCode::LeaseBusy );
		}

		try {
			return $work( $lease );
		} finally {
			$this->release( $lease );
		}
	}

	/**
	 * Take a lease that is free or has expired. Null when another holder keeps it. A lease is not reentrant.
	 */
	public function acquire( string $name, int $seconds, int $wait = 0 ): ?Lease {
		$lease = new Lease( $name, bin2hex( random_bytes( 16 ) ) );

		// Attempts are counted instead of timed, because a test can hold the clock still.
		$left = $wait * self::ATTEMPTS_PER_SECOND;

		while ( ! $this->take( $lease, $seconds ) ) {
			if ( $left <= 0 ) {
				return null;
			}

			usleep( self::PAUSE );
			--$left;
		}

		return $lease;
	}

	/**
	 * Let the lease end this many seconds from now.
	 *
	 * @return bool False when it expired and somebody else took it: stop, and write nothing more.
	 */
	public function extend( Lease $lease, int $seconds ): bool {
		$this->database()->run( 'UPDATE %i SET expires_at = %s WHERE name = %s AND owner = %s', Database::table( 'locks' ), self::end( $seconds ), $lease->name, $lease->owner );

		return $this->is_held( $lease );
	}

	/** Give the lease back. A lease that somebody else took over stays theirs. */
	public function release( Lease $lease ): void {
		try {
			$this->database()->run( 'DELETE FROM %i WHERE name = %s AND owner = %s', Database::table( 'locks' ), $lease->name, $lease->owner );
		} catch ( StorageFailure ) {
			// The work is done and must not look failed. The lease expires by itself.
		}
	}

	/**
	 * Remove the leases of processes that died.
	 *
	 * @param int $most See Requests::delete_expired().
	 */
	public function delete_expired( int $most ): int {
		return $this->database()->run( 'DELETE FROM %i WHERE expires_at < %s ORDER BY expires_at LIMIT %d', Database::table( 'locks' ), Database::date( Clock::now() ), $most );
	}

	/**
	 * One statement decides who gets the lease. It expires in the second after its last one, so that whole
	 * seconds never make it shorter than promised.
	 */
	private function take( Lease $lease, int $seconds ): bool {
		$now = Database::date( Clock::now() );
		$end = self::end( $seconds );

		try {
			$this->database()->run(
				'INSERT INTO %i (name, owner, expires_at) VALUES (%s, %s, %s)
				ON DUPLICATE KEY UPDATE owner = IF(expires_at < %s, %s, owner), expires_at = IF(expires_at < %s, %s, expires_at)',
				Database::table( 'locks' ),
				$lease->name,
				$lease->owner,
				$end,
				$now,
				$lease->owner,
				$now,
				$end
			);

			return $this->is_held( $lease );
		} catch ( StorageFailure $error ) {
			if ( $error->lost_a_race() ) {
				return false;
			}

			throw $error;
		}
	}

	/** Reads the owner, because the number of changed rows depends on the flags of the connection. */
	private function is_held( Lease $lease ): bool {
		return $this->database()->value( 'SELECT owner FROM %i WHERE name = %s', Database::table( 'locks' ), $lease->name ) === $lease->owner;
	}

	private static function end( int $seconds ): string {
		return Database::date( Clock::now()->modify( "+$seconds seconds" ) );
	}

	private function database(): Database {
		return $this->database ??= new Database( new SeparateConnection() );
	}
}
