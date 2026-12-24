<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Http;

use Casoware\CustomChoices\Engine\IssueCode;
use Casoware\CustomChoices\Storage\Database;
use Casoware\CustomChoices\Storage\Refused;
use Casoware\CustomChoices\Storage\StorageFailure;
use Casoware\CustomChoices\Tests\Support\DefinitionStore;
use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Throwable;
use wpdb;

/**
 * Transactions that the database ends by itself, on real connections. What they have written is read through a second
 * connection, which only sees what was kept.
 */
final class LostTransactionTest extends HttpTestCase {
	private const ROWS = array( 'before', 'inner', 'after', 'next' );

	private Database $database;

	private wpdb $other;

	protected function setUp(): void {
		$this->database = DefinitionStore::database();
		$this->other    = Tasks::connect();
		$GLOBALS['wpdb']->suppress_errors();
		$this->put( ...self::ROWS );
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb']->query( "DELETE FROM {$GLOBALS['wpdb']->options} WHERE option_name LIKE 'cwchoice_test_%'" );
		$GLOBALS['wpdb']->suppress_errors( false );
		wp_cache_flush();
		parent::tearDown();
	}

	public function test_an_inner_failure_is_undone_alone(): void {
		$this->database->atomically(
			function (): void {
				$this->write( 'before' );
				$this->catch(
					fn() => $this->database->atomically(
						function (): void {
						$this->write( 'inner' );
						throw new RuntimeException( 'No.' );
						}
					)
				);
				$this->write( 'after' );
			}
		);

		$this->assertSame( array( 'before', 'after' ), $this->kept() );
	}

	public function test_an_outer_failure_undoes_the_inner_success(): void {
		$error = $this->catch(
			fn() => $this->database->atomically(
				function (): void {
					$this->write( 'before' );
					$this->database->atomically( fn() => $this->write( 'inner' ) );
					throw new RuntimeException( 'No.' );
				}
			)
		);

		$this->assertSame( array( 'No.', array() ), array( $error?->getMessage(), $this->kept() ) );
		$this->assert_next_works();
	}

	/** By default, that undoes the statement alone, so the inner call fails and the outer one goes on. */
	public function test_a_lock_that_is_not_given_in_time_is_no_loss(): void {
		$GLOBALS['wpdb']->query( 'SET SESSION innodb_lock_wait_timeout = 1' );
		$this->other->query( 'START TRANSACTION' );
		$this->other->query( "UPDATE {$this->other->options} SET option_value = '7' WHERE option_name = 'cwchoice_test_next'" );
		$error = null;

		$this->database->atomically(
			function () use ( &$error ): void {
				$this->write( 'before' );
				$error = $this->catch( fn() => $this->database->atomically( fn() => array( $this->write( 'inner' ), $this->write( 'next' ) ) ) );
				$this->write( 'after' );
			}
		);

		$this->other->query( 'ROLLBACK' );
		$GLOBALS['wpdb']->query( 'SET SESSION innodb_lock_wait_timeout = DEFAULT' );
		$this->assertStringContainsString( 'Lock wait timeout', (string) $error?->getMessage() );
		$this->assertSame( array( 'before', 'after' ), $this->kept() );
	}

	/**
	 * @return array<string, array{bool}>
	 */
	public static function voices(): array {
		return array(
			'the statement throws'           => array( true ),
			'the statement fails in silence' => array( false ),
		);
	}

	#[DataProvider( 'voices' )]
	public function test_a_deadlock_ends_the_whole_transaction( bool $aloud ): void {
		$names = array( 'a', 'b' );
		$this->put( 'a', 'b', ...array_map( static fn( string $row ): string => "{$row}_a", array( 'before', 'after', 'next' ) ), ...array_map( static fn( string $row ): string => "{$row}_b", array( 'before', 'after', 'next' ) ) );
		$folder = sys_get_temp_dir() . '/' . uniqid( 'cwchoice', true );
		mkdir( $folder );
		$seen = array_combine(
			$names,
			Worker::together( array( new Worker( 'deadlock', array( $folder, 'a', 'b', $aloud ) ), new Worker( 'deadlock', array( $folder, 'b', 'a', $aloud ) ) ) )
		);
		array_map( static fn( string $name ): bool => unlink( "$folder/$name" ), $names );
		rmdir( $folder );

		$lost   = array_keys( array_filter( $seen, static fn( array $one ): bool => null !== $one['end'] ) );
		$winner = array_values( array_diff( $names, $lost ) );
		$this->assertCount( 1, $lost );
		$this->assertSame( array_fill_keys( array( 'thrown', 'second', 'end' ), null ) + array( 'next' => true ), $seen[ $winner[0] ] );

		$text = 'Deadlock found when trying to get lock; try restarting transaction';
		$this->assertSame( array( $text, $text, true ), array( $seen[ $lost[0] ]['thrown'], $seen[ $lost[0] ]['end'], $seen[ $lost[0] ]['next'] ) );
		$this->assertSame( "Nothing more is written in a lost transaction: $text", $seen[ $lost[0] ]['second'] );

		// The row of the loser that the winner wanted has one change, and none of the loser.
		$rows = array( 'a', 'b', "before_$lost[0]", "after_$lost[0]", "before_$winner[0]", "after_$winner[0]" );
		$this->assertSame( array( 'x', 'x', null, null, 'x', 'x' ), array_map( $this->value( ... ), $rows ) );
	}

	/**
	 * @return array<string, array{Closure(self): mixed, string}> What ends the transaction, and what is reported.
	 */
	public static function ends(): array {
		return array(
			'the connection is cut, and WordPress makes another' => array(
				static function ( self $test ): void {
					$test->cut();
				},
				'Cannot execute statement in a READ ONLY transaction',
			),
			'the connection is cut, and only something else fails' => array(
				static function ( self $test ): void {
					$test->cut();
					Refused::because( IssueCode::StaleRevision );
				},
				'connection to the database was lost',
			),
			'another plugin commits'               => array( static fn() => $GLOBALS['wpdb']->query( 'COMMIT' ), 'Another statement ended the transaction.' ),
			'another plugin takes everything back' => array( static fn() => $GLOBALS['wpdb']->query( 'ROLLBACK' ), 'Another statement ended the transaction.' ),
			'another plugin starts a transaction'  => array( static fn() => $GLOBALS['wpdb']->query( 'START TRANSACTION' ), 'Another statement ended the transaction.' ),
		);
	}

	/** @param Closure(self): mixed $end */
	#[DataProvider( 'ends' )]
	public function test_nothing_is_written_after_the_end( Closure $end, string $message ): void {
		$inner = null;
		$later = null;
		$error = $this->catch(
			function () use ( $end, &$inner, &$later ): void {
				$this->database->atomically(
					function () use ( $end, &$inner, &$later ): void {
						$inner = $this->catch(
							fn() => $this->database->atomically(
								function () use ( $end ): void {
									$end( $this );
									$this->write( 'inner' );
								}
							)
						);
						$later = $this->catch( fn() => $GLOBALS['wpdb']->query( "UPDATE {$GLOBALS['wpdb']->options} SET option_value = 'x' WHERE option_name = 'cwchoice_test_after'" ) );
					}
				);
			}
		);

		$this->assertInstanceOf( Throwable::class, $inner );
		$this->assertInstanceOf( StorageFailure::class, $error, 'Although somebody has caught the first one.' );
		$this->assertStringContainsString( $message, $error->getMessage() );
		$this->assertStringStartsWith( 'Nothing more is written in a lost transaction', (string) $later?->getMessage() );
		$this->assertSame( array(), $this->kept() );
		$this->assert_next_works();
	}

	/** The first error is the one that arrives, whatever the end of the connection adds to it. */
	public function test_a_refusal_stays_a_refusal(): void {
		$error = $this->catch(
			fn() => $this->database->atomically(
				fn() => $this->database->atomically(
					function (): void {
						$this->write( 'inner' );
						$this->cut();
						Refused::because( IssueCode::StaleRevision );
					}
				)
			)
		);

		$this->assertInstanceOf( Refused::class, $error );
		$this->assertSame( array(), $this->kept() );
		$this->assert_next_works();
	}

	/** WordPress sends the statement that found no connection again, on a new one that keeps every statement by itself. */
	public function test_a_lost_connection_is_noticed_without_an_inner_call(): void {
		foreach ( array( fn() => $this->write( 'after' ), static fn() => $GLOBALS['wpdb']->query( "UPDATE {$GLOBALS['wpdb']->options} SET option_value = 'x' WHERE option_name = 'cwchoice_test_after'" ), static fn() => null ) as $write ) {
			$error = $this->catch(
				fn() => $this->database->atomically(
					function () use ( $write ): void {
						$this->write( 'before' );
						$this->cut();
						$this->catch( $write );
					}
				)
			);

			$this->assertInstanceOf( StorageFailure::class, $error );
			$this->assertSame( array(), $this->kept() );
		}

		$this->assert_next_works();
	}

	/** WordPress would take the answer of the new connection for that of the old one. */
	public function test_a_connection_that_is_lost_at_the_end_is_no_success(): void {
		$cut = function ( string $sql ): string {
			if ( 'COMMIT' === $sql ) {
				mysqli_query( $this->other->__get( 'dbh' ), 'KILL ' . mysqli_thread_id( $GLOBALS['wpdb']->__get( 'dbh' ) ) ); // phpcs:ignore WordPress.DB.RestrictedFunctions
			}

			return $sql;
		};
		add_filter( 'query', $cut );
		$error = $this->catch( fn() => $this->database->atomically( fn() => $this->write( 'before' ) ) );
		remove_filter( 'query', $cut );

		$this->assertStringContainsString( 'lost at the end of the transaction', (string) $error?->getMessage() );
		$this->assertSame( array(), $this->kept() );
		$this->assert_next_works();
	}

	private function cut(): void {
		// Past the filter for statements, which is one for all connections.
		mysqli_query( $this->other->__get( 'dbh' ), 'KILL ' . (int) $GLOBALS['wpdb']->get_var( 'SELECT CONNECTION_ID()' ) ); // phpcs:ignore WordPress.DB.RestrictedFunctions
	}

	private function assert_next_works(): void {
		$this->database->atomically( fn() => $this->database->atomically( fn() => $this->write( 'next' ) ) );
		$this->assertContains( 'next', $this->kept() );
	}

	private function write( string $row ): int {
		return $this->database->run( "UPDATE %i SET option_value = 'x' WHERE option_name = %s", Database::store_table( 'options' ), "cwchoice_test_$row" );
	}

	private function put( string ...$rows ): void {
		foreach ( $rows as $row ) {
			$this->other->query( $this->other->prepare( 'INSERT INTO %i (option_name, option_value) VALUES (%s, %s) ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)', $this->other->options, "cwchoice_test_$row", '' ) );
		}
	}

	private function value( string $row ): ?string {
		return $this->other->get_var( $this->other->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $this->other->options, "cwchoice_test_$row" ) );
	}

	/** @return list<string> */
	private function kept(): array {
		return array_values( array_filter( self::ROWS, fn( string $row ): bool => 'x' === $this->value( $row ) ) );
	}

	private function catch( Closure $work ): ?Throwable {
		try {
			$work();
		} catch ( Throwable $error ) {
			return $error;
		}

		return null;
	}
}
