<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Integration;

use Casoware\CustomChoices\Admin\ProductModes;
use Casoware\CustomChoices\Catalog\SalesModes;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use WC_Admin_Meta_Boxes;
use WC_Admin_Post_Types;

/** The field "Sales channels", sent through the forms of WooCommerce. */
final class ProductModesTest extends StoreTestCase {
	protected function setUp(): void {
		parent::setUp();
		$this->act_as( 'manager' );
		$this->reset_meta_boxes();
	}

	protected function tearDown(): void {
		$this->reset_meta_boxes();
		parent::tearDown();
	}

	/**
	 * @param array<string, string> $changes Of the request.
	 */
	#[DataProvider( 'forms' )]
	public function test_the_product_form_stores_the_choice( array $changes, string $expected, bool $has_error = false ): void {
		update_post_meta( 601, SalesModes::META, 'component_only' );

		$this->submit( 601, $changes );

		$this->assertSame( $expected, self::mode( 601 ) );
		$this->assertCount( $has_error ? 1 : 0, WC_Admin_Meta_Boxes::$meta_box_errors );
	}

	/**
	 * @return iterable<string, array{0: array<string, string>, 1: string, 2?: bool}>
	 */
	public static function forms(): iterable {
		yield 'another mode' => array( array( 'cwchoice_sales_mode' => 'both' ), 'both' );
		yield 'no mode of its own' => array( array( 'cwchoice_sales_mode' => '' ), '' );
		yield 'a form without the field' => array( array(), 'component_only' );
		yield 'a wrong value' => array( array( 'cwchoice_sales_mode' => 'free' ), 'component_only', true );
		yield 'a wrong nonce' => array(
			array(
				'cwchoice_sales_mode'    => 'both',
				'woocommerce_meta_nonce' => 'wrong',
			),
			'component_only',
		);
	}

	public function test_only_people_who_may_edit_the_product_change_it(): void {
		$this->act_as( 'customer' );
		$this->submit( 601, array( 'cwchoice_sales_mode' => 'both' ) );
		$this->assertSame( 'component_only', self::mode( 601 ) );

		// Even where somebody else calls the hook without a check.
		$_REQUEST['cwchoice_sales_mode'] = 'both';
		$product                         = wc_get_product( 601 );
		( new ProductModes() )->save( $product );
		$this->assertSame( 'component_only', $product->get_meta( SalesModes::META ) );
	}

	public function test_saving_a_product_never_gives_it_a_mode(): void {
		delete_post_meta( 850, SalesModes::META );
		$this->submit( 850, array( 'cwchoice_sales_mode' => '' ) );
		$this->assertFalse( metadata_exists( 'post', 850, SalesModes::META ) );

		update_post_meta( 850, SalesModes::META, 'someday' );
		require_once WC()->plugin_path() . '/includes/admin/wc-meta-box-functions.php';
		$form = $this->capture( static fn() => ProductModes::render( 850 ) )['output'];
		$this->assertStringContainsString( '<option value="someday" selected=\'selected\'>', $form );
		$this->submit( 850, array( 'cwchoice_sales_mode' => 'someday' ) );
		$this->assertSame( 'someday', self::mode( 850 ) );
		$this->assertSame( array(), WC_Admin_Meta_Boxes::$meta_box_errors );
	}

	public function test_a_closed_product_leaves_the_shop(): void {
		$this->submit( 850, array( 'cwchoice_sales_mode' => 'component_only' ) );

		$this->assertSame( 'hidden', wc_get_product( 850 )->get_catalog_visibility() );
	}

	public function test_variations_are_stored_by_their_own_request(): void {
		$this->save_variations( array( 1 => 'both' ) );
		$this->assertSame( '', self::mode( 101 ) );
		$this->assertSame( 'both', self::mode( 102 ) );

		$answer = $this->save_variations( array( 1 => 'free' ) );
		$this->assertStringContainsString( 'does not exist', $answer );
		$this->assertSame( 'both', self::mode( 102 ) );

		$this->save_variations( array( 1 => 'retail' ), 'wrong' );
		$this->assertSame( 'both', self::mode( 102 ) );

		$this->act_as( 'customer' );
		$this->save_variations( array( 1 => 'retail' ) );
		$this->assertSame( 'both', self::mode( 102 ) );
	}

	/**
	 * @param array<string, string> $changes Of the request.
	 */
	#[DataProvider( 'bulk_edits' )]
	public function test_the_bulk_edit_changes_a_mode_only_when_asked( array $changes, string $expected ): void {
		$_REQUEST = $changes + array(
			'woocommerce_bulk_edit'        => '1',
			'woocommerce_quick_edit_nonce' => wp_create_nonce( 'woocommerce_quick_edit_nonce' ),
		);
		( new WC_Admin_Post_Types() )->bulk_and_quick_edit_save_post( 601, get_post( 601 ) );
		wp_cache_flush();

		$this->assertSame( $expected, self::mode( 601 ) );
	}

	/**
	 * @return iterable<string, array{array<string, string>, string}>
	 */
	public static function bulk_edits(): iterable {
		yield 'no change' => array( array( 'cwchoice_bulk_sales_mode' => '' ), 'component_only' );
		yield 'a mode' => array( array( 'cwchoice_bulk_sales_mode' => 'both' ), 'both' );
		yield 'back to WooCommerce' => array( array( 'cwchoice_bulk_sales_mode' => 'follow' ), '' );
		yield 'a wrong value' => array( array( 'cwchoice_bulk_sales_mode' => 'free' ), 'component_only' );
		yield 'a wrong nonce' => array(
			array(
				'cwchoice_bulk_sales_mode'     => 'both',
				'woocommerce_quick_edit_nonce' => 'wrong',
			),
			'component_only',
		);
	}

	/** @phpstan-impure */
	private static function mode( int $id ): mixed {
		return get_post_meta( $id, SalesModes::META, true );
	}

	/**
	 * Save a product as its screen does.
	 *
	 * @param array<string, string> $fields
	 */
	private function submit( int $id, array $fields ): void {
		$product  = wc_get_product( $id );
		$form     = $fields + array(
			'post_ID'                => (string) $id,
			'woocommerce_meta_nonce' => wp_create_nonce( 'woocommerce_save_data' ),
			'product-type'           => $product->get_type(),
			'_sku'                   => $product->get_sku(),
			'_regular_price'         => $product->get_regular_price(),
		);
		$_POST    = $form;
		$_REQUEST = $form;

		$this->reset_meta_boxes();
		( new WC_Admin_Meta_Boxes() )->save_meta_boxes( $id, get_post( $id ) );
		wp_cache_flush();
	}

	/**
	 * @param array<int, string> $modes By the position in the form, of the variations 101 and 102.
	 */
	private function save_variations( array $modes, ?string $nonce = null ): string {
		$form     = array(
			'security'                     => $nonce ?? wp_create_nonce( 'save-variations' ),
			'product_id'                   => '100',
			'product-type'                 => 'variable',
			'variable_post_id'             => array( '101', '102' ),
			'variable_enabled'             => array( 'on', 'on' ),
			'variable_sku'                 => array( 'CAB-BLK', 'CAB-BLU' ),
			'variable_regular_price'       => array( '40', '45' ),
			'variable_cwchoice_sales_mode' => $modes,
		);
		$_POST    = $form;
		$_REQUEST = $form;
		add_filter( 'wp_doing_ajax', '__return_true' );
		$answer = $this->capture( static fn() => do_action( 'wp_ajax_woocommerce_save_variations' ) );
		remove_filter( 'wp_doing_ajax', '__return_true' );
		wp_cache_flush();

		return $answer['output'];
	}

	/** WooCommerce saves one product in a request. */
	private function reset_meta_boxes(): void {
		( new ReflectionProperty( WC_Admin_Meta_Boxes::class, 'saved_meta_boxes' ) )->setValue( null, false );
		WC_Admin_Meta_Boxes::$meta_box_errors = array();
	}
}
