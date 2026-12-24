<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Integration;

use Casoware\CustomChoices\Admin\ProductWatch;
use Casoware\CustomChoices\Catalog\SalesModes;
use Casoware\CustomChoices\Tests\Support\DefinitionStore;
use Closure;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * What staff learn when a product that a published definition needs is changed. The definition `cable` adds the sleeve
 * 601 to the cable 100, and `kit` needs a variation of the product 200.
 */
final class ProductWatchTest extends StoreTestCase {
	/** @var list<string> What each handler of the log got. */
	private array $log = array();

	protected function setUp(): void {
		parent::setUp();
		$this->act_as( 'manager' );
		DefinitionStore::publish( 'cable@7' );
		add_filter(
			'woocommerce_logger_log_message',
			function ( string $message ): string {
				$this->log[] = $message;
				return $message;
			}
		);
	}

	/**
	 * @param Closure(): mixed $change
	 * @param Closure(): mixed $repair
	 */
	#[DataProvider( 'harm' )]
	public function test_harm_is_done_logged_and_reported_until_it_is_repaired( Closure $change, string $error, ?Closure $repair ): void {
		$change();
		$this->end_request();

		$this->assertSame( array( 'cable' ), get_option( ProductWatch::OPTION ) );
		$this->assertSame( array( "The published definition cable offers or adds products that do not fit any more: $error (product 601)." ), array_values( array_unique( $this->log ) ) );

		$notice = $this->notice();
		$this->assertStringContainsString( 'definition=cable">Definition cable@7</a> (on: Cab)', $notice );

		if ( null === $repair ) {
			$this->assertStringContainsString( 'Missing product 601', $notice );
			return;
		}

		$this->assertStringContainsString( 'post=601', $notice );
		$this->assertArrayHasKey( 'cwchoice_broken', apply_filters( 'display_post_states', array(), get_post( 601 ) ) );

		$repair();
		$this->end_request();
		$this->assertSame( '', $this->notice() );
		$this->assertFalse( get_option( ProductWatch::OPTION ) );
	}

	/**
	 * @return iterable<string, array{Closure(): mixed, string, (Closure(): mixed)|null}>
	 */
	public static function harm(): iterable {
		yield 'sold only on its own' => array(
			static fn() => update_post_meta( 601, SalesModes::META, 'retail' ),
			'not_a_component',
			static fn() => update_post_meta( 601, SalesModes::META, 'component_only' ),
		);
		yield 'no mode' => array(
			static fn() => delete_post_meta( 601, SalesModes::META ),
			'not_a_component',
			static fn() => add_post_meta( 601, SalesModes::META, 'both' ),
		);
		yield 'a draft' => array(
			static fn() => self::store( array( 'status' => 'draft' ) ),
			'product_unavailable',
			static fn() => self::store( array( 'status' => 'publish' ) ),
		);
		yield 'the trash' => array(
			static fn() => wp_trash_post( 601 ),
			'product_unavailable',
			static fn() => self::store( array( 'status' => 'publish' ) ),
		);
		yield 'deleted' => array( static fn() => wp_delete_post( 601, true ), 'product_unavailable', null );
		yield 'no price' => array(
			static fn() => self::store( array( 'regular_price' => '' ) ),
			'missing_price',
			static fn() => self::store( array( 'regular_price' => '3' ) ),
		);
		yield 'no SKU' => array(
			static fn() => self::store( array( 'sku' => '' ) ),
			'missing_sku',
			static fn() => self::store( array( 'sku' => 'SLEEVE-2' ) ),
		);
		yield 'another type' => array(
			static fn() => wp_set_object_terms( 601, 'external', 'product_type' ),
			'product_unavailable',
			static fn() => wp_set_object_terms( 601, 'simple', 'product_type' ),
		);
	}

	public function test_the_product_of_a_needed_variation_counts_too(): void {
		DefinitionStore::publish( 'kit@2' );
		wp_trash_post( 200 );
		$this->end_request();

		$this->assertContains( 'kit', (array) get_option( ProductWatch::OPTION ) );
	}

	public function test_programs_are_never_stopped(): void {
		$answer = $this->rest( 'PUT', '/wc/v3/products/601', array( 'status' => 'draft' ) );
		$this->end_request();

		$this->assertSame( 200, $answer->get_status() );
		$this->assertSame( 'draft', get_post_status( 601 ) );
		$this->assertSame( array( 'cable' ), get_option( ProductWatch::OPTION ) );
	}

	public function test_harmless_changes_and_shoppers_cost_nothing(): void {
		self::store(
			array(
				'regular_price' => '5',
				'name'          => 'Sleeve',
			)
		);
		update_post_meta( 850, SalesModes::META, 'disabled' );
		$this->end_request();
		$this->assertFalse( get_option( ProductWatch::OPTION ) );

		$this->act_as( null );
		update_post_meta( 601, SalesModes::META, 'retail' );
		$before = $GLOBALS['wpdb']->num_queries;
		$this->end_request();
		$this->assertSame( $before, $GLOBALS['wpdb']->num_queries );
		$this->assertSame( array(), $this->log );
	}

	public function test_only_staff_see_the_notice(): void {
		update_post_meta( 601, SalesModes::META, 'retail' );
		$this->end_request();
		$this->act_as( 'customer' );

		$this->assertSame( '', $this->notice() );
		$this->assertSame( array(), apply_filters( 'display_post_states', array(), get_post( 601 ) ) );
	}

	/**
	 * @param array<string, string> $values
	 */
	private static function store( array $values ): void {
		$product = wc_get_product( 601 );
		$product->set_props( $values );
		$product->save();
	}

	/** What the forms of WordPress do last. The next request starts with empty caches. */
	private function end_request(): void {
		apply_filters( 'wp_redirect', '/wp-admin/edit.php', 302 );
		wp_cache_flush();
	}

	private function notice(): string {
		require_once ABSPATH . 'wp-admin/includes/admin.php';
		set_current_screen( 'edit-product' );
		$notice = $this->capture( static fn() => do_action( 'admin_notices' ) )['output'];
		unset( $GLOBALS['current_screen'] );

		return $notice;
	}
}
