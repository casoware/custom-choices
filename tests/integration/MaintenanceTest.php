<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Integration;

use Casoware\CustomChoices\Plugin;
use Casoware\CustomChoices\Storage\CheckRecords;
use Casoware\CustomChoices\Storage\Database;
use Casoware\CustomChoices\Storage\Leases;
use Casoware\CustomChoices\Storage\Maintenance;
use Casoware\CustomChoices\Tests\Support\DefinitionStore;

final class MaintenanceTest extends StoreTestCase {
	public function test_the_cleanup_is_scheduled_once_while_the_plugin_is_active(): void {
		$this->assertSame( 1, $this->scheduled(), 'Activation scheduled it.' );

		do_action( 'action_scheduler_ensure_recurring_actions' );
		$this->assertSame( 1, $this->scheduled() );

		Plugin::deactivate();
		$this->assertSame( 0, $this->scheduled() );

		do_action( 'action_scheduler_ensure_recurring_actions' );
		$this->assertSame( 1, $this->scheduled() );
	}

	/** The hook as the plugin has registered it, with an abandoned check beside one that somebody still waits for. */
	public function test_the_cleanup_removes_only_checks_that_have_expired(): void {
		$records = new CheckRecords( DefinitionStore::database() );
		$this->fix_clock( '2026-10-01T10:00:00Z' );
		$records->save( 'abandoned', array( 'parts' => 1 ) );
		$this->fix_clock( '2026-10-01T10:10:00Z' );
		$records->save( 'running', array( 'parts' => 2 ) );
		$this->fix_clock( '2026-10-01T10:16:00Z' );
		$this->assertNotFalse( get_option( 'cwchoice_check_abandoned' ), 'Nobody has removed it yet.' );

		do_action( Maintenance::CLEANUP );
		wp_cache_flush();

		// The row itself, because load() hides what has expired.
		$this->assertFalse( get_option( 'cwchoice_check_abandoned' ) );
		$this->assertSame( array( 'parts' => 2 ), $records->load( 'running' )['data'] ?? null );
	}

	/** A shop that never ran the job has more to remove than one action should. */
	public function test_expired_rows_go_in_small_steps(): void {
		$this->fix_clock( '2026-05-08 10:00:00' );
		$this->fill( 20500 );
		$largest = 0;
		$count   = static function ( string $query ) use ( &$largest ): string {
			$largest = max( $largest, preg_match( '/^DELETE.*cwchoice_requests.* LIMIT (\d+)$/s', $query, $found ) ? (int) $found[1] : 0 );
			return $query;
		};
		add_filter( 'query', $count );

		do_action( Maintenance::CLEANUP );
		$this->assertSame( array( 1000, 501 ), array( $largest, $this->rows() ), 'One that is not expired stays' );
		$this->assertSame( array( '2026-05-08 10:00:00' ), $this->sweeps() );

		do_action( Maintenance::SWEEP );
		$this->assertSame( 1, $this->rows() );
	}

	public function test_a_failed_cleanup_is_tried_again_in_an_hour(): void {
		$this->fix_clock( '2026-05-08 10:00:00' );
		$this->fill( 3 );
		( new Leases() )->acquire( 'cleanup-test', 10 );
		$this->fix_clock( '2026-05-08 11:00:00' );
		$break = static fn( string $query ): string => preg_match( '/^DELETE.*cwchoice_requests/s', $query ) ? 'DELETE FROM not_there' : $query;
		add_filter( 'query', $break );
		$GLOBALS['wpdb']->suppress_errors( true );

		do_action( Maintenance::CLEANUP );
		do_action( Maintenance::CLEANUP );
		$GLOBALS['wpdb']->suppress_errors( false );
		remove_filter( 'query', $break );
		$this->assertSame( 4, $this->rows() );
		$this->assertSame( '0', DefinitionStore::database()->value( 'SELECT COUNT(*) FROM %i', Database::table( 'locks' ) ), 'The leases do not wait for it' );
		$this->assertSame( array( '2026-05-08 12:00:00' ), $this->sweeps(), 'Once' );

		do_action( Maintenance::SWEEP );
		$this->assertSame( 1, $this->rows() );
	}

	/** Requests of a guest: so many that have expired, and one that has not. */
	private function fill( int $expired ): void {
		$digits = '(SELECT 0 n UNION SELECT 1 UNION SELECT 2 UNION SELECT 3 UNION SELECT 4 UNION SELECT 5 UNION SELECT 6 UNION SELECT 7 UNION SELECT 8 UNION SELECT 9)';
		$insert = "INSERT INTO %i (session_hash, request_id, input_hash, state, group_id, expires_at)
			SELECT REPEAT('a', 64), CONCAT(%s, a.n, b.n, c.n, d.n, e.n), REPEAT('b', 64), 'done', UUID(), %s FROM $digits a, $digits b, $digits c, $digits d, $digits e LIMIT %d";
		$this->assertSame( $expired, DefinitionStore::database()->run( $insert, Database::table( 'requests' ), 'expired-', '2026-05-08 09:59:59', $expired ) );
		$this->assertSame( 1, DefinitionStore::database()->run( $insert, Database::table( 'requests' ), 'current-', '2026-05-09 00:00:00', 1 ) );
	}

	private function rows(): int {
		return (int) DefinitionStore::database()->value( 'SELECT COUNT(*) FROM %i', Database::table( 'requests' ) );
	}

	/**
	 * @return list<string> When the rest is due.
	 */
	private function sweeps(): array {
		$due = array();

		foreach ( as_get_scheduled_actions(
			array(
				'hook'   => Maintenance::SWEEP,
				'status' => 'pending',
			)
		) as $action ) {
			$schedule = $action->get_schedule();
			$this->assertInstanceOf( \ActionScheduler_SimpleSchedule::class, $schedule );
			$due[] = $schedule->get_date()->format( 'Y-m-d H:i:s' );
		}

		return $due;
	}

	private function scheduled(): int {
		return count(
			as_get_scheduled_actions(
				array(
					'hook'   => Maintenance::CLEANUP,
					'status' => 'pending',
				),
				'ids'
			)
		);
	}
}
