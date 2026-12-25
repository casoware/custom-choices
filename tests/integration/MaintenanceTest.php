<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Integration;

use Casoware\CustomChoices\Plugin;
use Casoware\CustomChoices\Storage\CheckRecords;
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
