<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Storage;

use Closure;
use mysqli;
use Throwable;
use wpdb;

/**
 * The database transaction that is open, and the calls inside of it. See Database::atomically().
 *
 * The server can end a transaction by itself: a deadlock takes back everything and drops the savepoints, a lost
 * connection too, and a statement such as CREATE TABLE commits. What is written after that would be kept one by one.
 * So the transaction is watched while it is open. The error number does not say what is left of it: a lock wait
 * timeout undoes one statement, or everything, as the server is set up. Whether a savepoint is still there does.
 *
 * Once a transaction is lost, it stays lost, whoever catches the error: every further write in it is refused, and the
 * outermost call fails.
 */
final class Transaction {
	/** Statements that change nothing. Anything else is a write. */
	private const HARMLESS = '/^\s*\(?\s*(?:SELECT|SHOW|DESCRIBE|DESC|EXPLAIN|SET|DO|ROLLBACK)\b/i';

	/** Statements that leave the transaction as it is when they succeed. */
	private const ORDINARY = '/^\s*\(?\s*(?:SELECT|SHOW|DESCRIBE|DESC|EXPLAIN|DO|INSERT|UPDATE|DELETE|REPLACE|SAVEPOINT|RELEASE|ROLLBACK\s+TO)\b/i';

	/** Errors of a connection that is not there any more. */
	private const GONE = array( 2006, 2013 );

	private static ?self $current = null;

	/** Calls inside the outermost one that are running. */
	private int $depth = 0;

	/** The connection that has the transaction. Null when there are no savepoints to rely on. */
	private ?mysqli $own = null;

	/** The connection that WordPress used last. Null after a statement that may have ended the transaction. */
	private mixed $seen = null;

	/** @var list<mysqli> Connections that WordPress has made since the start. */
	private array $later = array();

	/** Why the transaction is lost. */
	private ?StorageFailure $loss = null;

	/** The error that was on its way when the loss was noticed. */
	private ?Throwable $first = null;

	private function __construct( private readonly wpdb $connection ) {}

	/** Whether what this request reads now may still be taken back. */
	public static function is_open(): bool {
		return null !== self::$current;
	}

	/**
	 * @template T
	 * @param Closure(): T $work
	 * @return T
	 */
	public static function run( wpdb $connection, Closure $work ): mixed {
		if ( null !== self::$current ) {
			return self::$current->inner( $work );
		}

		self::$current = new self( $connection );

		try {
			return self::$current->outermost( $work );
		} finally {
			self::$current = null;
		}
	}

	/**
	 * @template T
	 * @param Closure(): T $work
	 * @return T
	 */
	private function outermost( Closure $work ): mixed {
		$error = null;

		try {
			$this->start();
			$result = $work();
			$this->commit();
		} catch ( Throwable $thrown ) {
			$error = $thrown;
			$this->look( $thrown );
			$this->stop_watching();
			wc_transaction_query( 'rollback' );
		} finally {
			$this->stop_watching();
			array_map( static fn( mysqli $later ): bool => self::send( $later, 'SET SESSION TRANSACTION READ WRITE' ), $this->later );
		}

		if ( null !== $this->loss ) {
			$how   = $this->own === $this->connection->__get( 'dbh' ) ? '' : ' WordPress had to connect again.';
			$other = $error === $this->loss || $error === $this->first ? '' : " Then: {$error->getMessage()}";
			wc_get_logger()->error( "The database lost a transaction, and nothing of it was kept: {$this->loss->getMessage()}$how$other", array( 'source' => 'casoware-custom-choices' ) );

			// What was reported first is what went wrong. Everything after it is a consequence.
			throw $error === $this->first ? $error : $this->loss; // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Whoever shows it escapes it.
		}

		if ( null !== $error ) {
			throw $error;
		}

		return $result;
	}

	/**
	 * @template T
	 * @param Closure(): T $work
	 * @return T
	 */
	private function inner( Closure $work ): mixed {
		$this->look();
		$this->refuse_if_lost();
		++$this->depth;

		try {
			$this->set_savepoint( "cwchoice_$this->depth" );
			$this->set_savepoint( $this->probe() );
			$result = $work();

			// It is gone when the server has ended the transaction, and with it everything since the start.
			if ( null !== $this->own && ! self::send( $this->own, "RELEASE SAVEPOINT cwchoice_$this->depth" ) ) {
				$this->lose();
			}

			if ( null !== $this->loss ) {
				throw $this->loss;
			}

			return $result;
		} catch ( Throwable $error ) {
			if ( null === $this->loss && ( null === $this->own || ! self::send( $this->own, "ROLLBACK TO SAVEPOINT cwchoice_$this->depth" ) ) ) {
				$this->lose( $error );
			}

			throw $error;
		} finally {
			--$this->depth;
		}
	}

	private function start(): void {
		wc_transaction_query( 'start' );

		$connection = $this->connection->__get( 'dbh' );
		$this->seen = $connection;

		// A store can switch transactions off. An inner call that fails then cannot be undone, and counts as a loss.
		if ( $connection instanceof mysqli && true === constant( 'WC_USE_TRANSACTIONS' ) ) {
			if ( '' !== $this->connection->last_error ) {
				throw new StorageFailure( $this->connection->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- See above.
			}

			$this->own = $connection;
			$this->set_savepoint( $this->probe() );
		}

		add_filter( 'query', array( $this, 'watch' ), PHP_INT_MIN );
		add_filter( 'incompatible_sql_modes', array( $this, 'restrain' ) );
	}

	private function commit(): void {
		if ( null === $this->loss && null !== $this->own && ! self::send( $this->own, "RELEASE SAVEPOINT {$this->probe()}" ) ) {
			$this->lose();
		}

		if ( null !== $this->loss ) {
			throw $this->loss;
		}

		// From here on it is not lost, but kept or not.
		$own       = $this->own;
		$this->own = null;
		$this->stop_watching();
		wc_transaction_query( 'commit' );

		if ( null === $own ) {
			return;
		}

		if ( '' !== $this->connection->last_error ) {
			throw new StorageFailure( $this->connection->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- See above.
		}

		// WordPress repeats the statement on a new connection, where there is nothing to commit.
		if ( $own !== $this->connection->__get( 'dbh' ) ) {
			throw new StorageFailure( 'The connection to the database was lost at the end of the transaction. It may have been kept or not.' );
		}
	}

	/**
	 * Before each statement of the request, also those of WordPress and of other plugins, whose errors nobody throws.
	 *
	 * @throws StorageFailure When it would write although the transaction is lost.
	 */
	public function watch( mixed $sql ): mixed {
		$this->look();

		if ( ! is_string( $sql ) || 1 !== preg_match( self::HARMLESS, $sql ) ) {
			$this->refuse_if_lost();
		}

		if ( ! is_string( $sql ) || 1 !== preg_match( self::ORDINARY, $sql ) ) {
			$this->seen = null;
		}

		return $sql;
	}

	/**
	 * WordPress asks for this whenever it has connected. It then repeats the statement that failed, which would be kept
	 * by itself. So a connection that is made in the middle of a transaction may not write before its end.
	 */
	public function restrain( mixed $modes ): mixed {
		$new = $this->connection->__get( 'dbh' );

		if ( $new instanceof mysqli && $new !== $this->own && self::send( $new, 'SET SESSION TRANSACTION READ ONLY' ) ) {
			$this->later[] = $new;
		}

		return $modes;
	}

	private function stop_watching(): void {
		remove_filter( 'query', array( $this, 'watch' ), PHP_INT_MIN );
		remove_filter( 'incompatible_sql_modes', array( $this, 'restrain' ) );
	}

	/**
	 * Find out whether the transaction is still there, when the last statement failed or may have ended it, or the
	 * connection is another one.
	 */
	private function look( ?Throwable $error = null ): void {
		$now = $this->connection->__get( 'dbh' );

		if ( null !== $this->loss || null === $this->own || ( '' === $this->connection->last_error && $now === $this->seen ) ) {
			return;
		}

		$this->seen = $now;

		if ( ! self::send( $this->own, "RELEASE SAVEPOINT {$this->probe()}" ) ) {
			$this->lose( $error );
		} else {
			$this->set_savepoint( $this->probe() );
		}
	}

	/** The latest savepoint of the running call. Releasing it tells whether it was there, and undoes nothing. */
	private function probe(): string {
		return "cwchoice_probe_$this->depth";
	}

	private function lose( ?Throwable $error = null ): void {
		$this->first = $error;
		$this->loss  = $error instanceof StorageFailure ? $error : new StorageFailure( $this->reason(), 0, $error );
	}

	private function reason(): string {
		$is_gone = $this->own !== $this->connection->__get( 'dbh' ) || ( null !== $this->own && in_array( mysqli_errno( $this->own ), self::GONE, true ) ); // phpcs:ignore WordPress.DB.RestrictedFunctions -- WordPress does not tell it.

		return match ( true ) {
			$is_gone                             => 'The connection to the database was lost.',
			'' !== $this->connection->last_error => $this->connection->last_error,
			default                              => 'Another statement ended the transaction.',
		};
	}

	/**
	 * @throws StorageFailure With the loss as its cause.
	 */
	private function refuse_if_lost(): void {
		if ( null !== $this->loss ) {
			throw new StorageFailure( "Nothing more is written in a lost transaction: {$this->loss->getMessage()}", 0, $this->loss ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- See above.
		}
	}

	private function set_savepoint( string $name ): void {
		if ( null !== $this->own && ! self::send( $this->own, "SAVEPOINT $name" ) ) {
			$this->lose();
			$this->refuse_if_lost();
		}
	}

	/** Directly, because WordPress would connect again and repeat the statement there. */
	private static function send( mysqli $connection, string $sql ): bool {
		return false !== @mysqli_query( $connection, $sql ); // phpcs:ignore WordPress.DB, WordPress.PHP.NoSilencedErrors -- Only literals and numbers; a closed connection warns.
	}
}
