<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Http;

use Casoware\CustomChoices\Storage\Database;
use Casoware\CustomChoices\Storage\Maintenance;
use Casoware\CustomChoices\Storage\Migrator;
use Casoware\CustomChoices\Storage\References;
use Casoware\CustomChoices\Storage\Revisions;
use Casoware\CustomChoices\Storage\Schema;
use Casoware\CustomChoices\Storage\StoredRevision;
use Casoware\CustomChoices\Tests\Support\DefinitionStore;

/** Storage under real competition: every worker is a process with its own connection. */
final class StorageTest extends HttpTestCase {
	public function test_of_parallel_publishes_one_wins(): void {
		$stored = DefinitionStore::open()->create( 'Cable', DefinitionStore::fixture( 'cable@7' ) );

		for ( $round = 0; $round < 5; $round++ ) {
			$lock     = $round + 1;
			$expected = 0 === $round ? null : 6 + $round;
			$results  = Worker::together( array_map( static fn(): Worker => new Worker( 'publish', array( 'cable', $lock, $expected ) ), range( 1, 4 ) ) );
			sort( $results );

			$this->assertSame( array( 7 + $round, 'stale_revision', 'stale_revision', 'stale_revision' ), $results );
			$this->assertSame( array( 7 + $round, $lock + 1 ), array( DefinitionStore::open()->find( 'cable' )?->published_revision, DefinitionStore::open()->find( 'cable' )?->lock_version ) );
		}

		$history = ( new Revisions( DefinitionStore::database() ) )->history( $stored->id );
		$this->assertSame( array( 11, 10, 9, 8, 7 ), array_map( static fn( StoredRevision $revision ): int => $revision->revision, $history ) );
	}

	public function test_a_lease_lets_one_process_in_at_a_time(): void {
		$file = (string) tempnam( sys_get_temp_dir(), 'cwchoice' );
		$done = Worker::together( array_map( static fn(): Worker => new Worker( 'count', array( $file, 10 ) ), range( 1, 6 ) ) );

		$this->assertSame( array_fill( 0, 6, 'done' ), $done );
		$this->assertSame( '60', file_get_contents( $file ) );
		$this->assertSame( '0', $this->leases( 'counter' ) );
		unlink( $file );
	}

	public function test_the_lease_of_a_dead_process_is_taken_over_once(): void {
		$this->assertNull( Worker::run( 'take_and_die', array( 'dead', 2 ) ) );
		$this->assertSame( '1', $this->leases( 'dead' ) );

		$taken = Worker::together( array_map( static fn(): Worker => new Worker( 'take', array( 'dead', 60, 5 ) ), range( 1, 4 ) ) );
		sort( $taken );
		$this->assertSame( array( false, false, false, true ), $taken );
	}

	public function test_an_interrupted_migration_resumes_and_keeps_the_data(): void {
		$id = DefinitionStore::open()->find( 'mat' )->id ?? DefinitionStore::publish( 'mat@1' )->id;

		$this->assertNull( Worker::run( 'migrate_and_die', array( 3, array( 'refs', 'requests', 'scopes' ), Database::table( 'requests' ) . '` (' ) ) );
		$this->assertSame( array( '4', array( 'definitions', 'revisions', 'refs', 'locks' ) ), $this->version_and_tables() );
		$this->assertSame( '1', $this->leases( 'migration' ), 'The dead process holds the lease until it expires.' );

		$GLOBALS['wpdb']->query( $GLOBALS['wpdb']->prepare( "UPDATE %i SET expires_at = '2020-01-01'", Database::table( 'locks' ) ) );

		$requests = array_map( fn(): array => $this->shopper()->request( 'GET', '/product/adapter/' ), range( 1, 4 ) );
		$this->assertSame( array( 200, 200, 200, 200 ), array_map( static fn( Response $response ): int => $response->status, Shopper::parallel( $requests ) ) );
		$this->assertSame( array( '6', Schema::TABLES ), $this->version_and_tables() );
		$this->assertSame( '0', $this->leases( 'migration' ) );
		$this->assertSame( 'mat@1', ( new Revisions( DefinitionStore::database() ) )->get( $id, 1 )?->key() );

		// The upgrade also asks for the entries of the new tables.
		$index = new References( DefinitionStore::database() );
		$this->assertContains( 'mat', $index->check()->outdated );
		$this->assertTrue( as_has_scheduled_action( Maintenance::INDEX ) );
		do_action( Maintenance::INDEX, 0 );
		$this->assertSame( array(), $index->check()->outdated );
	}

	public function test_a_first_start_with_parallel_requests_creates_every_table_once(): void {
		foreach ( Schema::TABLES as $table ) {
			$GLOBALS['wpdb']->query( $GLOBALS['wpdb']->prepare( 'DROP TABLE %i', Database::table( $table ) ) );
		}

		delete_option( Migrator::OPTION );
		$requests = array_map( fn(): array => $this->shopper()->request( 'GET', '/product/adapter/' ), range( 1, 6 ) );
		$this->assertSame( array_fill( 0, 6, 200 ), array_map( static fn( Response $response ): int => $response->status, Shopper::parallel( $requests ) ) );
		$this->assertSame( array( '6', Schema::TABLES ), $this->version_and_tables() );
	}

	private function leases( string $name ): ?string {
		return DefinitionStore::database()->value( 'SELECT COUNT(*) FROM %i WHERE name = %s', Database::table( 'locks' ), $name );
	}

	/**
	 * @return array{mixed, list<string>}
	 */
	private function version_and_tables(): array {
		wp_cache_flush();

		return array( get_option( Migrator::OPTION ), Tasks::tables() );
	}
}
