<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Integration;

use Casoware\CustomChoices\Engine\IssueCode;
use Casoware\CustomChoices\Storage\Database;
use Casoware\CustomChoices\Storage\Lease;
use Casoware\CustomChoices\Storage\Leases;
use Casoware\CustomChoices\Storage\Refused;
use Casoware\CustomChoices\Tests\Support\DefinitionStore;
use RuntimeException;

final class LeasesTest extends StoreTestCase {
	private Leases $leases;

	private string $name;

	protected function setUp(): void {
		parent::setUp();
		$this->leases = new Leases();
		$this->name   = Leases::session( bin2hex( random_bytes( 32 ) ) );
	}

	protected function tearDown(): void {
		// Leases do not take part in the transaction of the test.
		$this->fix_clock( '2100-01-01' );
		$this->leases->delete_expired( 1000 );
		parent::tearDown();
	}

	public function test_a_lease_has_one_holder_until_it_expires(): void {
		$this->fix_clock( '2026-05-01 10:00:00' );
		$first = $this->leases->acquire( $this->name, 10 );
		$this->assertInstanceOf( Lease::class, $first );
		$this->assertNull( $this->leases->acquire( $this->name, 10 ) );

		$this->fix_clock( '2026-05-01 10:00:10' );
		$this->assertNull( $this->leases->acquire( $this->name, 10 ), 'Ten seconds are not over within the tenth second.' );

		$this->fix_clock( '2026-05-01 10:00:11' );
		$second = $this->leases->acquire( $this->name, 10 );
		$this->assertInstanceOf( Lease::class, $second );

		$this->assertFalse( $this->leases->extend( $first, 10 ), 'The first holder learns that it lost the lease.' );
		$this->leases->release( $first );
		$this->assertNull( $this->leases->acquire( $this->name, 10 ), 'Only the owner releases.' );

		$this->assertTrue( $this->leases->extend( $second, 60 ) );
		$this->fix_clock( '2026-05-01 10:01:00' );
		$this->assertNull( $this->leases->acquire( $this->name, 10 ) );

		$this->leases->release( $second );
		$this->assertInstanceOf( Lease::class, $this->leases->acquire( $this->name, 10 ) );
	}

	public function test_an_expired_lease_that_nobody_took_can_be_extended(): void {
		$this->fix_clock( '2026-05-01 10:00:00' );
		$lease = $this->leases->acquire( $this->name, 10 );
		$this->fix_clock( '2026-05-01 11:00:00' );

		$this->assertTrue( $this->leases->extend( $lease, 10 ) );
		$this->assertNull( $this->leases->acquire( $this->name, 10 ) );
	}

	public function test_hold_releases_after_success_and_failure(): void {
		$this->assertSame( 'result', $this->leases->hold( $this->name, 10, 0, static fn(): string => 'result' ) );

		try {
			$this->leases->hold( $this->name, 10, 0, static fn() => throw new RuntimeException( 'stop' ) );
		} catch ( RuntimeException $error ) {
			$this->assertSame( 'stop', $error->getMessage() );
		}

		$this->leases->hold(
			$this->name,
			10,
			0,
			function (): void {
				try {
					$this->leases->hold( $this->name, 10, 0, fn() => $this->fail( 'Two holders.' ) );
				} catch ( Refused $refused ) {
					$this->assertSame( IssueCode::LeaseBusy, $refused->error );
				}
			}
		);
	}

	/** This test runs in a transaction, as every one here. An older snapshot in it must neither mislead a lease nor be lost. */
	public function test_a_surrounding_transaction_changes_nothing(): void {
		$others = new Leases();
		$read   = fn(): ?string => DefinitionStore::database()->value( 'SELECT owner FROM %i WHERE name = %s', Database::table( 'locks' ), $this->name );
		update_option( 'cwchoice_test_a', '1' );
		$this->assertNull( $read() );

		$other = $others->acquire( $this->name, 10 );
		$this->assertNull( $read(), 'The snapshot does not know the lease.' );
		$this->assertNull( $this->leases->acquire( $this->name, 10 ) );

		$others->release( $other );
		$lease = $this->leases->acquire( $this->name, 10 );
		$this->assertInstanceOf( Lease::class, $lease );

		$GLOBALS['wpdb']->query( 'SAVEPOINT cwchoice_test' );
		$GLOBALS['wpdb']->query( 'ROLLBACK TO SAVEPOINT cwchoice_test' );
		$this->assertNull( $others->acquire( $this->name, 10 ), 'The lease is visible before the transaction ends.' );

		wp_cache_flush();
		$this->assertSame( '1', get_option( 'cwchoice_test_a' ), 'The transaction is still there.' );
	}
}
