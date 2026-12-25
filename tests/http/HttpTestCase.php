<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Http;

use Casoware\CustomChoices\Tests\Doubles\Log;
use Casoware\CustomChoices\Tests\Support\StoreCatalog;
use PHPUnit\Framework\TestCase;
use WC_Order;

use function Casoware\CustomChoices\Tests\Doubles\placed_orders;
use function Casoware\CustomChoices\Tests\Doubles\run_actions;
use function Casoware\CustomChoices\Tests\Doubles\set_options;

/**
 * Base of the suite "http": requests to the web server of the store, each in a process of its own.
 *
 * The store is loaded in this process as well, to arrange data and to check the result. Nothing is rolled
 * back: every class starts with the store restored from its snapshot, and its tests share what they change. Only the recorded files start empty.
 */
abstract class HttpTestCase extends TestCase {
	public static function setUpBeforeClass(): void {
		require dirname( __DIR__ ) . '/env/reset.php';
		wp_cache_flush();

		// This process still has the roles that another class added. add_role() would do nothing for those.
		wp_roles()->for_site();
	}

	/** Web requests say themselves that the store has changed. This process and the workers do not. */
	public static function tearDownAfterClass(): void {
		touch( Log::FOLDER . '/dirty' );
	}

	protected function tearDown(): void {
		$violations = Log::violations();
		Log::clear();
		$this->assertSame( array(), $violations );
	}

	/** A new browser without cookies. */
	protected function shopper(): Shopper {
		return new Shopper();
	}

	/**
	 * Every order that a customer placed, oldest first.
	 *
	 * @return list<WC_Order>
	 */
	protected function placed_orders(): array {
		wp_cache_flush();

		return placed_orders();
	}

	/** The balance that the next request will see. */
	protected function stock( int $product_id ): ?int {
		wp_cache_flush();

		return wc_get_product( $product_id )->get_stock_quantity();
	}

	/**
	 * Change products like the `catalogPatch` of a vector.
	 *
	 * @param array<int, array<string, mixed>> $patches Product ID => changed keys.
	 */
	protected function patch_catalog( array $patches ): void {
		wp_cache_flush();
		StoreCatalog::patch( $patches );
	}

	/** Switch a double on, or off with null; tests/doubles/store.php lists them. */
	protected function use_double( string $name, ?string $value = '1' ): void {
		wp_cache_flush();
		set_options( array( "cwchoice_test_$name" => $value ) );
	}

	/** Run the actions that are due in Action Scheduler and return how many ran. */
	protected function run_actions(): int {
		wp_cache_flush();

		return run_actions();
	}
}
