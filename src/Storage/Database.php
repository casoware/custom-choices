<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Storage;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use mysqli;
use wpdb;

/**
 * Prepared statements on the tables of the current site. A statement that fails is an exception, never a value
 * that a caller can overlook.
 */
final readonly class Database {
	private const DATE = 'Y-m-d H:i:s';

	/** Error number of the server for a table that does not exist. Its message depends on the language. */
	private const NO_TABLE = 1146;

	public function __construct( private wpdb $connection ) {}

	/**
	 * The full name of a table of this plugin, for the placeholder %i. Ask for it each time: switch_to_blog()
	 * changes it.
	 */
	public static function table( string $name ): string {
		return self::store_table( "cwchoice_$name" );
	}

	/** The full name of a table of another plugin on the current site. */
	public static function store_table( string $name ): string {
		return $GLOBALS['wpdb']->prefix . $name;
	}

	/** Dates are stored in UTC and in whole seconds. */
	public static function date( DateTimeImmutable $moment ): string {
		return $moment->setTimezone( new DateTimeZone( 'UTC' ) )->format( self::DATE );
	}

	public static function moment( string $date ): DateTimeImmutable {
		return new DateTimeImmutable( $date, new DateTimeZone( 'UTC' ) );
	}

	/**
	 * Do something on each site of the network, or on the only site.
	 *
	 * @param Closure(): void $work
	 */
	public static function on_every_site( Closure $work ): void {
		if ( ! is_multisite() ) {
			$work();
			return;
		}

		$site_ids = get_sites(
			array(
				'fields' => 'ids',
				'number' => 0,
			)
		);

		foreach ( $site_ids as $site_id ) {
			switch_to_blog( $site_id );

			try {
				$work();
			} finally {
				restore_current_blog();
			}
		}
	}

	/**
	 * Run a statement and return the number of rows that it changed.
	 *
	 * @param literal-string $sql With the placeholders of wpdb::prepare(). Texts of people need insert() or
	 *                            update(): WordPress refuses them here, because the tables mix character sets.
	 */
	public function run( string $sql, int|string ...$values ): int {
		return $this->result( $this->connection->query( $this->connection->prepare( $sql, ...$values ) ) ); // phpcs:ignore WordPress.DB -- The one place that sends statements: $sql is a literal and is prepared here.
	}

	/**
	 * @param literal-string $sql
	 * @return list<array<string, string|null>>
	 */
	public function rows( string $sql, int|string ...$values ): array {
		$this->run( $sql, ...$values );

		return array_map( get_object_vars( ... ), array_values( (array) $this->connection->last_result ) );
	}

	/**
	 * The first column of the first row, or null.
	 *
	 * @param literal-string $sql
	 */
	public function value( string $sql, int|string ...$values ): ?string {
		$row = $this->rows( $sql, ...$values )[0] ?? array( null );

		return reset( $row );
	}

	/**
	 * @param string                         $table  Short name.
	 * @param array<string, int|string|null> $values By column.
	 * @return int The ID of the new row.
	 */
	public function insert( string $table, array $values ): int {
		$this->result( $this->connection->insert( self::table( $table ), $values, self::formats( $values ) ) );

		return $this->connection->insert_id;
	}

	/**
	 * @param string                         $table  Short name.
	 * @param array<string, int|string|null> $values By column.
	 * @param array<string, int|string>      $where  Values that the row has to have.
	 * @return int The number of changed rows.
	 */
	public function update( string $table, array $values, array $where ): int {
		return $this->result( $this->connection->update( self::table( $table ), $values, $where, self::formats( $values ), self::formats( $where ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Own tables; a compare-and-swap must not read a cache.
	}

	/**
	 * Do everything or nothing. Work that calls this again inside of it gets a savepoint: when it fails, the caller can
	 * catch that and go on, and the outermost call decides about all of it. Any other open transaction is committed
	 * first.
	 *
	 * When the server has ended the transaction, as after a deadlock, no write in it is accepted any more, and the
	 * outermost call throws even when somebody has caught the error.
	 *
	 * @template T
	 * @param Closure(): T $work
	 * @return T
	 */
	public function atomically( Closure $work ): mixed {
		return Transaction::run( $this->connection, $work );
	}

	private function result( int|bool $result ): int {
		if ( false === $result ) {
			$link = $this->connection->__get( 'dbh' );

			if ( $link instanceof mysqli && self::NO_TABLE === $link->errno ) {
				Repair::suspect();
			}

			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- For the log; whoever shows it escapes it.
			throw new StorageFailure( '' === $this->connection->last_error ? 'The database did not accept the statement.' : $this->connection->last_error );
		}

		return (int) $result;
	}

	/**
	 * @param array<string, int|string|null> $values
	 * @return list<string>
	 */
	private static function formats( array $values ): array {
		return array_map( static fn( int|string|null $value ): string => is_int( $value ) ? '%d' : '%s', array_values( $values ) );
	}
}
