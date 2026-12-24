<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Integration;

use Casoware\CustomChoices\Plugin;
use Casoware\CustomChoices\Storage\Maintenance;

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
