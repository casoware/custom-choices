<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Unit;

use Casoware\CustomChoices\Requirements;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RequirementsTest extends TestCase {
	public static function setUpBeforeClass(): void {
		require_once __DIR__ . '/Stubs/wordpress.php';
	}

	/**
	 * @return array<string, array{?string, bool, string}>
	 */
	public static function versions(): array {
		return array(
			'missing'           => array( null, false, 'WooCommerce is not running' ),
			'too old'           => array( '11.2.2', false, 'version 11.2.2 is active' ),
			'loaded after boot' => array( '11.3.0', true, 'loaded too late' ),
		);
	}

	#[DataProvider( 'versions' )]
	public function test_each_failure_has_its_own_notice( ?string $version, bool $met, string $notice ): void {
		$this->assertSame( $met, Requirements::is_met( $version ) );
		$this->assertStringContainsString( $notice, Requirements::message( $version ) );
	}
}
