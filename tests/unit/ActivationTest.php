<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Unit;

use Casoware\CustomChoices\Plugin;
use PHPUnit\Framework\TestCase;

final class ActivationTest extends TestCase {
	public static function setUpBeforeClass(): void {
		require_once __DIR__ . '/Stubs/wordpress.php';
	}

	public function test_only_administrators_and_shop_managers_get_the_capabilities(): void {
		$GLOBALS['cwchoice_test_roles'] = array(
			'administrator' => $this->role(),
			'shop_manager'  => $this->role(),
			'customer'      => $this->role(),
		);

		Plugin::activate();

		$this->assertSame(
			array(
				'administrator' => array( 'cwchoice_manage', 'cwchoice_fulfill' ),
				'shop_manager'  => array( 'cwchoice_manage', 'cwchoice_fulfill' ),
				'customer'      => array(),
			),
			array_map( static fn( object $granted ): array => $granted->caps, $GLOBALS['cwchoice_test_roles'] )
		);
	}

	private function role(): object {
		return new class() {
			/** @var list<string> */
			public array $caps = array();

			public function add_cap( string $capability ): void {
				$this->caps[] = $capability;
			}
		};
	}
}
