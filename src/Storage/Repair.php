<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Storage;

use Casoware\CustomChoices\Clock;
use Casoware\CustomChoices\Engine\Definition\Scope;
use Closure;

/**
 * Finds out what is wrong with the tables, makes missing ones again, and remembers what it could not solve.
 *
 * Tables get lost when somebody restores or copies a store with a tool that skips unknown ones, and are never there
 * when the user of the database may not create any. A healthy store pays nothing for this: only an error, the daily
 * job, an activation, or a screen for staff while something is wrong leads here.
 *
 * It cannot bring back what was in a table. Which definitions are gone, InForce still knows.
 */
final class Repair {
	/** Only there while something is wrong. Loaded with every request. */
	public const OPTION = 'cwchoice_trouble';

	/** Seconds before a request looks again at what could not be solved. */
	private const PAUSE = 600;

	private static bool $is_suspected = false;

	private readonly References $references;

	public function __construct( private readonly Database $database, private readonly Migrator $migrator ) {
		$this->references = new References( $database );
	}

	/** Something could not be read, or was not there. The end of the request looks at it, when no transaction is open. */
	public static function suspect(): void {
		self::$is_suspected = true;
	}

	/** Whether definitions that were in force are missing in the tables. Costs nothing. */
	public static function is_lost(): bool {
		return self::state()['lost'];
	}

	/** Whether somebody has looked at the trouble a moment ago. Costs nothing. */
	public static function is_waiting(): bool {
		return self::state()['retry'] > Clock::now()->getTimestamp();
	}

	/** Whether staff have to know about something. Costs nothing. */
	public static function is_needed(): bool {
		return isset( wp_load_alloptions()[ self::OPTION ] );
	}

	public function register(): void {
		// After WooCommerce has written the session of the shopper.
		add_action( 'shutdown', array( $this, 'finish' ), 1000 );
	}

	/** Once per request, however many statements have failed, and not in every request. */
	public function finish(): void {
		if ( self::$is_suspected && ! self::is_waiting() ) {
			$this->look();
		}
	}

	/**
	 * Find out how the tables are, and make missing ones.
	 *
	 * @param bool $is_urgent Try to make them also when the database has refused it a moment ago.
	 */
	public function look( bool $is_urgent = false ): void {
		$is_silent = $GLOBALS['wpdb']->suppress_errors( true );

		try {
			if ( $is_urgent || ! self::is_waiting() ) {
				$this->restore_tables();
			}

			$broken = $this->broken();
			self::remember( $broken, $this->has_lost( array() === $broken ) );
		} catch ( StorageFailure $error ) {
			self::log( 'The tables could not be checked: ' . $error->getMessage() );
		} finally {
			$GLOBALS['wpdb']->suppress_errors( $is_silent );
			// What failed in here was known before.
			self::$is_suspected = false;
		}
	}

	/**
	 * The tables that are missing or cannot be read, as of the last look.
	 *
	 * @return list<string> Full names.
	 */
	public static function broken_tables(): array {
		return self::state()['broken'];
	}

	/**
	 * The definitions that were in force and that nobody can sell now.
	 *
	 * @return array<string, Scope> By key.
	 */
	public function lost(): array {
		return self::is_needed() ? $this->references->lost() : array();
	}

	/**
	 * Give up what is lost: its products are sold without choices from now on. A definition of which only the
	 * published revision is gone is paused, so that somebody can publish its draft again.
	 *
	 * @param Closure(string): void $pause Takes a definition out of force that is still in the table.
	 */
	public function give_up( Closure $pause ): void {
		foreach ( array_keys( $this->lost() ) as $key ) {
			try {
				$pause( $key );
			} catch ( StorageFailure | Refused ) {
				// Without its table there is nothing to pause, and somebody else may have done it.
			}

			$this->references->leave( $key );
			wc_get_logger()->warning( "The definition $key was given up. Its products are sold without its choices.", array( 'source' => 'casoware-custom-choices' ) );
		}

		$this->look( true );
	}

	private function restore_tables(): void {
		$missing = $this->migrator->missing();

		if ( array() === $missing && $this->migrator->is_current() ) {
			return;
		}

		try {
			// Another process may be at it. Then the next look finds the tables.
			if ( $this->migrator->repair() && array() !== $missing ) {
				self::log( 'Tables were missing and were made again, empty: ' . implode( ', ', $missing ) . '.' );
				Maintenance::start_index();
			}
		} catch ( StorageFailure $error ) {
			self::log( 'The tables could not be made: ' . $error->getMessage() );
		}
	}

	/**
	 * @return list<string>
	 */
	private function broken(): array {
		$broken = $this->migrator->missing();

		foreach ( array_diff( array_map( Database::table( ... ), Schema::TABLES ), $broken ) as $table ) {
			try {
				$this->database->run( 'SELECT 1 FROM %i LIMIT 1', $table );
			} catch ( StorageFailure ) {
				$broken[] = $table;
			}
		}

		return $broken;
	}

	/**
	 * Whether definitions are missing that were in force. Notes the ones that are there on the way.
	 *
	 * @param bool $is_readable Whether every table can be read.
	 */
	private function has_lost( bool $is_readable ): bool {
		// The option may have gone with an older backup, or a cache may not know it.
		if ( $is_readable && ! Definitions::were_published() && null !== $this->database->value( 'SELECT id FROM %i WHERE published_revision IS NOT NULL LIMIT 1', Database::table( 'definitions' ) ) ) {
			Definitions::note_publication();
		}

		if ( ! Definitions::were_published() ) {
			return false;
		}

		if ( $is_readable ) {
			$this->references->write_down();
		}

		return array() !== $this->references->lost();
	}

	/**
	 * @param list<string> $broken
	 */
	private static function remember( array $broken, bool $lost ): void {
		if ( array() === $broken && ! $lost ) {
			if ( self::is_needed() ) {
				delete_option( self::OPTION );
			}

			return;
		}

		$retry = self::is_waiting() ? self::state()['retry'] : Clock::now()->getTimestamp() + self::PAUSE;
		$state = compact( 'retry', 'broken', 'lost' );

		if ( self::state() !== $state ) {
			update_option( self::OPTION, $state, true );
		}
	}

	/**
	 * @return array{retry: int, broken: list<string>, lost: bool}
	 */
	private static function state(): array {
		$stored = self::is_needed() ? get_option( self::OPTION ) : array();
		$stored = is_array( $stored ) ? $stored : array();

		return array(
			'retry'  => (int) ( $stored['retry'] ?? 0 ),
			'broken' => array_values( array_filter( (array) ( $stored['broken'] ?? array() ), is_string( ... ) ) ),
			'lost'   => true === ( $stored['lost'] ?? null ),
		);
	}

	private static function log( string $text ): void {
		wc_get_logger()->critical( $text, array( 'source' => 'casoware-custom-choices' ) );
	}
}
