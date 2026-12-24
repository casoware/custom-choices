<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Integration;

use Casoware\CustomChoices\Storage\StorageFailure;
use Casoware\CustomChoices\Tests\Support\DefinitionStore;
use RuntimeException;

/** Transactions inside transactions. */
final class DatabaseTest extends StoreTestCase {
	public function test_the_outermost_call_decides_about_everything(): void {
		$database   = DefinitionStore::database();
		$statements = array();
		add_filter(
			'query',
			static function ( string $sql ) use ( &$statements ): string {
				if ( 1 === preg_match( '/^(START|SAVEPOINT|RELEASE|ROLLBACK|COMMIT)/', $sql ) ) {
					$statements[] = $sql;
				}

				return $sql;
			}
		);

		try {
			$database->atomically(
				static function () use ( $database ): void {
					update_option( 'cwchoice_test_outer', '1' );
					$database->atomically( static fn() => $database->atomically( static fn() => update_option( 'cwchoice_test_inner', '1' ) ) );
					throw new RuntimeException( 'After the inner ones have ended.' );
				}
			);
		} catch ( RuntimeException $error ) {
			wp_cache_flush();
			$this->assertSame( 'After the inner ones have ended.', $error->getMessage() );
		}

		$this->assertSame( array( false, false ), array( get_option( 'cwchoice_test_outer' ), get_option( 'cwchoice_test_inner' ) ) );
		$this->assertSame( array( 'START TRANSACTION', 'SAVEPOINT `cwchoice_1`', 'SAVEPOINT `cwchoice_2`', 'RELEASE SAVEPOINT `cwchoice_2`', 'RELEASE SAVEPOINT `cwchoice_1`', 'ROLLBACK' ), $statements );
	}

	public function test_an_inner_failure_can_be_survived(): void {
		$database = DefinitionStore::database();
		$database->atomically(
			static function () use ( $database ): void {
				update_option( 'cwchoice_test_outer', '1' );

				try {
					$database->atomically(
						static function () use ( $database ): void {
							update_option( 'cwchoice_test_inner', '1' );
							$GLOBALS['wpdb']->suppress_errors();
							$database->run( 'SELECT 1 FROM no_such_table' );
						}
					);
				} catch ( StorageFailure ) {
					$GLOBALS['wpdb']->suppress_errors( false );
				}
			}
		);
		wp_cache_flush();

		$this->assertSame( array( '1', false ), array( get_option( 'cwchoice_test_outer' ), get_option( 'cwchoice_test_inner' ) ) );
	}
}
